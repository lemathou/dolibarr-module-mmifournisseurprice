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
 * \file    mmifp_famille_admin.php
 * \ingroup mmifournisseurprice
 * \brief   Administration de la taxonomie famille/gamme + remise par famille (RM1800).
 */

// B1 (RM1800) : force le controle de jeton CSRF meme si MAIN_SECURITY_CSRF_WITH_TOKEN=0 cote
// instance. Des lors, toute requete portant 'action'/'massaction' (POST ou GET) exige un jeton
// valide (voir main.inc.php:553 et 584). Les formulaires du module emettent deja newToken().
if (!defined('CSRFCHECK_WITH_TOKEN')) {
	define('CSRFCHECK_WITH_TOKEN', '1');
}
require_once 'main_load.inc.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/custom/mmifournisseurprice/class/mmifp_pricing.class.php';

$langs->loadLangs(array('main', 'companies', 'products'));

if (!$user->hasRight('mmifournisseurprice', 'ingest', 'read')) {
	accessforbidden();
}
$canwrite = $user->hasRight('mmifournisseurprice', 'ingest', 'write');

$form = new Form($db);
$action = GETPOST('action', 'aZ09');
$P = MAIN_DB_PREFIX;

// Fournisseur + millesime courants (defauts : 1er trouve)
$socid = GETPOST('socid', 'int');
$year  = GETPOST('year', 'int');
$onlymissing = GETPOST('onlymissing', 'int');
$search_code = GETPOST('search_code', 'alpha');
$batchid = GETPOST('batchid', 'int');

