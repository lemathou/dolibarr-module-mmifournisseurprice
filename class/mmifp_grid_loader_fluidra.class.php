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
 * \file    class/mmifp_grid_loader_fluidra.class.php
 * \ingroup mmifournisseurprice
 * \brief   Chargeur des conditions commerciales FLUIDRA (onglet "DERCYA VC1").
 *
 * Produit deux jeux de donnees a partir du classeur "Conditions Commerciales" :
 *   - familles : taxonomie famille/gamme + taux de remise base par famille
 *   - articles : prix net negocie reference-par-reference (integre la remise 2
 *                en cascade et les deals specifiques)
 */
class MMIFPGridLoaderFluidra
{
	const LOADER_NAME = 'MMIFPGridLoaderFluidra';
	const LOADER_VERSION = '1.0';
	const SUPPLIER_CODE = 'FCF';
	const SHEET_NAME = 'DERCYA VC1 - 2026';
	const FIRST_DATA_ROW = 12;

	/** @var array Colonnes logiques de l'onglet conditions */
	private $col = array(
		'code_famille'      => 'A',
		'famille'           => 'C',
		'ref_article'       => 'D',
		'designation'       => 'E',
		'prix_catalogue_ht' => 'K',
		'remise1'           => 'T',
		'remise2'           => 'U',
		'prix_net_ht'       => 'V',
	);

	/**
	 * Mapping prefixe code famille -> gamme commerciale (code, libelle).
	 * Ordre : prefixes les plus longs d'abord (RPPR avant R).
	 *
	 * @var array
	 */
	private $gammeMap = array(
		'RPPR' => array('R', 'Pieces de rechange'),
		'CN'   => array('C', 'Construction'),
		'FI'   => array('F', 'Sur mesure'),
		'MA'   => array('M', 'Magasin'),
		'PP'   => array('P', 'Piscine publique'),
		'NK'   => array('N', 'Bassin naturel & Koi'),
		'VA'   => array('V', 'Volets automatiques'),
		'L'    => array('L', 'Laghetto'),
	);

	/** @var array Gammes de premier niveau (lignes a code mono-lettre). */
	private $gammeTopLevel = array(
		'C' => 'Construction',
		'M' => 'Magasin',
		'F' => 'Sur mesure',
		'P' => 'Piscine publique',
		'N' => 'Bassin naturel & Koi',
		'R' => 'Pieces de rechange',
		'L' => 'Laghetto',
	);

	/**
	 * Metadonnees du chargeur.
	 *
	 * @return array
	 */
	public function getMetadata()
	{
		return array(
			'loader'        => self::LOADER_NAME,
			'version'       => self::LOADER_VERSION,
			'supplier_code' => self::SUPPLIER_CODE,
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
	 * Determine la gamme (code, libelle) a partir d'un code famille.
	 *
	 * @param  string $codeFamille
	 * @return array  array(gamme_code|null, gamme_label|null)
	 */
	public function resolveGamme($codeFamille)
	{
		$cf = strtoupper(trim($codeFamille));
		if ($cf === '') {
			return array(null, null);
		}
		// Code de premier niveau (mono-lettre)
		if (isset($this->gammeTopLevel[$cf])) {
			return array($cf, $this->gammeTopLevel[$cf]);
		}
		// Par prefixe (du plus long au plus court grace a l'ordre du tableau)
		foreach ($this->gammeMap as $prefix => $gamme) {
			if (strpos($cf, $prefix) === 0) {
				return array($gamme[0], $gamme[1]);
			}
		}
		// Inconnu : on retient le dernier caractere comme indice, sans libelle (a arbitrer)
		return array(substr($cf, -1), null);
	}

	/**
	 * Parse le classeur des conditions commerciales.
	 *
	 * @param  string $filePath
	 * @param  int    $validYear
	 * @return array  array('familles'=>array, 'articles'=>array)
	 */
	public function parse($filePath, $validYear)
	{
		$this->ensureSpreadsheetLoaded();

		$reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($filePath);
		$reader->setReadDataOnly(true);
		$spreadsheet = $reader->load($filePath);
		$ws = $spreadsheet->getSheetByName(self::SHEET_NAME);
		if (!$ws) {
			throw new Exception('Onglet "'.self::SHEET_NAME.'" introuvable dans '.basename($filePath));
		}
		$lastRow = $ws->getHighestDataRow();

		$familles = array(); // code_famille => array(...)
		$articles = array();

		for ($r = self::FIRST_DATA_ROW; $r <= $lastRow; $r++) {
			$cf = $this->cell($ws, 'code_famille', $r);
			if ($cf === '') {
				continue;
			}
			// Ignore les lignes de synthese / parasites (codes non alphanumeriques, ex. "'99'")
			if (!preg_match('/^[A-Z0-9]+$/i', $cf)) {
				continue;
			}
			$refArticle = $this->cell($ws, 'ref_article', $r);
			$remise1 = $this->num($this->cell($ws, 'remise1', $r));
			$remise2 = $this->num($this->cell($ws, 'remise2', $r));
			$net = $this->num($this->cell($ws, 'prix_net_ht', $r));
			$catalog = $this->num($this->cell($ws, 'prix_catalogue_ht', $r));

			$isHeader = ($refArticle === '' || $refArticle === $cf);

			if ($isHeader) {
				// Ligne d'en-tete famille : porte le libelle et la remise base
				list($gcode, $glabel) = $this->resolveGamme($cf);
				if (!isset($familles[$cf])) {
					$familles[$cf] = array(
						'code_famille'  => $cf,
						'label_famille' => $this->cell($ws, 'famille', $r),
						'gamme_code'    => $gcode,
						'gamme_label'   => $glabel,
						'remise'        => $remise1,
					);
				} else {
					if ($this->cell($ws, 'famille', $r) !== '') {
						$familles[$cf]['label_famille'] = $this->cell($ws, 'famille', $r);
					}
					if ($remise1 !== null && $familles[$cf]['remise'] === null) {
						$familles[$cf]['remise'] = $remise1;
					}
				}
				continue;
			}

			// Ligne article : prix net negocie (prioritaire). On ignore si pas de net.
			if ($net === null) {
				continue;
			}
			// Garantit l'existence de la famille (au cas ou l'en-tete manque)
			if (!isset($familles[$cf])) {
				list($gcode, $glabel) = $this->resolveGamme($cf);
				$familles[$cf] = array(
					'code_famille'  => $cf,
					'label_famille' => '',
					'gamme_code'    => $gcode,
					'gamme_label'   => $glabel,
					'remise'        => null,
				);
			}
			$articles[] = array(
				'ref_fourn'        => $refArticle,
				'code_famille'     => $cf,
				'price_catalog_ht' => $catalog,
				'remise1'          => $remise1,
				'remise2'          => $remise2,
				'price_net_ht'     => $net,
			);
		}

		return array('familles' => array_values($familles), 'articles' => $articles);
	}

	/**
	 * Lit une cellule logique (trim string).
	 *
	 * @param  object $ws
	 * @param  string $key
	 * @param  int    $row
	 * @return string
	 */
	private function cell($ws, $key, $row)
	{
		return trim((string) $ws->getCell($this->col[$key].$row)->getValue());
	}

	/**
	 * Convertit une cellule en float, NULL si vide/non numerique.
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
