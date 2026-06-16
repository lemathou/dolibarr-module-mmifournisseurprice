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
 * \file    class/mmifp_price_journal.class.php
 * \ingroup mmifournisseurprice
 * \brief   Journal qualifie des applications de prix d'achat + idempotence par empreinte.
 *
 * Chaque ecriture de prix reel (projection vers llx_product_fournisseur_price)
 * est tracee : cause, lot d'origine, ancien -> nouveau, auteur, date. Une
 * empreinte (millesime|date hausse|prix) permet de detecter qu'un bareme a deja
 * ete applique a l'identique sur une ligne tarif (rejouer = no-op).
 */
class MMIFP_PriceJournal
{
	/**
	 * Empreinte d'idempotence d'une application de prix. La provenance est une chaine
	 * (date d'effet Y-m-d, ou millesime) : deux grilles d'une meme annee donnent des
	 * empreintes distinctes. NB : ne pas caster en int (perdrait le jour/mois).
	 *
	 * @param  int|string  $provenance Provenance du bareme (date d'effet Y-m-d ou annee)
	 * @param  string|null $hikeDate   Date d'effet de la hausse appliquee (Y-m-d) ou null
	 * @param  float       $newPrice   Prix d'achat applique
	 * @return string                  SHA1
	 */
	public static function fingerprint($provenance, $hikeDate, $newPrice)
	{
		return sha1(trim((string) $provenance).'|'.($hikeDate ? $hikeDate : '').'|'.number_format((float) $newPrice, 5, '.', ''));
	}

