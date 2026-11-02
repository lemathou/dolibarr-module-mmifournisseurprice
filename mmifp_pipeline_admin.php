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
 * \file    mmifp_pipeline_admin.php
 * \ingroup mmifournisseurprice
 * \brief   Statuts "pipeline" des fournisseurs + liste des fournisseurs en attente (H2 / RM1800).
 *
 * Vue consolidee : qui est PRET pour la prod, qui est EN ATTENTE et POURQUOI (motif =
 * pipeline_note). Permet de marquer prêt/en-attente n'importe quel fournisseur, meme
 * sans lot ingere (ex. matrice CAB, grille manquante), pour que le motif soit visible.
 */

// B1 (RM1800) : force le controle de jeton CSRF (POST de mise a jour du statut).
if (!defined('CSRFCHECK_WITH_TOKEN')) {
	define('CSRFCHECK_WITH_TOKEN', '1');
}
require_once 'main_load.inc.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/custom/mmifournisseurprice/class/mmifp_projector.class.php';

$langs->loadLangs(array('main', 'companies'));

if (!$user->hasRight('mmifournisseurprice', 'ingest', 'read')) {
	accessforbidden();
}
$canwrite = $user->hasRight('mmifournisseurprice', 'ingest', 'write');

$form = new Form($db);
$P = MAIN_DB_PREFIX;
$action = GETPOST('action', 'aZ09');
$overviewurl = dol_buildpath('/custom/mmifournisseurprice/mmifp_overview.php', 1);

// --- Enregistrement du statut d'un fournisseur ---
if ($action == 'save_pipeline' && $canwrite) {
	$socid = GETPOST('socid', 'int');
	$ready = GETPOST('pipeline_ready', 'int') ? true : false;
	$note  = GETPOST('pipeline_note', 'restricthtml');
	if ($socid > 0 && MMIFP_Projector::setSupplierPipeline($db, $user, $conf, $socid, $ready, $note)) {
		setEventMessages('Statut du fournisseur mis à jour.', null, 'mesgs');
	} else {
		setEventMessages('Échec de la mise à jour.', null, 'errors');
	}
}

llxHeader('', 'Statuts pipeline fournisseurs');
print load_fiche_titre('Statuts pipeline fournisseurs', '<a class="button" href="'.$overviewurl.'">← Pilotage</a>', 'object_product');
print '<span class="opacitymedium">Un fournisseur « prêt production » se projette normalement ; un fournisseur « en attente » déclenche une confirmation à la projection. Le <strong>motif</strong> ci-dessous explique ce qui bloque (fichier manquant, décision, remise à valider…).</span><br><br>';

// Fournisseurs connus du module = ceux ayant un profil OU un lot.
$sql = "SELECT s.rowid, s.nom, pr.pipeline_ready, pr.pipeline_note, pr.pipeline_validated_by, pr.pipeline_validated_at
	FROM ".$P."societe s
	LEFT JOIN ".$P."mmifp_supplier_profile pr ON pr.fk_soc = s.rowid AND pr.entity IN (".getEntity('societe').")
	WHERE s.rowid IN (
		SELECT fk_soc FROM ".$P."mmifp_supplier_profile
		UNION SELECT fk_soc FROM ".$P."mmifp_crawl_batch)
	ORDER BY (COALESCE(pr.pipeline_ready,0)=1), s.nom";
$res = $db->query($sql);
$rows = array();
while ($res && ($o = $db->fetch_object($res))) {
	$rows[] = $o;
}

