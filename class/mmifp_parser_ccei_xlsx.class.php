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
 * \file    class/mmifp_parser_ccei_xlsx.class.php
 * \ingroup mmifournisseurprice
 * \brief   Ingestion d'un catalogue CCEI (C.C.E.I) (XLSX multi-onglets) vers le staging (RM1800).
 *
 * Modele tarifaire CCEI : catalogue brut "TARIF" + une remise PLATE par onglet
 * (cellule REMISE, ex. 0.52) => net = catalogue x (1 - remise) [modele GRID].
 * Chaque onglet = une gamme (Traitement, Eclairage, Automatisme...). Les lignes
 * de sous-titre (col A seule, sans prix) sont des groupes/familles commerciales.
 * Le prix retenu = 1er palier degressif (petite quantite), palier 5+ conserve en attributs.
 */

require_once dirname(__FILE__).'/mmifp_supplier_parser.class.php';
require_once dirname(__FILE__).'/mmifp_staging_item.class.php';

class MMIFPParserCceiXlsx implements MMIFP_SupplierParser
{
	const PARSER_NAME = 'ccei_xlsx';
	const PARSER_VERSION = '1.0';
	const SUPPLIER_CODE = 'CCEI';

	/**
	 * Mapping onglet -> code gamme (sert de code_famille pour la jointure grille remise).
	 * Tout onglet non liste est derive par slug de son titre.
	 *
	 * @var array<string,array{code:string,label:string}>
	 */
	private $sheetGamme = array(
		'TRAITEMENT'         => array('code' => 'CCEI_TRAIT',   'label' => 'Traitement'),
		'PRODUITS CONNECTES' => array('code' => 'CCEI_CONNECT', 'label' => 'Produits connectes'),
		'ECLAIRAGE'          => array('code' => 'CCEI_ECLAIR',  'label' => 'Eclairage'),
		'AUTOMATISME'        => array('code' => 'CCEI_AUTOM',   'label' => 'Automatisme'),
		'PIECES DETACHEES'   => array('code' => 'CCEI_PIECES',  'label' => 'Pieces detachees'),
	);

	/**
	 * {@inheritDoc}
	 *
	 * @param  string $filePath
	 * @return bool
	 */
	public function supports($filePath)
	{
		$base = basename($filePath);
		return (bool) preg_match('/ccei/i', $base) && preg_match('/\.xlsx$/i', $base);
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
			'model'         => 'A', // catalogue brut + remise plate (GRID)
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

		$lineGlobal = 0;
		foreach ($spreadsheet->getAllSheets() as $ws) {
			$title = trim((string) $ws->getTitle());
			$gamme = $this->resolveGamme($title);

			$lastCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($ws->getHighestColumn());
			$lastRow = $ws->getHighestDataRow();

			$remise = $this->findRemise($ws, $lastCol);
			$map = $this->findHeaderMap($ws, $lastCol);
			if ($map === null || !isset($map['cols']['ref']) || !isset($map['cols']['tarif'])) {
				// Onglet sans grille produit reconnaissable : on saute proprement.
				continue;
			}
			$cols = $map['cols'];
			$headerRow = $map['row'];
			$currentGroup = null;

			for ($r = $headerRow + 1; $r <= $lastRow; $r++) {
				$ref   = $this->cellAt($ws, $cols['ref'], $r);
				$tarif = isset($cols['tarif']) ? $this->num($this->cellAt($ws, $cols['tarif'], $r)) : null;
				$label = isset($cols['label']) ? $this->cellAt($ws, $cols['label'], $r) : '';

				// Pas de prix : ligne de groupe (sous-titre famille) ou separateur.
				if ($tarif === null) {
					if ($ref !== '' && $label === '') {
						$currentGroup = $ref; // sous-titre de famille commerciale
					}
					continue;
				}
				if ($ref === '') {
					continue; // prix sans reference : on ignore
				}

				$lineGlobal++;
				$item = new MMIFP_StagingItem();
				$item->supplier_code = self::SUPPLIER_CODE;
				$item->ref_fourn = $ref;
				$item->ean = isset($cols['ean']) ? MMIFP_StagingItem::normalizeEan($this->cellAt($ws, $cols['ean'], $r)) : null;
				$item->label_raw = ($label !== '') ? $label : null;
				$item->label_normalized = MMIFP_StagingItem::normalizeLabel($label);
				$item->price_catalog_ht = $tarif;
				$item->currency = 'EUR';
				// Cle de jointure grille remise (supplier_famille.code_famille).
				$item->discount_category = $gamme['code'];
				$item->discount_pct = ($remise !== null) ? round($remise * 100, 4) : null;
				$item->line_in_source = $r;

				// Eco-contribution (DEEE / eco-taxe) si colonne presente et valeur resolue.
				if (isset($cols['eco'])) {
					$eco = $this->num($this->cellAt($ws, $cols['eco'], $r));
					if ($eco !== null) {
						$item->deee_amount = $eco;
					}
				}

				$desc = isset($cols['desc']) ? $this->cellAt($ws, $cols['desc'], $r) : '';
				$tarif5plus = isset($cols['tarif5']) ? $this->num($this->cellAt($ws, $cols['tarif5'], $r)) : null;

				// Couche 2 : attributs CCEI exploitables.
				$item->attributes = array(
					'onglet'         => $title,
					'gamme_code'     => $gamme['code'],
					'gamme_label'    => $gamme['label'],
					'famille_groupe' => $currentGroup,
					'description'    => ($desc !== '') ? $desc : null,
					'remise_plate'   => $remise,
					'tarif_5plus'    => $tarif5plus,
				);

				// Couche 3 : ligne source verbatim (audit).
				$verbatim = array();
				foreach ($cols as $key => $colIdx) {
					$verbatim[$key] = $this->cellAt($ws, $colIdx, $r);
				}
				$verbatim['_onglet'] = $title;
				$item->raw_blob = $verbatim;

				yield $item;
			}
		}
	}

