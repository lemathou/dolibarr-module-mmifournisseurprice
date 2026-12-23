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
 * \file    mmifp_staging.php
 * \ingroup mmifournisseurprice
 * \brief   Liste des lignes de catalogue fournisseur ingerees (staging du pipeline, RM1800).
 */

// B1 (RM1800) : force le controle de jeton CSRF meme si MAIN_SECURITY_CSRF_WITH_TOKEN=0 cote
// instance -> l'action de masse "forcer" (POST) exige un jeton valide.
if (!defined('CSRFCHECK_WITH_TOKEN')) {
	define('CSRFCHECK_WITH_TOKEN', '1');
}
require_once 'main_load.inc.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/custom/mmifournisseurprice/class/mmifp_projector.class.php';

$langs->loadLangs(array('main', 'companies', 'products'));

// Securite : droit dedie d'acces a l'ingestion
if (!$user->hasRight('mmifournisseurprice', 'ingest', 'read')) {
	accessforbidden();
}
$canwrite = $user->hasRight('mmifournisseurprice', 'ingest', 'write');

$form = new Form($db);
$action = GETPOST('action', 'aZ09');

// Parametres de liste
$search_ref    = GETPOST('search_ref', 'alpha');
$search_ean    = GETPOST('search_ean', 'alpha');
$search_label  = GETPOST('search_label', 'alpha');
$search_status = GETPOST('search_status', 'alpha');
$search_review = GETPOST('search_review', 'alpha'); // '' | 'todo' (a revoir) | 'ok'
$search_batch  = GETPOST('search_batch', 'int');
$search_socid  = GETPOST('search_socid', 'int');
$optioncss     = GETPOST('optioncss', 'aZ09');

$limit     = GETPOST('limit', 'int') ? GETPOST('limit', 'int') : $conf->liste_limit;
$sortfield = GETPOST('sortfield', 'aZ09comma');
$sortorder = GETPOST('sortorder', 'aZ09comma');
$page      = GETPOSTISSET('pageplusone') ? (GETPOST('pageplusone') - 1) : GETPOST('page', 'int');
if (empty($page) || $page < 0) {
	$page = 0;
}
$offset = $limit * $page;
if (empty($sortfield)) {
	$sortfield = 's.rowid';
}
if (empty($sortorder)) {
	$sortorder = 'DESC';
}

// Reset des filtres
if (GETPOST('button_removefilter_x', 'alpha') || GETPOST('button_removefilter.x', 'alpha') || GETPOST('button_removefilter', 'alpha')) {
	$search_ref = $search_ean = $search_label = $search_status = $search_review = '';
	$search_batch = $search_socid = 0;
}

// H1 : action de masse « forcer la mise a jour » sur les lignes cochees. Passe par le helper
// partage projectStagingLine (derive le prix, journalise le forcage). Traite avant tout affichage.
$massForced = null;
if ($action == 'force_selected' && $canwrite) {
	$toselect = GETPOST('toselect', 'array');
	$done = 0; $err = 0; $skip = 0;
	foreach ((array) $toselect as $sid) {
		$r = MMIFP_Projector::projectStagingLine($db, $user, $conf, (int) $sid, true);
		if ($r['status'] === 'applied') { $done++; }
		elseif ($r['status'] === 'error') { $err++; }
		else { $skip++; }
	}
	$massForced = 'Forçage : '.$done.' appliquée(s), '.$skip.' sans effet, '.$err.' en échec (tracé au journal).';
	setEventMessages($massForced, null, $err ? 'warnings' : 'mesgs');
}

$statuses = array(
	'PENDING'   => 'En attente',
	'MATCHED'   => 'Rapproché',
	'AMBIGUOUS' => 'Ambigu',
	'UNMATCHED' => 'Non rapproché',
	'IGNORED'   => 'Ignoré',
	'PROJECTED' => 'Projeté',
	'ERROR'     => 'Erreur',
);

// Construction du WHERE commun
$sqlwhere = " WHERE s.entity IN (".getEntity('societe').")";
if ($search_ref) {
	$sqlwhere .= natural_search('s.ref_fourn', $search_ref);
}
if ($search_ean) {
	$sqlwhere .= natural_search('s.ean', $search_ean);
}
if ($search_label) {
	$sqlwhere .= natural_search('s.label_raw', $search_label);
}
if ($search_status && isset($statuses[$search_status])) {
	$sqlwhere .= " AND s.match_status = '".$db->escape($search_status)."'";
}
if ($search_review === 'todo') {
	$sqlwhere .= " AND s.needs_review = 1";
} elseif ($search_review === 'ok') {
	$sqlwhere .= " AND (s.needs_review = 0 OR s.needs_review IS NULL)";
}
if ($search_batch > 0) {
	$sqlwhere .= " AND s.batch_id = ".((int) $search_batch);
}
if ($search_socid > 0) {
	$sqlwhere .= " AND s.fk_soc = ".((int) $search_socid);
}

