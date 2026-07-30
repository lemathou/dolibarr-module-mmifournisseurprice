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
 * \file    mmifp_overview.php
 * \ingroup mmifournisseurprice
 * \brief   Accueil "Tarifs Fournisseur" : synthese par fournisseur + derniers lots (RM1800).
 *
 * Page de pilotage en lecture seule. Bloc 1 : une ligne par fournisseur ayant des
 * lots, avec la couverture du barème de son dernier lot ingéré. Bloc 2 : les derniers
 * lots tous fournisseurs confondus. La couverture est calculée par
 * MMIFP_Projector::coverage() (source partagée avec le journal).
 */

require_once 'main_load.inc.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/custom/mmifournisseurprice/class/mmifp_projector.class.php';
require_once DOL_DOCUMENT_ROOT.'/custom/mmifournisseurprice/class/mmifp_ingestor.class.php'; // registre + resolveSupplier

$langs->loadLangs(array('main', 'companies', 'products'));

if (!$user->hasRight('mmifournisseurprice', 'ingest', 'read')) {
	accessforbidden();
}

$P = MAIN_DB_PREFIX;
$journalurl = dol_buildpath('/custom/mmifournisseurprice/mmifp_price_journal.php', 1);
$stagingurl = dol_buildpath('/custom/mmifournisseurprice/mmifp_staging.php', 1);
$hikeurl    = dol_buildpath('/custom/mmifournisseurprice/mmifp_hike_admin.php', 1);
$uploadurl  = dol_buildpath('/custom/mmifournisseurprice/mmifp_upload.php', 1);
$pipelineurl = dol_buildpath('/custom/mmifournisseurprice/mmifp_pipeline_admin.php', 1);
$historyurl  = dol_buildpath('/custom/mmifournisseurprice/mmifp_price_history.php', 1);

