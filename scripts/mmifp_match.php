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
 * \file    scripts/mmifp_match.php
 * \ingroup mmifournisseurprice
 * \brief   Lance le matching staging -> produits Dolibarr sur un batch (RM1800).
 *
 * Usage : depuis ce repertoire (scripts/) :
 *   php mmifp_match.php <batch_id> [reset]
 */

$script_file = basename(__FILE__);

require_once __DIR__.'/../master_load.inc.php';
require_once __DIR__.'/../class/mmifp_matcher.class.php';

@ini_set('memory_limit', '1024M');

if (empty($argv[1]) || !ctype_digit((string) $argv[1])) {
	print "Usage: php ".$script_file." <batch_id> [reset]\n";
	exit(1);
}
$batch_id = (int) $argv[1];
$doreset = (isset($argv[2]) && $argv[2] === 'reset');

$matcher = new MMIFP_Matcher($db);

if ($doreset) {
	$matcher->resetBatch($batch_id);
	print "Batch #".$batch_id." remis a PENDING.\n";
}

$t0 = microtime(true);
$stats = $matcher->matchBatch($batch_id);
$dt = round(microtime(true) - $t0, 1);

// Mise a jour des compteurs du batch
$matched   = $stats['EAN'] + $stats['REF_FOURN'] + $stats['SUPPLIER_REF'] + $stats['FUZZY_MATCH'];
$ambiguous = $stats['AMBIGUOUS'];
$unmatched = $stats['UNMATCHED'];
$db->query("UPDATE ".MAIN_DB_PREFIX."mmifp_crawl_batch
	SET status='MATCHED', nb_items_matched=".$matched.", nb_items_ambiguous=".$ambiguous.",
		nb_items_unmatched=".$unmatched."
	WHERE rowid=".$batch_id);

print "==== Matching batch #".$batch_id." (".$dt."s) ====\n";
print sprintf("  EAN strict      : %5d\n", $stats['EAN']);
print sprintf("  Ref. fournisseur: %5d\n", $stats['REF_FOURN']);
print sprintf("  Supplier_ref EF : %5d\n", $stats['SUPPLIER_REF']);
print sprintf("  Fuzzy libelle   : %5d\n", $stats['FUZZY_MATCH']);
print sprintf("  -> MATCHED total: %5d\n", $matched);
print sprintf("  AMBIGUOUS       : %5d\n", $ambiguous);
print sprintf("  UNMATCHED       : %5d\n", $unmatched);

exit(0);
