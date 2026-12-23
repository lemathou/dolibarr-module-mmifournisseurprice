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
 * \file    class/mmifp_rollback.class.php
 * \ingroup mmifournisseurprice
 * \brief   Rollback reversible des applications de tarif (R1).
 *
 * Le ledger llx_mmifp_price_application EST l'historique. Chaque ligne tarif LOGIQUE
 * (produit, fournisseur, ref_fourn) forme une PILE d'applications ordonnee par rowid.
 * NB : on NE keye PAS sur fk_product_fournisseur_price -- update_buyprice REALLOUE ce
 * rowid (delete + recreate) a chaque ecriture, il n'est donc pas stable. Le triplet
 * (produit, fournisseur, ref) l'est, et c'est la vraie identite d'une ligne tarif.
 * Regles :
 *   - On restaure une VALEUR ABSOLUE (old_price_ht/old_sell_ht deja capturee),
 *     jamais l'inverse d'un delta -> pas de double comptage possible.
 *   - On n'annule que la TETE de pile (LIFO) : annuler A quand B (hausse) est
 *     par-dessus impose d'annuler B d'abord. C'est la contrainte d'ordre demandee.
 *   - Le rollback est lui-meme un enregistrement (entry_type=ROLLBACK) qui remet
 *     l'empreinte a l'etat restaure -> re-appliquer la grille refonctionne.
 *   - Achat et vente lies : restaure le PV a l'identique, en protegeant une
 *     retouche manuelle du PV faite depuis l'application.
 */
require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.class.php';
require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.product.class.php';
require_once dirname(__FILE__).'/mmifp_price_journal.class.php';

class MMIFP_Rollback
{
	/**
	 * Charge une ligne du ledger.
	 *
	 * @param  DoliDB $db
	 * @param  int    $id
	 * @return object|null
	 */
	public static function application($db, $id)
	{
		$P = MAIN_DB_PREFIX;
		$r = $db->query("SELECT * FROM ".$P."mmifp_price_application WHERE rowid = ".((int) $id));
		if ($r && ($o = $db->fetch_object($r))) {
			return $o;
		}
		return null;
	}

