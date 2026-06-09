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
 * \file    scripts/mmifp_ingest_fluidra.php
 * \ingroup mmifournisseurprice
 * \brief   Ingestion d'un catalogue FLUIDRA Pool (XLSX) vers les tables de staging (RM1800).
 *
 * Usage : depuis ce repertoire (scripts/) :
 *   php mmifp_ingest_fluidra.php <chemin_local.xlsx> [chemin_source_logique]
 */

$script_file = basename(__FILE__);

require_once __DIR__.'/../master_load.inc.php';
require_once __DIR__.'/../class/mmifp_parser_fluidra_pool_xlsx.class.php';

@ini_set('memory_limit', '1024M');

if (empty($argv[1])) {
	print "Usage: php ".$script_file." <chemin_local.xlsx> [chemin_source_logique]\n";
	exit(1);
}
$localPath = $argv[1];
$sourcePath = !empty($argv[2]) ? $argv[2] : basename($localPath);
if (!is_readable($localPath)) {
	print "Fichier introuvable ou illisible : ".$localPath."\n";
	exit(1);
}

$parser = new MMIFPParserFluidraPoolXlsx();
$meta = $parser->getMetadata();

// 1) Resolution du fournisseur (FCF = FLUIDRA COMMERCIAL FRANCE)
$sqlsoc = "SELECT rowid, nom FROM ".MAIN_DB_PREFIX."societe
	WHERE fournisseur = 1 AND entity IN (".getEntity('societe').")
	AND nom LIKE 'FLUIDRA COMMERCIAL%' ORDER BY rowid LIMIT 1";
$ressoc = $db->query($sqlsoc);
if (!$ressoc || !($objsoc = $db->fetch_object($ressoc))) {
	print "Fournisseur FCF (FLUIDRA COMMERCIAL FRANCE) introuvable dans llx_societe.\n";
	exit(1);
}
$fk_soc = (int) $objsoc->rowid;
print "Fournisseur : ".$objsoc->nom." (rowid=".$fk_soc.")\n";

$now = dol_now();
$nowdb = $db->idate($now);
$file_hash = sha1_file($localPath);
$triggered_by = 1; // CLI : super-utilisateur par defaut

// 2) Creation du lot (batch)
$db->begin();
$sqlbatch = "INSERT INTO ".MAIN_DB_PREFIX."mmifp_crawl_batch
	(entity, datec, fk_soc, source_files, status, triggered_by)
	VALUES (".((int) $conf->entity).", '".$db->escape($nowdb)."', ".$fk_soc.",
	'".$db->escape(json_encode(array($sourcePath)))."', 'PARSING', ".$triggered_by.")";
if (!$db->query($sqlbatch)) {
	print "Echec creation batch : ".$db->lasterror()."\n";
	$db->rollback();
	exit(1);
}
$batch_id = (int) $db->last_insert_id(MAIN_DB_PREFIX."mmifp_crawl_batch");
$db->commit();
print "Batch #".$batch_id." cree.\n";

// 3) Parsing + insertion staging
$nb_parsed = 0;
$nb_inserted = 0;
$nb_skipped = 0;
$nb_with_price = 0;
$nb_with_ean = 0;

$db->begin();
foreach ($parser->parse($localPath) as $item) {
	$nb_parsed++;
	$line_hash = $item->computeLineHash();

	$cols = array(
		'entity'                       => (int) $conf->entity,
		'datec'                        => "'".$db->escape($nowdb)."'",
		'source_file_path'             => "'".$db->escape($sourcePath)."'",
		'source_file_hash'             => "'".$db->escape($file_hash)."'",
		'parser_name'                  => "'".$db->escape($meta['parser'])."'",
		'parser_version'               => "'".$db->escape($meta['version'])."'",
		'batch_id'                     => $batch_id,
		'line_in_source'               => is_null($item->line_in_source) ? 'NULL' : (int) $item->line_in_source,
		'fk_soc'                       => $fk_soc,
		'ref_fourn'                    => sqlstr($db, $item->ref_fourn),
		'ean'                          => sqlstr($db, $item->ean),
		'label_raw'                    => sqlstr($db, $item->label_raw),
		'label_normalized'             => sqlstr($db, $item->label_normalized),
		'price_catalog_ht'             => sqlnum($item->price_catalog_ht),
		'price_net_ht'                 => sqlnum($item->price_net_ht),
		'currency'                     => "'".$db->escape($item->currency)."'",
		'discount_category'            => sqlstr($db, $item->discount_category),
		'weight_net_kg'                => sqlnum($item->weight_net_kg),
		'weight_gross_kg'              => sqlnum($item->weight_gross_kg),
		'volume_m3'                    => sqlnum($item->volume_m3),
		'length_m'                     => sqlnum($item->length_m),
		'width_m'                      => sqlnum($item->width_m),
		'height_m'                     => sqlnum($item->height_m),
		'deee_code'                    => sqlstr($db, $item->deee_code),
		'deee_amount'                  => sqlnum($item->deee_amount),
		'rep_code'                     => sqlstr($db, $item->rep_code),
		'rep_amount'                   => sqlnum($item->rep_amount),
		'customs_code'                 => sqlstr($db, $item->customs_code),
		'country_origin'               => sqlstr($db, $item->country_origin),
		'attributes_json'              => sqlstr($db, is_null($item->attributes) ? null : json_encode($item->attributes, JSON_UNESCAPED_UNICODE)),
		'raw_blob'                     => sqlstr($db, is_null($item->raw_blob) ? null : json_encode($item->raw_blob, JSON_UNESCAPED_UNICODE)),
		'line_hash'                    => "'".$db->escape($line_hash)."'",
		'match_status'                 => "'PENDING'",
	);

	$sql = "INSERT IGNORE INTO ".MAIN_DB_PREFIX."mmifp_crawl_staging
		(".implode(', ', array_keys($cols)).") VALUES (".implode(', ', array_values($cols)).")";
	$resql = $db->query($sql);
	if (!$resql) {
		print "  ! ligne ".$item->line_in_source." : ".$db->lasterror()."\n";
		$nb_skipped++;
		continue;
	}
	if ($db->affected_rows($resql) > 0) {
		$nb_inserted++;
		if (!is_null($item->price_catalog_ht)) {
			$nb_with_price++;
		}
		if (!is_null($item->ean)) {
			$nb_with_ean++;
		}
	} else {
		$nb_skipped++; // doublon (batch_id, line_hash) deja present
	}
}
$db->commit();

// 4) Cloture du batch
$sqlupd = "UPDATE ".MAIN_DB_PREFIX."mmifp_crawl_batch
	SET status = 'PARSED', nb_items_parsed = ".$nb_parsed."
	WHERE rowid = ".$batch_id;
$db->query($sqlupd);

print "----------------------------------------\n";
print "Lignes parsees     : ".$nb_parsed."\n";
print "Lignes inserees    : ".$nb_inserted."\n";
print "Doublons/ignorees  : ".$nb_skipped."\n";
print "  dont avec prix   : ".$nb_with_price."\n";
print "  dont avec EAN    : ".$nb_with_ean."\n";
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
