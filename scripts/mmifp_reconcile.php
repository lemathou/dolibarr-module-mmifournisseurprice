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
 * \file    scripts/mmifp_reconcile.php
 * \ingroup mmifournisseurprice
 * \brief   Qualification NON DESTRUCTIVE des prix d'achat actuels (RM1800).
 *
 * Ne modifie aucun prix. Compare le prix d'achat actuel de chaque produit rapproche
 * aux references portees par une grille de reference (lot) : net pre-hausse (millesime
 * de base) et net post-hausse (millesime + hausse en vigueur). En deduit le statut :
 *   - A_JOUR        : prix actuel == net post-hausse  -> rien a faire
 *   - HAUSSE_MANQ   : prix actuel == net pre-hausse   -> manque la hausse en vigueur
 *   - ANTERIEUR     : prix actuel != aux deux         -> grille anterieure (candidat 2025) ou de travers
 *   - SANS_PRIX     : aucun tarif d'achat en base pour cette ref
 *
 * Par defaut : rapport seul (dry-run). Avec 'apply' : estampille la provenance dans le
 * journal (old==new, prix inchange) pour A_JOUR et HAUSSE_MANQ, ce qui alimente l'audit
 * millesime et les ecrans, et s'articule avec REPLACE_STALE (la hausse manquante sera
 * appliquee a la prochaine projection ; l'a-jour restera intact).
 *
 * Usage : depuis ce repertoire (scripts/) :
 *   php mmifp_reconcile.php <fk_soc> <ref_batch_id> [apply]
 */

$script_file = basename(__FILE__);

require_once __DIR__.'/../master_load.inc.php';
require_once __DIR__.'/../class/mmifp_price_journal.class.php';
require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';

if (empty($argv[1]) || empty($argv[2])) {
	print "Usage: php ".$script_file." <fk_soc> <ref_batch_id> [apply]\n";
	exit(1);
}
$fk_soc = (int) $argv[1];
$ref_batch = (int) $argv[2];
$doApply = (!empty($argv[3]) && $argv[3] === 'apply');
$P = MAIN_DB_PREFIX;

$user = new User($db);
$user->fetch(1);

