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
 * \file    mmifp_price_journal.php
 * \ingroup mmifournisseurprice
 * \brief   Journal des applications de prix + rapport de couverture d'un lot (RM1800).
 */

// B1 (RM1800) : force le controle de jeton CSRF meme si MAIN_SECURITY_CSRF_WITH_TOKEN=0 cote
// instance. Des lors, toute requete portant 'action'/'massaction' (POST ou GET) exige un jeton
// valide (voir main.inc.php:553 et 584). Les formulaires du module emettent deja newToken().
if (!defined('CSRFCHECK_WITH_TOKEN')) {
	define('CSRFCHECK_WITH_TOKEN', '1');
}
require_once 'main_load.inc.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/custom/mmifournisseurprice/class/mmifp_projector.class.php';

$langs->loadLangs(array('main', 'companies', 'products'));

if (!$user->hasRight('mmifournisseurprice', 'ingest', 'read')) {
	accessforbidden();
}
$canwrite = $user->hasRight('mmifournisseurprice', 'ingest', 'write');

$form = new Form($db);
$P = MAIN_DB_PREFIX;
$action = GETPOST('action', 'aZ09');

$search_batch  = GETPOST('search_batch', 'int');
$search_source = GETPOST('search_source', 'alpha');
$search_ref    = GETPOST('search_ref', 'alpha');
$limit  = GETPOST('limit', 'int') ? GETPOST('limit', 'int') : $conf->liste_limit;
$page   = GETPOST('page', 'int');
if (empty($page) || $page < 0) {
	$page = 0;
}
$offset = $limit * $page;

// Liste des lots (et batch par defaut = le plus recent)
$batchoptions = array();
$rb = $db->query("SELECT b.rowid, b.datec, s.nom FROM ".$P."mmifp_crawl_batch b
	LEFT JOIN ".$P."societe s ON s.rowid = b.fk_soc ORDER BY b.rowid DESC");
while ($rb && ($o = $db->fetch_object($rb))) {
	$batchoptions[$o->rowid] = '#'.$o->rowid.' '.$o->nom.' ('.dol_print_date($db->jdate($o->datec), 'day').')';
}
if (empty($search_batch) && $batchoptions) {
	$search_batch = array_key_first($batchoptions);
}

$sourceoptions = array('NEGOTIATED' => 'Prix négocié', 'GRID' => 'Remise famille', 'CATALOG' => 'Catalogue', 'MANUAL' => 'Manuel', 'CREATE' => 'Création');

// Projection en masse du lot (rapprochees + tarifees ; deja a jour = sautees)
if ($action == 'project_batch' && $canwrite && $search_batch > 0) {
	@set_time_limit(0);
	$r = MMIFP_Projector::projectBatch($db, $user, $conf, $search_batch);
	$msg = 'Projection du lot #'.$search_batch.' : '.$r['applied'].' appliquée(s), '.$r['skipped'].' déjà à jour (sautée(s)), '
		.(isset($r['protected']) && $r['protected'] ? $r['protected'].' protégée(s), ' : '').$r['errors'].' erreur(s).';
	if (!empty($r['samples'])) {
		$msg .= ' — '.implode(' ; ', array_slice($r['samples'], 0, 3));
	}
	setEventMessages($msg, null, $r['errors'] ? 'warnings' : 'mesgs');
}

// Programmation de la grille : date d'effet + projection automatique (opt-in)
if ($action == 'set_schedule' && $canwrite && $search_batch > 0) {
	$eff = GETPOST('effective_date', 'alpha');
	$auto = GETPOST('auto_apply', 'int') ? 1 : 0;
	if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $eff)) {
		setEventMessages('Date d\'application invalide (attendu AAAA-MM-JJ).', null, 'errors');
	} else {
		// Re-programmer = réarmer l'auto-application (efface l'horodatage precedent).
		$db->query("UPDATE ".$P."mmifp_crawl_batch SET effective_date='".$db->escape($eff)."',
			auto_apply=".$auto.", valid_year=".((int) substr($eff, 0, 4)).", auto_applied_at=NULL
			WHERE rowid=".((int) $search_batch));
		setEventMessages('Grille #'.$search_batch.' programmée le '.$eff.($auto ? ' (projection automatique activée)' : ' (projection manuelle)').'.', null, 'mesgs');
	}
}

llxHeader('', 'Journal des prix fournisseur');
print load_fiche_titre('Journal des prix & couverture des barèmes', '', 'object_product');

// ---------------------------------------------------------------------------
// Rapport de couverture du lot selectionne
// ---------------------------------------------------------------------------
print '<form method="GET" action="'.$_SERVER['PHP_SELF'].'">';
print 'Lot '.$form->selectarray('search_batch', $batchoptions, $search_batch, 0, 0, 0, '', 0, 0, 0, '', 'maxwidth300');
print ' &nbsp; <button type="submit" class="button button-search">Afficher</button>';
print '</form><br>';

