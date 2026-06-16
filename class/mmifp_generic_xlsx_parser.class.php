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
 * \file    class/mmifp_generic_xlsx_parser.class.php
 * \ingroup mmifournisseurprice
 * \brief   Parser XLSX generique pilote par config (RM1800).
 *
 * Couvre la famille "net par ligne" (ACWA, APF, POOLSTAR...) : une config par
 * fournisseur decrit la selection de feuille, le mapping des colonnes par
 * mots-cles, le report de sections et la categorie de remise. Le net est resolu
 * uniformement : colonne net si presente, sinon tarif x (1 - remise), sinon tarif.
 * Les cas multi-feuilles a remise plate (CCEI) ou catalogue+grille a joindre
 * (FLUIDRA) restent des parsers dedies.
 *
 * @see MMIFP_SupplierConfig pour le format de config.
 */

require_once dirname(__FILE__).'/mmifp_supplier_parser.class.php';
require_once dirname(__FILE__).'/mmifp_staging_item.class.php';

class MMIFP_GenericXlsxParser implements MMIFP_SupplierParser
{
	const PARSER_VERSION = '1.0';

	/** @var array Config fournisseur (voir MMIFP_SupplierConfig). */
	private $cfg;

	/** Champs "coeur" geres specifiquement ; tout autre champ mappe va en attributs. */
	private static $coreFields = array('ref', 'net', 'catalog', 'remise', 'ean', 'label');

