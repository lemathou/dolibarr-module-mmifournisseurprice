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
 * \file    class/mmifp_parser_poolstar_xlsx.class.php
 * \ingroup mmifournisseurprice
 * \brief   Ingestion d'un tarif POOLSTAR (XLSX) vers le staging (RM1800).
 *
 * Modele POOLSTAR : le tarif general porte deja, par ligne, le tarif HT (TG) ET
 * la remise DERCYA negociee => le net est resolu dans la feuille meme
 * (net = tarif x (1 - remise)). On se ramene donc a du "net par ligne"
 * (NEGOTIATED), sans jointure vers la grille de remises separee. EAN present.
 * Les lignes de section (reference seule, sans tarif) sont des sous-titres.
 */

require_once dirname(__FILE__).'/mmifp_supplier_parser.class.php';
require_once dirname(__FILE__).'/mmifp_staging_item.class.php';

class MMIFPParserPoolstarXlsx implements MMIFP_SupplierParser
{
	const PARSER_NAME = 'poolstar_xlsx';
	const PARSER_VERSION = '1.0';
	const SUPPLIER_CODE = 'POOLSTAR';

	/**
	 * {@inheritDoc}
	 *
	 * @param  string $filePath
	 * @return bool
	 */
	public function supports($filePath)
	{
		$base = basename($filePath);
		return (bool) preg_match('/poolstar|tarif.*general/i', $base) && preg_match('/\.xlsx$/i', $base);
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
			'model'         => 'NET', // net par ligne resolu dans le tarif (NEGOTIATED)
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

		// Feuille tarif (titre contenant TARIF), a defaut la derniere.
		$ws = null;
		foreach ($spreadsheet->getAllSheets() as $sheet) {
			if (stripos($sheet->getTitle(), 'TARIF') !== false) {
				$ws = $sheet;
				break;
			}
		}
		if ($ws === null) {
			$all = $spreadsheet->getAllSheets();
			$ws = end($all);
		}
		$title = trim((string) $ws->getTitle());
		$lastCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($ws->getHighestColumn());
		$lastRow = $ws->getHighestDataRow();

		$map = $this->findHeaderMap($ws, $lastCol);
		if ($map === null) {
			return;
		}
		$cols = $map['cols'];
		$currentSection = null;
		$currentFamille = null;

		for ($r = $map['row'] + 1; $r <= $lastRow; $r++) {
			$ref = isset($cols['ref']) ? $this->cellAt($ws, $cols['ref'], $r) : '';
			$catalog = isset($cols['catalog']) ? $this->num($this->cellAt($ws, $cols['catalog'], $r)) : null;

			// Famille remise : reportee tant qu'une nouvelle n'apparait pas.
			if (isset($cols['fam_remise'])) {
				$fr = $this->cellAt($ws, $cols['fam_remise'], $r);
				if ($fr !== '') {
					$currentFamille = $fr;
				}
			}

			// Ligne de section (reference seule, sans tarif) : sous-titre.
			if ($catalog === null) {
				if ($ref !== '') {
					$currentSection = $ref;
				}
				continue;
			}
			if ($ref === '') {
				continue;
			}

			$remise = isset($cols['remise']) ? $this->num($this->cellAt($ws, $cols['remise'], $r)) : null;
			if ($remise !== null && $remise > 1) {
				$remise = $remise / 100;
			}
			// Net resolu dans le tarif : tarif x (1 - remise) ; sinon tarif = net (Pa Net).
			$net = ($remise !== null) ? round($catalog * (1 - $remise), 5) : $catalog;

			$label = isset($cols['label']) ? $this->cellAt($ws, $cols['label'], $r) : '';

			$item = new MMIFP_StagingItem();
			$item->supplier_code = self::SUPPLIER_CODE;
			$item->ref_fourn = $ref;
			$item->ean = isset($cols['ean']) ? MMIFP_StagingItem::normalizeEan($this->cellAt($ws, $cols['ean'], $r)) : null;
			$item->label_raw = ($label !== '') ? $label : null;
			$item->label_normalized = MMIFP_StagingItem::normalizeLabel($label);
			$item->price_catalog_ht = $catalog;
			$item->price_net_ht = $net;
			$item->currency = 'EUR';
			$item->discount_pct = ($remise !== null) ? round($remise * 100, 4) : null;
			if (isset($cols['eco'])) {
				$eco = $this->num($this->cellAt($ws, $cols['eco'], $r));
				if ($eco !== null) {
					$item->deee_amount = $eco;
				}
			}
			$item->line_in_source = $r;

			$item->attributes = array(
				'feuille'          => $title,
				'section'          => $currentSection,
				'famille_remise'   => $currentFamille,
				'famille_transport'=> isset($cols['fam_transport']) ? ($this->cellAt($ws, $cols['fam_transport'], $r) ?: null) : null,
			);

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
	 * En-tete reconnu des qu'on trouve la reference ET le tarif HT.
	 *
	 * @param  object $ws
	 * @param  int    $lastCol
	 * @return array{row:int,cols:array<string,int>}|null
	 */
	private function findHeaderMap($ws, $lastCol)
	{
		for ($r = 1; $r <= 10; $r++) {
			$cols = array();
			for ($c = 1; $c <= $lastCol; $c++) {
				$h = MMIFP_StagingItem::normalizeLabel($this->cellAt($ws, $c, $r));
				if ($h === null || $h === '') {
					continue;
				}
				if (!isset($cols['ref']) && strpos($h, 'REFERENCE') !== false) {
					$cols['ref'] = $c;
				} elseif (!isset($cols['catalog']) && strpos($h, 'TARIF') !== false && strpos($h, 'HT') !== false && strpos($h, 'TTC') === false) {
					$cols['catalog'] = $c;
				} elseif (!isset($cols['remise']) && strpos($h, 'REMISE') !== false && strpos($h, '2026') !== false
					&& strpos($h, 'QUANT') === false && strpos($h, '2025') === false) {
					$cols['remise'] = $c;
				} elseif (!isset($cols['ean']) && strpos($h, 'EAN') !== false) {
					$cols['ean'] = $c;
				} elseif (!isset($cols['label']) && strpos($h, 'DESIGNATION') !== false) {
					$cols['label'] = $c;
				} elseif (!isset($cols['eco']) && strpos($h, 'DEEE') !== false) {
					$cols['eco'] = $c;
				} elseif (!isset($cols['fam_remise']) && strpos($h, 'FAMILLE') !== false && strpos($h, 'REMISE') !== false) {
					$cols['fam_remise'] = $c;
				} elseif (!isset($cols['fam_transport']) && strpos($h, 'FAMILLE') !== false && strpos($h, 'TRANSPORT') !== false) {
					$cols['fam_transport'] = $c;
				}
			}
			if (isset($cols['ref']) && isset($cols['catalog'])) {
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
