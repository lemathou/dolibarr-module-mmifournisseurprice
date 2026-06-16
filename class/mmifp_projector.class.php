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
	 * @param  array|null       $policy   Qualification du lot : array('grid_kind','apply_mode','valid_year').
	 *                                     NULL = comportement historique (idempotence par empreinte seule).
	 * @return array  array('status'=>'applied'|'skipped'|'error', 'error'=>string,
	 *                'pfp'=>int, 'old'=>float|null, 'new'=>float)
	 */
	public static function applyPriceToProduct($db, $user, $conf, $item, $product, $buyprice, $tva, $isCreate = false, $policy = null)
	{
		$P = MAIN_DB_PREFIX;
		$ref_fourn = (string) $item->ref_fourn;
		$out = array('status' => 'error', 'error' => '', 'pfp' => 0, 'old' => null, 'new' => (float) $buyprice);

		// Contexte de tracabilite
		$validYear = !empty($item->pricing_valid_year) ? (int) $item->pricing_valid_year : (int) dol_print_date(dol_now(), '%Y');
		$hikeDate = null;
		$rh = $db->query("SELECT MAX(effective_date) d FROM ".$P."mmifp_supplier_hike
			WHERE fk_soc = ".((int) $item->fk_soc)." AND effective_date <= '".$db->idate(dol_now())."'");
		if ($rh && ($oh = $db->fetch_object($rh)) && $oh->d) {
			$hikeDate = $oh->d;
		}
		$srcType = in_array($item->price_net_source, array('NEGOTIATED', 'GRID')) ? $item->price_net_source : ($isCreate ? 'CREATE' : 'MANUAL');
		$srcLabel = MMIFP_PriceJournal::buildLabel($item, self::supplierName($db, (int) $item->fk_soc));
		$newFingerprint = MMIFP_PriceJournal::fingerprint($validYear, $hikeDate, $buyprice);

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

		$skip = false;
		if ($existingPfp > 0) {
			$lastFp = MMIFP_PriceJournal::lastFingerprint($db, $existingPfp);
			if ($lastFp !== null && $lastFp === $newFingerprint) {
				$skip = true; // barème déjà appliqué à l'identique
			}
		}

		// Politique d'application qualifiee par le lot (grille ABSOLUE).
		// REPLACE_STALE (defaut) : on n'ecrase QUE les perimes / non renseignes / prix divergents ;
		// un produit deja bien millesime AU bon prix reste intact. FILL : ne touche pas un prix existant.
		// REPLACE_ALL : aucun saut supplementaire (idempotence par empreinte conservee).
		if (!$skip && !$isCreate && $existingPfp > 0 && is_array($policy)) {
			$mode = !empty($policy['apply_mode']) ? $policy['apply_mode'] : 'REPLACE_STALE';
			if ($mode === 'FILL') {
				$skip = true; // prix deja present -> intact
			} elseif ($mode === 'REPLACE_STALE') {
				$incomingYear = !empty($policy['valid_year']) ? (int) $policy['valid_year'] : $validYear;
				$existingYear = self::existingProvenanceYear($db, (int) $product->id, (int) $item->fk_soc);
				$priceMatches = ($oldPrice !== null && abs((float) $oldPrice - (float) $buyprice) < 0.005);
				if ($existingYear !== null && $existingYear >= $incomingYear && $priceMatches) {
					$skip = true; // bien millesime + bon prix -> on ne touche pas
				}
			}
		}

		if (!$skip) {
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
				'hike_date'    => $hikeDate,
				'old_price'    => $oldPrice,
				'new_price'    => $buyprice,
				'fingerprint'  => $newFingerprint,
			));
		}

		// Marque la ligne staging projetee
		$db->query("UPDATE ".$P."mmifp_crawl_staging
			SET match_status='PROJECTED', fk_product=".((int) $product->id).",
				fk_product_fournisseur_price=".($pfpid > 0 ? $pfpid : 'NULL').",
				match_strategy=".($isCreate ? "'CREATED'" : "match_strategy").",
				reviewer_user_id=".((int) $user->id).", reviewed_at='".$db->idate(dol_now())."'
			WHERE rowid=".((int) $item->rowid));

		$out['status'] = $skip ? 'skipped' : 'applied';
		return $out;
	}

	/**
	 * Millesime de provenance actuel d'un prix d'achat : le plus recent valid_year
	 * journalise pour ce produit/fournisseur. NULL si jamais qualifie (= a re-estampiller).
	 *
	 * @param  DoliDB $db
	 * @param  int    $fk_product
	 * @param  int    $fk_soc
	 * @return int|null
	 */
	protected static function existingProvenanceYear($db, $fk_product, $fk_soc)
	{
		$P = MAIN_DB_PREFIX;
		$r = $db->query("SELECT MAX(valid_year) AS y FROM ".$P."mmifp_price_application
			WHERE fk_product = ".((int) $fk_product)." AND fk_soc = ".((int) $fk_soc)."
			AND valid_year IS NOT NULL");
		if ($r && ($o = $db->fetch_object($r)) && $o->y !== null) {
			return (int) $o->y;
		}
		return null;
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
	public static function coverage($db, $batch_id)
	{
		$P = MAIN_DB_PREFIX;
		$cov = array('A_JOUR' => 0, 'OBSOLETE' => 0, 'A_PROJETER' => 0, 'NON_RAPPROCHE' => 0, 'A_ARBITRER' => 0, 'total' => 0);
		$sql = "SELECT CASE
				WHEN s.price_net_ht IS NULL THEN 'A_ARBITRER'
				WHEN s.fk_product IS NULL THEN 'NON_RAPPROCHE'
				WHEN j.rowid IS NULL THEN 'A_PROJETER'
				WHEN j.valid_year = s.pricing_valid_year
					AND ABS(j.new_price_ht - COALESCE(s.price_net_ht_post_hike, s.price_net_ht)) < 0.01 THEN 'A_JOUR'
				ELSE 'OBSOLETE'
			END AS coverage, COUNT(*) n
			FROM ".$P."mmifp_crawl_staging s
			LEFT JOIN (
				SELECT j1.fk_staging, j1.valid_year, j1.new_price_ht, j1.rowid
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
		$res = array('applied' => 0, 'skipped' => 0, 'errors' => 0, 'samples' => array());

		// Qualification du lot : nature (ABSOLUTE/DELTA), mode d'application, millesime.
		$policy = null;
		$rb = $db->query("SELECT grid_kind, apply_mode, valid_year FROM ".$P."mmifp_crawl_batch WHERE rowid = ".$batch_id);
		if ($rb && ($ob = $db->fetch_object($rb))) {
			$policy = array(
				'grid_kind'  => $ob->grid_kind,
				'apply_mode' => $ob->apply_mode,
				'valid_year' => is_null($ob->valid_year) ? null : (int) $ob->valid_year,
			);
		}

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
				$res[$r['status']]++;
			}
		}
		return $res;
	}
}