// Listes de selection (fournisseurs / annees presents)
$socoptions = array();
$rs = $db->query("SELECT DISTINCT f.fk_soc, s.nom FROM ".$P."mmifp_supplier_famille f
	LEFT JOIN ".$P."societe s ON s.rowid = f.fk_soc ORDER BY s.nom");
while ($rs && ($o = $db->fetch_object($rs))) {
	$socoptions[$o->fk_soc] = $o->nom;
}
$yearoptions = array();
$ry = $db->query("SELECT DISTINCT valid_year FROM ".$P."mmifp_supplier_famille ORDER BY valid_year DESC");
while ($ry && ($o = $db->fetch_object($ry))) {
	$yearoptions[$o->valid_year] = $o->valid_year;
}
if (empty($socid) && $socoptions) {
	$socid = array_key_first($socoptions);
}
if (empty($year) && $yearoptions) {
	$year = array_key_first($yearoptions);
}

// --- Enregistrement des remises ---
if ($action == 'save' && $canwrite) {
	$remises = GETPOST('remise', 'array');
	$gammes  = GETPOST('gamme_label', 'array');
	$notes   = GETPOST('note', 'array');
	$nb = 0;
	$db->begin();
	foreach ($remises as $rowid => $val) {
		$rowid = (int) $rowid;
		$val = trim(str_replace(',', '.', $val));
		// remise saisie en pourcent dans l'UI -> stockee en fraction 0-1
		if ($val === '' || !is_numeric($val)) {
			$remsql = 'NULL';
		} else {
			$frac = ((float) $val) / 100;
			$remsql = (string) $frac;
		}
		$gl = isset($gammes[$rowid]) ? "'".$db->escape(trim($gammes[$rowid]))."'" : 'gamme_label';
		$nt = isset($notes[$rowid]) ? (trim($notes[$rowid]) === '' ? 'NULL' : "'".$db->escape(trim($notes[$rowid]))."'") : 'note';
		// B2 (RM1800) : maj contrainte au fournisseur/annee affiches et a l'entite courante.
		// Un rowid hors de la liste montree (autre fournisseur, autre millesime, autre entite)
		// est un no-op.
		$sql = "UPDATE ".$P."mmifp_supplier_famille
			SET remise = ".$remsql.", gamme_label = ".$gl.", note = ".$nt.", tms = CURRENT_TIMESTAMP
			WHERE rowid = ".$rowid." AND fk_soc = ".((int) $socid)
			." AND valid_year = ".((int) $year)." AND entity = ".((int) $conf->entity);
		if ($db->query($sql)) {
			$nb++;
		}
	}
	$db->commit();
	setEventMessages($nb.' famille(s) enregistrée(s).', null, 'mesgs');
}

// --- Recalcul des prix d'un lot ---
if ($action == 'recalc' && $canwrite && $batchid > 0) {
	$r = MMIFP_Pricing::applyToBatch($db, $batchid, $year, true);
	if ($r['ok']) {
		$msg = 'Lot #'.$batchid.' recalculé : '
			.(isset($r['net']['NEGOTIATED']) ? $r['net']['NEGOTIATED'] : 0).' négociés + '
			.(isset($r['net']['GRID']) ? $r['net']['GRID'] : 0).' via remise famille + '
			.(isset($r['net']['AUCUN']) ? $r['net']['AUCUN'] : 0).' à arbitrer.';
		setEventMessages($msg, null, 'mesgs');
	} else {
		setEventMessages('Echec du recalcul : '.$r['error'], null, 'errors');
	}
}

// --- Chargement des familles ---
$wheremiss = $onlymissing ? " AND f.remise IS NULL" : "";
if ($search_code) {
	$wheremiss .= " AND f.code_famille = '".$db->escape($search_code)."'";
}
$sql = "SELECT f.rowid, f.code_famille, f.label_famille, f.gamme_code, f.gamme_label, f.remise, f.note,
	(SELECT COUNT(*) FROM ".$P."mmifp_crawl_staging s WHERE s.fk_soc = f.fk_soc AND s.discount_category = f.code_famille) nb_lignes
	FROM ".$P."mmifp_supplier_famille f
	WHERE f.fk_soc = ".((int) $socid)." AND f.valid_year = ".((int) $year)."
	AND f.entity IN (".getEntity('societe').")".$wheremiss."
	ORDER BY f.gamme_code, f.code_famille";
$resql = $db->query($sql);

// Lots disponibles pour le recalcul
$batchoptions = array();
$rb = $db->query("SELECT b.rowid, b.datec, s.nom FROM ".$P."mmifp_crawl_batch b
	LEFT JOIN ".$P."societe s ON s.rowid = b.fk_soc WHERE b.fk_soc = ".((int) $socid)." ORDER BY b.rowid DESC");
while ($rb && ($o = $db->fetch_object($rb))) {
	$batchoptions[$o->rowid] = '#'.$o->rowid.' '.$o->nom.' ('.dol_print_date($db->jdate($o->datec), 'day').')';
}

llxHeader('', 'Familles & remises fournisseur');
print load_fiche_titre('Familles & remises fournisseur', '', 'object_product');

print '<span class="opacitymedium">La remise par famille sert de prix d\'achat par défaut (catalogue × (1 − remise)) quand aucun prix négocié article n\'existe. Remise vide = à arbitrer.</span><br><br>';

// Filtres
print '<form method="GET" action="'.$_SERVER['PHP_SELF'].'">';
print 'Fournisseur '.$form->selectarray('socid', $socoptions, $socid, 0, 0, 0, '', 0, 0, 0, '', 'maxwidth300');
print ' &nbsp; Millésime '.$form->selectarray('year', $yearoptions, $year, 0);
print ' &nbsp; <label><input type="checkbox" name="onlymissing" value="1"'.($onlymissing ? ' checked' : '').'> sans remise uniquement</label>';
print ' &nbsp; <button type="submit" class="button button-search">Afficher</button>';
if ($search_code) {
	print ' &nbsp; <span class="opacitymedium">filtré sur <strong>'.dol_escape_htmltag($search_code).'</strong></span>';
	print ' &nbsp; <a href="'.$_SERVER['PHP_SELF'].'?socid='.((int) $socid).'&year='.((int) $year).'">← Toutes les familles</a>';
}
print '</form><br>';

// Tableau editable
$ctxurl = '?socid='.((int) $socid).'&year='.((int) $year).($search_code ? '&search_code='.urlencode($search_code) : '');
print '<form method="POST" action="'.$_SERVER['PHP_SELF'].$ctxurl.'">';
print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="save">';
print '<div class="div-table-responsive"><table class="liste centpercent">';
print '<tr class="liste_titre"><th>Gamme</th><th>Code famille</th><th>Libellé famille</th><th class="right">Remise %</th><th class="right">Lignes catalogue</th><th>Note</th></tr>';
$i = 0;
while ($resql && ($o = $db->fetch_object($resql))) {
	$i++;
	$remval = is_null($o->remise) ? '' : rtrim(rtrim(number_format((float) $o->remise * 100, 2, '.', ''), '0'), '.');
	$cls = is_null($o->remise) ? ' style="background:#fff6f0;"' : '';
	print '<tr class="oddeven"'.$cls.'>';
	print '<td>'.dol_escape_htmltag($o->gamme_code).' <span class="opacitymedium small">'.dol_escape_htmltag($o->gamme_label).'</span></td>';
	print '<td><strong>'.dol_escape_htmltag($o->code_famille).'</strong></td>';
	print '<td>'.dol_escape_htmltag($o->label_famille).'</td>';
	print '<td class="right"><input type="text" name="remise['.((int) $o->rowid).']" value="'.dol_escape_htmltag($remval).'" class="width50 right"'.($canwrite ? '' : ' disabled').'></td>';
	print '<td class="right">'.((int) $o->nb_lignes).'</td>';
	print '<td><input type="hidden" name="gamme_label['.((int) $o->rowid).']" value="'.dol_escape_htmltag($o->gamme_label).'"><input type="text" name="note['.((int) $o->rowid).']" value="'.dol_escape_htmltag($o->note).'" class="quatrevingtpercent"'.($canwrite ? '' : ' disabled').'></td>';
	print '</tr>';
}
if (!$i) {
	print '<tr><td colspan="6" class="opacitymedium center">Aucune famille pour ce fournisseur/millésime.</td></tr>';
}
print '</table></div>';
if ($canwrite && $i) {
	print '<br><div class="center"><input type="submit" class="button" value="Enregistrer les remises"></div>';
}
print '</form>';

// Recalcul d'un lot
if ($canwrite && $batchoptions) {
	print '<br><div class="div-table-responsive-no-min"><table class="border centpercent"><tr class="liste_titre"><td colspan="2">Répercuter sur un lot ingéré</td></tr>';
	print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'?socid='.((int) $socid).'&year='.((int) $year).'">';
	print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="recalc">';
	print '<tr><td class="titlefield">Lot</td><td>'.$form->selectarray('batchid', $batchoptions, $batchid, 1).'</td></tr>';
	print '<tr><td colspan="2" class="center"><input type="submit" class="button" value="Recalculer les prix de ce lot"> <span class="opacitymedium">(applique remises + hausses sur le lot)</span></td></tr>';
	print '</form></table></div>';
}

llxFooter();
$db->close();
