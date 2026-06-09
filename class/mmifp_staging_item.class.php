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
 * \file    class/mmifp_staging_item.class.php
 * \ingroup mmifournisseurprice
 * \brief   DTO d'une ligne de catalogue fournisseur parsee (pipeline d'ingestion, RM1800).
 */

/**
 * Objet de transfert : une ligne de catalogue fournisseur normalisee,
 * produite par un MMIFP_SupplierParser, en route vers llx_mmifp_crawl_staging.
 */
class MMIFP_StagingItem
{
	/** @var string Code interne du fournisseur (FCF, FIF, ASCOMAT...) */
	public $supplier_code;
	/** @var string|null Reference catalogue fournisseur */
	public $ref_fourn;
	/** @var string|null EAN13 (13 chiffres) si disponible */
	public $ean;
	/** @var string|null Libelle tel qu'observe */
	public $label_raw;
	/** @var string|null Libelle normalise (majuscules, sans accents, espaces simples) */
	public $label_normalized;
	/** @var float|null PVR catalogue HT (modele A/D) */
	public $price_catalog_ht;
	/** @var float|null Prix net negocie HT (modele B/C) */
	public $price_net_ht;
	/** @var string Devise ISO (EUR par defaut) */
	public $currency = 'EUR';
	/** @var string|null Code TVA si fourni */
	public $vat_code;
	/** @var float|null Remise % appliquee si connue */
	public $discount_pct;
	/** @var string|null Categorie de remise (code famille pour la jointure grille) */
	public $discount_category;
	/** @var float|null Hausse % appliquee */
	public $hike_pct;
	/** @var string|null Reference doc hausse */
	public $hike_reference;
	/** @var string|null Colisage */
	public $packaging;
	/** @var int|null Delai de livraison en jours */
	public $delivery_days;

	// --- Logistique & dimensions (inputs calcul transport, communs) ---
	/** @var float|null Poids net (kg) */
	public $weight_net_kg;
	/** @var float|null Poids brut (kg) */
	public $weight_gross_kg;
	/** @var float|null Volume (m3) */
	public $volume_m3;
	/** @var float|null Longueur (m) */
	public $length_m;
	/** @var float|null Largeur (m) */
	public $width_m;
	/** @var float|null Hauteur (m) */
	public $height_m;

	// --- Eco-contributions (reglementaire) ---
	/** @var string|null Code DEEE */
	public $deee_code;
	/** @var float|null Montant DEEE */
	public $deee_amount;
	/** @var string|null Code REP */
	public $rep_code;
	/** @var float|null Montant REP */
	public $rep_amount;

	// --- Classification / origine ---
	/** @var string|null Nomenclature douaniere */
	public $customs_code;
	/** @var string|null Pays d'origine */
	public $country_origin;

	/** @var array|null Regles transport specifiques fournisseur */
	public $shipping;
	/** @var array|null Couche 2 : attributs normalises propres au fournisseur */
	public $attributes;
	/** @var array|null Couche 3 : ligne source verbatim (audit) */
	public $raw_blob;
	/** @var int|null Numero de ligne dans le fichier source */
	public $line_in_source;

	/**
	 * Normalise un libelle : majuscules, sans accents, espaces multiples reduits, trim.
	 *
	 * @param  string|null $s
	 * @return string|null
	 */
	public static function normalizeLabel($s)
	{
		if ($s === null) {
			return null;
		}
		$s = (string) $s;
		if (function_exists('transliterator_transliterate')) {
			$t = transliterator_transliterate('Any-Latin; Latin-ASCII; Upper()', $s);
			if ($t !== false && $t !== null) {
				$s = $t;
			}
		} else {
			$s = strtoupper(strtr($s, array(
				'à'=>'A','â'=>'A','ä'=>'A','á'=>'A','ã'=>'A','å'=>'A',
				'é'=>'E','è'=>'E','ê'=>'E','ë'=>'E',
				'î'=>'I','ï'=>'I','í'=>'I','ì'=>'I',
				'ô'=>'O','ö'=>'O','ó'=>'O','ò'=>'O','õ'=>'O',
				'û'=>'U','ü'=>'U','ú'=>'U','ù'=>'U',
				'ç'=>'C','ñ'=>'N',
			)));
			$s = strtoupper($s);
		}
		$s = preg_replace('/\s+/u', ' ', $s);
		return trim($s);
	}

	/**
	 * Normalise un EAN : ne garde que les chiffres, NULL si pas un EAN13 plausible.
	 *
	 * @param  string|null $raw
	 * @return string|null
	 */
	public static function normalizeEan($raw)
	{
		if ($raw === null) {
			return null;
		}
		$digits = preg_replace('/\D+/', '', (string) $raw);
		if (strlen($digits) < 8 || strlen($digits) > 14) {
			return null;
		}
		return $digits;
	}

	/**
	 * Empreinte d'idempotence de la ligne (SHA1 sur les champs identifiants normalises).
	 *
	 * @return string
	 */
	public function computeLineHash()
	{
		$parts = array(
			(string) $this->supplier_code,
			(string) $this->ref_fourn,
			(string) $this->ean,
			(string) $this->label_normalized,
			$this->price_catalog_ht === null ? '' : (string) $this->price_catalog_ht,
			$this->price_net_ht === null ? '' : (string) $this->price_net_ht,
		);
		return sha1(implode('|', $parts));
	}
}
