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
 * \file    class/mmifp_matcher.class.php
 * \ingroup mmifournisseurprice
 * \brief   Moteur de matching staging -> produit Dolibarr (pipeline d'ingestion, RM1800).
 */

require_once dirname(__FILE__).'/mmifp_staging_item.class.php';

/**
 * Rapproche les lignes de staging avec les produits Dolibarr existants selon une
 * cascade de strategies (spec §10.4) : EAN strict -> ref_fourn (ligne tarif) ->
 * supplier_ref (extrafield) -> fuzzy libelle -> UNMATCHED.
 */
class MMIFP_Matcher
{
	/** @var DoliDB */
	private $db;

	/** Seuils du fuzzy libelle */
	const FUZZY_MATCH = 0.90;
	const FUZZY_AMBIGUOUS = 0.70;

	/** @var array Index produits pour le fuzzy : premier token -> liste [rowid, norm, label] */
	private $productIndex = null;

	/**
	 * @param DoliDB $db
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Remet toutes les lignes d'un batch a l'etat PENDING (pour rejouer le matching).
	 *
	 * @param  int $batch_id
	 * @return void
	 */
	public function resetBatch($batch_id)
	{
		$this->db->query("UPDATE ".MAIN_DB_PREFIX."mmifp_crawl_staging
			SET match_status='PENDING', match_strategy=NULL, match_score=NULL,
				fk_product=NULL, fk_product_fournisseur_price=NULL, needs_review=0, review_note=NULL
			WHERE batch_id=".((int) $batch_id));
	}

	/**
	 * Lance la cascade de matching sur les lignes PENDING d'un batch.
	 *
	 * @param  int $batch_id
	 * @return array Statistiques par strategie / statut
	 */
	public function matchBatch($batch_id)
	{
		$batch_id = (int) $batch_id;
		$stats = array('EAN' => 0, 'REF_FOURN' => 0, 'SUPPLIER_REF' => 0, 'SUPPLIER_REF_XSOC' => 0,
			'FUZZY_MATCH' => 0, 'AMBIGUOUS' => 0, 'UNMATCHED' => 0);

		// --- Strategie 1 : EAN strict (1 seul produit avec ce code-barres) ---
		$this->db->query("UPDATE ".MAIN_DB_PREFIX."mmifp_crawl_staging s
			JOIN (SELECT barcode, MIN(rowid) fk_product FROM ".MAIN_DB_PREFIX."product
				WHERE barcode IS NOT NULL AND barcode<>'' GROUP BY barcode HAVING COUNT(*)=1) ub
				ON ub.barcode = s.ean
			SET s.match_status='MATCHED', s.match_strategy='EAN', s.fk_product=ub.fk_product, s.needs_review=0
			WHERE s.batch_id=".$batch_id." AND s.match_status='PENDING' AND s.ean IS NOT NULL AND s.ean<>''");
		$stats['EAN'] = $this->countBy($batch_id, 'EAN');

		// --- Strategie 2 : ref_fourn deja presente sur une ligne tarif du fournisseur ---
		$this->db->query("UPDATE ".MAIN_DB_PREFIX."mmifp_crawl_staging s
			JOIN ".MAIN_DB_PREFIX."product_fournisseur_price pfp ON pfp.fk_soc=s.fk_soc AND pfp.ref_fourn=s.ref_fourn
			SET s.match_status='MATCHED', s.match_strategy='REF_FOURN', s.fk_product=pfp.fk_product,
				s.fk_product_fournisseur_price=pfp.rowid, s.needs_review=0
			WHERE s.batch_id=".$batch_id." AND s.match_status='PENDING' AND s.ref_fourn IS NOT NULL AND s.ref_fourn<>''");
		$stats['REF_FOURN'] = $this->countBy($batch_id, 'REF_FOURN');

		// --- Strategie 3 : extrafield produit (fk_soc_fournisseur, supplier_ref) = (fournisseur, ref) ---
		// La paire d'extrafields porte le fournisseur par defaut du produit ET sa reference :
		// on exige les DEUX. Sans le fournisseur, la reference seule provoque des collisions
		// entre fournisseurs (une meme ref designant deux articles differents).
		$this->db->query("UPDATE ".MAIN_DB_PREFIX."mmifp_crawl_staging s
			JOIN (SELECT supplier_ref, fk_soc_fournisseur, MIN(fk_object) fk_product
				FROM ".MAIN_DB_PREFIX."product_extrafields
				WHERE supplier_ref IS NOT NULL AND supplier_ref<>''
				  AND fk_soc_fournisseur IS NOT NULL AND fk_soc_fournisseur<>''
				GROUP BY supplier_ref, fk_soc_fournisseur HAVING COUNT(*)=1) us
				ON us.supplier_ref = s.ref_fourn AND us.fk_soc_fournisseur = s.fk_soc
			SET s.match_status='MATCHED', s.match_strategy='SUPPLIER_REF', s.fk_product=us.fk_product, s.needs_review=1
			WHERE s.batch_id=".$batch_id." AND s.match_status='PENDING' AND s.ref_fourn IS NOT NULL AND s.ref_fourn<>''");
		$stats['SUPPLIER_REF'] = $this->countBy($batch_id, 'SUPPLIER_REF');

		// --- Strategie 3bis : reference seule, SANS le fournisseur -- DESACTIVEE PAR DEFAUT ---
		// Rapproche sur la seule egalite des references, tous fournisseurs confondus. Ne peut
		// tomber, par construction, que sur des produits qui n'ont PAS le fournisseur du lot
		// (sinon les strategies 2 et 3 les auraient deja pris). Source averee de faux positifs :
		// une pompe a chaleur s'est vu attribuer le prix d'un tube de colle partageant la
		// reference MS125. A n'activer qu'en connaissance de cause, et jamais sans relecture.
		// Les lignes produites sont marquees XSOC : la projection leur interdit de CREER une
		// ligne tarif chez un fournisseur qui n'a pas encore ce produit (cf. MMIFP_Projector).
		if (getDolGlobalInt('MMIFP_MATCH_SUPPLIER_REF_CROSS_SOC')) {
			$this->db->query("UPDATE ".MAIN_DB_PREFIX."mmifp_crawl_staging s
				JOIN (SELECT supplier_ref, MIN(fk_object) fk_product FROM ".MAIN_DB_PREFIX."product_extrafields
					WHERE supplier_ref IS NOT NULL AND supplier_ref<>'' GROUP BY supplier_ref HAVING COUNT(*)=1) us
					ON us.supplier_ref = s.ref_fourn
				SET s.match_status='MATCHED', s.match_strategy='SUPPLIER_REF_XSOC', s.fk_product=us.fk_product,
					s.needs_review=1,
					s.review_note='".$this->db->escape('Rapprochement par référence seule, SANS contrôle du fournisseur : le produit n\'est pas sourcé chez ce fournisseur. À vérifier avant toute projection.')."'
				WHERE s.batch_id=".$batch_id." AND s.match_status='PENDING' AND s.ref_fourn IS NOT NULL AND s.ref_fourn<>''");
			$stats['SUPPLIER_REF_XSOC'] = $this->countBy($batch_id, 'SUPPLIER_REF_XSOC');
		}

		// --- Lien vers la ligne tarif existante pour les MATCHED qui n'en ont pas encore ---
		// En deux temps, du plus sur au moins sur. Le rattachement joignait auparavant sur le
		// seul couple (produit, fournisseur) : quand un produit a plusieurs lignes tarif chez
		// le meme fournisseur (references distinctes, parfois une coquille), MySQL en
		// choisissait une arbitrairement et le prix pouvait atterrir sur la mauvaise.

		// 1) Correspondance exacte de la reference : c'est la meme ligne tarif, sans doute possible.
		$this->db->query("UPDATE ".MAIN_DB_PREFIX."mmifp_crawl_staging s
			JOIN ".MAIN_DB_PREFIX."product_fournisseur_price pfp
				ON pfp.fk_product=s.fk_product AND pfp.fk_soc=s.fk_soc AND pfp.ref_fourn=s.ref_fourn
			SET s.fk_product_fournisseur_price=pfp.rowid
			WHERE s.batch_id=".$batch_id." AND s.match_status='MATCHED'
			AND s.fk_product IS NOT NULL AND s.fk_product_fournisseur_price IS NULL");

		// 2) Reference differente : on n'accepte que s'il n'existe QU'UNE ligne tarif chez ce
		//    fournisseur pour ce produit. Sinon on laisse le lien vide plutot que de tirer au
		//    sort : la projection creera ou ciblera la bonne ligne a partir de la reference.
		$this->db->query("UPDATE ".MAIN_DB_PREFIX."mmifp_crawl_staging s
			JOIN (SELECT fk_product, fk_soc, MIN(rowid) rowid FROM ".MAIN_DB_PREFIX."product_fournisseur_price
				GROUP BY fk_product, fk_soc HAVING COUNT(*)=1) pfp
				ON pfp.fk_product=s.fk_product AND pfp.fk_soc=s.fk_soc
			SET s.fk_product_fournisseur_price=pfp.rowid
			WHERE s.batch_id=".$batch_id." AND s.match_status='MATCHED'
			AND s.fk_product IS NOT NULL AND s.fk_product_fournisseur_price IS NULL");

		// --- Strategie 4 : fuzzy libelle (PHP, avec blocking par premier token) ---
		$fuzzy = $this->fuzzyPass($batch_id);
		$stats['FUZZY_MATCH'] = $fuzzy['match'];
		$stats['AMBIGUOUS'] = $fuzzy['ambiguous'];

		// --- Reste : UNMATCHED ---
		$this->db->query("UPDATE ".MAIN_DB_PREFIX."mmifp_crawl_staging
			SET match_status='UNMATCHED' WHERE batch_id=".$batch_id." AND match_status='PENDING'");
		$stats['UNMATCHED'] = $this->countByStatus($batch_id, 'UNMATCHED');

		// --- En-tete du lot : statut + compteurs ---
		// Fait ici (et non chez l'appelant) pour que TOUT chemin d'appel laisse le lot
		// coherent : l'import UI appelait matchBatch() sans mettre a jour l'en-tete, qui
		// restait a PARSED / compteurs a zero alors que le staging etait bien rapproche.
		$this->updateBatchCounters($batch_id, $stats);

		return $stats;
	}

	/**
	 * Reporte les compteurs de matching sur l'en-tete du lot.
	 *
	 * @param  int   $batch_id
	 * @param  array $stats    Retour de matchBatch()
	 * @return void
	 */
	private function updateBatchCounters($batch_id, $stats)
	{
		$matched = (int) $stats['EAN'] + (int) $stats['REF_FOURN']
			+ (int) $stats['SUPPLIER_REF'] + (int) $stats['FUZZY_MATCH']
			+ (isset($stats['SUPPLIER_REF_XSOC']) ? (int) $stats['SUPPLIER_REF_XSOC'] : 0);

		$this->db->query("UPDATE ".MAIN_DB_PREFIX."mmifp_crawl_batch
			SET status='MATCHED', nb_items_matched=".$matched.",
				nb_items_ambiguous=".((int) $stats['AMBIGUOUS']).",
				nb_items_unmatched=".((int) $stats['UNMATCHED'])."
			WHERE rowid=".((int) $batch_id));
	}

	/**
	 * Passe fuzzy sur les lignes encore PENDING.
	 *
	 * @param  int $batch_id
	 * @return array
	 */
	private function fuzzyPass($batch_id)
	{
		$this->buildProductIndex();
		$nbmatch = 0;
		$nbambig = 0;

		$res = $this->db->query("SELECT rowid, label_normalized FROM ".MAIN_DB_PREFIX."mmifp_crawl_staging
			WHERE batch_id=".((int) $batch_id)." AND match_status='PENDING'
			AND label_normalized IS NOT NULL AND label_normalized<>''");
		if (!$res) {
			return array('match' => 0, 'ambiguous' => 0);
		}

		while ($obj = $this->db->fetch_object($res)) {
			$norm = $obj->label_normalized;
			$token = strtok($norm, ' ');
			if ($token === false || $token === '' || !isset($this->productIndex[$token])) {
				continue; // pas de bloc candidat -> restera UNMATCHED
			}
			$best = null;
			$bestscore = 0.0;
			$candidates = array();
			foreach ($this->productIndex[$token] as $cand) {
				$score = $this->similarity($norm, $cand['norm']);
				if ($score > $bestscore) {
					$bestscore = $score;
					$best = $cand;
				}
				if ($score >= self::FUZZY_AMBIGUOUS) {
					$candidates[] = $cand['rowid'].'('.round($score, 2).')';
				}
			}
			if ($best === null) {
				continue;
			}

			if ($bestscore >= self::FUZZY_MATCH) {
				$this->updateMatch($obj->rowid, 'MATCHED', 'FUZZY_LABEL', $best['rowid'], $bestscore, 1, null);
				$nbmatch++;
			} elseif ($bestscore >= self::FUZZY_AMBIGUOUS) {
				$note = 'Candidats: '.implode(', ', array_slice($candidates, 0, 3));
				$this->updateMatch($obj->rowid, 'AMBIGUOUS', 'FUZZY_LABEL', $best['rowid'], $bestscore, 1, $note);
				$nbambig++;
			}
			// sinon : laisse PENDING -> deviendra UNMATCHED
		}
		return array('match' => $nbmatch, 'ambiguous' => $nbambig);
	}

	/**
	 * Charge tous les produits en index { premier_token => [ {rowid, norm} ] }.
	 *
	 * @return void
	 */
	private function buildProductIndex()
	{
		if ($this->productIndex !== null) {
			return;
		}
		$this->productIndex = array();
		$res = $this->db->query("SELECT rowid, label FROM ".MAIN_DB_PREFIX."product
			WHERE entity IN (".getEntity('product').") AND label IS NOT NULL AND label<>''");
		if (!$res) {
			return;
		}
		while ($obj = $this->db->fetch_object($res)) {
			$norm = MMIFP_StagingItem::normalizeLabel($obj->label);
			if ($norm === null || $norm === '') {
				continue;
			}
			$token = strtok($norm, ' ');
			if ($token === false || $token === '') {
				continue;
			}
			if (!isset($this->productIndex[$token])) {
				$this->productIndex[$token] = array();
			}
			$this->productIndex[$token][] = array('rowid' => (int) $obj->rowid, 'norm' => $norm);
		}
	}

	/**
	 * Similarite normalisee entre deux libelles (1 = identique), basee sur Levenshtein.
	 *
	 * @param  string $a
	 * @param  string $b
	 * @return float
	 */
	private function similarity($a, $b)
	{
		if ($a === $b) {
			return 1.0;
		}
		$la = strlen($a);
		$lb = strlen($b);
		$max = max($la, $lb);
		if ($max === 0) {
			return 0.0;
		}
		// levenshtein limite a 255 caracteres
		if ($la > 255 || $lb > 255) {
			similar_text($a, $b, $pct);
			return $pct / 100;
		}
		$lev = levenshtein($a, $b);
		return 1 - ($lev / $max);
	}

	/**
	 * Met a jour une ligne de staging apres matching fuzzy.
	 *
	 * @return void
	 */
	private function updateMatch($rowid, $status, $strategy, $fk_product, $score, $needs_review, $note)
	{
		$sql = "UPDATE ".MAIN_DB_PREFIX."mmifp_crawl_staging SET
			match_status='".$this->db->escape($status)."',
			match_strategy='".$this->db->escape($strategy)."',
			fk_product=".((int) $fk_product).",
			match_score=".((float) $score).",
			needs_review=".((int) $needs_review).",
			review_note=".($note === null ? 'NULL' : "'".$this->db->escape($note)."'")."
			WHERE rowid=".((int) $rowid);
		$this->db->query($sql);
	}

	/**
	 * Compte les lignes d'un batch matchees par une strategie donnee.
	 *
	 * @param  int    $batch_id
	 * @param  string $strategy
	 * @return int
	 */
	private function countBy($batch_id, $strategy)
	{
		$res = $this->db->query("SELECT COUNT(*) nb FROM ".MAIN_DB_PREFIX."mmifp_crawl_staging
			WHERE batch_id=".((int) $batch_id)." AND match_strategy='".$this->db->escape($strategy)."'");
		$o = $this->db->fetch_object($res);
		return $o ? (int) $o->nb : 0;
	}

	/**
	 * Compte les lignes d'un batch par statut.
	 *
	 * @param  int    $batch_id
	 * @param  string $status
	 * @return int
	 */
	private function countByStatus($batch_id, $status)
	{
		$res = $this->db->query("SELECT COUNT(*) nb FROM ".MAIN_DB_PREFIX."mmifp_crawl_staging
			WHERE batch_id=".((int) $batch_id)." AND match_status='".$this->db->escape($status)."'");
		$o = $this->db->fetch_object($res);
		return $o ? (int) $o->nb : 0;
	}
}