	/**
	 * @param array $config Config fournisseur (cle 'fields' obligatoire).
	 */
	public function __construct(array $config)
	{
		$this->cfg = $config;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param  string $filePath
	 * @return bool
	 */
	public function supports($filePath)
	{
		if (!preg_match('/\.xls[xm]?$/i', basename($filePath))) {
			return false;
		}
		if (!empty($this->cfg['supports_regex'])) {
			return (bool) preg_match($this->cfg['supports_regex'], basename($filePath));
		}
		return true;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array
	 */
	public function getMetadata()
	{
		return array(
			'parser'        => !empty($this->cfg['parser_name']) ? $this->cfg['parser_name'] : 'generic_xlsx',
			'version'       => self::PARSER_VERSION,
			'supplier_code' => $this->cfg['supplier_code'],
			'model'         => 'NET',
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

		foreach ($this->selectSheets($spreadsheet) as $ws) {
			foreach ($this->parseSheet($ws) as $item) {
				yield $item;
			}
		}
	}

	/**
	 * Selectionne les feuilles a traiter selon la config ('sheet' => first|all|title).
	 *
	 * @param  object $spreadsheet
	 * @return array  Liste de worksheets
	 */
	private function selectSheets($spreadsheet)
	{
		$mode = isset($this->cfg['sheet']['mode']) ? $this->cfg['sheet']['mode'] : 'first';
		$all = $spreadsheet->getAllSheets();
		if ($mode === 'all') {
			return $all;
		}
		if ($mode === 'title' && !empty($this->cfg['sheet']['title'])) {
			$needle = $this->cfg['sheet']['title'];
			foreach ($all as $ws) {
				if (stripos($ws->getTitle(), $needle) !== false) {
					return array($ws);
				}
			}
			return array(end($all));
		}
		return array($spreadsheet->getSheet(0));
	}

	/**
	 * Parse une feuille et produit les items.
	 *
	 * @param  object $ws
	 * @return \Generator
	 */
	private function parseSheet($ws)
	{
		$title = trim((string) $ws->getTitle());
		$lastCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($ws->getHighestColumn());
		$lastRow = $ws->getHighestDataRow();

		$map = $this->findHeaderMap($ws, $lastCol);
		if ($map === null) {
			return;
		}
		$cols = $map['cols'];
		$sectionCarry = !empty($this->cfg['section_carry']);
		$carryFields = !empty($this->cfg['carry_fields']) ? $this->cfg['carry_fields'] : array();
		$catField = isset($this->cfg['discount_category_field']) ? $this->cfg['discount_category_field'] : null;

		$currentSection = null;
		$carry = array();

		for ($r = $map['row'] + 1; $r <= $lastRow; $r++) {
			$ref = isset($cols['ref']) ? $this->cellAt($ws, $cols['ref'], $r) : '';

			// Report des champs qui se propagent (ex. famille remise POOLSTAR).
			foreach ($carryFields as $cf) {
				if (isset($cols[$cf])) {
					$v = $this->cellAt($ws, $cols[$cf], $r);
					if ($v !== '') {
						$carry[$cf] = $v;
					}
				}
			}

			$catalog = isset($cols['catalog']) ? $this->num($this->cellAt($ws, $cols['catalog'], $r)) : null;
			$remise = isset($cols['remise']) ? $this->num($this->cellAt($ws, $cols['remise'], $r)) : null;
			if ($remise !== null && $remise > 1) {
				$remise = $remise / 100;
			}
			$netCol = isset($cols['net']) ? $this->num($this->cellAt($ws, $cols['net'], $r)) : null;

			// Resolution uniforme du net : colonne net, sinon tarif x (1 - remise), sinon tarif.
			if ($netCol !== null) {
				$net = $netCol;
			} elseif ($catalog !== null) {
				$net = ($remise !== null) ? round($catalog * (1 - $remise), 5) : $catalog;
			} else {
				$net = null;
			}
			// Option : un prix a 0 vaut "pas de prix" (lignes de section a 0, placeholders).
			if (!empty($this->cfg['skip_zero_price']) && $net !== null && $net == 0.0) {
				$net = null;
			}

			// Pas de prix exploitable : ligne de section (report) ou separateur.
			if ($net === null) {
				if ($sectionCarry && $ref !== '') {
					$currentSection = $ref;
				}
				continue;
			}
			if ($ref === '') {
				continue;
			}

			$label = isset($cols['label']) ? $this->cellAt($ws, $cols['label'], $r) : '';

			$item = new MMIFP_StagingItem();
			$item->supplier_code = $this->cfg['supplier_code'];
			$item->ref_fourn = $ref;
			$item->ean = isset($cols['ean']) ? MMIFP_StagingItem::normalizeEan($this->cellAt($ws, $cols['ean'], $r)) : null;
			$item->label_raw = ($label !== '') ? $label : null;
			$item->label_normalized = MMIFP_StagingItem::normalizeLabel($label);
			$item->price_catalog_ht = $catalog;
			$item->price_net_ht = $net;
			$item->currency = 'EUR';
			$item->discount_pct = ($remise !== null) ? round($remise * 100, 4) : null;
			$item->line_in_source = $r;

			// Categorie de remise (cle GRID eventuelle) depuis le champ designe.
			if ($catField !== null && isset($cols[$catField])) {
				$cv = $this->cellAt($ws, $cols[$catField], $r);
				$item->discount_category = ($cv !== '') ? $cv : null;
			}

			// Champs metiers connus -> proprietes dediees.
			if (isset($cols['eco'])) {
				$eco = $this->num($this->cellAt($ws, $cols['eco'], $r));
				if ($eco !== null) {
					$item->deee_amount = $eco;
				}
			}
			foreach (array('weight' => 'weight_net_kg', 'weight_net' => 'weight_net_kg', 'weight_gross' => 'weight_gross_kg') as $f => $prop) {
				if (isset($cols[$f])) {
					$w = $this->num($this->cellAt($ws, $cols[$f], $r));
					if ($w !== null) {
						$item->$prop = $w;
					}
				}
			}
			if (isset($cols['customs'])) {
				$hs = $this->cellAt($ws, $cols['customs'], $r);
				$item->customs_code = ($hs !== '') ? $hs : null;
			}

			// Attributs : feuille, section, champs reportes, et tout champ mappe hors coeur.
			$attrs = array('feuille' => $title);
			if ($sectionCarry) {
				$attrs['section'] = $currentSection;
			}
			foreach ($carry as $k => $v) {
				$attrs[$k] = $v;
			}
			foreach ($cols as $field => $colIdx) {
				if (in_array($field, self::$coreFields, true) || isset($attrs[$field])) {
					continue;
				}
				$v = $this->cellAt($ws, $colIdx, $r);
				$attrs[$field] = ($v !== '') ? $v : null;
			}
			$item->attributes = $attrs;

			// Couche 3 : verbatim mappe (audit).
			$verbatim = array();
			foreach ($cols as $field => $colIdx) {
				$verbatim[$field] = $this->cellAt($ws, $colIdx, $r);
			}
			$item->raw_blob = $verbatim;

			yield $item;
		}
	}

	/**
	 * Localise la ligne d'en-tete et mappe les colonnes via les regles de la config.
	 * En-tete reconnu des qu'on trouve 'ref' ET un prix ('net' ou 'catalog').
	 *
	 * @param  object $ws
	 * @param  int    $lastCol
	 * @return array{row:int,cols:array<string,int>}|null
	 */
	private function findHeaderMap($ws, $lastCol)
	{
		$rules = $this->cfg['fields'];
		$maxHeaderRow = !empty($this->cfg['header_scan_rows']) ? (int) $this->cfg['header_scan_rows'] : 15;
		for ($r = 1; $r <= $maxHeaderRow; $r++) {
			$cols = array();
			for ($c = 1; $c <= $lastCol; $c++) {
				$h = MMIFP_StagingItem::normalizeLabel($this->cellAt($ws, $c, $r));
				if ($h === null || $h === '') {
					continue;
				}
				foreach ($rules as $field => $fieldRules) {
					if (isset($cols[$field])) {
						continue;
					}
					if ($this->headerMatches($h, $fieldRules)) {
						$cols[$field] = $c;
						break; // une colonne sert au plus un champ
					}
				}
			}
			if (isset($cols['ref']) && (isset($cols['net']) || isset($cols['catalog']))) {
				return array('row' => $r, 'cols' => $cols);
			}
		}
		return null;
	}

	/**
	 * Un en-tete normalise valide-t-il l'une des regles d'un champ ?
	 * Regle : array('equals'=>'X') ou array('has'=>array(...), 'not'=>array(...)).
	 *
	 * @param  string $h      En-tete normalise (majuscule, sans accents)
	 * @param  array  $rules  Liste de regles (OU logique entre regles)
	 * @return bool
	 */
	private function headerMatches($h, $rules)
	{
		foreach ($rules as $rule) {
			if (isset($rule['equals'])) {
				if ($h === MMIFP_StagingItem::normalizeLabel($rule['equals'])) {
					return true;
				}
				continue;
			}
			$ok = true;
			if (!empty($rule['has'])) {
				foreach ($rule['has'] as $needle) {
					if (strpos($h, MMIFP_StagingItem::normalizeLabel($needle)) === false) {
						$ok = false;
						break;
					}
				}
			}
			if ($ok && !empty($rule['not'])) {
				foreach ($rule['not'] as $needle) {
					if (strpos($h, MMIFP_StagingItem::normalizeLabel($needle)) !== false) {
						$ok = false;
						break;
					}
				}
			}
			if ($ok) {
				return true;
			}
		}
		return false;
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
		$cell = $ws->getCell($letter.$row);
		// Cellule en formule : on prend la valeur calculee MISE EN CACHE dans le
		// fichier (sans recalcul, robuste aux VLOOKUP cross-feuilles). A defaut,
		// tentative de calcul ; sinon la formule brute (rejetee par num()).
		if ($cell->isFormula()) {
			$v = $cell->getOldCalculatedValue();
			if ($v === null || $v === '') {
				try {
					$v = $cell->getCalculatedValue();
				} catch (\Throwable $e) {
					$v = $cell->getValue();
				}
			}
			return trim((string) $v);
		}
		return trim((string) $cell->getValue());
	}

	/**
	 * Convertit une valeur de cellule en float, NULL si vide/non numerique.
	 * Tolere virgule decimale, espaces (milliers) et symbole euro.
	 *
	 * @param  string $v
	 * @return float|null
	 */
	private function num($v)
	{
		if ($v === '' || $v === null) {
			return null;
		}
		$v = str_replace(array(' ', "\xc2\xa0", '€'), '', (string) $v);
		$v = str_replace(',', '.', $v);
		if (!is_numeric($v)) {
			return null;
		}
		return (float) $v;
	}
}
