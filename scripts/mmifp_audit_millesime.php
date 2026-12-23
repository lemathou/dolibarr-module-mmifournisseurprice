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
 * \file    scripts/mmifp_audit_millesime.php
 * \ingroup mmifournisseurprice
 * \brief   Audit du millesime des prix d'achat reels d'un fournisseur (RM1800).
 *
 * Lecture seule. Pour chaque ligne de tarif fournisseur (llx_product_fournisseur_price),
 * on lit le millesime de provenance = le plus recent valid_year journalise dans
 * llx_mmifp_price_application. Une ligne sans journal = NON QUALIFIEE (legacy, a re-estampiller).
 * Restitue la distribution par millesime : c'est la photo du "bazar" a rationaliser.
 *
 * Usage : depuis ce repertoire (scripts/) :
 *   php mmifp_audit_millesime.php <fk_soc> [annee_baseline_cible]
 */

$script_file = basename(__FILE__);

require_once __DIR__.'/../master_load.inc.php';

if (empty($argv[1])) {
	print "Usage: php ".$script_file." <fk_soc> [annee_baseline_cible]\n";
	exit(1);
}
$fk_soc = (int) $argv[1];
$target = !empty($argv[2]) ? (int) $argv[2] : (int) dol_print_date(dol_now(), '%Y');
$P = MAIN_DB_PREFIX;

// Fournisseur
$rs = $db->query("SELECT nom FROM ".$P."societe WHERE rowid = ".$fk_soc);
$nom = ($rs && ($o = $db->fetch_object($rs))) ? $o->nom : ('#'.$fk_soc);

// Profil declare
$prof = null;
$rp = $db->query("SELECT catalog_kind, default_apply_mode, net_model, label FROM ".$P."mmifp_supplier_profile WHERE fk_soc = ".$fk_soc." LIMIT 1");
if ($rp && ($op = $db->fetch_object($rp))) {
	$prof = $op;
}

print "=========================================================\n";
print " Audit millesime  -  ".$nom." (fk_soc=".$fk_soc.")\n";
print " Baseline cible   : ".$target."\n";
if ($prof) {
	print " Profil           : ".$prof->catalog_kind." / ".$prof->default_apply_mode." / net=".$prof->net_model."\n";
} else {
	print " Profil           : (aucun profil declare)\n";
}
print "=========================================================\n";

// Pour chaque ligne tarif, le millesime de provenance le plus recent.
$sql = "SELECT pfp.rowid AS pfp, pfp.fk_product, pfp.ref_fourn, pfp.price,
			(SELECT MAX(pa.valid_year) FROM ".$P."mmifp_price_application pa
				WHERE pa.fk_product = pfp.fk_product AND pa.fk_soc = pfp.fk_soc
				AND pa.valid_year IS NOT NULL) AS prov_year
		FROM ".$P."product_fournisseur_price pfp
		WHERE pfp.fk_soc = ".$fk_soc."
		ORDER BY pfp.fk_product";
$rl = $db->query($sql);
if (!$rl) {
	print "Erreur lecture tarifs : ".$db->lasterror()."\n";
	exit(1);
}

$dist = array();        // millesime => nb
$total = 0;
$stale = 0;             // perimes (prov_year < target)
$unqualified = 0;       // jamais journalises
$samples_unq = array();
while (($r = $db->fetch_object($rl))) {
	$total++;
	if (is_null($r->prov_year)) {
		$key = 'NON QUALIFIE';
		$unqualified++;
		if (count($samples_unq) < 10) {
			$samples_unq[] = $r->ref_fourn.'  (prod #'.$r->fk_product.', prix '.number_format((float) $r->price, 2, ',', ' ').')';
		}
	} else {
		$key = (string) ((int) $r->prov_year);
		if ((int) $r->prov_year < $target) {
			$stale++;
		}
	}
	if (!isset($dist[$key])) {
		$dist[$key] = 0;
	}
	$dist[$key]++;
}

// Tri : millesimes decroissants puis NON QUALIFIE en dernier
uksort($dist, function ($a, $b) {
	if ($a === 'NON QUALIFIE') {
		return 1;
	}
	if ($b === 'NON QUALIFIE') {
		return -1;
	}
	return ((int) $b) - ((int) $a);
});

print "Lignes de tarif fournisseur : ".$total."\n";
print "---------------------------------------------------------\n";
print str_pad("Millesime", 16)." | ".str_pad("Lignes", 8)." | %\n";
print "---------------------------------------------------------\n";
foreach ($dist as $k => $n) {
	$pct = $total > 0 ? round(100 * $n / $total, 1) : 0;
	print str_pad($k, 16)." | ".str_pad((string) $n, 8)." | ".$pct." %\n";
}
print "---------------------------------------------------------\n";
print "A re-estampiller en baseline ".$target." (REPLACE_STALE) :\n";
print "  - perimes (millesime < ".$target.")  : ".$stale."\n";
print "  - non qualifies (sans journal)       : ".$unqualified."\n";
print "  => total a traiter                   : ".($stale + $unqualified)."\n";
print "  => deja a jour (intacts)             : ".($total - $stale - $unqualified)."\n";

if (!empty($samples_unq)) {
	print "---------------------------------------------------------\n";
	print "Echantillon non qualifies :\n";
	foreach ($samples_unq as $s) {
		print "  . ".$s."\n";
	}
}
print "=========================================================\n";
exit(0);
