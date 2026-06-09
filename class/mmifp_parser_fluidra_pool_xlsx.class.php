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
 * \file    class/mmifp_parser_fluidra_pool_xlsx.class.php
 * \ingroup mmifournisseurprice
 * \brief   Parseur du catalogue FLUIDRA "TARIF Pool" XLSX (modele A : catalogue plat PVR HT).
 */

require_once dirname(__FILE__).'/mmifp_supplier_parser.class.php';
require_once dirname(__FILE__).'/mmifp_staging_item.class.php';

/**
 * Parseur du tarif Pool FLUIDRA (entite FCF).
 *
 * Structure attendue (verifiee 2026-06-09, feuille "TARIF GENERAL") :
 *   - en-tete en ligne 8, donnees a partir de la ligne 9
 *   - A Code Famille | B Famille | C Code Article | D Designation | E Page
 *     I EAN 13 | O Volume (M3) | P Poids Net (KG) | Q Poids Brut (KG)
 *     R DEEE Code | S DEEE Montant | T/U/V REP/LITHIUM/ECODDS | W Prix Catalogue HT | X Prix Recommande TTC
 */
class MMIFPParserFluidraPoolXlsx implements MMIFP_SupplierParser
{
	const PARSER_NAME = 'MMIFPParserFluidraPoolXlsx';
	const PARSER_VERSION = '1.0';
	const SUPPLIER_CODE = 'FCF'; // FLUIDRA COMMERCIAL FRANCE
	const HEADER_ROW = 8;
	const FIRST_DATA_ROW = 9;

	/** @var array Mapping logique -> colonne XLSX */
	private $col = array(
		'code_famille'      => 'A',
		'famille'           => 'B',
		'ref_fourn'         => 'C',
		'label'             => 'D',
		'page'              => 'E',
		'substitue'         => 'F',
		'substitution'      => 'G',
		'commentaires'      => 'H',
		'ean'               => 'I',
		'customs_code'      => 'J', // Nomenclature douaniere
		'country_origin'    => 'K', // Pays d'origine
		'length_m'          => 'L',
		'width_m'           => 'M',
		'height_m'          => 'N',
		'volume_m3'         => 'O',
		'poids_net_kg'      => 'P',
		'poids_brut_kg'     => 'Q',
		'deee_code'         => 'R',
		'deee_montant'      => 'S',
		'rep_type'          => 'T',
		'rep_code'          => 'U',
		'rep_montant'       => 'V',
		'prix_catalogue_ht' => 'W',
		'prix_ttc'          => 'X',
	);

	/**
	 * {@inheritDoc}
	 */
	public function supports($filePath)
	{
		$base = basename($filePath);
		return (bool) preg_match('/fluidra/i', $base) && preg_match('/pool/i', $base) && preg_match('/\.xlsx$/i', $base);
	}

	/**
	 * {@inheritDoc}
	 */
	public function getMetadata()
	{
		return array(
			'parser'        => self::PARSER_NAME,
			'version'       => self::PARSER_VERSION,
			'supplier_code' => self::SUPPLIER_CODE,
			'model'         => 'A', // catalogue plat PVR HT
		);
	}

