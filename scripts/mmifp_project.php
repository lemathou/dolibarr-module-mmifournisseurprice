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
 * \file    scripts/mmifp_project.php
 * \ingroup mmifournisseurprice
 * \brief   Projection en masse d'un lot vers les tarifs d'achat reels (RM1800, CLI).
 *
 * Equivalent de l'action « project_batch » de l'ecran Journal des prix, mais en
 * ligne de commande. Respecte la qualification du lot (grid_kind / apply_mode /
 * valid_year) : REPLACE_STALE par defaut, idempotent.
 *
 * Usage : depuis ce repertoire (scripts/) :
 *   php mmifp_project.php <batch_id> [user_id]
 */

$script_file = basename(__FILE__);

require_once __DIR__.'/../master_load.inc.php';
require_once __DIR__.'/../class/mmifp_projector.class.php';
require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';

if (empty($argv[1])) {
	print "Usage: php ".$script_file." <batch_id> [user_id]\n";
	exit(1);
}
$batch_id = (int) $argv[1];
$uid = !empty($argv[2]) ? (int) $argv[2] : 1;

// Utilisateur pour la tracabilite (auteur des modifications et du journal)
$user = new User($db);
if ($user->fetch($uid) <= 0) {
	print "Utilisateur #".$uid." introuvable.\n";
	exit(1);
}
$user->getrights();

// Rappel de la qualification du lot
$P = MAIN_DB_PREFIX;
$rb = $db->query("SELECT b.fk_soc, s.nom, b.grid_kind, b.apply_mode, b.valid_year, b.grid_label
	FROM ".$P."mmifp_crawl_batch b LEFT JOIN ".$P."societe s ON s.rowid = b.fk_soc
	WHERE b.rowid = ".$batch_id);
if (!$rb || !($ob = $db->fetch_object($rb))) {
	print "Lot #".$batch_id." introuvable.\n";
	exit(1);
}
print "Lot #".$batch_id." : ".$ob->nom." | ".$ob->grid_kind." / ".$ob->apply_mode
	." / millesime ".($ob->valid_year ?: 'n/a')." | ".($ob->grid_label ?: '')."\n";
print "Auteur : ".$user->getFullName($langs)." (#".$user->id.")\n";
print "---------------------------------------------------------\n";

$r = MMIFP_Projector::projectBatch($db, $user, $conf, $batch_id);

// Mise a jour du compteur du lot
$db->query("UPDATE ".$P."mmifp_crawl_batch SET nb_items_projected = ".((int) $r['applied'])." WHERE rowid = ".$batch_id);

print "Appliquees (ecrites) : ".$r['applied']."\n";
print "Sautees (intactes)   : ".$r['skipped']."\n";
print "Perimees (refusees)  : ".(isset($r['stale']) ? $r['stale'] : 0)." (grille plus ancienne que celle appliquee)\n";
print "Protegees (retouche) : ".(isset($r['protected']) ? $r['protected'] : 0)."\n";
print "Erreurs              : ".$r['errors']."\n";
if (!empty($r['samples'])) {
	print "Echantillon :\n";
	foreach (array_slice($r['samples'], 0, 10) as $s) {
		print "  . ".$s."\n";
	}
}
exit($r['errors'] > 0 ? 2 : 0);
