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
 * Pilote par MMIFP_SupplierConfig : un seul script pour tous les fournisseurs de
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
require_once __DIR__.'/../class/mmifp_generic_xlsx_parser.class.php';
require_once __DIR__.'/../class/mmifp_supplier_config.class.php';

@ini_set('memory_limit', '4096M');

if (empty($argv[1]) || empty($argv[2])) {
	print "Usage: php ".$script_file." <CODE> <chemin_local.xlsx> [annee] [chemin_source_logique]\n";
	print "Codes disponibles : ".implode(', ', MMIFP_SupplierConfig::codes())."\n";
	exit(1);
}
$code = strtoupper($argv[1]);
$localPath = $argv[2];
$validYear = !empty($argv[3]) ? (int) $argv[3] : (int) dol_print_date(dol_now(), '%Y');
$sourcePath = !empty($argv[4]) ? $argv[4] : basename($localPath);
$P = MAIN_DB_PREFIX;

$cfg = MMIFP_SupplierConfig::get($code);
if ($cfg === null) {
	print "Aucune config pour '".$code."'. Disponibles : ".implode(', ', MMIFP_SupplierConfig::codes())."\n";
	exit(1);
}
if (!is_readable($localPath)) {
	print "Fichier introuvable ou illisible : ".$localPath."\n";
	exit(1);
}

// Parser : generique XLSX par defaut, ou classe dediee declaree par la config
// (ex. PDF). Permet d'etendre a d'autres moteurs sans toucher a l'ingestion.
if (!empty($cfg['parser_class'])) {
	if (!empty($cfg['parser_file'])) {
		require_once __DIR__.'/../class/'.$cfg['parser_file'];
	}
	$parserClass = $cfg['parser_class'];
	$parser = new $parserClass($cfg);
} else {
	$parser = new MMIFP_GenericXlsxParser($cfg);
}
$meta = $parser->getMetadata();

// 1) Resolution du fournisseur
$like = !empty($cfg['societe_like']) ? $cfg['societe_like'] : ($code.'%');
$sqlsoc = "SELECT rowid, nom FROM ".$P."societe
	WHERE fournisseur = 1 AND entity IN (".getEntity('societe').")
	AND nom LIKE '".$db->escape($like)."' ORDER BY rowid LIMIT 1";
$ressoc = $db->query($sqlsoc);
if (!$ressoc || !($objsoc = $db->fetch_object($ressoc))) {
	print "Fournisseur introuvable (nom LIKE '".$like."').\n";
	exit(1);
}
$fk_soc = (int) $objsoc->rowid;
print "Fournisseur : ".$objsoc->nom." (rowid=".$fk_soc.") | ".$code." | millesime ".$validYear."\n";

$now = dol_now();
$nowdb = $db->idate($now);
$file_hash = sha1_file($localPath);
$gridLabel = $objsoc->nom.' tarif '.$validYear;

// 2) Creation du lot qualifie (ABSOLUTE / REPLACE_STALE)
$db->begin();
$sqlbatch = "INSERT INTO ".$P."mmifp_crawl_batch
	(entity, datec, fk_soc, source_files, status, grid_kind, apply_mode, valid_year, grid_label, triggered_by)
	VALUES (".((int) $conf->entity).", '".$db->escape($nowdb)."', ".$fk_soc.",
	'".$db->escape(json_encode(array($sourcePath)))."', 'PARSING', 'ABSOLUTE', 'REPLACE_STALE',
	".$validYear.", '".$db->escape($gridLabel)."', 1)";
if (!$db->query($sqlbatch)) {
	print "Echec creation batch : ".$db->lasterror()."\n";
	$db->rollback();
	exit(1);
}
$batch_id = (int) $db->last_insert_id($P."mmifp_crawl_batch");
$db->commit();
print "Batch #".$batch_id." cree.\n";

// 3) Parsing + insertion staging + alimentation negotiated_price
$nb_parsed = 0;
$nb_inserted = 0;
$nb_skipped = 0;
$nb_neg = 0;
$nb_with_ean = 0;

