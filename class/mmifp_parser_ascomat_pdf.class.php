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
 * \file    class/mmifp_parser_ascomat_pdf.class.php
 * \ingroup mmifournisseurprice
 * \brief   Ingestion du catalogue ASCOMAT (PDF texte) vers le staging (RM1800).
 *
 * ARCHETYPE : catalogue x remise. Le PDF ASCOMAT ne donne QUE des prix PUBLICS
 * (HT et TTC, ratio 1,20). Le net d'achat DERCYA = HT x (1 - remise), la remise
 * venant des conditions commerciales (Conditions2024.pdf) : remise generale 42 %,
 * avec des familles a taux different (blocs polystyrene 50/55 %, Rainbow Spas 40 %,
 * Sauna/Hammam/Bains nordiques 35 %, Couverture EDEN 30 %).
 *
 * Extraction : pdftotext -layout, puis lignes "<REF> <DESIGNATION> <HT> <TTC>".
 * Le couple HT/TTC (ratio ~1,20) sert de filtre anti-bruit sur les 450 pages.
 *
 * LIMITE CONNUE (v1) : la remise par famille repose sur la detection de sections
 * (mots-cles). En l'absence de section reconnue, on applique la remise generale
 * (defaut 42 %). La JUSTESSE de la remise par produit doit etre validee sur les
 * produits reels (cf. divergence base dev/prod) avant usage en production.
 */

require_once dirname(__FILE__).'/mmifp_supplier_parser.class.php';
require_once dirname(__FILE__).'/mmifp_staging_item.class.php';

class MMIFP_PdfAscomatParser implements MMIFP_SupplierParser
{
	const PARSER_VERSION = '1.0';

	/** @var array Config fournisseur. */
	private $cfg;

	/** @var float Remise generale par defaut (%), surchargée par section. */
	private $defaultRemise;

	/** @var array<string,float> Mot-cle de section (normalisé) => remise %. */
	private $remiseByFamily;

	/** @var bool Detection de remise par section (opt-in). OFF par defaut : voir note. */
	private $sectionRemise;

	/**
	 * @param array $config Config fournisseur.
	 */
	public function __construct(array $config = array())
	{
		$this->cfg = $config;
		$this->defaultRemise = isset($config['default_remise']) ? (float) $config['default_remise'] : 42.0;
		// La detection de section est DESACTIVEE par defaut : le report de remise "colle" une
		// famille speciale sans jamais revenir au general (pas de marqueur de section generale
		// fiable dans le PDF), ce qui produit des remises faussement confiantes (ex. 50 % sur des
		// produits a 42 %). Tant que le mapping ref->famille n'est pas fiabilise sur donnees
		// reelles, on applique la remise GENERALE uniforme. Activable via cfg['section_remise'].
		$this->sectionRemise = !empty($config['section_remise']);
		// Surcharges par famille (Conditions2024.pdf). Cles normalisees (majuscules, sans accents).
		$this->remiseByFamily = isset($config['remise_by_family']) ? $config['remise_by_family'] : array(
			'POLYSTYRENE' => 50.0,
			'ESCABLOC'    => 50.0,
			'RAINBOW'     => 40.0,
			'SAUNA'       => 35.0,
			'HAMMAM'      => 35.0,
			'NORDIQUE'    => 35.0,
			'EDEN'        => 30.0,
		);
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
			'parser'        => !empty($this->cfg['parser_name']) ? $this->cfg['parser_name'] : 'ascomat_pdf',
			'version'       => self::PARSER_VERSION,
			'supplier_code' => !empty($this->cfg['supplier_code']) ? $this->cfg['supplier_code'] : 'ASCOMAT',
			'model'         => 'GRID', // catalogue x remise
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
		$supplierCode = !empty($this->cfg['supplier_code']) ? $this->cfg['supplier_code'] : 'ASCOMAT';
		$lines = preg_split('/\r\n|\r|\n/', $text);

		$currentRemise = $this->defaultRemise;
		$lineNo = 0;
		foreach ($lines as $raw) {
			$lineNo++;

			// Une ligne PRODUIT se termine par deux montants FR : <HT>  <TTC>.
			if (preg_match('/^\s*([A-Z0-9][A-Z0-9.\/\-]{2,20})\s+(.+?)\s+([\d  ]+,\d{2})\s+([\d  ]+,\d{2})\s*$/u', $raw, $m)) {
				$ht = $this->num($m[3]);
				$ttc = $this->num($m[4]);
				if ($ht === null || $ht <= 0 || $ttc === null) {
					continue;
				}
				// Filtre anti-bruit : un vrai couple public HT/TTC a un ratio ~1,20 (TVA 20 %).
				$ratio = $ttc / $ht;
				if ($ratio < 1.18 || $ratio > 1.22) {
					continue;
				}
				$ref = trim($m[1]);
				$label = trim($m[2]);
				if ($ref === '' || !preg_match('/[A-Za-z0-9]/', $ref)) {
					continue;
				}
				$net = round($ht * (1 - $currentRemise / 100), 5);

				$item = new MMIFP_StagingItem();
				$item->supplier_code = $supplierCode;
				$item->ref_fourn = $ref;
				$item->ean = null;
				$item->label_raw = ($label !== '') ? $label : null;
				$item->label_normalized = MMIFP_StagingItem::normalizeLabel($label);
				$item->price_catalog_ht = $ht;
				$item->price_net_ht = $net;
				$item->currency = 'EUR';
				$item->discount_pct = $currentRemise;
				$item->line_in_source = $lineNo;
				$item->attributes = array('source' => 'pdf', 'tarif_ht' => $ht, 'remise_pct' => $currentRemise, 'ttc_public' => $ttc);
				$item->raw_blob = array('line' => trim($raw));

				yield $item;
				continue;
			}

			// Sinon : ligne sans couple de prix. En mode section (opt-in seulement), un en-tete
			// de famille courte change la remise courante. OFF par defaut (cf. constructeur).
			if (!$this->sectionRemise) {
				continue;
			}
			$trim = trim($raw);
			if ($trim === '' || mb_strlen($trim) > 45) {
				continue;
			}
			$norm = MMIFP_StagingItem::normalizeLabel($trim);
			foreach ($this->remiseByFamily as $kw => $rem) {
				if (strpos($norm, $kw) !== false) {
					$currentRemise = (float) $rem;
					break;
				}
			}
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