// H2 : nombre de fournisseurs en attente avec motif (pour le bouton d'acces).
$nbwait = 0;
$rw = $db->query("SELECT COUNT(*) nb FROM ".$P."mmifp_supplier_profile
	WHERE pipeline_ready = 0 AND pipeline_note IS NOT NULL AND TRIM(pipeline_note) <> '' AND entity IN (".getEntity('societe').")");
if ($rw && ($ow = $db->fetch_object($rw))) {
	$nbwait = (int) $ow->nb;
}

llxHeader('', 'Tarifs Fournisseur');
$titlebuttons = '<a class="button" href="'.$historyurl.'">Historique / Rollback</a> '
	.'<a class="button" href="'.$pipelineurl.'">Statuts pipeline'.($nbwait ? ' <span class="badge badge-status8">'.$nbwait.' en attente</span>' : '').'</a> '
	.'<a class="button" href="'.$uploadurl.'">+ Importer un tarif</a>';
print load_fiche_titre('Tarifs Fournisseur — pilotage', $titlebuttons, 'object_product');

// ---------------------------------------------------------------------------
// Bloc 1 — Mon parc fournisseurs : configurés (registre) + ingérés, avec statut
// ---------------------------------------------------------------------------
print '<div class="fichecenter"><div class="fichehalfleft" style="width:100%;">';
print '<table class="liste centpercent">';
print '<tr class="liste_titre">';
print '<th>Fournisseur</th><th>Statut</th><th class="right">Lots</th><th>Dernier tarif</th>';
print '<th class="right" title="% à jour sur lignes projetables du dernier lot">À jour</th>';
print '<th class="right">À jour</th><th class="right">Obsolète</th><th class="right">À projeter</th>';
print '<th class="right">Non rappr.</th><th class="right">À arbitrer</th><th></th>';
print '</tr>';

// Lots ingérés, synthèse par fournisseur (fk_soc => infos du dernier lot).
$ingested = array();
$res = $db->query("SELECT b.fk_soc, s.nom, COUNT(*) nb, MAX(b.datec) lastdate,
	CAST(SUBSTRING_INDEX(GROUP_CONCAT(b.rowid ORDER BY b.rowid DESC), ',', 1) AS UNSIGNED) last_batch
	FROM ".$P."mmifp_crawl_batch b
	LEFT JOIN ".$P."societe s ON s.rowid = b.fk_soc
	GROUP BY b.fk_soc, s.nom ORDER BY lastdate DESC");
while ($res && ($o = $db->fetch_object($res))) {
	$ingested[(int) $o->fk_soc] = $o;
}

// Rendu d'une ligne "fournisseur ingéré" (couverture du dernier lot).
$renderIngested = function ($nom, $fk_soc, $nb, $lastdate, $last_batch) use ($db, $journalurl, $hikeurl) {
	$cov = MMIFP_Projector::coverage($db, (int) $last_batch);
	$projectable = $cov['A_JOUR'] + $cov['OBSOLETE'] + $cov['A_PROJETER'];
	$pct = $projectable > 0 ? round($cov['A_JOUR'] * 100 / $projectable, 1) : 0;
	$pctcls = $pct >= 90 ? '#27ae60' : ($pct >= 50 ? '#e67e22' : '#c0392b');
	$pipe = MMIFP_Projector::supplierPipeline($db, (int) $fk_soc);
	$pipeBadge = $pipe['ready']
		? ' <span class="badge badge-status4 badge-status" title="pipeline finalisé — prêt production">✅</span>'
		: ' <span class="badge badge-status8 badge-status" title="pipeline non finalisé — projection sous confirmation">⚠</span>';
	print '<tr class="oddeven">';
	print '<td><strong>'.dol_escape_htmltag($nom ? $nom : ('#'.$fk_soc)).'</strong>'.$pipeBadge.'</td>';
	print '<td><span class="badge badge-status4 badge-status">ingéré</span></td>';
	print '<td class="right">'.((int) $nb).'</td>';
	print '<td class="nowrap">'.dol_print_date($db->jdate($lastdate), 'day').' <span class="opacitymedium small">#'.((int) $last_batch).'</span></td>';
	print '<td class="right"><strong style="color:'.$pctcls.';">'.$pct.' %</strong></td>';
	print '<td class="right">'.($cov['A_JOUR'] ?: '<span class="opacitymedium">0</span>').'</td>';
	print '<td class="right">'.($cov['OBSOLETE'] ? '<span style="color:#c0392b;">'.$cov['OBSOLETE'].'</span>' : '<span class="opacitymedium">0</span>').'</td>';
	print '<td class="right">'.($cov['A_PROJETER'] ? '<strong>'.$cov['A_PROJETER'].'</strong>' : '<span class="opacitymedium">0</span>').'</td>';
	print '<td class="right">'.($cov['NON_RAPPROCHE'] ?: '<span class="opacitymedium">0</span>').'</td>';
	print '<td class="right">'.($cov['A_ARBITRER'] ? '<span style="color:#e67e22;">'.$cov['A_ARBITRER'].'</span>' : '<span class="opacitymedium">0</span>').'</td>';
	print '<td class="right nowrap">';
	print '<a class="button small" href="'.$journalurl.'?search_batch='.((int) $last_batch).'" title="Journal &amp; couverture">Journal</a> ';
	print '<a class="button small" href="'.$hikeurl.'?socid='.((int) $fk_soc).'" title="Hausses">Hausses</a>';
	print '</td></tr>';
};

// Fournisseurs CONFIGURÉS (registre alimenté par le module d'ingestion), dédupliqués
// par société résolue (sinon par code) : un même fournisseur peut avoir plusieurs
// configs (APF + APFUPDATE, CF GROUP + AQX/SM).
$configured = array();
foreach (MMIFP_SupplierRegistry::codes() as $code) {
	$cfg = MMIFP_SupplierRegistry::get($code);
	if (!is_array($cfg)) {
		continue;
	}
	$sup = MMIFP_Ingestor::resolveSupplier($db, $conf, $cfg, $code);
	if ($sup) {
		$key = 'soc'.$sup['fk_soc']; $nom = $sup['nom']; $fk = (int) $sup['fk_soc'];
	} else {
		$sc = !empty($cfg['supplier_code']) ? $cfg['supplier_code'] : $code;
		$key = 'code'.$sc; $nom = $sc; $fk = 0;
	}
	if (!isset($configured[$key])) {
		$configured[$key] = array('nom' => $nom, 'fk_soc' => $fk, 'codes' => array());
	}
	$configured[$key]['codes'][] = $code;
}

$nrows = 0;
// 1) Les fournisseurs configurés (ingéré ou pas encore importé).
foreach ($configured as $c) {
	$nrows++;
	$fk = (int) $c['fk_soc'];
	if ($fk > 0 && isset($ingested[$fk])) {
		$o = $ingested[$fk];
		$renderIngested($o->nom ? $o->nom : $c['nom'], $fk, $o->nb, $o->lastdate, $o->last_batch);
		unset($ingested[$fk]);
	} else {
		print '<tr class="oddeven">';
		print '<td><strong>'.dol_escape_htmltag($c['nom']).'</strong> <span class="opacitymedium small">('.dol_escape_htmltag(implode(', ', $c['codes'])).')</span></td>';
		print '<td><span class="badge badge-status1 badge-status" title="fournisseur configuré, aucun tarif importé">à importer</span></td>';
		print '<td class="right"><span class="opacitymedium">0</span></td>';
		print '<td class="opacitymedium">—</td>';
		print '<td class="center opacitymedium" colspan="6">jamais importé</td>';
		print '<td class="right nowrap"><a class="button small" href="'.$uploadurl.'">Importer</a></td>';
		print '</tr>';
	}
}
// 2) Les fournisseurs INGÉRÉS non couverts par une config (ex. CCEI, script dédié).
foreach ($ingested as $fk => $o) {
	$nrows++;
	$renderIngested($o->nom, $fk, $o->nb, $o->lastdate, $o->last_batch);
}
if (!$nrows) {
	print '<tr><td colspan="11" class="opacitymedium center">Aucun fournisseur configuré ni ingéré. Le module d\'ingestion (fournisseurs) est-il activé ? Sinon, <a href="'.$uploadurl.'">importer un tarif</a>.</td></tr>';
}
print '</table>';
print '</div></div>';

print '<br>';

// ---------------------------------------------------------------------------
// Bloc 2 — Derniers lots (tous fournisseurs)
// ---------------------------------------------------------------------------
$statuslabels = array(
	'PARSING' => 'En cours', 'PARSED' => 'Parsé', 'MATCHED' => 'Rapproché',
	'PROJECTED' => 'Projeté', 'CLOSED' => 'Clôturé',
);
print load_fiche_titre('Derniers lots ingérés', '', '');
print '<table class="liste centpercent">';
print '<tr class="liste_titre"><th>Lot</th><th>Fournisseur</th><th>Importé</th><th>Date d\'application</th><th>Auto</th><th>Grille</th><th class="right">Lignes</th><th>Statut</th><th></th></tr>';
$today = dol_print_date(dol_now(), '%Y-%m-%d');
$sql2 = "SELECT b.rowid, b.datec, b.status, b.nb_items_parsed, b.effective_date, b.auto_apply, b.auto_applied_at, b.grid_label, s.nom
	FROM ".$P."mmifp_crawl_batch b
	LEFT JOIN ".$P."societe s ON s.rowid = b.fk_soc
	ORDER BY b.rowid DESC ".$db->plimit(15, 0);
$res2 = $db->query($sql2);
$nlot = 0;
while ($res2 && ($o = $db->fetch_object($res2))) {
	$nlot++;
	$st = isset($statuslabels[$o->status]) ? $statuslabels[$o->status] : $o->status;
	$eff = !empty($o->effective_date) ? substr($o->effective_date, 0, 10) : '';
	if (!empty($o->auto_applied_at)) {
		$auto = '<span class="badge badge-status4 badge-status" title="appliquée le '.dol_print_date($db->jdate($o->auto_applied_at), 'dayhour').'">appliquée</span>';
	} elseif ($o->auto_apply) {
		$auto = ($eff !== '' && $eff > $today) ? '<span class="badge badge-status1 badge-status">programmée</span>' : '<span class="badge badge-status1 badge-status">à appliquer</span>';
	} else {
		$auto = '<span class="opacitymedium">—</span>';
	}
	print '<tr class="oddeven">';
	print '<td><a href="'.$journalurl.'?search_batch='.((int) $o->rowid).'">#'.((int) $o->rowid).'</a></td>';
	print '<td>'.dol_escape_htmltag($o->nom ? $o->nom : ('#'.$o->rowid)).'</td>';
	print '<td class="nowrap">'.dol_print_date($db->jdate($o->datec), 'dayhour').'</td>';
	print '<td class="nowrap">'.($eff !== '' ? dol_escape_htmltag($eff) : '<span class="opacitymedium">—</span>').'</td>';
	print '<td>'.$auto.'</td>';
	print '<td class="tdoverflowmax200" title="'.dol_escape_htmltag($o->grid_label).'">'.dol_escape_htmltag($o->grid_label).'</td>';
	print '<td class="right">'.((int) $o->nb_items_parsed).'</td>';
	print '<td>'.dol_escape_htmltag($st).'</td>';
	print '<td class="right"><a class="button small" href="'.$journalurl.'?search_batch='.((int) $o->rowid).'">Voir</a></td>';
	print '</tr>';
}
if (!$nlot) {
	print '<tr><td colspan="9" class="opacitymedium center">Aucun lot.</td></tr>';
}
print '</table>';

llxFooter();
$db->close();
