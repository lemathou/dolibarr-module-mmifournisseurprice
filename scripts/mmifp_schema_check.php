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
 * \file    scripts/mmifp_schema_check.php
 * \ingroup mmifournisseurprice
 * \brief   Garde-fou d'idempotence du schema (RM1800) — parade au bug de classe C1.
 *
 * Dolibarr rejoue les sql/llx_*.sql a chaque (re)activation mais TOLERE l'erreur
 * "table deja existante" : sur une base existante, un CREATE TABLE est saute, donc
 * une colonne ajoutee depuis n'arrive JAMAIS a moins d'etre reportee dans le
 * fichier de migration llx_zz_mmifp_migrations.sql. Rien n'obligeait ce report :
 * ce script le controle.
 *
 * Deux verifications complementaires :
 *   A. fichiers + base : chaque colonne declaree dans un CREATE TABLE existe dans
 *      la table reelle. Attrape "le schema en base est en retard sur le code".
 *   B. fichiers seuls  : chaque "ALTER ... ADD COLUMN" de la migration est bien
 *      recopie dans le CREATE correspondant. Attrape "colonne future oubliee dans
 *      le CREATE" -> une installation NEUVE serait incomplete.
 *
 * Usage (depuis ce repertoire) :
 *   php mmifp_schema_check.php
 * Code de sortie 1 si une anomalie bloquante est trouvee (usage pre-deploiement).
 *
 * A LANCER avant toute reactivation du module en prod (verif C1/migration).
 */

$script_file = basename(__FILE__);
require_once __DIR__.'/../master_load.inc.php';

$sqldir = __DIR__.'/../sql';
$migfile = $sqldir.'/llx_zz_mmifp_migrations.sql';

$errors = array();   // anomalies bloquantes -> exit 1
$warnings = array(); // a signaler, non bloquant

/**
 * Extrait les colonnes declarees dans un fichier CREATE TABLE du module.
 * Retourne array('table' => nom, 'columns' => array(colname => true)) ou null.
 *
 * @param  string $path
 * @return array|null
 */
function mmifp_parse_create($path)
{
	$sql = file_get_contents($path);
	if ($sql === false) {
		return null;
	}
	if (!preg_match('/CREATE\s+TABLE\s+`?([a-z0-9_]+)`?\s*\(/i', $sql, $m)) {
		return null; // pas un CREATE TABLE (ex: fichier .key.sql ou migration)
	}
	$table = $m[1];
	// Corps entre la premiere parenthese ouvrante et la derniere fermante.
	$open = strpos($sql, '(', stripos($sql, 'CREATE'));
	$close = strrpos($sql, ')');
	$body = substr($sql, $open + 1, $close - $open - 1);

	$columns = array();
	$keywords = array('PRIMARY', 'UNIQUE', 'KEY', 'INDEX', 'CONSTRAINT', 'FOREIGN', 'FULLTEXT', 'CHECK', 'SPATIAL');
	foreach (explode("\n", $body) as $line) {
		$line = trim($line);
		if ($line === '' || $line[0] === '-') {
			continue; // vide ou commentaire SQL
		}
		if (!preg_match('/^`?([a-z0-9_]+)`?\s+/i', $line, $mm)) {
			continue; // pas une definition de colonne
		}
		$name = $mm[1];
		if (in_array(strtoupper($name), $keywords, true)) {
			continue; // ligne de cle, pas de colonne
		}
		$columns[$name] = true;
	}
	return array('table' => $table, 'columns' => $columns);
}

// Colonnes reellement presentes dans une table (information_schema).
$liveColumns = function ($table) use ($db) {
	$cols = array();
	$res = $db->query("SELECT column_name FROM information_schema.columns
		WHERE table_schema = DATABASE() AND table_name = '".$db->escape($table)."'");
	while ($res && ($o = $db->fetch_object($res))) {
		$cols[strtolower($o->column_name)] = true;
	}
	return $cols;
};

// --- Verification A : CREATE declare -> present en base -------------------------
$creates = array();
foreach (glob($sqldir.'/llx_mmifp_*.sql') as $path) {
	if (substr($path, -8) === '.key.sql') {
		continue;
	}
	$c = mmifp_parse_create($path);
	if ($c === null) {
		continue;
	}
	$creates[$c['table']] = $c['columns'];
	$live = $liveColumns($c['table']);
	if (empty($live)) {
		$warnings[] = 'Table '.$c['table'].' absente de cette base (non installee ici) — verif A sautee.';
		continue;
	}
	foreach ($c['columns'] as $col => $_) {
		if (!isset($live[strtolower($col)])) {
			$errors[] = "A. Colonne declaree mais ABSENTE en base : ".$c['table'].".".$col
				."  -> a ajouter dans ".basename($migfile)." (ALTER ADD COLUMN).";
		}
	}
}

// --- Verification B : ADD COLUMN de la migration -> present dans le CREATE ------
if (is_readable($migfile)) {
	$mig = file_get_contents($migfile);
	// ALTER TABLE x ADD COLUMN c ...   (tolere les retours a la ligne)
	if (preg_match_all('/ALTER\s+TABLE\s+`?([a-z0-9_]+)`?\s+ADD\s+COLUMN\s+`?([a-z0-9_]+)`?/is', $mig, $mm, PREG_SET_ORDER)) {
		foreach ($mm as $set) {
			$table = $set[1];
			$col = $set[2];
			if (!isset($creates[$table])) {
				$warnings[] = "B. ".$table." recoit un ADD COLUMN mais aucun CREATE parse pour cette table.";
				continue;
			}
			if (!isset($creates[$table][$col])) {
				$errors[] = "B. Colonne ".$table.".".$col." ajoutee par la migration mais ABSENTE du CREATE TABLE "
					."-> une installation NEUVE ne l'aura pas. La reporter dans sql/".$table.".sql.";
			}
		}
	}
} else {
	$warnings[] = 'Fichier de migration introuvable : '.basename($migfile);
}

// --- Rapport --------------------------------------------------------------------
print "\n== Controle de coherence du schema (".count($creates)." tables CREATE analysees) ==\n";
foreach ($warnings as $w) {
	print "  [warn] ".$w."\n";
}
if (empty($errors)) {
	print "\nOK — aucune divergence bloquante entre CREATE, migration et base.\n";
	exit(0);
}
print "\nANOMALIES (".count($errors).") :\n";
foreach ($errors as $e) {
	print "  - ".$e."\n";
}
print "\n";
exit(1);
