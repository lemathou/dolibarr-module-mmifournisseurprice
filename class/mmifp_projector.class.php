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
	 * @return array  array('status'=>'applied'|'skipped'|'error', 'error'=>string,
	 *                'pfp'=>int, 'old'=>float|null, 'new'=>float)
	 */
	public static function applyPriceToProduct($db, $user, $conf, $item, $product, $buyprice, $tva, $isCreate = false)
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
		$srcLabel = MMIFP_PriceJournal::buildLabel($item);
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

		if (!$skip) {
			$ret = $product->add_fournisseur($user, $item->fk_soc, $ref_fourn, 1);
			if ($ret < 0 && $ret != -3) {
				$out['error'] = $product->error;
				return $out;
			}
			$supplier = new Fournisseur($db);
			$supplier->fetch($item->fk_soc);
			$ret = $product->update_buyprice(1, $buyprice, $user, 'HT', $supplier, 0, $ref_fourn, $tva, 0, 0, 0, 0, 0, '', array(), '', 0, 'HT', 1, '', '', (string) $item->ean, !empty($item->ean) ? 2 : '');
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

		$sql = "SELECT * FROM ".$P."mmifp_crawl_staging
			WHERE batch_id = ".$batch_id."
				AND fk_product IS NOT NULL
				AND price_net_ht IS NOT NULL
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
			$r = self::applyPriceToProduct($db, $user, $conf, $item, $product, $buyprice, 20, false);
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
