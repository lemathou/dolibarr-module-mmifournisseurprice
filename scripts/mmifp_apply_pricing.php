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
 * \file    scripts/mmifp_apply_pricing.php
 * \ingroup mmifournisseurprice
 * \brief   Calcule le prix d'achat net (remise incluse) des lignes de staging
 *          d'un lot, a partir des conditions commerciales chargees (RM1800).
 *
 * Resolution a deux niveaux :
 *   1) NEGOTIATED : prix net negocie article-par-article (integre la cascade)
 *   2) GRID       : sinon prix_catalogue x (1 - remise_famille)
 *   Les lignes dont la famille n'a pas de remise restent sans prix net (a arbitrer).
 *
 * Usage : depuis ce repertoire (scripts/) :
 *   php mmifp_apply_pricing.php <batch_id> <annee> [reset]
 */

$script_file = basename(__FILE__);

require_once __DIR__.'/../master_load.inc.php';

if (empty($argv[1]) || empty($argv[2])) {
	print "Usage: php ".$script_file." <batch_id> <annee> [reset]\n";
	exit(1);
}
$batch_id = (int) $argv[1];
$validYear = (int) $argv[2];
$doReset = (!empty($argv[3]) && $argv[3] === 'reset');

$P = MAIN_DB_PREFIX;

// fk_soc du lot
$resb = $db->query("SELECT fk_soc FROM ".$P."mmifp_crawl_batch WHERE rowid = ".$batch_id);
if (!$resb || !($ob = $db->fetch_object($resb))) {
	print "Batch #".$batch_id." introuvable.\n";
	exit(1);
}
$fk_soc = (int) $ob->fk_soc;
print "Batch #".$batch_id." (fk_soc=".$fk_soc."), millesime ".$validYear."\n";

if ($doReset) {
	$db->query("UPDATE ".$P."mmifp_crawl_staging
		SET price_net_ht = NULL, price_net_source = NULL, discount_pct = NULL
		WHERE batch_id = ".$batch_id);
	print "Reset des prix nets effectue.\n";
}

$db->begin();

// 1) Niveau NEGOTIATED : prix net negocie article-par-article (prioritaire)
$sqlNeg = "UPDATE ".$P."mmifp_crawl_staging s
	JOIN ".$P."mmifp_negotiated_price n
		ON n.fk_soc = s.fk_soc AND n.valid_year = ".$validYear." AND n.ref_fourn = s.ref_fourn
	SET s.price_net_ht = n.price_net_ht,
		s.discount_pct = CASE WHEN s.price_catalog_ht > 0
			THEN ROUND((1 - n.price_net_ht / s.price_catalog_ht) * 100, 4) ELSE NULL END,
		s.price_net_source = 'NEGOTIATED'
	WHERE s.batch_id = ".$batch_id."
		AND s.ref_fourn IS NOT NULL AND s.ref_fourn <> ''";
if (!$db->query($sqlNeg)) {
	print "Echec niveau NEGOTIATED : ".$db->lasterror()."\n";
	$db->rollback();
	exit(1);
}

// 2) Niveau GRID : remise famille pour le reste (famille avec remise definie)
$sqlGrid = "UPDATE ".$P."mmifp_crawl_staging s
	JOIN ".$P."mmifp_supplier_famille f
		ON f.fk_soc = s.fk_soc AND f.valid_year = ".$validYear." AND f.code_famille = s.discount_category
	SET s.price_net_ht = ROUND(s.price_catalog_ht * (1 - f.remise), 5),
		s.discount_pct = ROUND(f.remise * 100, 4),
		s.price_net_source = 'GRID'
	WHERE s.batch_id = ".$batch_id."
		AND (s.price_net_source IS NULL OR s.price_net_source = '')
		AND s.price_catalog_ht IS NOT NULL
		AND f.remise IS NOT NULL";
if (!$db->query($sqlGrid)) {
	print "Echec niveau GRID : ".$db->lasterror()."\n";
	$db->rollback();
	exit(1);
}

$db->commit();

// 3) Bilan
$bilan = array();
$ressum = $db->query("SELECT COALESCE(price_net_source, 'AUCUN') src, COUNT(*) n
	FROM ".$P."mmifp_crawl_staging WHERE batch_id = ".$batch_id."
	GROUP BY COALESCE(price_net_source, 'AUCUN')");
print "----------------------------------------\n";
$total = 0;
while ($o = $db->fetch_object($ressum)) {
	$bilan[$o->src] = (int) $o->n;
	$total += (int) $o->n;
}
foreach (array('NEGOTIATED', 'GRID', 'AUCUN') as $k) {
	printf("  %-10s : %d\n", $k, isset($bilan[$k]) ? $bilan[$k] : 0);
}
print "  TOTAL      : ".$total."\n";

// Familles sans prix net (a arbitrer)
$resmiss = $db->query("SELECT s.discount_category cf, COUNT(*) n
	FROM ".$P."mmifp_crawl_staging s
	WHERE s.batch_id = ".$batch_id." AND s.price_net_source IS NULL
		AND s.price_catalog_ht IS NOT NULL
	GROUP BY s.discount_category ORDER BY n DESC");
$miss = array();
while ($o = $db->fetch_object($resmiss)) {
	$miss[] = $o->cf." (".$o->n.")";
}
if ($miss) {
	print "Familles sans prix net (a arbitrer) : ".implode(', ', $miss)."\n";
}
print "Termine.\n";

exit(0);