	/**
	 * Resout la gamme (code + label) depuis le titre d'onglet.
	 *
	 * @param  string $title
	 * @return array{code:string,label:string}
	 */
	private function resolveGamme($title)
	{
		$key = MMIFP_StagingItem::normalizeLabel($title);
		if (isset($this->sheetGamme[$key])) {
			return $this->sheetGamme[$key];
		}
		$slug = preg_replace('/[^A-Z0-9]+/', '_', $key);
		return array('code' => 'CCEI_'.trim($slug, '_'), 'label' => $title);
	}

	/**
	 * Localise la remise plate de l'onglet (cellule "REMISE" puis 1er nombre a droite).
	 *
	 * @param  object $ws       Worksheet
	 * @param  int    $lastCol  Index derniere colonne
	 * @return float|null       Fraction (ex. 0.52) ou null
	 */
	private function findRemise($ws, $lastCol)
	{
		for ($r = 1; $r <= 15; $r++) {
			for ($c = 1; $c <= min($lastCol, 4); $c++) {
				$v = $this->cellAt($ws, $c, $r);
				if ($v !== '' && stripos($v, 'REMISE') !== false) {
					for ($cc = $c + 1; $cc <= min($lastCol, $c + 6); $cc++) {
						$n = $this->num($this->cellAt($ws, $cc, $r));
						if ($n !== null) {
							return ($n > 1) ? $n / 100 : $n; // tolere 52 ou 0.52
						}
					}
				}
			}
		}
		return null;
	}

	/**
	 * Localise la ligne d'en-tete et mappe les colonnes par libelle.
	 *
	 * @param  object $ws       Worksheet
	 * @param  int    $lastCol  Index derniere colonne
	 * @return array{row:int,cols:array<string,int>}|null
	 */
	private function findHeaderMap($ws, $lastCol)
	{
		for ($r = 1; $r <= 15; $r++) {
			$cols = array();
			$seenRef = false;
			$tarifSet = false;
			for ($c = 1; $c <= $lastCol; $c++) {
				$h = MMIFP_StagingItem::normalizeLabel($this->cellAt($ws, $c, $r));
				if ($h === null || $h === '') {
					continue;
				}
				if (!isset($cols['ref']) && strpos($h, 'REFERENCE') === 0) {
					$cols['ref'] = $c; $seenRef = true;
				} elseif (!isset($cols['label']) && strpos($h, 'DESIGNATION') !== false) {
					$cols['label'] = $c;
				} elseif (!isset($cols['desc']) && strpos($h, 'DESCRIPTION') !== false) {
					$cols['desc'] = $c;
				} elseif (!$tarifSet && strpos($h, 'TARIF') !== false) {
					$cols['tarif'] = $c;       // palier de base (petite quantite)
					$cols['tarif5'] = $c + 1;  // palier degressif eventuel (5+)
					$tarifSet = true;
				} elseif (!isset($cols['eco']) && strpos($h, 'ECO') !== false) {
					$cols['eco'] = $c;
				} elseif (!isset($cols['ean']) && strpos($h, 'EAN') !== false) {
					$cols['ean'] = $c;
				}
			}
			if ($seenRef && $tarifSet) {
				// Le palier 5+ n'a de sens que s'il y a une vraie 2e colonne tarif (sous-ligne 1-5/5+).
				// On le garde par defaut ; les valeurs absentes resteront null.
				return array('row' => $r, 'cols' => $cols);
			}
		}
		return null;
	}

	/**
	 * Lit une cellule par index de colonne (1-based) et numero de ligne (trim string).
	 *
	 * @param  object $ws   Worksheet
	 * @param  int    $col  Index colonne (1-based)
	 * @param  int    $row  Numero de ligne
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