$db->begin();
foreach ($parser->parse($localPath) as $item) {
	$nb_parsed++;
	$line_hash = $item->computeLineHash();

	$cols = array(
		'entity'            => (int) $conf->entity,
		'datec'             => "'".$db->escape($nowdb)."'",
		'source_file_path'  => "'".$db->escape($sourcePath)."'",
		'source_file_hash'  => "'".$db->escape($file_hash)."'",
		'parser_name'       => "'".$db->escape($meta['parser'])."'",
		'parser_version'    => "'".$db->escape($meta['version'])."'",
		'batch_id'          => $batch_id,
		'line_in_source'    => is_null($item->line_in_source) ? 'NULL' : (int) $item->line_in_source,
		'fk_soc'            => $fk_soc,
		'ref_fourn'         => sqlstr($db, $item->ref_fourn),
		'ean'               => sqlstr($db, $item->ean),
		'label_raw'         => sqlstr($db, $item->label_raw),
		'label_normalized'  => sqlstr($db, $item->label_normalized),
		'price_catalog_ht'  => sqlnum($item->price_catalog_ht),
		'price_net_ht'      => sqlnum($item->price_net_ht),
		'currency'          => "'".$db->escape($item->currency)."'",
		'discount_pct'      => sqlnum($item->discount_pct),
		'discount_category' => sqlstr($db, $item->discount_category),
		'weight_net_kg'     => sqlnum($item->weight_net_kg),
		'weight_gross_kg'   => sqlnum($item->weight_gross_kg),
		'deee_amount'       => sqlnum($item->deee_amount),
		'customs_code'      => sqlstr($db, $item->customs_code),
		'attributes_json'   => sqlstr($db, is_null($item->attributes) ? null : json_encode($item->attributes, JSON_UNESCAPED_UNICODE)),
		'raw_blob'          => sqlstr($db, is_null($item->raw_blob) ? null : json_encode($item->raw_blob, JSON_UNESCAPED_UNICODE)),
		'line_hash'         => "'".$db->escape($line_hash)."'",
		'match_status'      => "'PENDING'",
	);

	$sql = "INSERT IGNORE INTO ".$P."mmifp_crawl_staging
		(".implode(', ', array_keys($cols)).") VALUES (".implode(', ', array_values($cols)).")";
	$resql = $db->query($sql);
	if (!$resql) {
		print "  ! ligne ".$item->line_in_source." : ".$db->lasterror()."\n";
		$nb_skipped++;
		continue;
	}
	if ($db->affected_rows($resql) <= 0) {
		$nb_skipped++;
		continue;
	}
	$nb_inserted++;
	if (!is_null($item->ean)) {
		$nb_with_ean++;
	}

	if (!is_null($item->price_net_ht) && $item->ref_fourn !== null && $item->ref_fourn !== '') {
		$sqlneg = "INSERT INTO ".$P."mmifp_negotiated_price
			(entity, datec, fk_soc, supplier_code, valid_year, ref_fourn, code_famille,
			 price_catalog_ht, remise1, price_net_ht, source_file)
			VALUES (".((int) $conf->entity).", '".$db->escape($nowdb)."', ".$fk_soc.",
			'".$db->escape($meta['supplier_code'])."', ".$validYear.", ".sqlstr($db, $item->ref_fourn).",
			".sqlstr($db, $item->discount_category).", ".sqlnum($item->price_catalog_ht).",
			".(is_null($item->discount_pct) ? 'NULL' : (string) ((float) $item->discount_pct / 100)).",
			".((float) $item->price_net_ht).", ".sqlstr($db, $sourcePath).")
			ON DUPLICATE KEY UPDATE price_net_ht = VALUES(price_net_ht),
				price_catalog_ht = VALUES(price_catalog_ht), remise1 = VALUES(remise1),
				code_famille = VALUES(code_famille), source_file = VALUES(source_file)";
		if ($db->query($sqlneg)) {
			$nb_neg++;
		}
	}
}
$db->commit();

// 4) Cloture du lot
$db->query("UPDATE ".$P."mmifp_crawl_batch
	SET status = 'PARSED', nb_items_parsed = ".$nb_parsed." WHERE rowid = ".$batch_id);

print "----------------------------------------\n";
print "Lignes parsees      : ".$nb_parsed."\n";
print "Lignes inserees     : ".$nb_inserted."\n";
print "Doublons/ignorees   : ".$nb_skipped."\n";
print "Prix negocies poses : ".$nb_neg."\n";
print "  dont avec EAN     : ".$nb_with_ean."\n";
print "Batch #".$batch_id." -> PARSED\n";
exit(0);

/**
 * Echappe une chaine pour SQL, ou retourne NULL.
 *
 * @param  DoliDB      $db
 * @param  string|null $v
 * @return string
 */
function sqlstr($db, $v)
{
	if ($v === null || $v === '') {
		return 'NULL';
	}
	return "'".$db->escape($v)."'";
}

/**
 * Formate un nombre pour SQL, ou NULL.
 *
 * @param  float|null $v
 * @return string
 */
function sqlnum($v)
{
	if ($v === null || $v === '') {
		return 'NULL';
	}
	return (string) ((float) $v);
}
