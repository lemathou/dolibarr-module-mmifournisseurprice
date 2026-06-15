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
 * \file    class/mmifp_parser_acwa_xlsx.class.php
 * \ingroup mmifournisseurprice
 * \brief   Ingestion d'un catalogue ACWA (BioPool/ACIS) (XLSX) vers le staging (RM1800).
 *
 * Modele tarifaire ACWA : "net direct" (modele NEGOTIATED). Une feuille unique,
 * une ligne par article, le prix net negocie est donne directement (colonne
 * "Votre prix net HT"). Pas de remise par famille a arbitrer : le net fait foi.
 * Le prix public et la remise, s'ils sont presents, sont conserves pour audit.
 * L'en-tete est localise par mots-cles (robuste aux lignes de titre au-dessus).
 */

require_once dirname(__FILE__).'/mmifp_supplier_parser.class.php';
require_once dirname(__FILE__).'/mmifp_staging_item.class.php';

class MMIFPParserAcwaXlsx implements MMIFP_SupplierParser
{
	const PARSER_NAME = 'acwa_xlsx';
	const PARSER_VERSION = '1.0';
	const SUPPLIER_CODE = 'ACWA';

	/**
	 * {@inheritDoc}
	 *
	 * @param  string $filePath
	 * @return bool
	 */
	public function supports($filePath)
	{
		$base = basename($filePath);
		return (bool) preg_match('/acwa|grilletarifaire|bio.?pool/i', $base) && preg_match('/\.xlsx$/i', $base);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array
	 */
	public function getMetadata()
	{
		return array(
			'parser'        => self::PARSER_NAME,
			'version'       => self::PARSER_VERSION,
			'supplier_code' => self::SUPPLIER_CODE,
			'model'         => 'NET', // net direct (NEGOTIATED)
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
	 * @return \Generator  Suite de MMIFP_StagingItem
	 */
	public function parse($filePath)
	{
		$this->ensureSpreadsheetLoaded();

		$reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($filePath);
		$reader->setReadDataOnly(true);
		$spreadsheet = $reader->load($filePath);

		$ws = $spreadsheet->getSheet(0);
		$title = trim((string) $ws->getTitle());
		$lastCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($ws->getHighestColumn());
		$lastRow = $ws->getHighestDataRow();

		$map = $this->findHeaderMap($ws, $lastCol);
		if ($map === null) {
			return; // en-tete introuvable : rien a produire
		}
		$cols = $map['cols'];
		$headerRow = $map['row'];

		for ($r = $headerRow + 1; $r <= $lastRow; $r++) {
			$ref = isset($cols['ref']) ? $this->cellAt($ws, $cols['ref'], $r) : '';
			if ($ref === '') {
				continue; // ligne sans reference : separateur / sous-titre
			}

			$net = isset($cols['net']) ? $this->num($this->cellAt($ws, $cols['net'], $r)) : null;
			$catalog = isset($cols['catalog']) ? $this->num($this->cellAt($ws, $cols['catalog'], $r)) : null;
			$remise = isset($cols['remise']) ? $this->num($this->cellAt($ws, $cols['remise'], $r)) : null;
			if ($remise !== null && $remise > 1) {
				$remise = $remise / 100; // tolere 30 ou 0.30
			}
			// Net direct prioritaire ; a defaut, derive du public et de la remise.
			if ($net === null && $catalog !== null && $remise !== null) {
				$net = round($catalog * (1 - $remise), 5);
			}
			if ($net === null) {
				continue; // aucun prix exploitable
			}

			$label = isset($cols['label']) ? $this->cellAt($ws, $cols['label'], $r) : '';
			$famCode = isset($cols['fam_code']) ? $this->cellAt($ws, $cols['fam_code'], $r) : '';
			$famLabel = isset($cols['fam_label']) ? $this->cellAt($ws, $cols['fam_label'], $r) : '';

			$item = new MMIFP_StagingItem();
			$item->supplier_code = self::SUPPLIER_CODE;
			$item->ref_fourn = $ref;
			$item->ean = isset($cols['ean']) ? MMIFP_StagingItem::normalizeEan($this->cellAt($ws, $cols['ean'], $r)) : null;
			$item->label_raw = ($label !== '') ? $label : null;
			$item->label_normalized = MMIFP_StagingItem::normalizeLabel($label);
			$item->price_catalog_ht = $catalog;
			$item->price_net_ht = $net;
			$item->currency = 'EUR';
			$item->discount_category = ($famCode !== '') ? $famCode : null;
			$item->discount_pct = ($remise !== null) ? round($remise * 100, 4) : null;
			if (isset($cols['weight'])) {
				$w = $this->num($this->cellAt($ws, $cols['weight'], $r));
				if ($w !== null) {
					$item->weight_net_kg = $w;
				}
			}
			if (isset($cols['customs'])) {
				$hs = $this->cellAt($ws, $cols['customs'], $r);
				$item->customs_code = ($hs !== '') ? $hs : null;
			}
			$item->line_in_source = $r;

			// Couche 2 : attributs ACWA exploitables.
			$item->attributes = array(
				'feuille'          => $title,
				'famille_code'     => ($famCode !== '') ? $famCode : null,
				'famille_tarifaire'=> ($famLabel !== '') ? $famLabel : null,
				'marque'           => isset($cols['marque']) ? ($this->cellAt($ws, $cols['marque'], $r) ?: null) : null,
				'grande_famille'   => isset($cols['grande_famille']) ? ($this->cellAt($ws, $cols['grande_famille'], $r) ?: null) : null,
				'date_debut'       => isset($cols['date_debut']) ? ($this->cellAt($ws, $cols['date_debut'], $r) ?: null) : null,
				'date_fin'         => isset($cols['date_fin']) ? ($this->cellAt($ws, $cols['date_fin'], $r) ?: null) : null,
			);

			// Couche 3 : ligne source verbatim (audit).
			$verbatim = array();
			foreach ($cols as $key => $colIdx) {
				$verbatim[$key] = $this->cellAt($ws, $colIdx, $r);
			}
			$item->raw_blob = $verbatim;

			yield $item;
		}
	}

	/**
	 * Localise la ligne d'en-tete et mappe les colonnes par mot-cle.
	 * En-tete reconnu des qu'on trouve la reference article ET le prix net.
	 *
	 * @param  object $ws       Worksheet
	 * @param  int    $lastCol  Index derniere colonne
	 * @return array{row:int,cols:array<string,int>}|null
	 */
	private function findHeaderMap($ws, $lastCol)
	{
		for ($r = 1; $r <= 12; $r++) {
			$cols = array();
			for ($c = 1; $c <= $lastCol; $c++) {
				$h = MMIFP_StagingItem::normalizeLabel($this->cellAt($ws, $c, $r));
				if ($h === null || $h === '') {
					continue;
				}
				if (!isset($cols['ref']) && strpos($h, 'CODE ARTICLE') !== false && strpos($h, 'VOTRE') === false) {
					$cols['ref'] = $c;
				} elseif (!isset($cols['net']) && strpos($h, 'PRIX NET') !== false) {
					$cols['net'] = $c;
				} elseif (!isset($cols['catalog']) && strpos($h, 'PRIX PUBLIC') !== false) {
					$cols['catalog'] = $c;
				} elseif (!isset($cols['remise']) && $h === 'REMISE') {
					$cols['remise'] = $c;
				} elseif (!isset($cols['label']) && strpos($h, 'DESIGNATION') !== false) {
					$cols['label'] = $c;
				} elseif (!isset($cols['ean']) && strpos($h, 'EAN') !== false && strpos($h, 'SPECIFIQUE') === false) {
					$cols['ean'] = $c;
				} elseif (!isset($cols['fam_label']) && strpos($h, 'FAMILLE TARIFAIRE') !== false) {
					$cols['fam_label'] = $c;
				} elseif (!isset($cols['fam_code']) && $h === 'CODE') {
					$cols['fam_code'] = $c;
				} elseif (!isset($cols['marque']) && $h === 'MARQUE') {
					$cols['marque'] = $c;
				} elseif (!isset($cols['grande_famille']) && strpos($h, 'GRANDE FAMILLE') !== false) {
					$cols['grande_famille'] = $c;
				} elseif (!isset($cols['weight']) && strpos($h, 'POIDS') !== false) {
					$cols['weight'] = $c;
				} elseif (!isset($cols['customs']) && strpos($h, 'HS CODE') !== false) {
					$cols['customs'] = $c;
				} elseif (!isset($cols['date_debut']) && strpos($h, 'DATE DEBUT') !== false) {
					$cols['date_debut'] = $c;
				} elseif (!isset($cols['date_fin']) && strpos($h, 'DATE DE FIN') !== false) {
					$cols['date_fin'] = $c;
				}
			}
			if (isset($cols['ref']) && isset($cols['net'])) {
				return array('row' => $r, 'cols' => $cols);
			}
		}
		return null;
	}

	/**
	 * Lit une cellule par index de colonne (1-based) et numero de ligne (trim string).
	 *
	 * @param  object $ws
	 * @param  int    $col
	 * @param  int    $row
	 * @return string
	 */
	private function cellAt($ws, $col, $row)
	{
		$letter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($col);
		return trim((string) $ws->getCell($letter.$row)->getValue());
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
