#!/bin/php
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
 * \file    scripts/mmifp_parser_selftest.php
 * \ingroup mmifournisseurprice
 * \brief   Verifie que le parser generique (config) reproduit un parser bespoke (RM1800).
 *
 * Compare, ligne a ligne et sans aucune ecriture en base, la sortie du parser
 * dedie d'un fournisseur et celle du MMIFP_GenericXlsxParser pilote par sa config.
 * Sert de non-regression avant de retirer un parser bespoke.
 *
 * Usage : php mmifp_parser_selftest.php <BespokeClass> <CODE> <fichier.xlsx>
 *   ex.  php mmifp_parser_selftest.php MMIFPParserAcwaXlsx ACWA /chemin/ACWA.xlsx
 */

$script_file = basename(__FILE__);

require_once __DIR__.'/../master_load.inc.php';
require_once __DIR__.'/../class/mmifp_generic_xlsx_parser.class.php';
require_once __DIR__.'/../class/mmifp_supplier_registry.class.php';

@ini_set('memory_limit', '4096M');

if (empty($argv[1]) || empty($argv[2]) || empty($argv[3])) {
	print "Usage: php ".$script_file." <BespokeClass> <CODE> <fichier.xlsx>\n";
	exit(1);
}
$bespokeClass = $argv[1];
$code = $argv[2];
$file = $argv[3];

$bespokeFile = __DIR__.'/../class/mmifp_parser_'.strtolower($code).'_xlsx.class.php';
if (is_readable($bespokeFile)) {
	require_once $bespokeFile;
}
if (!class_exists($bespokeClass)) {
	print "Classe bespoke introuvable : ".$bespokeClass."\n";
	exit(1);
}
$cfg = MMIFP_SupplierRegistry::get($code);
if ($cfg === null) {
	print "Config absente pour ".$code."\n";
	exit(1);
}

/**
 * Indexe les items d'un parser par ligne source, avec les champs compares.
 *
 * @param  MMIFP_SupplierParser $parser
 * @param  string               $file
 * @return array<int,array>
 */
function collect($parser, $file)
{
	$out = array();
	foreach ($parser->parse($file) as $it) {
		$out[(int) $it->line_in_source] = array(
			'ref'     => (string) $it->ref_fourn,
			'ean'     => (string) $it->ean,
			'net'     => is_null($it->price_net_ht) ? '' : number_format((float) $it->price_net_ht, 5, '.', ''),
			'catalog' => is_null($it->price_catalog_ht) ? '' : number_format((float) $it->price_catalog_ht, 5, '.', ''),
			'remise'  => is_null($it->discount_pct) ? '' : number_format((float) $it->discount_pct, 4, '.', ''),
			'cat'     => (string) $it->discount_category,
		);
	}
	return $out;
}

$a = collect(new $bespokeClass(), $file);
$b = collect(new MMIFP_GenericXlsxParser($cfg), $file);

print "Bespoke : ".count($a)." items | Generique : ".count($b)." items\n";

$allLines = array_unique(array_merge(array_keys($a), array_keys($b)));
sort($allLines);
$diffs = 0;
$shown = 0;
foreach ($allLines as $ln) {
	$ra = isset($a[$ln]) ? $a[$ln] : null;
	$rb = isset($b[$ln]) ? $b[$ln] : null;
	if ($ra === $rb) {
		continue;
	}
	$diffs++;
	if ($shown < 12) {
		$shown++;
		if ($ra === null) {
			print "  L".$ln." : present generique seul -> ".json_encode($rb, JSON_UNESCAPED_UNICODE)."\n";
		} elseif ($rb === null) {
			print "  L".$ln." : present bespoke seul   -> ".json_encode($ra, JSON_UNESCAPED_UNICODE)."\n";
		} else {
			$champs = array();
			foreach ($ra as $k => $v) {
				if (!isset($rb[$k]) || $rb[$k] !== $v) {
					$champs[] = $k.": '".$v."' vs '".($rb[$k] ?? '')."'";
				}
			}
			print "  L".$ln." : ".implode(' | ', $champs)."\n";
		}
	}
}

print "----------------------------------------\n";
print ($diffs === 0 ? "OK : sorties IDENTIQUES (".count($a)." items)\n" : "DIFFERENCES : ".$diffs." ligne(s) divergente(s)\n");
exit($diffs === 0 ? 0 : 2);