	/**
	 * Tete de pile d'une ligne tarif LOGIQUE (produit, fournisseur, ref) : derniere
	 * APPLICATION (entry_type=APPLY) encore active (status=APPLIED). Seule annulable.
	 *
	 * @param  DoliDB $db
	 * @param  int    $fkProduct
	 * @param  int    $fkSoc
	 * @param  string $refFourn
	 * @return object|null
	 */
	public static function lineHead($db, $fkProduct, $fkSoc, $refFourn)
	{
		$P = MAIN_DB_PREFIX;
		$r = $db->query("SELECT * FROM ".$P."mmifp_price_application
			WHERE fk_product = ".((int) $fkProduct)." AND fk_soc = ".((int) $fkSoc)."
			AND ref_fourn = '".$db->escape((string) $refFourn)."'
			AND entry_type = 'APPLY' AND status = 'APPLIED'
			ORDER BY rowid DESC LIMIT 1");
		if ($r && ($o = $db->fetch_object($r))) {
			return $o;
		}
		return null;
	}

	/**
	 * Application immediatement SOUS une ligne dans la pile (etat vers lequel on
	 * revient), sur le meme triplet logique. Sert a recopier l'empreinte/provenance
	 * de l'etat restaure sur la ligne ROLLBACK, pour que les garde-fous (idempotence,
	 * anteriorite, retouche) repartent d'un etat coherent.
	 *
	 * @param  DoliDB $db
	 * @param  object $app    Application annulee (fournit le triplet)
	 * @return object|null
	 */
	public static function stateBelow($db, $app)
	{
		$P = MAIN_DB_PREFIX;
		$r = $db->query("SELECT * FROM ".$P."mmifp_price_application
			WHERE fk_product = ".((int) $app->fk_product)." AND fk_soc = ".((int) $app->fk_soc)."
			AND ref_fourn = '".$db->escape((string) $app->ref_fourn)."'
			AND entry_type = 'APPLY' AND rowid < ".((int) $app->rowid)."
			ORDER BY rowid DESC LIMIT 1");
		if ($r && ($o = $db->fetch_object($r))) {
			return $o;
		}
		return null;
	}

	/**
	 * Une application est-elle annulable (LIFO) ? Vrai seulement si elle est la
	 * tete de pile de sa ligne tarif logique (produit, fournisseur, ref).
	 *
	 * @param  DoliDB $db
	 * @param  object $app  Ligne ledger (entry_type=APPLY)
	 * @return array  ['ok'=>bool,'reason'=>string,'blocking'=>array(rowid,fk_batch)]
	 */
	public static function canRollback($db, $app)
	{
		$out = array('ok' => false, 'reason' => '', 'blocking' => null);
		if (!$app || $app->entry_type !== 'APPLY') {
			$out['reason'] = "Cet enregistrement n'est pas une application annulable.";
			return $out;
		}
		if ($app->status !== 'APPLIED') {
			$out['reason'] = "Application deja annulee.";
			return $out;
		}
		$head = self::lineHead($db, (int) $app->fk_product, (int) $app->fk_soc, (string) $app->ref_fourn);
		if ($head && (int) $head->rowid !== (int) $app->rowid) {
			$out['reason'] = "Une application plus recente (#".((int) $head->rowid)
				.", lot #".((int) $head->fk_batch).") a ete posee par-dessus : l'annuler d'abord.";
			$out['blocking'] = array('rowid' => (int) $head->rowid, 'fk_batch' => (int) $head->fk_batch);
			return $out;
		}
		$out['ok'] = true;
		return $out;
	}

	/**
	 * Annule UNE application (restaure achat + vente a l'identique), trace, LIFO.
	 * Gere sa propre transaction. Idempotent vis-a-vis d'une application deja annulee.
	 *
	 * @param  DoliDB     $db
	 * @param  User       $user
	 * @param  object     $conf
	 * @param  int        $applicationId
	 * @param  int|null   $group  Identifiant de run (rollback de masse), ou null
	 * @return array  ['status'=>'reverted'|'protected'|'blocked'|'error','error'=>string,
	 *                 'sell_restored'=>bool,'warnings'=>array,'rollback_id'=>int]
	 */
	public static function rollbackLine($db, $user, $conf, $applicationId, $group = null)
	{
		$P = MAIN_DB_PREFIX;
		$out = array('status' => 'error', 'error' => '', 'sell_restored' => false, 'warnings' => array(), 'rollback_id' => 0);

		$app = self::application($db, (int) $applicationId);
		if (!$app) {
			$out['error'] = "Application #".((int) $applicationId)." introuvable.";
			return $out;
		}
		$can = self::canRollback($db, $app);
		if (!$can['ok']) {
			$out['status'] = ($can['blocking'] !== null) ? 'blocked' : 'error';
			$out['error'] = $can['reason'];
			return $out;
		}

		$fkProduct = (int) $app->fk_product;
		$fkSoc = (int) $app->fk_soc;
		$refFourn = (string) $app->ref_fourn;
		$isCreation = ($app->old_price_ht === null); // l'application avait CREE la ligne tarif

		$product = new ProductFournisseur($db);
		if ($product->fetch($fkProduct) <= 0) {
			$out['error'] = "Produit #".$fkProduct." introuvable.";
			return $out;
		}
		$tva = (isset($product->tva_tx) && $product->tva_tx !== '') ? (float) $product->tva_tx : 20;

		$db->begin();

		// --- 1) Detection retouche manuelle (AVANT de toucher au prix d'achat) ---
		// Prix d'achat : le prix vif (ligne COURANTE du triplet -- le rowid a pu etre
		// realloue) diverge-t-il de ce que l'application avait pose ?
		$curLine = MMIFP_PriceJournal::currentLine($db, $fkProduct, $fkSoc, $refFourn);
		$liveBuy = $curLine['price'];
		if (!$isCreation && $liveBuy !== null && $app->new_price_ht !== null
			&& abs((float) $liveBuy - (float) $app->new_price_ht) > 0.005) {
			$out['warnings'][] = "Le prix d'achat avait ete modifie a la main depuis l'application ("
				.price((float) $liveBuy).") : restaure a ".price((float) $app->old_price_ht).".";
		}
		// Prix de vente : capture de l'etat vif + detection retouche manuelle du PV.
		$sellLiveBefore = MMIFP_PriceJournal::sellPrices($db, $fkProduct);
		$sellProtected = false;
		if ((int) $app->sell_changed === 1) {
			$expectedNewSell = ($app->new_sell_ht === null) ? null : (float) $app->new_sell_ht;
			$levels = array_keys($sellLiveBefore);
			sort($levels);
			$baseLv = !empty($levels) ? $levels[0] : 1;
			$liveBaseSell = isset($sellLiveBefore[$baseLv]) ? (float) $sellLiveBefore[$baseLv] : null;
			if ($expectedNewSell !== null && $liveBaseSell !== null
				&& abs($liveBaseSell - $expectedNewSell) > 0.005) {
				$sellProtected = true;
				$out['warnings'][] = "Prix de vente retouche a la main depuis l'application ("
					.price($liveBaseSell)." au lieu de ".price($expectedNewSell)." attendu) : "
					."NON ecrase (protege).";
			}
		}

		// --- 2) Restaure le prix d'achat (valeur absolue capturee) ---
		if ($isCreation) {
			// L'application avait cree la ligne tarif -> on la supprime (pas de "ligne a 0").
			// On cible la ligne COURANTE du triplet (rowid potentiellement realloue).
			if (!empty($curLine['rowid'])) {
				$rr = $product->remove_product_fournisseur_price((int) $curLine['rowid']);
				if ($rr < 0) {
					$db->rollback();
					$out['error'] = "Echec suppression ligne tarif : ".$product->error;
					return $out;
				}
			}
		} else {
			$supplier = new Fournisseur($db);
			$supplier->fetch((int) $app->fk_soc);
			$rr = $product->update_buyprice(1, (float) $app->old_price_ht, $user, 'HT', $supplier, 0,
				(string) $app->ref_fourn, $tva, 0, 0, 0, 0, 0, '', array(), '', 0, 'HT', 1, '', '', '', '');
			if ($rr < 0) {
				$db->rollback();
				$out['error'] = "Echec restauration prix d'achat : ".$product->error;
				return $out;
			}
		}

		// --- 3) Restaure le prix de vente a l'identique (sauf retouche protegee) ---
		if ((int) $app->sell_changed === 1 && !$sellProtected) {
			$targets = array(); // level => price a restaurer
			if (!empty($app->sell_snapshot)) {
				$snap = json_decode($app->sell_snapshot, true);
				if (is_array($snap)) {
					foreach ($snap as $lv => $oldnew) {
						if (isset($oldnew['old']) && $oldnew['old'] !== null) {
							$targets[(int) $lv] = (float) $oldnew['old'];
						}
					}
				}
			}
			if (empty($targets) && $app->old_sell_ht !== null) {
				// Mono-niveau : la colonne suffit. Niveau de base = plus petit niveau vif.
				$levels = array_keys($sellLiveBefore);
				sort($levels);
				$baseLv = !empty($levels) ? $levels[0] : 1;
				$targets[$baseLv] = (float) $app->old_sell_ht;
			}
			foreach ($targets as $lv => $price) {
				$rp = $product->updatePrice($price, 'HT', $user, ($tva !== '' ? $tva : ''), 0, (int) $lv);
				if ($rp < 0) {
					$db->rollback();
					$out['error'] = "Echec restauration prix de vente (niveau ".$lv.") : ".$product->error;
					return $out;
				}
				$out['sell_restored'] = true;
			}
		}

		// --- 4) Marque l'application annulee ---
		$db->query("UPDATE ".$P."mmifp_price_application SET status = 'REVERTED'
			WHERE rowid = ".((int) $app->rowid));

		// --- 5) Appose la ligne ROLLBACK (empreinte = etat restaure) ---
		$below = self::stateBelow($db, $app);
		$restoredPrice = $isCreation ? 0.0 : (float) $app->old_price_ht;
		// Rowid COURANT du triplet apres restauration (le rowid a pu etre realloue par
		// update_buyprice) -> reference stable pour la trace. 0 si ligne supprimee (creation).
		$afterLine = $isCreation ? array('rowid' => 0) : MMIFP_PriceJournal::currentLine($db, $fkProduct, $fkSoc, $refFourn);
		if ($below) {
			$fp = $below->fingerprint;
			$effDate = $below->effective_date;
			$hikeDate = $below->hike_date;
			$validYear = is_null($below->valid_year) ? null : (int) $below->valid_year;
		} else {
			// Rien sous la pile : etat pre-outil. Empreinte deliberement distincte de
			// toute grille (provenance vide) pour ne pas bloquer une re-application.
			$fp = MMIFP_PriceJournal::fingerprint('', null, $restoredPrice);
			$effDate = null;
			$hikeDate = null;
			$validYear = null;
		}
		$noteParts = array('annulation de #'.((int) $app->rowid).' ('.$app->source_label.')');
		if ($group !== null) {
			$noteParts[] = 'run '.((int) $group);
		}
		if (!empty($out['warnings'])) {
			$noteParts[] = implode(' ', $out['warnings']);
		}
		$note = dol_trunc(implode(' — ', $noteParts), 250, 'right', 'UTF-8', 1);

		$rollbackId = MMIFP_PriceJournal::record($db, $user, array(
			'entity'         => (int) $conf->entity,
			'fk_soc'         => (int) $app->fk_soc,
			'fk_product'     => $fkProduct,
			'fk_pfp'         => (int) $afterLine['rowid'],
			'fk_batch'       => is_null($app->fk_batch) ? 0 : (int) $app->fk_batch,
			'fk_staging'     => is_null($app->fk_staging) ? 0 : (int) $app->fk_staging,
			'ref_fourn'      => $app->ref_fourn,
			'source_type'    => 'ROLLBACK',
			'source_label'   => '↩ annulation — '.$app->source_label,
			'valid_year'     => $validYear,
			'effective_date' => $effDate,
			'hike_date'      => $hikeDate,
			'old_price'      => is_null($app->new_price_ht) ? null : (float) $app->new_price_ht,
			'new_price'      => $restoredPrice,
			'fingerprint'    => $fp,
			'note'           => $note,
			'entry_type'     => 'ROLLBACK',
			'status'         => 'APPLIED',
			'fk_reverts'     => (int) $app->rowid,
			'fk_rollback_group' => ($group !== null) ? (int) $group : 0,
			// Sens du PV inverse : on defait new_sell -> old_sell.
			'old_sell'       => is_null($app->new_sell_ht) ? null : (float) $app->new_sell_ht,
			'new_sell'       => is_null($app->old_sell_ht) ? null : (float) $app->old_sell_ht,
			'sell_changed'   => ($out['sell_restored'] ? 1 : 0),
		));
		if ($rollbackId < 0) {
			$db->rollback();
			$out['error'] = "Echec enregistrement de l'annulation.";
			return $out;
		}

		$db->commit();
		$out['rollback_id'] = (int) $rollbackId;
		$out['status'] = $sellProtected ? 'protected' : 'reverted';
		return $out;
	}

	/**
	 * Applications actives (APPLIED) d'un lot, candidates a l'annulation.
	 *
	 * @param  DoliDB $db
	 * @param  int    $fkBatch
	 * @return array<int,object>
	 */
	public static function batchApplications($db, $fkBatch)
	{
		$P = MAIN_DB_PREFIX;
		$rows = array();
		$r = $db->query("SELECT * FROM ".$P."mmifp_price_application
			WHERE fk_batch = ".((int) $fkBatch)." AND entry_type = 'APPLY' AND status = 'APPLIED'
			ORDER BY rowid DESC");
		while ($r && ($o = $db->fetch_object($r))) {
			$rows[] = $o;
		}
		return $rows;
	}

	/**
	 * Pre-controle LIFO d'un rollback de lot : chaque application active du lot
	 * doit etre la tete de sa ligne tarif. Sinon la ligne est bloquee (un lot plus
	 * recent l'a ecrasee) et DOIT etre annulee d'abord.
	 *
	 * @param  DoliDB $db
	 * @param  int    $fkBatch
	 * @return array  ['ok'=>bool,'rows'=>array,'blocked'=>array,'blocking_batches'=>array]
	 */
	public static function canRollbackBatch($db, $fkBatch)
	{
		$rows = self::batchApplications($db, (int) $fkBatch);
		$blocked = array();
		$blockingBatches = array();
		foreach ($rows as $app) {
			$can = self::canRollback($db, $app);
			if (!$can['ok']) {
				$blocked[] = array('app' => $app, 'reason' => $can['reason']);
				if (!empty($can['blocking']['fk_batch'])) {
					$blockingBatches[(int) $can['blocking']['fk_batch']] = true;
				}
			}
		}
		return array(
			'ok'      => empty($blocked),
			'rows'    => $rows,
			'blocked' => $blocked,
			'blocking_batches' => array_keys($blockingBatches),
		);
	}

	/**
	 * Prochain identifiant de run d'annulation (regroupe les lignes d'un rollback de
	 * masse). Suffisant pour un usage admin mono-utilisateur.
	 *
	 * @param  DoliDB $db
	 * @return int
	 */
	public static function nextGroupId($db)
	{
		$P = MAIN_DB_PREFIX;
		$r = $db->query("SELECT COALESCE(MAX(fk_rollback_group),0)+1 g FROM ".$P."mmifp_price_application");
		if ($r && ($o = $db->fetch_object($r))) {
			return (int) $o->g;
		}
		return 1;
	}

	/**
	 * Annule en masse toutes les applications actives d'un lot. Refuse EN BLOC si une
	 * ligne est bloquee par un lot plus recent (rien ecrit). Sinon annule sous un
	 * meme run (fk_rollback_group).
	 *
	 * @param  DoliDB $db
	 * @param  User   $user
	 * @param  object $conf
	 * @param  int    $fkBatch
	 * @return array  ['status'=>'blocked'|'done','group'=>int,'reverted'=>int,'protected'=>int,
	 *                 'errors'=>int,'blocked'=>array,'blocking_batches'=>array,'samples'=>array]
	 */
	public static function rollbackBatch($db, $user, $conf, $fkBatch)
	{
		$pre = self::canRollbackBatch($db, (int) $fkBatch);
		if (!$pre['ok']) {
			return array(
				'status' => 'blocked', 'group' => 0, 'reverted' => 0, 'protected' => 0, 'errors' => 0,
				'blocked' => $pre['blocked'], 'blocking_batches' => $pre['blocking_batches'], 'samples' => array(),
			);
		}
		$group = self::nextGroupId($db);
		$res = array('status' => 'done', 'group' => $group, 'reverted' => 0, 'protected' => 0,
			'errors' => 0, 'blocked' => array(), 'blocking_batches' => array(), 'samples' => array());

		// On annule dans l'ordre rowid DESC (tete en premier) : batchApplications l'a deja trie.
		foreach ($pre['rows'] as $app) {
			$r = self::rollbackLine($db, $user, $conf, (int) $app->rowid, $group);
			if ($r['status'] === 'reverted') {
				$res['reverted']++;
			} elseif ($r['status'] === 'protected') {
				$res['reverted']++;
				$res['protected']++;
			} else {
				$res['errors']++;
				if (count($res['samples']) < 10) {
					$res['samples'][] = 'App #'.((int) $app->rowid).' : '.$r['error'];
				}
			}
		}
		return $res;
	}
}
