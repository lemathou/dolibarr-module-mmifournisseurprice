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
 * \file    class/mmifp_parser_filtrinov_pdf.class.php
 * \ingroup mmifournisseurprice
 * \brief   Ingestion d'un tarif FILTRINOV (PDF texte) vers le staging (RM1800).
 *
 * Le tarif FILTRINOV est un PDF a colonnes (texte, pas scanne). On l'extrait via
 * `pdftotext -layout` (poppler-utils) qui preserve l'alignement, puis on lit les
 * lignes produit "<REF> <DESIGNATION> <TARIF> <REM>% <PRIX HT> EUR". Modele
 * net-par-ligne : le PRIX HT est le net (= tarif x (1 - remise)). Pas d'EAN.
 * La reference est la colonne de gauche, presente meme quand la designation
 * s'enroule sur plusieurs lignes.
 */

require_once dirname(__FILE__).'/mmifp_supplier_parser.class.php';
require_once dirname(__FILE__).'/mmifp_staging_item.class.php';

class MMIFP_PdfFiltrinovParser implements MMIFP_SupplierParser
{
	const PARSER_VERSION = '1.0';

	/** @var array Config fournisseur. */
	private $cfg;

	/**
	 * @param array $config Config fournisseur (supplier_code, pdftotext_bin optionnel).
	 */
	public function __construct(array $config = array())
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
		return (bool) preg_match('/\.pdf$/i', basename($filePath));
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array
	 */
	public function getMetadata()
	{
		return array(
			'parser'        => !empty($this->cfg['parser_name']) ? $this->cfg['parser_name'] : 'filtrinov_pdf',
			'version'       => self::PARSER_VERSION,
			'supplier_code' => !empty($this->cfg['supplier_code']) ? $this->cfg['supplier_code'] : 'FILTRINOV',
			'model'         => 'NET',
		);
	}

	/**
	 * Extrait le texte du PDF en preservant les colonnes (pdftotext -layout).
	 *
	 * @param  string $filePath
	 * @return string
	 */
	private function extractText($filePath)
	{
		$bin = !empty($this->cfg['pdftotext_bin']) ? $this->cfg['pdftotext_bin'] : 'pdftotext';
		$cmd = escapeshellcmd($bin).' -layout -nopgbrk -enc UTF-8 '.escapeshellarg($filePath).' - 2>/dev/null';
		$out = shell_exec($cmd);
		if ($out === null || trim($out) === '') {
			throw new Exception('pdftotext indisponible ou extraction vide. Installer poppler-utils.');
		}
		return $out;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param  string $filePath
	 * @return \Generator  Suite de MMIFP_StagingItem
	 */
	public function parse($filePath)
	{
		$text = $this->extractText($filePath);
		$supplierCode = !empty($this->cfg['supplier_code']) ? $this->cfg['supplier_code'] : 'FILTRINOV';
		$lines = preg_split('/\r\n|\r|\n/', $text);

		$lineNo = 0;
		foreach ($lines as $raw) {
			$lineNo++;
			// Une ligne produit se termine par : <tarif>  <rem>%  <prix> EUR (nombres FR).
			if (!preg_match('/^(.*?)\s{2,}([\d  ]+,\d{2})\s+(\d{1,2})\s*%\s+([\d  ]+,\d{2})\s*(?:€|EUR)?/u', $raw, $m)) {
				continue;
			}
			$left = trim($m[1]);
			if ($left === '') {
				continue;
			}
			// Colonne de gauche = reference ; le reste (avant le tarif) = designation.
			$parts = preg_split('/\s{2,}/', $left);
			$ref = trim($parts[0]);
			$label = trim(implode(' ', array_slice($parts, 1)));
			if ($ref === '' || !preg_match('/[A-Za-z0-9]/', $ref)) {
				continue;
			}

			$catalog = $this->num($m[2]);
			$remise = (float) $m[3];
			$net = $this->num($m[4]);
			if ($net === null) {
				continue;
			}

			$item = new MMIFP_StagingItem();
			$item->supplier_code = $supplierCode;
			$item->ref_fourn = $ref;
			$item->ean = null;
			$item->label_raw = ($label !== '') ? $label : null;
			$item->label_normalized = MMIFP_StagingItem::normalizeLabel($label);
			$item->price_catalog_ht = $catalog;
			$item->price_net_ht = $net;
			$item->currency = 'EUR';
			$item->discount_pct = $remise;
			$item->line_in_source = $lineNo;
			$item->attributes = array('source' => 'pdf', 'tarif_ht' => $catalog, 'remise_pct' => $remise);
			$item->raw_blob = array('line' => trim($raw));

			yield $item;
		}
	}

	/**
	 * Convertit un nombre au format FR ("2 356,00") en float, NULL si invalide.
	 *
	 * @param  string $v
	 * @return float|null
	 */
	private function num($v)
	{
		$v = str_replace(array(' ', "\xc2\xa0"), '', (string) $v);
		$v = str_replace(',', '.', $v);
		if ($v === '' || !is_numeric($v)) {
			return null;
		}
		return (float) $v;
	}
}
