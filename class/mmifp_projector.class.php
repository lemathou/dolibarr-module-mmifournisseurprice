<?php
/* Copyright (C) 2026 Mathieu Moulin <mathieu@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    class/mmifp_projector.class.php
 * \ingroup mmifournisseurprice
 * \brief   Projection du prix d'achat staging vers le tarif reel Dolibarr,
 *          avec journalisation qualifiee et idempotence par empreinte (RM1800).
 *
 * Logique unique partagee par la fiche de revue (unitaire) et l'action
 * « projeter tout le lot » (masse).
 */
require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.class.php';
require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.product.class.php';
require_once dirname(__FILE__).'/mmifp_price_journal.class.php';

class MMIFP_Projector
{
	/**
	 * Applique un prix d'achat a un produit (tarif fournisseur), trace et idempotent.
	 * Ne gere PAS la transaction : l'appelant ouvre/ferme begin()/commit().
	 *
	 * @param  DoliDB           $db
	 * @param  User             $user
	 * @param  object           $conf
	 * @param  object           $item     Ligne staging (champs prix/hausse/famille)
	 * @param  ProductFournisseur $product Produit cible deja charge (ou cree)
	 * @param  float            $buyprice Prix d'achat a appliquer
	 * @param  float            $tva
	 * @param  bool             $isCreate Vrai si le produit vient d'etre cree
	 * @param  array|null       $policy   Qualification du lot (cf. batchPolicy). NULL = a charger
	 *                                     depuis le lot de la ligne ; ce n'est PAS un mode sans garde-fou.
	 * @param  bool             $force    FORCAGE explicite (H1) : outrepasse la retouche manuelle
	 *                                     protegee, le veto d'anteriorite (stale) et FILL. N'outrepasse
	 *                                     PAS le refus de creation croisee (SUPPLIER_REF_XSOC). Le
	 *                                     forcage ecrit ET journalise (fk_user + note), il ne contourne
	 *                                     jamais la trace : l'audit montre qui a passe outre.
	 * @return array  array('status'=>'applied'|'skipped'|'stale'|'protected'|'error', 'error'=>string,
	 *                'pfp'=>int, 'old'=>float|null, 'new'=>float, 'forced'=>bool)
	 */
	public static function applyPriceToProduct($db, $user, $conf, $item, $product, $buyprice, $tva, $isCreate = false, $policy = null, $force = false)
	{
		$P = MAIN_DB_PREFIX;
		$ref_fourn = (string) $item->ref_fourn;
		$out = array('status' => 'error', 'error' => '', 'pfp' => 0, 'old' => null, 'new' => (float) $buyprice);

		// La politique du lot n'est JAMAIS optionnelle : sans elle, les garde-fous (retouche
		// manuelle, FILL, anteriorite) etaient tous desactives et la provenance retombait sur
		// un 1er janvier fictif. L'appelant peut la fournir (projection en masse, qui la lit
		// une fois pour tout le lot) ; sinon on la charge ici depuis le lot de la ligne.
		if (!is_array($policy)) {
			$policy = self::batchPolicy($db, (int) $item->batch_id);
		}

		// Contexte de tracabilite. La PROVENANCE est une date d'effet (effective_date du
		// lot) : deux grilles d'une meme annee se distinguent. valid_year reste derive
		// pour l'affichage/legacy.
		$effDate = !empty($policy['effective_date']) ? substr((string) $policy['effective_date'], 0, 10) : null;
		if ($effDate === null && !empty($item->pricing_valid_year)) {
			$effDate = sprintf('%04d-01-01', (int) $item->pricing_valid_year);
		}
		$validYear = $effDate !== null ? (int) substr($effDate, 0, 4)
			: (!empty($item->pricing_valid_year) ? (int) $item->pricing_valid_year : (int) dol_print_date(dol_now(), '%Y'));
		$hikeDate = null;
		$rh = $db->query("SELECT MAX(effective_date) d FROM ".$P."mmifp_supplier_hike
			WHERE fk_soc = ".((int) $item->fk_soc)." AND effective_date <= '".$db->idate(dol_now())."'");
		if ($rh && ($oh = $db->fetch_object($rh)) && $oh->d) {
			$hikeDate = $oh->d;
		}
		$srcType = in_array($item->price_net_source, array('NEGOTIATED', 'GRID')) ? $item->price_net_source : ($isCreate ? 'CREATE' : 'MANUAL');
		$srcLabel = MMIFP_PriceJournal::buildLabel($item, self::supplierName($db, (int) $item->fk_soc), $effDate);
		// H1 : un forcage reste tracable. On PREFIXE la qualification (visible au journal) et on
		// pose une note nominative ; la qualification reelle (negocie/remise) est conservee apres.
		if ($force) {
			$srcLabel = '⚠ forcé — '.$srcLabel;
		}
		$forceNote = $force ? ('forçage manuel (garde-fou outrepassé) — utilisateur #'.((int) $user->id)) : '';
		$newFingerprint = MMIFP_PriceJournal::fingerprint($effDate !== null ? $effDate : $validYear, $hikeDate, $buyprice);

		// Ligne tarif existante (ancien prix + idempotence)
		$existingPfp = 0;
		$oldPrice = null;
		if (!$isCreate) {
			$rq = $db->query("SELECT rowid, price FROM ".$P."product_fournisseur_price
				WHERE fk_product = ".((int) $product->id)." AND fk_soc = ".((int) $item->fk_soc)."
				AND ref_fourn = '".$db->escape($ref_fourn)."' ORDER BY rowid LIMIT 1");
			if ($rq && ($op = $db->fetch_object($rq))) {
				$existingPfp = (int) $op->rowid;
				$oldPrice = is_null($op->price) ? null : (float) $op->price;
			}
		}
		$out['old'] = $oldPrice;

		// Rapprochement croise (reference seule, sans controle du fournisseur) : on refuse de
		// CREER une ligne tarif chez un fournisseur qui n'a pas encore ce produit. C'est ce
		// chemin qui avait attribue le prix d'un tube de colle a une pompe a chaleur, via une
		// reference partagee. Mettre a jour une ligne existante reste permis : dans ce cas le
		// couple (produit, fournisseur) est deja etabli, ce n'est plus une supposition.
		if (!$isCreate && $existingPfp == 0 && !empty($item->match_strategy)
			&& $item->match_strategy === 'SUPPLIER_REF_XSOC') {
			$db->query("UPDATE ".$P."mmifp_crawl_staging
				SET needs_review = 1, review_note = '".$db->escape('Projection refusée : rapprochement par référence seule, et ce produit n\'a pas de ligne tarif chez ce fournisseur. Créer la ligne manuellement si le rapprochement est juste.')."'
				WHERE rowid = ".((int) $item->rowid));
			$out['status'] = 'protected';
			return $out;
		}

		$skip = false;
		$protected = false;
		$stale = false; // grille plus ancienne que celle deja appliquee -> refus motive
		$mode = $policy['apply_mode'];

		// Provenance outil (dernier prix ecrit + sa date d'effet). Sert a la fois au
		// garde-fou retouche manuelle et au veto d'anteriorite. REPLACE_ALL est un
		// override explicite : ni provenance, ni garde-fou.
		$prov = array('has' => false, 'date' => null, 'price' => null);
		if (!$isCreate && $existingPfp > 0 && $mode !== 'REPLACE_ALL') {
			$prov = self::existingProvenance($db, (int) $product->id, (int) $item->fk_soc, $ref_fourn, $existingPfp);
		}

		// 1) Garde-fou RETOUCHE MANUELLE, evalue AVANT tout raccourci.
		//    Le court-circuit par empreinte (2) ne consulte que le journal, jamais le prix
		//    vif : une correction faite hors outil passait donc pour « deja a jour », sans
		//    signalement, la base et l'outil divergeant en silence.
		//    H1 : un forcage explicite outrepasse ce garde-fou (mais journalise le forcage).
		if (!$force && $prov['has'] && $prov['price'] !== null && $oldPrice !== null
			&& abs((float) $oldPrice - (float) $prov['price']) > 0.005) {
			$protected = true;
		}

		// 2) Idempotence : bareme deja applique a l'identique sur cette ligne tarif.
		//    H1 : sous forcage on n'esquive pas, on ecrit une trace de forcage (sans dommage).
		if (!$force && !$protected && $existingPfp > 0) {
			$lastFp = MMIFP_PriceJournal::lastFingerprint($db, $existingPfp);
			if ($lastFp !== null && $lastFp === $newFingerprint) {
				$skip = true;
			}
		}

		// 3) Politique d'application qualifiee par le lot (grille ABSOLUE). $policy est
		//    toujours un tableau (cf. batchPolicy) : aucun chemin ne projette sans garde-fou.
		//    H1 : le forcage outrepasse FILL et le veto d'anteriorite (stale).
		if (!$force && !$protected && !$skip && !$isCreate && $existingPfp > 0) {
			if ($mode === 'FILL') {
				$skip = true; // prix deja present -> intact
			} elseif ($mode === 'REPLACE_STALE' && $prov['has']
				&& $prov['date'] !== null && $effDate !== null) {
				if ($prov['date'] > $effDate) {
					// VETO D'ANTERIORITE : une grille plus ancienne que celle deja appliquee
					// ne doit JAMAIS ecraser, quel que soit le prix. C'est un veto a part
					// entiere, pas une condition du raccourci ci-dessous : les confondre
					// laissait une vieille grille remplacer un tarif recent des lors que
					// les prix differaient.
					$skip = true;
					$stale = true;
				} elseif ($prov['date'] === $effDate
					&& $oldPrice !== null && abs((float) $oldPrice - (float) $buyprice) < 0.005) {
					$skip = true; // deja a jour a cette meme date, au bon prix
				}
			}
		}

		// Retouche manuelle protegee : on n'ecrase pas, on flague pour revue.
		if ($protected) {
			$db->query("UPDATE ".$P."mmifp_crawl_staging
				SET needs_review = 1, review_note = '".$db->escape('Retouche manuelle protégée : grille '.($effDate !== null ? $effDate : '').' non appliquée (prix modifié hors outil)')."'
				WHERE rowid = ".((int) $item->rowid));
			$out['pfp'] = $existingPfp;
			$out['status'] = 'protected';
			return $out;
		}

		// R1 : snapshot du PV AVANT l'ecriture (l'ecriture du prix d'achat declenche la
		// cascade de triggers qui recalcule le PV ; on capture donc l'etat d'avant pour
		// pouvoir le restaurer a l'identique au rollback). Uniquement sur le chemin ecrivant.
		$sellBefore = array();
		if (!$skip) {
			$sellBefore = MMIFP_PriceJournal::sellPrices($db, (int) $product->id);
			$ret = $product->add_fournisseur($user, $item->fk_soc, $ref_fourn, 1);
			if ($ret < 0 && $ret != -3) {
				$out['error'] = $product->error;
				return $out;
			}
			$supplier = new Fournisseur($db);
			$supplier->fetch($item->fk_soc);
			// NB : on ne renseigne PAS le code-barres de la ligne tarif depuis l'EAN.
			// Dolibarr impose l'unicite globale (barcode, type, entity) sur
			// product_fournisseur_price ; or un meme EAN est partage entre fournisseurs
			// pour un meme produit -> collision. L'EAN reste trace en staging/journal.
			$ret = $product->update_buyprice(1, $buyprice, $user, 'HT', $supplier, 0, $ref_fourn, $tva, 0, 0, 0, 0, 0, '', array(), '', 0, 'HT', 1, '', '', '', '');
			if ($ret < 0) {
				$out['error'] = $product->error;
				return $out;
			}
		}

		$pfpid = $skip ? $existingPfp : (int) $product->product_fourn_price_id;
		$out['pfp'] = $pfpid;

		if (!$skip) {
			// R1 : snapshot du PV APRES la cascade de triggers (PV = f(prix d'achat)).
			$sellAfter = MMIFP_PriceJournal::sellPrices($db, (int) $product->id);
			$sd = MMIFP_PriceJournal::diffSell($sellBefore, $sellAfter);
			MMIFP_PriceJournal::record($db, $user, array(
				'entity'       => (int) $conf->entity,
				'fk_soc'       => (int) $item->fk_soc,
				'fk_product'   => (int) $product->id,
				'fk_pfp'       => $pfpid,
				'fk_batch'     => (int) $item->batch_id,
				'fk_staging'   => (int) $item->rowid,
				'ref_fourn'    => $ref_fourn,
				'source_type'  => $srcType,
				'source_label' => $srcLabel,
				'valid_year'   => $validYear,
				'effective_date' => $effDate,
				'hike_date'    => $hikeDate,
				'old_price'    => $oldPrice,
				'new_price'    => $buyprice,
				'fingerprint'  => $newFingerprint,
				'note'         => $forceNote,
				// R1 : lien achat <-> vente
				'old_sell'     => $sd['old'],
				'new_sell'     => $sd['new'],
				'sell_changed' => $sd['changed'] ? 1 : 0,
				'sell_snapshot' => $sd['snapshot'],
			));
		}

		// Marque la ligne staging projetee
		$db->query("UPDATE ".$P."mmifp_crawl_staging
			SET match_status='PROJECTED', fk_product=".((int) $product->id).",
				fk_product_fournisseur_price=".($pfpid > 0 ? $pfpid : 'NULL').",
				match_strategy=".($isCreate ? "'CREATED'" : "match_strategy").",
				reviewer_user_id=".((int) $user->id).", reviewed_at='".$db->idate(dol_now())."'
			WHERE rowid=".((int) $item->rowid));

		$out['forced'] = (bool) $force;
		$out['status'] = $stale ? 'stale' : ($skip ? 'skipped' : 'applied');
		return $out;
	}

	/**
	 * Projette UNE ligne staging, avec option de forcage (H1). Point d'entree partage par
	 * la fiche ligne et l'action de masse de la liste, pour ne pas re-implementer la chaine
	 * (esprit T9). Derive le prix d'achat de la ligne elle-meme (net apres hausse, sinon net)
	 * et refuse proprement ce qui n'est pas projetable.
	 *
	 * @param  DoliDB $db
	 * @param  User   $user
	 * @param  object $conf
	 * @param  int    $staging_id
	 * @param  bool   $force
	 * @return array  meme forme que applyPriceToProduct ; status 'error' avec message si non projetable
	 */
	public static function projectStagingLine($db, $user, $conf, $staging_id, $force = false)
	{
		$P = MAIN_DB_PREFIX;
		$staging_id = (int) $staging_id;
		$out = array('status' => 'error', 'error' => '', 'pfp' => 0, 'old' => null, 'new' => 0.0, 'forced' => (bool) $force);

		$r = $db->query("SELECT * FROM ".$P."mmifp_crawl_staging WHERE rowid = ".$staging_id
			." AND entity IN (".getEntity('societe').")");
		if (!$r || !($item = $db->fetch_object($r))) {
			$out['error'] = 'Ligne staging introuvable (#'.$staging_id.').';
			return $out;
		}
		// Prix d'achat = net apres hausse si present, sinon net de base. Pas de net -> a arbitrer.
		if ($item->price_net_ht === null && $item->price_net_ht_post_hike === null) {
			$out['error'] = 'Pas de prix net sur cette ligne (à arbitrer) — rien à projeter.';
			return $out;
		}
		$buyprice = ($item->price_net_ht_post_hike !== null) ? (float) $item->price_net_ht_post_hike : (float) $item->price_net_ht;
		if (empty($item->fk_product)) {
			$out['error'] = 'Ligne non rapprochée (aucun produit) — rien à projeter.';
			return $out;
		}
		require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.product.class.php';
		$product = new ProductFournisseur($db);
		if ($product->fetch((int) $item->fk_product) <= 0) {
			$out['error'] = 'Produit #'.((int) $item->fk_product).' introuvable.';
			return $out;
		}
		$tva = 20;
		return self::applyPriceToProduct($db, $user, $conf, $item, $product, $buyprice, $tva, false, null, (bool) $force);
	}

	/**
	 * Qualification d'un lot : nature de la grille, mode d'application, date d'effet
	 * (provenance) et millesime derive.
	 *
	 * Ne retourne JAMAIS null : un lot introuvable donne une politique par defaut
	 * restrictive (REPLACE_STALE, sans date), de facon qu'aucun appelant ne puisse
	 * projeter sans garde-fou. Un mode inconnu est ramene a REPLACE_STALE plutot que
	 * de traverser sans protection (le defaut doit etre le comportement le plus sur,
	 * pas le plus destructeur).
	 *
	 * @param  DoliDB $db
	 * @param  int    $batch_id
	 * @return array  ['grid_kind','apply_mode','valid_year','effective_date']
	 */
	/**
	 * Statut « pipeline » d'un fournisseur (H2). Un fournisseur est PRET pour la prod
	 * uniquement s'il a une ligne profil avec pipeline_ready=1 ; absence de profil ou
	 * pipeline_ready=0 => NON finalise (avertissement a la projection).
	 *
	 * @param  DoliDB $db
	 * @param  int    $fk_soc
	 * @return array  ['ready'=>bool,'note'=>string|null,'validated_by'=>int|null,'validated_at'=>string|null]
	 */
	public static function supplierPipeline($db, $fk_soc)
	{
		$P = MAIN_DB_PREFIX;
		$out = array('ready' => false, 'note' => null, 'validated_by' => null, 'validated_at' => null);
		$r = $db->query("SELECT pipeline_ready, pipeline_note, pipeline_validated_by, pipeline_validated_at
			FROM ".$P."mmifp_supplier_profile
			WHERE fk_soc = ".((int) $fk_soc)." AND entity IN (".getEntity('societe').") LIMIT 1");
		if ($r && ($o = $db->fetch_object($r))) {
			$out['ready']        = ((int) $o->pipeline_ready === 1);
			$out['note']         = $o->pipeline_note;
			$out['validated_by'] = is_null($o->pipeline_validated_by) ? null : (int) $o->pipeline_validated_by;
			$out['validated_at'] = $o->pipeline_validated_at;
		}
		return $out;
	}

	/**
	 * Raccourci booleen : le pipeline du fournisseur est-il finalise (H2) ?
	 *
	 * @param  DoliDB $db
	 * @param  int    $fk_soc
	 * @return bool
	 */
	public static function supplierPipelineReady($db, $fk_soc)
	{
		$s = self::supplierPipeline($db, $fk_soc);
		return (bool) $s['ready'];
	}

	/**
	 * Marque (ou de-marque) le pipeline d'un fournisseur comme finalise (H2). Trace
	 * l'auteur et la date. Cree la ligne profil si absente (upsert sur uk fk_soc/entity).
	 *
	 * @param  DoliDB $db
	 * @param  User   $user
	 * @param  object $conf
	 * @param  int    $fk_soc
	 * @param  bool   $ready
	 * @param  string $note
	 * @return bool
	 */
	public static function setSupplierPipeline($db, $user, $conf, $fk_soc, $ready, $note = '')
	{
		$P = MAIN_DB_PREFIX;
		$fk_soc = (int) $fk_soc;
		$rv = $ready ? 1 : 0;
		$now = $db->idate(dol_now());
		$sql = "INSERT INTO ".$P."mmifp_supplier_profile
			(entity, datec, fk_soc, pipeline_ready, pipeline_note, pipeline_validated_by, pipeline_validated_at)
			VALUES (".((int) $conf->entity).", '".$now."', ".$fk_soc.", ".$rv.",
			".($note === '' ? 'NULL' : "'".$db->escape($note)."'").", ".((int) $user->id).", '".$now."')
			ON DUPLICATE KEY UPDATE pipeline_ready=".$rv.",
			pipeline_note=".($note === '' ? 'NULL' : "'".$db->escape($note)."'").",
			pipeline_validated_by=".((int) $user->id).", pipeline_validated_at='".$now."', tms=CURRENT_TIMESTAMP";
		return (bool) $db->query($sql);
	}

	public static function batchPolicy($db, $batch_id)
	{
		$P = MAIN_DB_PREFIX;
		$policy = array(
			'grid_kind'      => 'ABSOLUTE',
			'apply_mode'     => 'REPLACE_STALE',
			'valid_year'     => null,
			'effective_date' => null,
		);
		if (empty($batch_id)) {
			return $policy;
		}
		$rb = $db->query("SELECT grid_kind, apply_mode, valid_year, effective_date
			FROM ".$P."mmifp_crawl_batch WHERE rowid = ".((int) $batch_id));
		if ($rb && ($ob = $db->fetch_object($rb))) {
			$mode = (string) $ob->apply_mode;
			if (!in_array($mode, array('REPLACE_STALE', 'REPLACE_ALL', 'FILL'), true)) {
				// INCREMENT (non implemente) ou valeur inattendue : on ne traverse pas
				// sans garde-fou, on retombe sur le mode par defaut documente.
				$mode = 'REPLACE_STALE';
			}
			$policy['grid_kind']      = $ob->grid_kind;
			$policy['apply_mode']     = $mode;
			$policy['valid_year']     = is_null($ob->valid_year) ? null : (int) $ob->valid_year;
			$policy['effective_date'] = empty($ob->effective_date) ? null : substr((string) $ob->effective_date, 0, 10);
		}
		return $policy;
	}

	/**
	 * Provenance actuelle d'un prix d'achat : derniere ligne journalisee par l'outil
	 * pour ce produit/fournisseur. Donne la date d'effet de reference (effective_date,
	 * derivee de valid_year si absente) et le dernier prix ecrit par l'outil. Sert a
	 * la fois au REPLACE_STALE (date) et au garde-fou retouche manuelle (prix).
	 *
	 * @param  DoliDB $db
	 * @param  int    $fk_product
	 * @param  int    $fk_soc
	 * @return array  ['has'=>bool,'date'=>string|null (YYYY-MM-DD),'price'=>float|null]
	 */
	protected static function existingProvenance($db, $fk_product, $fk_soc, $ref_fourn = '', $fkPfp = 0)
	{
		$P = MAIN_DB_PREFIX;
		// La provenance se lit sur la LIGNE TARIF, pas sur le couple (produit, fournisseur) :
		// un produit peut avoir plusieurs lignes chez le meme fournisseur (references
		// distinctes, parfois une coquille comme VRESR04F / VRESRO4F). Lire au niveau du
		// couple faisait comparer le prix d'une ligne a la provenance d'une AUTRE, d'ou des
		// "retouches manuelles" fantomes qui bloquaient definitivement une grille legitime.
		// Repli sur (produit, fournisseur, reference) pour les ecritures sans identifiant
		// de ligne tarif.
		$where = array();
		if (!empty($fkPfp)) {
			$where[] = "fk_product_fournisseur_price = ".((int) $fkPfp);
		}
		if ($ref_fourn !== '' && $ref_fourn !== null) {
			$where[] = "(fk_product = ".((int) $fk_product)." AND fk_soc = ".((int) $fk_soc)
				." AND ref_fourn = '".$db->escape($ref_fourn)."')";
		}
		if (empty($where)) {
			// Ni ligne tarif ni reference : on ne peut pas cibler, donc pas de provenance
			// (plutot qu'une provenance approximative qui declencherait un faux garde-fou).
			return array('has' => false, 'date' => null, 'price' => null);
		}
		$r = $db->query("SELECT effective_date, valid_year, new_price_ht
			FROM ".$P."mmifp_price_application
			WHERE ".implode(' OR ', $where)."
			ORDER BY rowid DESC LIMIT 1");
		if ($r && ($o = $db->fetch_object($r))) {
			$date = !empty($o->effective_date) ? substr((string) $o->effective_date, 0, 10)
				: (!empty($o->valid_year) ? sprintf('%04d-01-01', (int) $o->valid_year) : null);
			return array(
				'has'   => true,
				'date'  => $date,
				'price' => is_null($o->new_price_ht) ? null : (float) $o->new_price_ht,
			);
		}
		return array('has' => false, 'date' => null, 'price' => null);
	}

	/**
	 * Couverture du bareme d'un lot : repartition des lignes staging par etat
	 * vis-a-vis du dernier prix journalise. Source unique partagee par le journal
	 * et l'overview.
	 *
	 *   A_JOUR        bareme courant deja applique au tarif reel
	 *   OBSOLETE      bareme change depuis la derniere projection -> a reprojeter
	 *   A_PROJETER    rapproche + net calcule, jamais projete
	 *   NON_RAPPROCHE pas de produit Dolibarr associe
	 *   A_ARBITRER    pas de prix net (famille sans remise)
	 *
	 * @param  DoliDB $db
	 * @param  int    $batch_id
	 * @return array  ['A_JOUR'=>int,'OBSOLETE'=>int,'A_PROJETER'=>int,'NON_RAPPROCHE'=>int,'A_ARBITRER'=>int,'total'=>int]
	 */
	/**
	 * Recompte les compteurs d'en-tete d'un lot A PARTIR de la base (pas de stats en
	 * memoire). Idempotent. D2 (RM1800) : l'arbitrage ligne a ligne (fiche staging)
	 * changeait des match_status sans jamais retoucher l'en-tete -> l'accueil continuait
	 * d'afficher N ambigues apres qu'on les avait toutes arbitrees. On rappelle ceci
	 * apres chaque action d'arbitrage. Meme famille que F1/D1 : le report vit pres de la
	 * verite ligne a ligne, pas dans chaque appelant.
	 *
	 * Ne touche PAS au statut du lot (un lot projete ne doit pas repasser MATCHED par un
	 * simple arbitrage).
	 *
	 * @param  DoliDB $db
	 * @param  int    $batch_id
	 * @return void
	 */
	public static function refreshBatchCounters($db, $batch_id)
	{
		$P = MAIN_DB_PREFIX;
		$batch_id = (int) $batch_id;
		$db->query("UPDATE ".$P."mmifp_crawl_batch SET
				nb_items_matched   = (SELECT COUNT(*) FROM ".$P."mmifp_crawl_staging
					WHERE batch_id = ".$batch_id." AND match_status IN ('MATCHED','PROJECTED')),
				nb_items_ambiguous = (SELECT COUNT(*) FROM ".$P."mmifp_crawl_staging
					WHERE batch_id = ".$batch_id." AND match_status = 'AMBIGUOUS'),
				nb_items_unmatched = (SELECT COUNT(*) FROM ".$P."mmifp_crawl_staging
					WHERE batch_id = ".$batch_id." AND match_status = 'UNMATCHED'),
				nb_items_projected = (SELECT COUNT(*) FROM ".$P."mmifp_crawl_staging
					WHERE batch_id = ".$batch_id." AND match_status = 'PROJECTED')
			WHERE rowid = ".$batch_id);
	}

	public static function coverage($db, $batch_id)
	{
		$P = MAIN_DB_PREFIX;
		$cov = array('A_JOUR' => 0, 'OBSOLETE' => 0, 'A_PROJETER' => 0, 'NON_RAPPROCHE' => 0, 'A_ARBITRER' => 0, 'total' => 0);
		// "A jour" = la derniere application journalisee de la ligne porte le bon PRIX.
		// D3 (RM1800) : on ne compare plus la date d'effet. set_schedule reecrit
		// b.effective_date apres coup sans toucher au journal (et il ne DOIT pas y toucher :
		// c'est un log d'audit). Comparer les dates classait alors "Obsolete" des lignes au
		// bon prix, ce qui invitait a reprojeter -> declenchait le veto d'anteriorite A1.
		// "Obsolete" veut desormais dire une seule chose de verifiable : le prix differe.
		$sql = "SELECT CASE
				WHEN s.price_net_ht IS NULL THEN 'A_ARBITRER'
				WHEN s.fk_product IS NULL THEN 'NON_RAPPROCHE'
				WHEN j.rowid IS NULL THEN 'A_PROJETER'
				WHEN ABS(j.new_price_ht - COALESCE(s.price_net_ht_post_hike, s.price_net_ht)) < 0.01 THEN 'A_JOUR'
				ELSE 'OBSOLETE'
			END AS coverage, COUNT(*) n
			FROM ".$P."mmifp_crawl_staging s
			JOIN ".$P."mmifp_crawl_batch b ON b.rowid = s.batch_id
			LEFT JOIN (
				SELECT j1.fk_staging, j1.effective_date, j1.new_price_ht, j1.rowid
				FROM ".$P."mmifp_price_application j1
				JOIN (SELECT fk_staging, MAX(rowid) mx FROM ".$P."mmifp_price_application
					WHERE fk_staging IS NOT NULL GROUP BY fk_staging) jm
					ON jm.fk_staging = j1.fk_staging AND jm.mx = j1.rowid
			) j ON j.fk_staging = s.rowid
			WHERE s.batch_id = ".((int) $batch_id)."
			GROUP BY coverage";
		$rc = $db->query($sql);
		while ($rc && ($o = $db->fetch_object($rc))) {
			if (isset($cov[$o->coverage])) {
				$cov[$o->coverage] = (int) $o->n;
			}
			$cov['total'] += (int) $o->n;
		}
		return $cov;
	}

	/** @var array<int,string> Cache des noms de fournisseur (provenance du libelle). */
	protected static $socNameCache = array();

	/**
	 * Nom d'un fournisseur (mis en cache), pour le prefixe de provenance du
	 * libelle de qualification. Chaine vide si introuvable.
	 *
	 * @param  DoliDB $db
	 * @param  int    $fk_soc
	 * @return string
	 */
	protected static function supplierName($db, $fk_soc)
	{
		$fk_soc = (int) $fk_soc;
		if (!array_key_exists($fk_soc, self::$socNameCache)) {
			$nm = '';
			$r = $db->query("SELECT nom FROM ".MAIN_DB_PREFIX."societe WHERE rowid = ".$fk_soc);
			if ($r && ($o = $db->fetch_object($r))) {
				$nm = (string) $o->nom;
			}
			self::$socNameCache[$fk_soc] = $nm;
		}
		return self::$socNameCache[$fk_soc];
	}

	/**
	 * Projette en masse toutes les lignes rapprochees + tarifees d'un lot.
	 * Les lignes deja a jour (meme empreinte) sont sautees ; les produits non
	 * rapproches ne sont PAS crees (decision admin par ligne).
	 *
	 * @param  DoliDB $db
	 * @param  User   $user
	 * @param  object $conf
	 * @param  int    $batch_id
	 * @return array  array('applied'=>int,'skipped'=>int,'errors'=>int,'samples'=>array)
	 */
	public static function projectBatch($db, $user, $conf, $batch_id)
	{
		$P = MAIN_DB_PREFIX;
		$batch_id = (int) $batch_id;
		$res = array('applied' => 0, 'skipped' => 0, 'stale' => 0, 'protected' => 0, 'errors' => 0, 'samples' => array());

		// Qualification du lot : nature (ABSOLUTE/DELTA), mode d'application, date d'effet
		// (provenance) + millesime derive (legacy). Lue une fois pour tout le lot.
		$policy = self::batchPolicy($db, $batch_id);

		// N'auto-projette QUE les rapprochements surs. Les AMBIGUOUS (plusieurs
		// candidats) relevent de l'arbitrage humain via la fiche de revue ; PROJECTED
		// est conserve pour l'idempotence d'un rejeu.
		$sql = "SELECT * FROM ".$P."mmifp_crawl_staging
			WHERE batch_id = ".$batch_id."
				AND fk_product IS NOT NULL
				AND price_net_ht IS NOT NULL
				AND match_status IN ('MATCHED', 'PROJECTED')
			ORDER BY rowid";
		$rl = $db->query($sql);
		if (!$rl) {
			$res['errors']++;
			$res['samples'][] = 'Lecture lot : '.$db->lasterror();
			return $res;
		}

		while (($item = $db->fetch_object($rl))) {
			$buyprice = !is_null($item->price_net_ht_post_hike) ? (float) $item->price_net_ht_post_hike : (float) $item->price_net_ht;
			$product = new ProductFournisseur($db);
			if ($product->fetch((int) $item->fk_product) <= 0) {
				$res['errors']++;
				if (count($res['samples']) < 10) {
					$res['samples'][] = 'Produit #'.$item->fk_product.' introuvable (ligne '.$item->rowid.')';
				}
				continue;
			}
			$db->begin();
			$r = self::applyPriceToProduct($db, $user, $conf, $item, $product, $buyprice, 20, false, $policy);
			if ($r['status'] === 'error') {
				$db->rollback();
				$res['errors']++;
				if (count($res['samples']) < 10) {
					$res['samples'][] = 'Ligne '.$item->rowid.' : '.$r['error'];
				}
			} else {
				$db->commit();
				if (isset($res[$r['status']])) {
					$res[$r['status']]++;
				}
			}
		}

		// D1 (RM1800) : le report d'en-tete vit ICI, comme F1 l'a fait pour le matching.
		// Avant, seul le script CLI touchait nb_items_projected et seul le cron posait le
		// statut -> une projection par l'UI laissait l'entete a 0/MATCHED alors que des
		// lignes etaient projetees. On aligne le compteur sur la realite ligne a ligne :
		// exactement le nombre de lignes que la fiche staging montre comme "Projeté".
		$db->query("UPDATE ".$P."mmifp_crawl_batch SET nb_items_projected = (
				SELECT COUNT(*) FROM ".$P."mmifp_crawl_staging
				WHERE batch_id = ".$batch_id." AND match_status = 'PROJECTED')
			WHERE rowid = ".$batch_id);

		return $res;
	}

	/**
	 * Applique automatiquement les grilles dont la date d'effet est arrivee et qui
	 * sont cochees "auto" (opt-in), une seule fois. Appelee par le cron quotidien.
	 *
	 * Pour chaque lot : auto_apply=1, effective_date <= aujourd'hui, auto_applied_at NULL
	 * -> projection des lignes rapprochees (REPLACE_STALE, retouches manuelles protegees),
	 * puis horodatage auto_applied_at. Deux garde-fous contre la cloture prematuree :
	 * un lot en ERREUR n'est pas horodate (il serait retire du cron sans avoir tout fait),
	 * et un lot deja horodate est REPRIS des que des lignes ont ete rapprochees depuis --
	 * un lot n'est presque jamais rapproche a 100 % le jour J.
	 *
	 * @param  DoliDB $db
	 * @param  User   $user
	 * @param  object $conf
	 * @return array  ['batches'=>int,'applied'=>int,'skipped'=>int,'protected'=>int,'errors'=>int,'details'=>array]
	 */
	public static function applyScheduledGrids($db, $user, $conf)
	{
		$P = MAIN_DB_PREFIX;
		$summary = array('batches' => 0, 'applied' => 0, 'skipped' => 0, 'stale' => 0, 'protected' => 0,
			'errors' => 0, 'reouverts' => 0, 'details' => array());

		// Garde-fou : l'ecriture des prix exige un utilisateur valide avec ses droits.
		// En contexte cron/CLI, $user peut etre vide -> on charge un admin actif.
		if (empty($user) || empty($user->id)) {
			require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';
			$ru = $db->query("SELECT rowid FROM ".$P."user WHERE admin = 1 AND statut = 1 ORDER BY rowid LIMIT 1");
			if ($ru && ($ou = $db->fetch_object($ru))) {
				$user = new User($db);
				$user->fetch((int) $ou->rowid);
				$user->getrights();
			}
		}

		$today = dol_print_date(dol_now(), '%Y-%m-%d');
		// Deux populations, et la seconde est celle qu'on oubliait :
		//  (a) les grilles jamais appliquees dont la date d'effet est atteinte ;
		//  (b) les grilles DEJA appliquees mais dont des lignes ont ete rapprochees depuis.
		// Un lot n'est presque jamais rapproche a 100 % le jour J : sans (b), tout ce qui
		// etait arbitre le lendemain ne recevait jamais le nouveau tarif. Les lignes deja
		// projetees, elles, sont sautees par l'empreinte -- repasser ne coute rien.
		$rb = $db->query("SELECT b.rowid, b.grid_label, b.effective_date, b.auto_applied_at
			FROM ".$P."mmifp_crawl_batch b
			WHERE b.auto_apply = 1
				AND b.effective_date IS NOT NULL AND b.effective_date <= '".$db->escape($today)."'
				AND (
					b.auto_applied_at IS NULL
					OR EXISTS (SELECT 1 FROM ".$P."mmifp_crawl_staging s
						WHERE s.batch_id = b.rowid AND s.match_status = 'MATCHED'
						AND s.fk_product IS NOT NULL AND s.price_net_ht IS NOT NULL)
				)
			ORDER BY b.effective_date, b.rowid");
		$batchIds = array();
		while ($rb && ($ob = $db->fetch_object($rb))) {
			$batchIds[(int) $ob->rowid] = $ob;
		}

		foreach ($batchIds as $bid => $ob) {
			$r = self::projectBatch($db, $user, $conf, $bid);

			// Un lot en erreur n'est pas clos : le clore le retirerait du cron et les
			// lignes en echec ne seraient jamais rejouees. Il sera repris au passage
			// suivant. (Les lignes rapprochees plus tard sont couvertes par la clause (b)
			// de la selection ci-dessus, meme sur un lot deja horodate.)
			if (empty($r['errors'])) {
				$db->query("UPDATE ".$P."mmifp_crawl_batch SET auto_applied_at = '".$db->idate(dol_now())."',
					status = 'PROJECTED' WHERE rowid = ".((int) $bid));
			} else {
				$summary['reouverts']++;
				$summary['details'][] = 'Lot #'.$bid.' laissé ouvert : '.$r['errors']
					.' erreur(s). Sera repris au prochain passage.';
			}
			$summary['batches']++;
			$summary['applied']   += (int) $r['applied'];
			$summary['skipped']   += (int) $r['skipped'];
			$summary['stale']     += (int) (isset($r['stale']) ? $r['stale'] : 0);
			$summary['protected'] += (int) (isset($r['protected']) ? $r['protected'] : 0);
			$summary['errors']    += (int) $r['errors'];
			$summary['details'][] = 'Lot #'.$bid.' ('.$ob->grid_label.', '.substr((string) $ob->effective_date, 0, 10).') : '
				.$r['applied'].' appliquée(s), '.$r['skipped'].' déjà à jour, '
				.(isset($r['stale']) ? $r['stale'] : 0).' périmée(s), '
				.(isset($r['protected']) ? $r['protected'] : 0).' protégée(s), '.$r['errors'].' erreur(s).';
			dol_syslog('MMIFP applyScheduledGrids: lot #'.$bid.' applique ('.$r['applied'].' lignes)', LOG_INFO);
		}
		return $summary;
	}
}
