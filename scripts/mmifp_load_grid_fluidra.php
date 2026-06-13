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
 * \file    scripts/mmifp_load_grid_fluidra.php
 * \ingroup mmifournisseurprice
 * \brief   Charge les conditions commerciales FLUIDRA (taxonomie famille/gamme +
 *          remises + prix net negocies) vers les tables de reference (RM1800).
 *
 * Usage : depuis ce repertoire (scripts/) :
 *   php mmifp_load_grid_fluidra.php <conditions.xlsx> <annee> [chemin_source_logique]
 */

$script_file = basename(__FILE__);

require_once __DIR__.'/../master_load.inc.php';
require_once __DIR__.'/../class/mmifp_grid_loader_fluidra.class.php';

@ini_set('memory_limit', '1024M');

if (empty($argv[1]) || empty($argv[2])) {
	print "Usage: php ".$script_file." <conditions.xlsx> <annee> [chemin_source_logique]\n";
	exit(1);
}
$localPath = $argv[1];
$validYear = (int) $argv[2];
$sourcePath = !empty($argv[3]) ? $argv[3] : basename($localPath);
if (!is_readable($localPath)) {
	print "Fichier introuvable ou illisible : ".$localPath."\n";
	exit(1);
}
if ($validYear < 2000 || $validYear > 2100) {
	print "Annee invalide : ".$validYear."\n";
	exit(1);
}

$loader = new MMIFPGridLoaderFluidra();
$meta = $loader->getMetadata();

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
print "Fournisseur : ".$objsoc->nom." (rowid=".$fk_soc."), millesime ".$validYear."\n";

// 2) Parsing du classeur conditions
$data = $loader->parse($localPath, $validYear);
$familles = $data['familles'];
$articles = $data['articles'];
print "Parse : ".count($familles)." familles, ".count($articles)." articles negocies.\n";

$now = dol_now();
$nowdb = $db->idate($now);

// 3) Upsert taxonomie famille/gamme + remise
$nb_fam = 0;
$nb_fam_sans_remise = 0;
$db->begin();
foreach ($familles as $f) {
	list($gcode, $glabel) = array($f['gamme_code'], $f['gamme_label']);
	if ($f['remise'] === null) {
		$nb_fam_sans_remise++;
	}
	$cols = array(
		'entity'        => (int) $conf->entity,
		'datec'         => "'".$db->escape($nowdb)."'",
		'fk_soc'        => $fk_soc,
		'supplier_code' => "'".$db->escape($meta['supplier_code'])."'",
		'valid_year'    => $validYear,
		'code_famille'  => "'".$db->escape($f['code_famille'])."'",
		'label_famille' => sqlstr($db, $f['label_famille']),
		'gamme_code'    => sqlstr($db, $gcode),
		'gamme_label'   => sqlstr($db, $glabel),
		'remise'        => sqlnum($f['remise']),
		'source_file'   => "'".$db->escape($sourcePath)."'",
	);
	$sql = "INSERT INTO ".MAIN_DB_PREFIX."mmifp_supplier_famille
		(".implode(', ', array_keys($cols)).") VALUES (".implode(', ', array_values($cols)).")
		ON DUPLICATE KEY UPDATE
			label_famille = VALUES(label_famille),
			gamme_code    = VALUES(gamme_code),
			gamme_label   = VALUES(gamme_label),
			remise        = VALUES(remise),
			source_file   = VALUES(source_file),
			tms           = CURRENT_TIMESTAMP";
	if (!$db->query($sql)) {
		print "  ! famille ".$f['code_famille']." : ".$db->lasterror()."\n";
		$db->rollback();
		exit(1);
	}
	$nb_fam++;
}
$db->commit();

// 4) Upsert prix net negocies article-par-article
$nb_art = 0;
$db->begin();
foreach ($articles as $a) {
	$cols = array(
		'entity'           => (int) $conf->entity,
		'datec'            => "'".$db->escape($nowdb)."'",
		'fk_soc'           => $fk_soc,
		'supplier_code'    => "'".$db->escape($meta['supplier_code'])."'",
		'valid_year'       => $validYear,
		'ref_fourn'        => "'".$db->escape($a['ref_fourn'])."'",
		'code_famille'     => sqlstr($db, $a['code_famille']),
		'price_catalog_ht' => sqlnum($a['price_catalog_ht']),
		'remise1'          => sqlnum($a['remise1']),
		'remise2'          => sqlnum($a['remise2']),
		'price_net_ht'     => sqlnum($a['price_net_ht']),
		'source_file'      => "'".$db->escape($sourcePath)."'",
	);
	$sql = "INSERT INTO ".MAIN_DB_PREFIX."mmifp_negotiated_price
		(".implode(', ', array_keys($cols)).") VALUES (".implode(', ', array_values($cols)).")
		ON DUPLICATE KEY UPDATE
			code_famille     = VALUES(code_famille),
			price_catalog_ht = VALUES(price_catalog_ht),
			remise1          = VALUES(remise1),
			remise2          = VALUES(remise2),
			price_net_ht     = VALUES(price_net_ht),
			source_file      = VALUES(source_file),
			tms              = CURRENT_TIMESTAMP";
	if (!$db->query($sql)) {
		print "  ! article ".$a['ref_fourn']." : ".$db->lasterror()."\n";
		$db->rollback();
		exit(1);
	}
	$nb_art++;
}
$db->commit();

print "----------------------------------------\n";
print "Familles upsert    : ".$nb_fam." (dont sans remise : ".$nb_fam_sans_remise.")\n";
print "Articles negocies  : ".$nb_art."\n";
print "Termine.\n";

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