	/**
	 * Charge l'autoloader PhpSpreadsheet embarque dans Dolibarr (si pas deja charge).
	 *
	 * @return void
	 */
	private function ensureSpreadsheetLoaded()
	{
		if (class_exists('PhpOffice\\PhpSpreadsheet\\IOFactory')) {
			return;
		}
		if (!defined('DOL_DOCUMENT_ROOT')) {
			throw new Exception('DOL_DOCUMENT_ROOT non defini : impossible de charger PhpSpreadsheet.');
		}
		require_once DOL_DOCUMENT_ROOT.'/includes/phpoffice/phpspreadsheet/src/autoloader.php';
		require_once DOL_DOCUMENT_ROOT.'/includes/Psr/autoloader.php';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param  string $filePath
	 * @return \Generator
	 */
	public function parse($filePath)
	{
		$this->ensureSpreadsheetLoaded();

		$reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($filePath);
		$reader->setReadDataOnly(true);
		$spreadsheet = $reader->load($filePath);
		$ws = $spreadsheet->getActiveSheet();
		$lastRow = $ws->getHighestDataRow();

		for ($r = self::FIRST_DATA_ROW; $r <= $lastRow; $r++) {
			$ref = $this->cell($ws, 'ref_fourn', $r);
			$label = $this->cell($ws, 'label', $r);

			// Ligne vide ou ligne de section (ni reference ni libelle) -> on ignore
			if ($ref === '' && $label === '') {
				continue;
			}

			$item = new MMIFP_StagingItem();
			$item->supplier_code = self::SUPPLIER_CODE;
			$item->ref_fourn = ($ref !== '') ? $ref : null;
			$item->ean = MMIFP_StagingItem::normalizeEan($this->cell($ws, 'ean', $r));
			$item->label_raw = ($label !== '') ? $label : null;
			$item->label_normalized = MMIFP_StagingItem::normalizeLabel($label);
			$item->price_catalog_ht = $this->num($this->cell($ws, 'prix_catalogue_ht', $r));
			$item->currency = 'EUR';
			$item->discount_category = ($this->cell($ws, 'code_famille', $r) ?: null);
			$item->line_in_source = $r;

			// Couche 1 : champs classiques promus (communs a tous fournisseurs)
			$item->weight_net_kg   = $this->num($this->cell($ws, 'poids_net_kg', $r));
			$item->weight_gross_kg = $this->num($this->cell($ws, 'poids_brut_kg', $r));
			$item->volume_m3       = $this->num($this->cell($ws, 'volume_m3', $r));
			$item->length_m        = $this->num($this->cell($ws, 'length_m', $r));
			$item->width_m         = $this->num($this->cell($ws, 'width_m', $r));
			$item->height_m        = $this->num($this->cell($ws, 'height_m', $r));
			$item->deee_code       = ($this->cell($ws, 'deee_code', $r) ?: null);
			$item->deee_amount     = $this->num($this->cell($ws, 'deee_montant', $r));
			$item->rep_code        = ($this->cell($ws, 'rep_code', $r) ?: null);
			$item->rep_amount      = $this->num($this->cell($ws, 'rep_montant', $r));
			$item->customs_code    = ($this->cell($ws, 'customs_code', $r) ?: null);
			$item->country_origin  = ($this->cell($ws, 'country_origin', $r) ?: null);

			// Couche 2 : attributs specifiques FLUIDRA, exploitables
			$item->attributes = array(
				'code_famille' => $this->cell($ws, 'code_famille', $r),
				'famille'      => $this->cell($ws, 'famille', $r),
				'page'         => $this->cell($ws, 'page', $r),
				'substitue'    => $this->cell($ws, 'substitue', $r),
				'substitution' => $this->cell($ws, 'substitution', $r),
				'commentaires' => $this->cell($ws, 'commentaires', $r),
				'rep_type'     => $this->cell($ws, 'rep_type', $r),
				'prix_ttc'     => $this->num($this->cell($ws, 'prix_ttc', $r)),
			);

			// Couche 3 : ligne source verbatim (audit)
			$verbatim = array();
			foreach ($this->col as $key => $letter) {
				$verbatim[$letter] = $this->cell($ws, $key, $r);
			}
			$item->raw_blob = $verbatim;

			yield $item;
		}
	}

	/**
	 * Lit une cellule logique (trim string).
	 *
	 * @param  object $ws    Worksheet
	 * @param  string $key   Cle logique du mapping
	 * @param  int    $row   Numero de ligne
	 * @return string
	 */
	private function cell($ws, $key, $row)
	{
		return trim((string) $ws->getCell($this->col[$key].$row)->getValue());
	}

	/**
	 * Convertit une valeur de cellule en float, NULL si vide/non numerique.
	 * Tolere la virgule decimale et les espaces (separateurs de milliers).
	 *
	 * @param  string $v
	 * @return float|null
	 */
	private function num($v)
	{
		if ($v === '' || $v === null) {
			return null;
		}
		$v = str_replace(array(' ', "\xc2\xa0"), '', (string) $v);
		$v = str_replace(',', '.', $v);
		if (!is_numeric($v)) {
			return null;
		}
		return (float) $v;
	}
}
