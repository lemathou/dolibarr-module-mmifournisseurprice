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
 * \file    scripts/mmifp_ingest_poolstar.php
 * \ingroup mmifournisseurprice
 * \brief   Ingestion d'un catalogue ACWA (XLSX net direct) vers le staging (RM1800).
 *
 * Modele "net direct" (NEGOTIATED) : en plus du staging, peuple
 * llx_mmifp_negotiated_price (ref_fourn -> prix net) qui est la source canonique
 * du net pour le moteur de pricing. Ensuite mmifp_apply_pricing reprend ce net.
 *
 * Usage : depuis ce repertoire (scripts/) :
 *   php mmifp_ingest_poolstar.php <chemin_local.xlsx> [annee] [chemin_source_logique]
 */

$script_file = basename(__FILE__);

require_once __DIR__.'/../master_load.inc.php';
require_once __DIR__.'/../class/mmifp_parser_poolstar_xlsx.class.php';

@ini_set('memory_limit', '1024M');

if (empty($argv[1])) {
	print "Usage: php ".$script_file." <chemin_local.xlsx> [annee] [chemin_source_logique]\n";
	exit(1);
}
$localPath = $argv[1];
$validYear = !empty($argv[2]) ? (int) $argv[2] : (int) dol_print_date(dol_now(), '%Y');
$sourcePath = !empty($argv[3]) ? $argv[3] : basename($localPath);
if (!is_readable($localPath)) {
	print "Fichier introuvable ou illisible : ".$localPath."\n";
	exit(1);
}

$parser = new MMIFPParserPoolstarXlsx();
$meta = $parser->getMetadata();
$P = MAIN_DB_PREFIX;

// 1) Resolution du fournisseur ACWA
$sqlsoc = "SELECT rowid, nom FROM ".$P."societe
	WHERE fournisseur = 1 AND entity IN (".getEntity('societe').")
	AND nom LIKE 'POOLSTAR%' ORDER BY rowid LIMIT 1";
$ressoc = $db->query($sqlsoc);
if (!$ressoc || !($objsoc = $db->fetch_object($ressoc))) {
	print "Fournisseur POOLSTAR introuvable dans llx_societe.\n";
	exit(1);
}
$fk_soc = (int) $objsoc->rowid;
print "Fournisseur : ".$objsoc->nom." (rowid=".$fk_soc.") | millesime ".$validYear."\n";

$now = dol_now();
$nowdb = $db->idate($now);
$file_hash = sha1_file($localPath);
$triggered_by = 1;

// 2) Creation du lot qualifie (ABSOLUTE / REPLACE_STALE)
$db->begin();
$sqlbatch = "INSERT INTO ".$P."mmifp_crawl_batch
	(entity, datec, fk_soc, source_files, status, grid_kind, apply_mode, valid_year, grid_label, triggered_by)
	VALUES (".((int) $conf->entity).", '".$db->escape($nowdb)."', ".$fk_soc.",
	'".$db->escape(json_encode(array($sourcePath)))."', 'PARSING', 'ABSOLUTE', 'REPLACE_STALE',
	".$validYear.", '".$db->escape('POOLSTAR tarif '.$validYear)."', ".$triggered_by.")";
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
		$nb_skipped++; // doublon
		continue;
	}
	$nb_inserted++;
	if (!is_null($item->ean)) {
		$nb_with_ean++;
	}

	// Net direct -> prix negocie canonique (upsert sur cle fk_soc+valid_year+ref_fourn)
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