// --- Bloc 1 : EN ATTENTE avec motif (l'actionnable) ---
print load_fiche_titre('⚠ Fournisseurs en attente (motif renseigné)', '', '');
print '<div class="div-table-responsive-no-min"><table class="liste centpercent">';
print '<tr class="liste_titre"><th>Fournisseur</th><th>Motif / ce qui bloque</th></tr>';
$nbwait = 0;
foreach ($rows as $o) {
	$ready = ((int) $o->pipeline_ready === 1);
	if ($ready || $o->pipeline_note === null || trim($o->pipeline_note) === '') {
		continue; // en attente = non pret ET motif renseigne
	}
	$nbwait++;
	print '<tr class="oddeven"><td><strong>'.dol_escape_htmltag($o->nom).'</strong></td><td>'.dol_escape_htmltag($o->pipeline_note).'</td></tr>';
}
if (!$nbwait) {
	print '<tr><td colspan="2" class="opacitymedium center">Aucun fournisseur en attente avec un motif renseigné. Renseignez un motif ci-dessous pour qu\'il apparaisse ici.</td></tr>';
}
print '</table></div><br>';

// --- Bloc 2 : gestion de tous les fournisseurs connus ---
print load_fiche_titre('Tous les fournisseurs suivis', '', '');
print '<div class="div-table-responsive"><table class="liste centpercent">';
print '<tr class="liste_titre"><th>Fournisseur</th><th>Statut</th><th>Motif / note</th>'.($canwrite ? '<th></th>' : '').'</tr>';
foreach ($rows as $o) {
	$ready = ((int) $o->pipeline_ready === 1);
	$badge = $ready
		? '<span class="badge badge-status4 badge-status">✅ prêt production</span>'
		: '<span class="badge badge-status8 badge-status">⚠ en attente</span>';
	print '<tr class="oddeven">';
	print '<td><strong>'.dol_escape_htmltag($o->nom).'</strong></td>';
	if ($canwrite) {
		print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
		print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="save_pipeline"><input type="hidden" name="socid" value="'.((int) $o->rowid).'">';
		print '<td>'.$badge.'<br><label class="small"><input type="checkbox" name="pipeline_ready" value="1"'.($ready ? ' checked' : '').'> prêt production</label></td>';
		print '<td><input type="text" name="pipeline_note" class="quatrevingtpercent" value="'.dol_escape_htmltag($o->pipeline_note).'" placeholder="ex: CAB matrice — décision Yann ; ou remise à valider"></td>';
		print '<td class="center"><button type="submit" class="button button-save">Enregistrer</button></td>';
		print '</form>';
	} else {
		print '<td>'.$badge.'</td><td>'.dol_escape_htmltag($o->pipeline_note).'</td>';
	}
	print '</tr>';
}
if (empty($rows)) {
	print '<tr><td colspan="4" class="opacitymedium center">Aucun fournisseur suivi (ni profil ni lot).</td></tr>';
}
print '</table></div><br>';

// --- Bloc 3 : ajouter un fournisseur non encore suivi (ex. CAB, ALBIXON) ---
if ($canwrite) {
	$socoptions = array();
	$rs = $db->query("SELECT rowid, nom FROM ".$P."societe WHERE fournisseur = 1 AND entity IN (".getEntity('societe').") ORDER BY nom");
	while ($rs && ($o = $db->fetch_object($rs))) {
		$socoptions[$o->rowid] = $o->nom;
	}
	print '<div class="div-table-responsive-no-min"><table class="border centpercent">';
	print '<tr class="liste_titre"><td colspan="2">Ajouter / mettre en attente un fournisseur (même sans lot)</td></tr>';
	print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
	print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="save_pipeline"><input type="hidden" name="pipeline_ready" value="0">';
	print '<tr><td class="titlefield">Fournisseur</td><td>'.$form->selectarray('socid', $socoptions, '', 1, 0, 0, '', 0, 0, 0, '', 'maxwidth300').'</td></tr>';
	print '<tr><td>Motif</td><td><input type="text" name="pipeline_note" class="quatrevingtpercent" placeholder="ce qui bloque (fichier manquant, décision, matrice…)"></td></tr>';
	print '<tr><td colspan="2" class="center"><button type="submit" class="button">Mettre en attente avec ce motif</button></td></tr>';
	print '</form></table></div>';
}

llxFooter();
$db->close();
