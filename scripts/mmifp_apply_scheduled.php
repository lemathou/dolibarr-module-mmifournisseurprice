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
 * \file    scripts/mmifp_apply_scheduled.php
 * \ingroup mmifournisseurprice
 * \brief   Declenche manuellement la projection auto des grilles programmees (RM1800).
 *
 * Pendant CLI du cron quotidien (MMIFournisseurPriceUtils::applyScheduledGrids) :
 * applique les grilles cochees "auto" dont la date d'effet est atteinte, une seule
 * fois. Utile pour rattraper un passage manque ou pour tester.
 *
 *   php mmifp_apply_scheduled.php
 */

$script_file = basename(__FILE__);

require_once __DIR__.'/../master_load.inc.php';
require_once __DIR__.'/../class/mmifp_projector.class.php';

@ini_set('memory_limit', '2048M');
@set_time_limit(0);

$r = MMIFP_Projector::applyScheduledGrids($db, $user, $conf);

print "Grilles auto appliquees : ".$r['batches']." lot(s)\n";
print "  appliquees   : ".$r['applied']."\n";
print "  deja a jour  : ".$r['skipped']."\n";
print "  perimees     : ".(isset($r['stale']) ? $r['stale'] : 0)." (grille plus ancienne que l'appliquee)\n";
print "  protegees    : ".$r['protected']." (retouche manuelle)\n";
print "  erreurs      : ".$r['errors']."\n";
print "  lots ouverts : ".(isset($r['reouverts']) ? $r['reouverts'] : 0)." (non clos, repris au prochain passage)\n";
foreach ($r['details'] as $d) {
	print " - ".$d."\n";
}
exit($r['errors'] ? 1 : 0);