	/**
	 * Derniere empreinte appliquee sur une ligne tarif.
	 *
	 * @param  DoliDB $db
	 * @param  int    $fkPfp Ligne product_fournisseur_price
	 * @return string|null
	 */
	public static function lastFingerprint($db, $fkPfp)
	{
		if (empty($fkPfp)) {
			return null;
		}
		$res = $db->query("SELECT fingerprint FROM ".MAIN_DB_PREFIX."mmifp_price_application
			WHERE fk_product_fournisseur_price = ".((int) $fkPfp)." ORDER BY rowid DESC LIMIT 1");
		if ($res && ($o = $db->fetch_object($res))) {
			return $o->fingerprint;
		}
		return null;
	}

	/**
	 * Prix d'achat actuel d'une ligne tarif (avant modification).
	 *
	 * @param  DoliDB $db
	 * @param  int    $fkPfp
	 * @return float|null
	 */
	public static function currentPrice($db, $fkPfp)
	{
		if (empty($fkPfp)) {
			return null;
		}
		$res = $db->query("SELECT price FROM ".MAIN_DB_PREFIX."product_fournisseur_price WHERE rowid = ".((int) $fkPfp));
		if ($res && ($o = $db->fetch_object($res))) {
			return is_null($o->price) ? null : (float) $o->price;
		}
		return null;
	}

	/**
	 * Enregistre une application de prix dans le journal.
	 *
	 * @param  DoliDB $db
	 * @param  User   $user
	 * @param  array  $a  Cles : fk_soc, fk_product, fk_pfp, fk_batch, fk_staging,
	 *                    ref_fourn, source_type, source_label, valid_year,
	 *                    hike_date, old_price, new_price, fingerprint, note
	 * @return int        rowid insere, ou <0 si erreur
	 */
	public static function record($db, $user, $a)
	{
		$P = MAIN_DB_PREFIX;
		$old = isset($a['old_price']) && $a['old_price'] !== null ? (float) $a['old_price'] : null;
		$new = (float) $a['new_price'];
		$delta = (!is_null($old) && $old > 0) ? round(($new / $old - 1) * 100, 4) : null;

		$cols = array(
			'entity'                       => (int) $a['entity'],
			'datec'                        => "'".$db->idate(dol_now())."'",
			'fk_soc'                       => (int) $a['fk_soc'],
			'fk_product'                   => (int) $a['fk_product'],
			'fk_product_fournisseur_price' => empty($a['fk_pfp']) ? 'NULL' : (int) $a['fk_pfp'],
			'fk_batch'                     => empty($a['fk_batch']) ? 'NULL' : (int) $a['fk_batch'],
			'fk_staging'                   => empty($a['fk_staging']) ? 'NULL' : (int) $a['fk_staging'],
			'ref_fourn'                    => empty($a['ref_fourn']) ? 'NULL' : "'".$db->escape($a['ref_fourn'])."'",
			'source_type'                  => "'".$db->escape($a['source_type'])."'",
			'source_label'                 => empty($a['source_label']) ? 'NULL' : "'".$db->escape($a['source_label'])."'",
			'valid_year'                   => empty($a['valid_year']) ? 'NULL' : (int) $a['valid_year'],
			'effective_date'               => empty($a['effective_date']) ? 'NULL' : "'".$db->escape($a['effective_date'])."'",
			'hike_date'                    => empty($a['hike_date']) ? 'NULL' : "'".$db->escape($a['hike_date'])."'",
			'old_price_ht'                 => is_null($old) ? 'NULL' : (string) $old,
			'new_price_ht'                 => (string) $new,
			'delta_pct'                    => is_null($delta) ? 'NULL' : (string) $delta,
			'fingerprint'                  => "'".$db->escape($a['fingerprint'])."'",
			'fk_user'                      => (int) $user->id,
			'note'                         => empty($a['note']) ? 'NULL' : "'".$db->escape($a['note'])."'",
		);
		$sql = "INSERT INTO ".$P."mmifp_price_application
			(".implode(', ', array_keys($cols)).") VALUES (".implode(', ', array_values($cols)).")";
		if (!$db->query($sql)) {
			return -1;
		}
		return (int) $db->last_insert_id($P."mmifp_price_application");
	}

	/**
	 * Construit un libelle de qualification lisible a partir d'une ligne staging.
	 *
	 * Le prefixe est le nom du fournisseur (provenance de la grille) suivi du
	 * millesime. Historiquement code en dur sur "FLUIDRA" (seul fournisseur a
	 * l'origine) ; desormais pilote par $supplierName pour refleter le vrai
	 * fournisseur du lot.
	 *
	 * @param  object      $item         Ligne staging (champs price_net_source, discount_category,
	 *                                   discount_pct, hike_pct, hike_reference, pricing_valid_year)
	 * @param  string      $supplierName Nom du fournisseur (prefixe de provenance)
	 * @param  string|null $effDate      Date d'effet de la grille (YYYY-MM-DD), prioritaire sur l'annee
	 * @return string
	 */
	public static function buildLabel($item, $supplierName = '', $effDate = null)
	{
		$parts = array();
		if ($item->price_net_source == 'NEGOTIATED') {
			$parts[] = 'prix négocié';
		} elseif ($item->price_net_source == 'GRID') {
			$parts[] = 'remise '.$item->discount_category.' '.round($item->discount_pct).' %';
		} else {
			$parts[] = 'catalogue';
		}
		if (!is_null($item->hike_pct)) {
			$parts[] = 'hausse +'.rtrim(rtrim(number_format((float) $item->hike_pct, 2, '.', ''), '0'), '.').' %';
		}
		// Provenance : date d'effet si connue (jj/mm/aaaa), sinon millesime. Formatage
		// manuel (pas de dependance Dolibarr : utilisable en CLI comme en web).
		if (!empty($effDate)) {
			$d = substr((string) $effDate, 0, 10);
			$prov = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) ? ($m[3].'/'.$m[2].'/'.$m[1]) : $d;
		} else {
			$prov = !empty($item->pricing_valid_year) ? $item->pricing_valid_year : '';
		}
		$prefix = trim($supplierName.' '.$prov);
		return trim($prefix.' — '.implode(' + ', $parts));
	}
}
