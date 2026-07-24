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
 * \file    scripts/mmifp_apply_pricing.php
 * \ingroup mmifournisseurprice
 * \brief   Calcule le prix d'achat net (remise) + net apres hausse des lignes de
 *          staging d'un lot (RM1800). Delegue a MMIFP_Pricing::applyToBatch().
 *
 * Usage : depuis ce repertoire (scripts/) :
 *   php mmifp_apply_pricing.php <batch_id> <annee> [reset]
 */

$script_file = basename(__FILE__);

require_once __DIR__.'/../master_load.inc.php';
require_once __DIR__.'/../class/mmifp_pricing.class.php';

if (empty($argv[1]) || empty($argv[2])) {
	print "Usage: php ".$script_file." <batch_id> <annee> [reset]\n";
	exit(1);
}
$batch_id = (int) $argv[1];
$validYear = (int) $argv[2];
$doReset = (!empty($argv[3]) && $argv[3] === 'reset');

$r = MMIFP_Pricing::applyToBatch($db, $batch_id, $validYear, $doReset);
if (!$r['ok']) {
	print "Echec : ".$r['error']."\n";
	exit(1);
}

$yearUsed = isset($r['valid_year']) ? $r['valid_year'] : $validYear;
print "Batch #".$batch_id." (fk_soc=".$r['fk_soc']."), millesime ".$yearUsed.($doReset ? " (reset)" : "")."\n";
if (!empty($r['year_overridden'])) {
	print "  [D6] Annee demandee ".$r['year_overridden']['asked']." ignoree : le lot est du millesime ".$r['year_overridden']['used'].".\n";
}
print "Hausse active : ".($r['hike_date'] ?: 'aucune')."\n";
print "----------------------------------------\n";
print "Prix net de base :\n";
foreach (array('NEGOTIATED', 'GRID', 'AUCUN') as $k) {
	printf("  %-10s : %d\n", $k, isset($r['net'][$k]) ? $r['net'][$k] : 0);
}
print "  TOTAL      : ".$r['total']."\n";
if (!empty($r['hike'])) {
	print "Hausse appliquee :\n";
	foreach ($r['hike'] as $h) {
		printf("  +%-5s%% : %-45s %d lignes\n", rtrim(rtrim((string) $h['pct'], '0'), '.'), $h['label'], $h['n']);
	}
}
if (!empty($r['missing'])) {
	$miss = array();
	foreach ($r['missing'] as $m) {
		$miss[] = $m['cf']." (".$m['n'].")";
	}
	print "Familles sans prix net (a arbitrer) : ".implode(', ', $miss)."\n";
}
print "Termine.\n";
exit(0);