// Comptage total
$sqlcount = "SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."mmifp_crawl_staging as s".$sqlwhere;
$rescount = $db->query($sqlcount);
$nbtotalofrecords = 0;
if ($rescount) {
	$objc = $db->fetch_object($rescount);
	$nbtotalofrecords = (int) $objc->nb;
}

// Resume par statut (sur le perimetre filtre, hors filtre statut lui-meme)
$sqlwhere_nostatus = " WHERE s.entity IN (".getEntity('societe').")";
if ($search_ref)        $sqlwhere_nostatus .= natural_search('s.ref_fourn', $search_ref);
if ($search_ean)        $sqlwhere_nostatus .= natural_search('s.ean', $search_ean);
if ($search_label)      $sqlwhere_nostatus .= natural_search('s.label_raw', $search_label);
if ($search_batch > 0)  $sqlwhere_nostatus .= " AND s.batch_id = ".((int) $search_batch);
if ($search_socid > 0)  $sqlwhere_nostatus .= " AND s.fk_soc = ".((int) $search_socid);
$summary = array();
$ressum = $db->query("SELECT s.match_status, COUNT(*) nb FROM ".MAIN_DB_PREFIX."mmifp_crawl_staging as s".$sqlwhere_nostatus." GROUP BY s.match_status");
if ($ressum) {
	while ($o = $db->fetch_object($ressum)) {
		$summary[$o->match_status] = (int) $o->nb;
	}
}
// H1 : nombre de lignes « a revoir » (bloquees par un garde-fou) sur le perimetre filtre.
$nbreview = 0;
$rrev = $db->query("SELECT COUNT(*) nb FROM ".MAIN_DB_PREFIX."mmifp_crawl_staging as s".$sqlwhere_nostatus." AND s.needs_review = 1");
if ($rrev && ($o = $db->fetch_object($rrev))) {
	$nbreview = (int) $o->nb;
}

// Requete principale
$sql = "SELECT s.rowid, s.batch_id, s.fk_soc, s.ref_fourn, s.ean, s.label_raw,
	s.price_catalog_ht, s.price_net_ht, s.price_net_source, s.discount_pct,
	s.discount_category, s.weight_net_kg, s.volume_m3, s.needs_review, s.review_note,
	s.match_status, s.match_score, s.datec, soc.nom as socname
	FROM ".MAIN_DB_PREFIX."mmifp_crawl_staging as s
	LEFT JOIN ".MAIN_DB_PREFIX."societe as soc ON soc.rowid = s.fk_soc".$sqlwhere;
$sql .= $db->order($sortfield, $sortorder);
$sql .= $db->plimit($limit + 1, $offset);

$resql = $db->query($sql);
if (!$resql) {
	dol_print_error($db);
	exit;
}
$num = $db->num_rows($resql);

