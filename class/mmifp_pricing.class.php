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
 * \file    class/mmifp_pricing.class.php
 * \ingroup mmifournisseurprice
 * \brief   Calcul du prix d'achat (net + hausse) des lignes de staging d'un lot.
 *
 * Logique unique partagee par le runner CLI (mmifp_apply_pricing.php) et le
 * bouton « recalculer » des ecrans d'administration. Ne produit aucune sortie :
 * retourne un tableau de statistiques.
 */
class MMIFP_Pricing
{
	/**
	 * Calcule le prix net (remise) puis le net apres hausse pour un lot.
	 *
	 * Resolution net  : NEGOTIATED (prix article) > GRID (remise famille).
	 * Resolution hausse : FAMILLE > GAMME > DEFAULT (date d'effet la plus
	 * recente <= aujourd'hui pour le fournisseur du lot).
	 *
	 * @param  DoliDB $db        Handler base
	 * @param  int    $batch_id  Lot a enrichir
	 * @param  int    $validYear Millesime du bareme/conditions
	 * @param  bool   $reset     Remet a NULL les prix avant recalcul
	 * @return array  array('ok'=>bool, 'error'=>string, 'fk_soc'=>int,
	 *                 'hike_date'=>string|null, 'net'=>array, 'hike'=>array,
	 *                 'missing'=>array, 'total'=>int)
	 */
	public static function applyToBatch($db, $batch_id, $validYear, $reset = false)
	{
		$P = MAIN_DB_PREFIX;
		$batch_id = (int) $batch_id;
		$validYear = (int) $validYear;
		$out = array('ok' => false, 'error' => '', 'fk_soc' => 0, 'hike_date' => null,
			'net' => array(), 'hike' => array(), 'missing' => array(), 'total' => 0);

		$resb = $db->query("SELECT fk_soc, valid_year FROM ".$P."mmifp_crawl_batch WHERE rowid = ".$batch_id);
		if (!$resb || !($ob = $db->fetch_object($resb))) {
			$out['error'] = 'Lot #'.$batch_id.' introuvable.';
			return $out;
		}
		$fk_soc = (int) $ob->fk_soc;
		$out['fk_soc'] = $fk_soc;

		// D6 (RM1800) : la retarification se fait sur l'annee du LOT, jamais sur celle
		// passee par l'appelant. Sinon un recalcul avec une autre annee (l'annee civile
		// par defaut des boutons UI) vide le staging via $reset puis ne le re-tarife pas :
		// les jointures NEGOTIATED/GRID portent sur valid_year et ne trouvent rien -> lot
		// vide de ses prix nets, non projetable, sans message. On corrige et on le signale.
		$batchYear = (int) $ob->valid_year;
		if ($batchYear > 0) {
			if ($validYear && $validYear !== $batchYear) {
				$out['year_overridden'] = array('asked' => $validYear, 'used' => $batchYear);
			}
			$validYear = $batchYear;
		}
		$out['valid_year'] = $validYear;

		if ($reset) {
			$db->query("UPDATE ".$P."mmifp_crawl_staging
				SET price_net_ht = NULL, price_net_source = NULL, discount_pct = NULL,
					pricing_valid_year = NULL,
					hike_pct = NULL, hike_reference = NULL, price_net_ht_post_hike = NULL
				WHERE batch_id = ".$batch_id);
		}

		// Date d'effet de hausse active : la plus recente <= aujourd'hui
		$hikeDate = null;
		$resh = $db->query("SELECT MAX(effective_date) d FROM ".$P."mmifp_supplier_hike
			WHERE fk_soc = ".$fk_soc." AND effective_date <= '".$db->idate(dol_now())."'");
		if ($resh && ($oh = $db->fetch_object($resh)) && $oh->d) {
			$hikeDate = $oh->d;
		}
		$out['hike_date'] = $hikeDate;

		$db->begin();

		// 1) NEGOTIATED : prix net negocie article-par-article (prioritaire)
		$sqlNeg = "UPDATE ".$P."mmifp_crawl_staging s
			JOIN ".$P."mmifp_negotiated_price n
				ON n.fk_soc = s.fk_soc AND n.valid_year = ".$validYear." AND n.ref_fourn = s.ref_fourn
			SET s.price_net_ht = n.price_net_ht,
				s.discount_pct = CASE WHEN s.price_catalog_ht > 0
					THEN ROUND((1 - n.price_net_ht / s.price_catalog_ht) * 100, 4) ELSE NULL END,
				s.price_net_source = 'NEGOTIATED', s.pricing_valid_year = ".$validYear."
			WHERE s.batch_id = ".$batch_id."
				AND s.ref_fourn IS NOT NULL AND s.ref_fourn <> ''";
		if (!$db->query($sqlNeg)) {
			$out['error'] = 'NEGOTIATED : '.$db->lasterror();
			$db->rollback();
			return $out;
		}

		// 2) GRID : remise famille pour le reste (famille avec remise definie)
		$sqlGrid = "UPDATE ".$P."mmifp_crawl_staging s
			JOIN ".$P."mmifp_supplier_famille f
				ON f.fk_soc = s.fk_soc AND f.valid_year = ".$validYear." AND f.code_famille = s.discount_category
			SET s.price_net_ht = ROUND(s.price_catalog_ht * (1 - f.remise), 5),
				s.discount_pct = ROUND(f.remise * 100, 4),
				s.price_net_source = 'GRID', s.pricing_valid_year = ".$validYear."
			WHERE s.batch_id = ".$batch_id."
				AND (s.price_net_source IS NULL OR s.price_net_source = '')
				AND s.price_catalog_ht IS NOT NULL
				AND f.remise IS NOT NULL";
		if (!$db->query($sqlGrid)) {
			$out['error'] = 'GRID : '.$db->lasterror();
			$db->rollback();
			return $out;
		}

		// 3) Hausse : FAMILLE > GAMME > DEFAUT
		if ($hikeDate !== null) {
			$hd = "'".$db->escape($hikeDate)."'";
			$post = "CASE WHEN s.price_net_ht IS NOT NULL
				THEN ROUND(s.price_net_ht * (1 + h.hike_pct / 100), 5) ELSE NULL END";

			$sqlHF = "UPDATE ".$P."mmifp_crawl_staging s
				JOIN ".$P."mmifp_supplier_hike h
					ON h.fk_soc = s.fk_soc AND h.effective_date = ".$hd."
					AND h.scope_type = 'FAMILLE' AND h.scope_value = s.discount_category
				SET s.hike_pct = h.hike_pct, s.hike_reference = h.label, s.price_net_ht_post_hike = ".$post."
				WHERE s.batch_id = ".$batch_id." AND s.hike_reference IS NULL";

			$sqlHG = "UPDATE ".$P."mmifp_crawl_staging s
				JOIN ".$P."mmifp_supplier_famille f
					ON f.fk_soc = s.fk_soc AND f.valid_year = ".$validYear." AND f.code_famille = s.discount_category
				JOIN ".$P."mmifp_supplier_hike h
					ON h.fk_soc = s.fk_soc AND h.effective_date = ".$hd."
					AND h.scope_type = 'GAMME' AND h.scope_value = f.gamme_code
				SET s.hike_pct = h.hike_pct, s.hike_reference = h.label, s.price_net_ht_post_hike = ".$post."
				WHERE s.batch_id = ".$batch_id." AND s.hike_reference IS NULL";

			$sqlHD = "UPDATE ".$P."mmifp_crawl_staging s
				JOIN ".$P."mmifp_supplier_hike h
					ON h.fk_soc = s.fk_soc AND h.effective_date = ".$hd." AND h.scope_type = 'DEFAULT'
				SET s.hike_pct = h.hike_pct, s.hike_reference = h.label, s.price_net_ht_post_hike = ".$post."
				WHERE s.batch_id = ".$batch_id." AND s.hike_reference IS NULL";

			foreach (array('FAMILLE' => $sqlHF, 'GAMME' => $sqlHG, 'DEFAULT' => $sqlHD) as $lvl => $q) {
				if (!$db->query($q)) {
					$out['error'] = 'Hausse '.$lvl.' : '.$db->lasterror();
					$db->rollback();
					return $out;
				}
			}
		}

		$db->commit();

		// Statistiques
		$rs = $db->query("SELECT COALESCE(price_net_source, 'AUCUN') src, COUNT(*) n
			FROM ".$P."mmifp_crawl_staging WHERE batch_id = ".$batch_id."
			GROUP BY COALESCE(price_net_source, 'AUCUN')");
		while ($o = $db->fetch_object($rs)) {
			$out['net'][$o->src] = (int) $o->n;
			$out['total'] += (int) $o->n;
		}
		$rh = $db->query("SELECT hike_reference lbl, hike_pct pct, COUNT(*) n
			FROM ".$P."mmifp_crawl_staging WHERE batch_id = ".$batch_id." AND hike_reference IS NOT NULL
			GROUP BY hike_reference, hike_pct ORDER BY n DESC");
		while ($o = $db->fetch_object($rh)) {
			$out['hike'][] = array('label' => $o->lbl, 'pct' => $o->pct, 'n' => (int) $o->n);
		}
		$rm = $db->query("SELECT discount_category cf, COUNT(*) n
			FROM ".$P."mmifp_crawl_staging WHERE batch_id = ".$batch_id." AND price_net_source IS NULL
				AND price_catalog_ht IS NOT NULL
			GROUP BY discount_category ORDER BY n DESC");
		while ($o = $db->fetch_object($rm)) {
			$out['missing'][] = array('cf' => $o->cf, 'n' => (int) $o->n);
		}

		$out['ok'] = true;
		return $out;
	}
}