if ($search_batch > 0) {
	$cov = MMIFP_Projector::coverage($db, $search_batch);
	$totcov = $cov['total'];
	$projectable = $cov['A_JOUR'] + $cov['OBSOLETE'] + $cov['A_PROJETER'];
	$pct = $projectable > 0 ? round($cov['A_JOUR'] * 100 / $projectable, 1) : 0;

	$cells = array(
		array('À jour', $cov['A_JOUR'], '#e8f6e8', 'barème courant appliqué au tarif réel'),
		array('Obsolète', $cov['OBSOLETE'], '#fff3cd', 'barème changé depuis la dernière projection → à reprojeter'),
		array('À projeter', $cov['A_PROJETER'], '#f0f4ff', 'rapproché, prix net calculé, jamais projeté'),
		array('Non rapproché', $cov['NON_RAPPROCHE'], '#f6f6f6', 'pas de produit Dolibarr associé'),
		array('À arbitrer', $cov['A_ARBITRER'], '#fff6f0', 'famille sans remise → pas de prix net'),
	);
	print '<div class="div-table-responsive-no-min"><table class="border centpercent">';
	print '<tr class="liste_titre"><td colspan="5">Couverture du barème — lot #'.((int) $search_batch).' &nbsp; <strong>'.$pct.' %</strong> à jour sur '.$projectable.' lignes projetables ('.$totcov.' lignes au total)</td></tr><tr>';
	foreach ($cells as $c) {
		print '<td class="center" style="background:'.$c[2].';" title="'.dol_escape_htmltag($c[3]).'"><span class="opacitymedium small">'.$c[0].'</span><br><span style="font-size:1.4em;">'.$c[1].'</span></td>';
	}
	print '</tr></table></div>';

	$pending = $cov['A_PROJETER'] + $cov['OBSOLETE'];
	if ($canwrite && $pending > 0) {
		print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'?search_batch='.((int) $search_batch).'" class="inline-block">';
		print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="project_batch">';
		print '<button type="submit" class="button" onclick="return confirm(\'Projeter '.$pending.' ligne(s) vers les tarifs réels ? Les lignes déjà à jour seront sautées.\');">Projeter le lot ('.$pending.' à appliquer)</button>';
		print ' <span class="opacitymedium">→ écrit les tarifs réels, trace au journal, saute ce qui est déjà à jour</span>';
		print '</form>';
	} elseif ($canwrite) {
		print '<span class="opacitymedium">Tout est à jour — rien à projeter.</span>';
	}
	print '<br><br>';

	// Programmation de la grille : date d'application + projection automatique le jour J
	$bobj = null;
	$rbo = $db->query("SELECT effective_date, auto_apply, auto_applied_at, grid_label FROM ".$P."mmifp_crawl_batch WHERE rowid=".((int) $search_batch));
	if ($rbo) {
		$bobj = $db->fetch_object($rbo);
	}
	if ($bobj) {
		$effval = !empty($bobj->effective_date) ? substr($bobj->effective_date, 0, 10) : '';
		print '<div class="div-table-responsive-no-min"><table class="border centpercent">';
		print '<tr class="liste_titre"><td colspan="2">Programmation de la grille — '.dol_escape_htmltag($bobj->grid_label).'</td></tr>';
		if (!empty($bobj->auto_applied_at)) {
			print '<tr><td class="titlefield">Statut</td><td><span class="badge badge-status4 badge-status">appliquée automatiquement le '.dol_print_date($db->jdate($bobj->auto_applied_at), 'dayhour').'</span></td></tr>';
		} elseif ($bobj->auto_apply) {
			$future = ($effval !== '' && $effval > dol_print_date(dol_now(), '%Y-%m-%d'));
			print '<tr><td class="titlefield">Statut</td><td><span class="badge badge-status1 badge-status">projection auto '.($future ? 'programmée le '.$effval : 'en attente du prochain cron').'</span></td></tr>';
		} else {
			print '<tr><td class="titlefield">Statut</td><td><span class="opacitymedium">projection manuelle</span></td></tr>';
		}
		if ($canwrite) {
			print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'?search_batch='.((int) $search_batch).'">';
			print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="set_schedule">';
			print '<tr><td>Date d\'application</td><td><input type="date" name="effective_date" value="'.dol_escape_htmltag($effval).'" class="width150"></td></tr>';
			print '<tr><td>Projection automatique</td><td><label><input type="checkbox" name="auto_apply" value="1"'.($bobj->auto_apply ? ' checked' : '').'> appliquer automatiquement le jour de la date d\'application (lignes rapprochées, retouches manuelles protégées)</label></td></tr>';
			print '<tr><td colspan="2" class="center"><input type="submit" class="button" value="Enregistrer la programmation"> <span class="opacitymedium small">re-programmer réarme l\'auto-application</span></td></tr>';
			print '</form>';
		}
		print '</table></div><br><br>';
	}
}