// Liste des batchs pour le filtre
$batchoptions = array();
$resb = $db->query("SELECT b.rowid, b.datec, b.nb_items_parsed, soc.nom as socname
	FROM ".MAIN_DB_PREFIX."mmifp_crawl_batch as b
	LEFT JOIN ".MAIN_DB_PREFIX."societe as soc ON soc.rowid = b.fk_soc
	ORDER BY b.rowid DESC");
if ($resb) {
	while ($ob = $db->fetch_object($resb)) {
		$batchoptions[$ob->rowid] = '#'.$ob->rowid.' - '.$ob->socname.' ('.dol_print_date($db->jdate($ob->datec), 'day').', '.$ob->nb_items_parsed.' lignes)';
	}
}

/*
 * Affichage
 */
$title = 'Ingestion fournisseurs — lignes en staging';
llxHeader('', $title);

$param = '';
if ($search_ref)        $param .= '&search_ref='.urlencode($search_ref);
if ($search_ean)        $param .= '&search_ean='.urlencode($search_ean);
if ($search_label)      $param .= '&search_label='.urlencode($search_label);
if ($search_status)     $param .= '&search_status='.urlencode($search_status);
if ($search_review)     $param .= '&search_review='.urlencode($search_review);
if ($search_batch > 0)  $param .= '&search_batch='.((int) $search_batch);
if ($search_socid > 0)  $param .= '&search_socid='.((int) $search_socid);
if ($limit != $conf->liste_limit) $param .= '&limit='.((int) $limit);

// Formulaire POST : porte a la fois la recherche et l'action de masse « forcer » (jeton CSRF).
// Le tri/pagination restent des liens GET (cf. $param) : ils n'ont pas d'action, pas de jeton requis.
print '<form method="POST" id="searchFormList" action="'.$_SERVER["PHP_SELF"].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
if ($optioncss != '') {
	print '<input type="hidden" name="optioncss" value="'.$optioncss.'">';
}
print '<input type="hidden" name="sortfield" value="'.$sortfield.'">';
print '<input type="hidden" name="sortorder" value="'.$sortorder.'">';

print_barre_liste($title, $page, $_SERVER["PHP_SELF"], $param, $sortfield, $sortorder, '', $num, $nbtotalofrecords, 'product', 0, '', '', $limit);

// Bandeau resume par statut
print '<div class="opacitymedium" style="margin-bottom:6px">';
$badges = array();
$tot = 0;
foreach ($statuses as $code => $lab) {
	if (!empty($summary[$code])) {
		$badges[] = $lab.' : <strong>'.$summary[$code].'</strong>';
		$tot += $summary[$code];
	}
}
print 'Total périmètre : <strong>'.$tot.'</strong>'.(count($badges) ? ' — '.implode(' · ', $badges) : '');
if ($nbreview > 0) {
	print ' — <span style="color:#c0392b;">⚠ À revoir : <strong>'.$nbreview.'</strong></span> (bloquées par un garde-fou)';
}
print '</div>';

// H1 : barre d'action de masse « forcer » (dans le meme formulaire POST que la recherche).
if ($canwrite) {
	print '<div style="margin:4px 0 8px 0;">';
	print '<button type="submit" name="action" value="force_selected" class="button" onclick="return confirm(\'Forcer la mise à jour des lignes cochées ?\\n\\nLe tarif de la grille sera appliqué malgré les garde-fous (retouche manuelle, antériorité). Chaque forçage est tracé au journal.\');">⚠ Forcer la mise à jour des lignes cochées</button>';
	print ' <span class="opacitymedium small">applique le tarif de la grille malgré les garde-fous ; chaque forçage est tracé au journal</span>';
	print '</div>';
}

print '<div class="div-table-responsive">';
print '<table class="tagtable liste">';

// Ligne de filtres
print '<tr class="liste_titre">';
print '<td class="center nowrap"><input type="checkbox" title="tout cocher/décocher" onclick="if(window.jQuery){jQuery(\'.rowcb\').prop(\'checked\', this.checked);}"></td>';
print '<td><input type="text" class="flat maxwidth75" name="search_ref" value="'.dol_escape_htmltag($search_ref).'" placeholder="Réf. fourn."></td>';
print '<td><input type="text" class="flat maxwidth100" name="search_ean" value="'.dol_escape_htmltag($search_ean).'" placeholder="EAN"></td>';
print '<td><input type="text" class="flat maxwidth150" name="search_label" value="'.dol_escape_htmltag($search_label).'" placeholder="Libellé"></td>';
print '<td class="right"></td>';
print '<td class="right"></td>';
print '<td></td>';
print '<td class="right"></td>';
print '<td>'.$form->selectarray('search_batch', $batchoptions, $search_batch, 1, 0, 0, '', 0, 0, 0, '', 'maxwidth200').'</td>';
print '<td>'.$form->selectarray('search_status', $statuses, $search_status, 1, 0, 0, '', 0, 0, 0, '', 'maxwidth125');
print ' '.$form->selectarray('search_review', array('todo' => '⚠ À revoir', 'ok' => 'Traité'), $search_review, 1, 0, 0, '', 0, 0, 0, '', 'maxwidth125').'</td>';
print '<td class="center">';
print '<button type="submit" class="button button-search" name="button_search" value="x"><span class="fa fa-search"></span></button>';
print '<button type="submit" class="button button-removefilter" name="button_removefilter" value="x"><span class="fa fa-times"></span></button>';
print '</td>';
print '</tr>';

// En-tetes
print '<tr class="liste_titre">';
print '<th class="center"></th>';
print_liste_field_titre('Réf. fournisseur', $_SERVER["PHP_SELF"], 's.ref_fourn', '', $param, '', $sortfield, $sortorder);
print_liste_field_titre('EAN', $_SERVER["PHP_SELF"], 's.ean', '', $param, '', $sortfield, $sortorder);
print_liste_field_titre('Libellé', $_SERVER["PHP_SELF"], 's.label_raw', '', $param, '', $sortfield, $sortorder);
print_liste_field_titre('Prix cat. HT', $_SERVER["PHP_SELF"], 's.price_catalog_ht', '', $param, 'class="right"', $sortfield, $sortorder);
print_liste_field_titre('Prix net HT', $_SERVER["PHP_SELF"], 's.price_net_ht', '', $param, 'class="right"', $sortfield, $sortorder);
print_liste_field_titre('Cat. remise', $_SERVER["PHP_SELF"], 's.discount_category', '', $param, '', $sortfield, $sortorder);
print_liste_field_titre('Poids (kg)', $_SERVER["PHP_SELF"], 's.weight_net_kg', '', $param, 'class="right"', $sortfield, $sortorder);
print_liste_field_titre('Fournisseur / batch', $_SERVER["PHP_SELF"], 'soc.nom', '', $param, '', $sortfield, $sortorder);
print_liste_field_titre('Statut', $_SERVER["PHP_SELF"], 's.match_status', '', $param, '', $sortfield, $sortorder);
print_liste_field_titre('Ingéré le', $_SERVER["PHP_SELF"], 's.datec', '', $param, 'class="center"', $sortfield, $sortorder);
print '</tr>';

$i = 0;
while ($i < min($num, $limit)) {
	$obj = $db->fetch_object($resql);
	if (!$obj) {
		break;
	}
	$i++;

	$statuslabel = isset($statuses[$obj->match_status]) ? $statuses[$obj->match_status] : $obj->match_status;

	$cardurl = dol_buildpath('/custom/mmifournisseurprice/mmifp_staging_card.php', 1).'?id='.((int) $obj->rowid);
	print '<tr class="oddeven">';
	print '<td class="center nowrap"><input type="checkbox" class="rowcb" name="toselect[]" value="'.((int) $obj->rowid).'"'.($canwrite ? '' : ' disabled').'></td>';
	print '<td><a href="'.$cardurl.'">'.dol_escape_htmltag($obj->ref_fourn ? $obj->ref_fourn : ('#'.$obj->rowid)).'</a></td>';
	print '<td>'.dol_escape_htmltag($obj->ean).'</td>';
	print '<td class="tdoverflowmax300" title="'.dol_escape_htmltag($obj->label_raw).'">'.dol_escape_htmltag($obj->label_raw).'</td>';
	print '<td class="right">'.(is_null($obj->price_catalog_ht) ? '' : price($obj->price_catalog_ht)).'</td>';
	if (is_null($obj->price_net_ht)) {
		print '<td class="right opacitymedium" title="famille sans remise négociée">—</td>';
	} else {
		$srcbadge = ($obj->price_net_source == 'NEGOTIATED') ? 'négocié' : (($obj->price_net_source == 'GRID') ? 'remise '.round($obj->discount_pct).'%' : '');
		print '<td class="right" title="'.dol_escape_htmltag($srcbadge).'">'.price($obj->price_net_ht).' <span class="opacitymedium small">'.dol_escape_htmltag($srcbadge).'</span></td>';
	}
	print '<td>'.dol_escape_htmltag($obj->discount_category).'</td>';
	print '<td class="right">'.(is_null($obj->weight_net_kg) ? '' : price($obj->weight_net_kg, 0, '', 0, 0, 3)).'</td>';
	print '<td>'.dol_escape_htmltag($obj->socname).' <span class="opacitymedium">#'.((int) $obj->batch_id).'</span></td>';
	$reviewbadge = !empty($obj->needs_review) ? ' <span class="badge badge-status8 badge-status" title="'.dol_escape_htmltag($obj->review_note).'">⚠ à revoir</span>' : '';
	print '<td>'.dol_escape_htmltag($statuslabel).(is_null($obj->match_score) ? '' : ' <span class="opacitymedium">('.round($obj->match_score, 2).')</span>').$reviewbadge.'</td>';
	print '<td class="center">'.dol_print_date($db->jdate($obj->datec), 'dayhour').'</td>';
	print '</tr>';
}

if ($num == 0) {
	print '<tr><td colspan="11" class="opacitymedium center">'.$langs->trans("NoRecordFound").'</td></tr>';
}

print '</table>';
print '</div>';
print '</form>';

llxFooter();
$db->close();