// Millesime + DATE D'EFFET de la grille de reference + date de hausse en vigueur
$rb = $db->query("SELECT s.nom, b.valid_year, b.effective_date, b.grid_label FROM ".$P."mmifp_crawl_batch b
	LEFT JOIN ".$P."societe s ON s.rowid = b.fk_soc WHERE b.rowid = ".$ref_batch);
if (!$rb || !($ob = $db->fetch_object($rb))) {
	print "Lot de reference #".$ref_batch." introuvable.\n";
	exit(1);
}
$refYear = (int) $ob->valid_year;
// D7 (RM1800) : la provenance canonique est la DATE D'EFFET (chaine), pas le millesime
// (entier). Le projector estampille fingerprint($effDate, ...) ; sans cette date, le
// reconcile produisait des empreintes non comparables (entier vs chaine) et n'ecrivait
// pas effective_date au journal.
$effDate = !empty($ob->effective_date) ? $ob->effective_date : null;
$hikeDate = null;
$rh = $db->query("SELECT MAX(effective_date) d FROM ".$P."mmifp_supplier_hike
	WHERE fk_soc = ".$fk_soc." AND effective_date <= '".$db->idate(dol_now())."'");
if ($rh && ($oh = $db->fetch_object($rh)) && $oh->d) {
	$hikeDate = $oh->d;
}

print "=========================================================\n";
print " Qualification (non destructive)  -  ".$ob->nom."\n";
print " Grille reference : #".$ref_batch." ".($ob->grid_label ?: '')." (millesime ".$refYear.")\n";
print " Hausse en vigueur: ".($hikeDate ?: 'aucune')."\n";
print " Mode             : ".($doApply ? 'APPLY (estampille le journal)' : 'DRY-RUN (rapport seul)')."\n";
print "=========================================================\n";

$sql = "SELECT st.rowid AS st_rowid, st.fk_product, st.ref_fourn, st.discount_category,
			st.price_net_ht AS net_pre, st.price_net_ht_post_hike AS net_post,
			pfp.rowid AS pfp_id, pfp.price AS live
		FROM ".$P."mmifp_crawl_staging st
		LEFT JOIN ".$P."product_fournisseur_price pfp
			ON pfp.fk_product = st.fk_product AND pfp.fk_soc = st.fk_soc AND pfp.ref_fourn = st.ref_fourn
		WHERE st.batch_id = ".$ref_batch."
			AND st.fk_product IS NOT NULL
			AND st.price_net_ht IS NOT NULL
		ORDER BY st.ref_fourn";
$rl = $db->query($sql);
if (!$rl) {
	print "Erreur lecture : ".$db->lasterror()."\n";
	exit(1);
}

$buckets = array('A_JOUR' => array(), 'HAUSSE_MANQ' => array(), 'ANTERIEUR' => array(), 'SANS_PRIX' => array());
$antBelow = 0; // prix actuel < net 2026 base  -> candidat grille plus ancienne
$antAbove = 0; // prix actuel > net 2026 +hausse -> au-dessus, potentiellement de travers
$stamped = 0;

if ($doApply) {
	$db->begin();
}

while (($r = $db->fetch_object($rl))) {
	$netPre = (float) $r->net_pre;
	$netPost = !is_null($r->net_post) ? (float) $r->net_post : $netPre;

	if (is_null($r->pfp_id) || is_null($r->live)) {
		$buckets['SANS_PRIX'][] = $r;
		continue;
	}
	$live = (float) $r->live;
	$tolPost = max(0.01, 0.005 * $netPost);
	$tolPre = max(0.01, 0.005 * $netPre);

	if (abs($live - $netPost) <= $tolPost) {
		$status = 'A_JOUR';
		$stampYear = $refYear;
		$stampHike = $hikeDate;
	} elseif (abs($live - $netPre) <= $tolPre) {
		$status = 'HAUSSE_MANQ';
		$stampYear = $refYear;
		$stampHike = null;
	} else {
		$status = 'ANTERIEUR';
		if ($live < $netPre - $tolPre) {
			$antBelow++;
		} elseif ($live > $netPost + $tolPost) {
			$antAbove++;
		}
	}
	$buckets[$status][] = $r;

	// Estampille de provenance (prix inchange : old == new)
	if ($doApply && $status !== 'ANTERIEUR') {
		// D7 : meme provenance que le projector -> date d'effet en chaine si connue,
		// sinon repli sur le millesime. Rend les empreintes comparables entre reconcile
		// et projection.
		$fp = MMIFP_PriceJournal::fingerprint($effDate !== null ? $effDate : $stampYear, $stampHike, $live);
		$lastFp = MMIFP_PriceJournal::lastFingerprint($db, (int) $r->pfp_id);
		if ($lastFp !== $fp) {
			$label = ($status === 'A_JOUR')
				? 'Qualification : grille '.$refYear.($stampHike ? ' + hausse '.$stampHike : '')
				: 'Qualification : grille '.$refYear.' (hausse '.($hikeDate ?: '').' manquante)';
			MMIFP_PriceJournal::record($db, $user, array(
				'entity'       => (int) $conf->entity,
				'fk_soc'       => $fk_soc,
				'fk_product'   => (int) $r->fk_product,
				'fk_pfp'       => (int) $r->pfp_id,
				'fk_batch'     => $ref_batch,
				'fk_staging'   => (int) $r->st_rowid,
				'ref_fourn'    => $r->ref_fourn,
				'source_type'  => 'QUALIFY',
				'source_label' => $label,
				'valid_year'   => $stampYear,
				'effective_date' => $effDate,
				'hike_date'    => $stampHike,
				'old_price'    => $live,
				'new_price'    => $live,
				'fingerprint'  => $fp,
			));
			$stamped++;
		}
	}
}

if ($doApply) {
	$db->commit();
}

$total = 0;
foreach ($buckets as $b) {
	$total += count($b);
}
$labels = array(
	'A_JOUR'      => 'A jour (grille '.$refYear.' + hausse mai)',
	'HAUSSE_MANQ' => 'Base '.$refYear.' (hausse en vigueur manquante)',
	'ANTERIEUR'   => 'Anterieur / hors grille '.$refYear.' (candidat 2025 ou de travers)',
	'SANS_PRIX'   => 'Sans tarif d\'achat en base',
);
print "Produits rapproches & tarifes : ".$total."\n";
print "---------------------------------------------------------\n";
foreach ($buckets as $k => $b) {
	$n = count($b);
	$pct = $total > 0 ? round(100 * $n / $total, 1) : 0;
	print str_pad($k, 13)." | ".str_pad((string) $n, 6)." | ".str_pad($pct.' %', 7)." | ".$labels[$k]."\n";
}
print "---------------------------------------------------------\n";
if (!empty($buckets['ANTERIEUR'])) {
	$nAnt = count($buckets['ANTERIEUR']);
	$between = $nAnt - $antBelow - $antAbove;
	print "Detail anterieurs (".$nAnt.") :\n";
	print "  - plus bas que la base 2026        : ".$antBelow."  -> candidat grille plus ancienne (ex. 2025), a mettre a jour\n";
	print "  - entre base et +hausse            : ".$between."  -> proche, ecart partiel / arrondi a verifier\n";
	print "  - plus haut que 2026 + hausse      : ".$antAbove."  -> au-dessus du tarif officiel, potentiellement de travers\n";
}

// Echantillons parlants par bucket
foreach (array('HAUSSE_MANQ', 'ANTERIEUR') as $k) {
	if (empty($buckets[$k])) {
		continue;
	}
	print "---------------------------------------------------------\n";
	print "Echantillon ".$k." (ref : actuel -> net 2026 base / +mai) :\n";
	foreach (array_slice($buckets[$k], 0, 8) as $r) {
		printf("  . %-14s %8.2f  ->  %8.2f / %8.2f  [%s]\n",
			$r->ref_fourn, (float) $r->live, (float) $r->net_pre,
			(is_null($r->net_post) ? (float) $r->net_pre : (float) $r->net_post),
			$r->discount_category);
	}
}

print "=========================================================\n";
if ($doApply) {
	print "Provenance estampillee dans le journal : ".$stamped." ligne(s).\n";
} else {
	print "DRY-RUN : aucune ecriture. Relancer avec 'apply' pour estampiller la provenance.\n";
}
exit(0);