// ---------------------------------------------------------------------------
// Journal des modifications de prix
// ---------------------------------------------------------------------------
$sqlwhere = " WHERE 1=1";
if ($search_batch > 0) {
	$sqlwhere .= " AND j.fk_batch = ".((int) $search_batch);
}
if ($search_source) {
	$sqlwhere .= " AND j.source_type = '".$db->escape($search_source)."'";
}
if ($search_ref) {
	$sqlwhere .= " AND j.ref_fourn LIKE '%".$db->escape($db->escapeforlike($search_ref))."%'";
}

$nbtotal = 0;
$rcnt = $db->query("SELECT COUNT(*) nb FROM ".$P."mmifp_price_application j".$sqlwhere);
if ($rcnt && ($o = $db->fetch_object($rcnt))) {
	$nbtotal = (int) $o->nb;
}

$sql = "SELECT j.rowid, j.datec, j.fk_product, j.ref_fourn, j.source_type, j.source_label,
	j.old_price_ht, j.new_price_ht, j.delta_pct, j.valid_year,
	p.ref pref, p.label plabel, u.lastname, u.firstname
	FROM ".$P."mmifp_price_application j
	LEFT JOIN ".$P."product p ON p.rowid = j.fk_product
	LEFT JOIN ".$P."user u ON u.rowid = j.fk_user".$sqlwhere."
	ORDER BY j.rowid DESC";
$sql .= $db->plimit($limit, $offset);
$resql = $db->query($sql);

$param = '&search_batch='.((int) $search_batch).'&search_source='.urlencode($search_source).'&search_ref='.urlencode($search_ref);
print_barre_liste('Modifications de prix tracées', $page, $_SERVER['PHP_SELF'], $param, '', '', '', $nbtotal, $nbtotal, 'generic', 0, '', '', $limit);

print '<form method="GET" action="'.$_SERVER['PHP_SELF'].'"><input type="hidden" name="search_batch" value="'.((int) $search_batch).'">';
print '<div class="div-table-responsive"><table class="liste centpercent">';
print '<tr class="liste_titre">';
print '<td>'.$form->selectarray('search_source', $sourceoptions, $search_source, 1, 0, 0, '', 0, 0, 0, '', 'maxwidth150').'</td>';
print '<td><input type="text" class="flat maxwidth100" name="search_ref" value="'.dol_escape_htmltag($search_ref).'" placeholder="Réf. fourn."></td>';
print '<td colspan="5" class="right"><button type="submit" class="button button-search"><span class="fa fa-search"></span></button></td>';
print '</tr>';
print '<tr class="liste_titre"><th>Date</th><th>Produit</th><th>Qualification</th><th class="right">Ancien HT</th><th class="right">Nouveau HT</th><th class="right">Δ %</th><th>Réf. fourn.</th></tr>';
$i = 0;
while ($resql && ($o = $db->fetch_object($resql))) {
	$i++;
	$prodlink = $o->fk_product
		? '<a href="'.dol_buildpath('/product/card.php', 1).'?id='.((int) $o->fk_product).'">'.dol_escape_htmltag($o->pref ? $o->pref : ('#'.$o->fk_product)).'</a>'
		: '—';
	$delta = is_null($o->delta_pct) ? '' : ($o->delta_pct > 0 ? '+' : '').price($o->delta_pct, 0, '', 0, 0, 2).' %';
	$deltacls = (!is_null($o->delta_pct) && $o->delta_pct > 0) ? ' style="color:#c0392b;"' : ((!is_null($o->delta_pct) && $o->delta_pct < 0) ? ' style="color:#27ae60;"' : '');
	print '<tr class="oddeven">';
	print '<td class="nowrap">'.dol_print_date($db->jdate($o->datec), 'dayhour').'</td>';
	print '<td class="tdoverflowmax200" title="'.dol_escape_htmltag($o->plabel).'">'.$prodlink.'</td>';
	print '<td class="tdoverflowmax300" title="'.dol_escape_htmltag($o->source_label).'">'.dol_escape_htmltag($o->source_label).'</td>';
	print '<td class="right">'.(is_null($o->old_price_ht) ? '<span class="opacitymedium">—</span>' : price($o->old_price_ht)).'</td>';
	print '<td class="right"><strong>'.price($o->new_price_ht).'</strong></td>';
	print '<td class="right"'.$deltacls.'>'.$delta.'</td>';
	print '<td>'.dol_escape_htmltag($o->ref_fourn).'</td>';
	print '</tr>';
}
if (!$i) {
	print '<tr><td colspan="7" class="opacitymedium center">Aucune modification de prix tracée'.($search_batch ? ' pour ce lot' : '').'.</td></tr>';
}
print '</table></div></form>';

llxFooter();
$db->close();
