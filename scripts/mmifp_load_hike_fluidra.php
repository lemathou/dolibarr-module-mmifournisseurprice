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
 * \file    scripts/mmifp_load_hike_fluidra.php
 * \ingroup mmifournisseurprice
 * \brief   Seed des regles de hausse FLUIDRA (lettre "hausse-fluidra", effet
 *          1er mai 2026) vers llx_mmifp_supplier_hike (RM1800).
 *
 * Le mapping categorie -> familles/gammes est l'interpretation de la lettre
 * (texte libre, non structure) : chaque regle porte son libelle source pour
 * audit. A revalider par le metier.
 *
 * Usage : depuis ce repertoire (scripts/) :
 *   php mmifp_load_hike_fluidra.php [chemin_source_logique]
 */

$script_file = basename(__FILE__);

require_once __DIR__.'/../master_load.inc.php';

$sourcePath = !empty($argv[1]) ? $argv[1] : 'FLUIDRA/FCF/hausse-fluidra.docx';
$effective_date = '2026-05-01'; // "a compter du 1er mai 2026"

// Resolution du fournisseur FCF
$sqlsoc = "SELECT rowid, nom FROM ".MAIN_DB_PREFIX."societe
	WHERE fournisseur = 1 AND entity IN (".getEntity('societe').")
	AND nom LIKE 'FLUIDRA COMMERCIAL%' ORDER BY rowid LIMIT 1";
$ressoc = $db->query($sqlsoc);
if (!$ressoc || !($objsoc = $db->fetch_object($ressoc))) {
	print "Fournisseur FCF introuvable.\n";
	exit(1);
}
$fk_soc = (int) $objsoc->rowid;
print "Fournisseur : ".$objsoc->nom." (rowid=".$fk_soc."), hausse au ".$effective_date."\n";

/*
 * Regles issues de la lettre FLUIDRA (effet 1er mai 2026) :
 *   - +3,5 % sur tous les produits standard et sur mesure (defaut)
 *   - Electrolyseurs : +15 % (ruthenium)          -> familles MA01M/MA02M/MA03M
 *   - Tubes souples et rigides : +12 % (PVC)       -> famille  CN05C (TUBES PVC)
 *   - PVC arme : +5 %                              -> familles FI03F/FI06F/FI07F
 *   - Abris et terrasses mobiles : +8 %            -> famille  FI11F
 *   - Robots : 0 %                                 -> familles MA10M/MA11M/MA12M/PP06P
 *   - Pieces de rechange : 0 %                     -> gamme    R
 */
$rules = array(
	array('DEFAULT', '',      3.5,  'Produits standard et sur mesure (+3,5 %)'),
	array('FAMILLE', 'MA01M', 15.0, 'Electrolyseurs (+15 %, ruthenium)'),
	array('FAMILLE', 'MA02M', 15.0, 'Electrolyseurs (+15 %, ruthenium)'),
	array('FAMILLE', 'MA03M', 15.0, 'Electrolyseurs (+15 %, ruthenium)'),
	array('FAMILLE', 'CN05C', 12.0, 'Tubes souples et rigides (+12 %, PVC)'),
	array('FAMILLE', 'FI03F', 5.0,  'PVC arme (+5 %)'),
	array('FAMILLE', 'FI06F', 5.0,  'PVC arme (+5 %)'),
	array('FAMILLE', 'FI07F', 5.0,  'PVC arme (+5 %)'),
	array('FAMILLE', 'FI11F', 8.0,  'Abris et terrasses mobiles (+8 %)'),
	array('FAMILLE', 'MA10M', 0.0,  'Robots (0 %)'),
	array('FAMILLE', 'MA11M', 0.0,  'Robots (0 %)'),
	array('FAMILLE', 'MA12M', 0.0,  'Robots (0 %)'),
	array('FAMILLE', 'PP06P', 0.0,  'Robots (0 %)'),
	array('GAMME',   'R',     0.0,  'Pieces de rechange (0 %)'),
);

$now = dol_now();
$nowdb = $db->idate($now);
$nb = 0;
$db->begin();
foreach ($rules as $r) {
	list($scopeType, $scopeValue, $hike, $label) = $r;
	$cols = array(
		'entity'         => (int) $conf->entity,
		'datec'          => "'".$db->escape($nowdb)."'",
		'fk_soc'         => $fk_soc,
		'supplier_code'  => "'FCF'",
		'effective_date' => "'".$db->escape($effective_date)."'",
		'scope_type'     => "'".$db->escape($scopeType)."'",
		'scope_value'    => "'".$db->escape($scopeValue)."'",
		'hike_pct'       => (string) ((float) $hike),
		'label'          => "'".$db->escape($label)."'",
		'source_file'    => "'".$db->escape($sourcePath)."'",
	);
	$sql = "INSERT INTO ".MAIN_DB_PREFIX."mmifp_supplier_hike
		(".implode(', ', array_keys($cols)).") VALUES (".implode(', ', array_values($cols)).")
		ON DUPLICATE KEY UPDATE hike_pct = VALUES(hike_pct), label = VALUES(label),
			source_file = VALUES(source_file), tms = CURRENT_TIMESTAMP";
	if (!$db->query($sql)) {
		print "  ! ".$scopeType." ".$scopeValue." : ".$db->lasterror()."\n";
		$db->rollback();
		exit(1);
	}
	$nb++;
}
$db->commit();

print "----------------------------------------\n";
print "Regles de hausse upsert : ".$nb."\n";
print "Termine.\n";
exit(0);
