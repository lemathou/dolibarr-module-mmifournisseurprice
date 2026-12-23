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
 * \file    scripts/mmifp_ingest.php
 * \ingroup mmifournisseurprice
 * \brief   Ingestion generique (config-driven) d'un tarif "net par ligne" (RM1800).
 *
 * Pilote par MMIFP_SupplierRegistry : un seul script pour tous les fournisseurs de
 * la famille net-par-ligne (ACWA, APF, POOLSTAR...). Peuple le staging ET
 * llx_mmifp_negotiated_price (le net devient prix negocie canonique), si bien que
 * mmifp_apply_pricing resout tout en NEGOTIATED.
 *
 * Usage : depuis ce repertoire (scripts/) :
 *   php mmifp_ingest.php <CODE_FOURNISSEUR> <chemin_local.xlsx> [annee] [chemin_source_logique]
 *   ex.  php mmifp_ingest.php ACWA /chemin/ACWA.xlsx 2026
 */

$script_file = basename(__FILE__);

require_once __DIR__.'/../master_load.inc.php';
require_once __DIR__.'/../class/mmifp_supplier_registry.class.php';
require_once __DIR__.'/../class/mmifp_ingestor.class.php';

@ini_set('memory_limit', '4096M');

if (empty($argv[1]) || empty($argv[2])) {
	print "Usage: php ".$script_file." <CODE> <chemin_local.xlsx> [date_application AAAA-MM-JJ] [chemin_source_logique]\n";
	print "Codes disponibles : ".implode(', ', MMIFP_SupplierRegistry::codes())."\n";
	exit(1);
}
$code = strtoupper($argv[1]);
$localPath = $argv[2];
$effDate = !empty($argv[3]) ? $argv[3] : dol_print_date(dol_now(), '%Y-%m-%d');
if (preg_match('/^\d{4}$/', $effDate)) {
	$effDate .= '-01-01'; // compat : un millesime seul devient le 1er janvier
}
$sourcePath = !empty($argv[4]) ? $argv[4] : basename($localPath);

$cfg = MMIFP_SupplierRegistry::get($code);
if ($cfg === null) {
	print "Aucune config pour '".$code."'. Disponibles : ".implode(', ', MMIFP_SupplierRegistry::codes())."\n";
	exit(1);
}
if (!is_readable($localPath)) {
	print "Fichier introuvable ou illisible : ".$localPath."\n";
	exit(1);
}

// 1) Resolution du fournisseur
$soc = MMIFP_Ingestor::resolveSupplier($db, $conf, $cfg, $code);
if ($soc === null) {
	$like = !empty($cfg['societe_like']) ? $cfg['societe_like'] : ($code.'%');
	print "Fournisseur introuvable (nom LIKE '".$like."').\n";
	exit(1);
}
print "Fournisseur : ".$soc['nom']." (rowid=".$soc['fk_soc'].") | ".$code." | date d'application ".$effDate."\n";

// 2-4) Ingestion (lot + staging + negotiated_price) via le coeur partage CLI/web.
// auto_apply reste a 0 en CLI (projection manuelle ou via mmifp_project.php).
$r = MMIFP_Ingestor::ingestFile($db, $conf, $user, $cfg, $soc['fk_soc'], $soc['nom'], $localPath, $effDate, $sourcePath, 0);
if (!empty($r['error'])) {
	print "Echec ingestion : ".$r['error']."\n";
	exit(1);
}

print "Batch #".$r['batch_id']." cree.\n";
print "----------------------------------------\n";
print "Lignes parsees      : ".$r['parsed']."\n";
print "Lignes inserees     : ".$r['inserted']."\n";
print "Doublons/ignorees   : ".$r['skipped']."\n";
print "Prix negocies poses : ".$r['neg']."\n";
print "  dont avec EAN     : ".$r['with_ean']."\n";
if (!empty($r['rejected'])) {
	print "\n!! ".count($r['rejected'])." ligne(s) ECARTEE(S) faute de valeur exploitable :\n";
	foreach (array_slice($r['rejected'], 0, 20) as $rj) {
		print "   ligne ".$rj['line']." (".$rj['ref'].") : ".$rj['reason']."\n";
	}
	if (count($r['rejected']) > 20) {
		print "   ... et ".(count($r['rejected']) - 20)." autre(s), voir le log du lot.\n";
	}
	print "\n";
}
if (!empty($r['conflicts'])) {
	print "\n!! ".count($r['conflicts'])." REFERENCE(S) EN DOUBLE avec des prix differents :\n";
	foreach ($r['conflicts'] as $c) {
		print "   ".$c['ref']." : ".implode(' / ', $c['prix'])." EUR (lignes ".implode(', ', $c['lignes']).")\n";
	}
	print "   -> aucun prix negocie retenu pour ces references, lignes signalees pour arbitrage.\n\n";
}
print "Batch #".$r['batch_id']." -> PARSED\n";
exit(0);
