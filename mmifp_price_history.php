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
 * \file    mmifp_price_history.php
 * \ingroup mmifournisseurprice
 * \brief   Historique & rollback des applications de tarif (R1).
 *
 * Trois surfaces :
 *   1. Vue synthetique : un lot appliqué = une ligne (appliquées / annulées, statut, Δ moyen).
 *   2. Vue détaillée par fournisseur / par lot : la pile par ligne tarif (APPLY/ROLLBACK).
 *   3. Historique des annulations (runs de rollback de masse).
 *
 * Le rollback (annulation) est gere ICI. La RE-APPLICATION renvoie vers le journal
 * (mmifp_price_journal.php) : chaine d'application unique, deja gardee par H2 (pipeline).
 */

// B1 : force le controle CSRF meme si l'instance ne l'impose pas.
if (!defined('CSRFCHECK_WITH_TOKEN')) {
	define('CSRFCHECK_WITH_TOKEN', '1');
}
require_once 'main_load.inc.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/custom/mmifournisseurprice/class/mmifp_rollback.class.php';

$langs->loadLangs(array('main', 'companies', 'products'));

if (!$user->hasRight('mmifournisseurprice', 'ingest', 'read')) {
	accessforbidden();
}
$canwrite = $user->hasRight('mmifournisseurprice', 'ingest', 'write');

$form = new Form($db);
$P = MAIN_DB_PREFIX;
$action = GETPOST('action', 'aZ09');
$socid  = GETPOST('socid', 'int');
$detail_batch = GETPOST('detail_batch', 'int');

$journalurl = dol_buildpath('/custom/mmifournisseurprice/mmifp_price_journal.php', 1);

// ---------------------------------------------------------------------------
// Actions (POST, CSRF, droit d'ecriture)
// ---------------------------------------------------------------------------

// Annulation d'un lot entier (rollback de masse, LIFO, refus en bloc si bloque).
if ($action == 'rollback_batch' && $canwrite) {
	$bid = GETPOST('fk_batch', 'int');
	if ($bid > 0) {
		@set_time_limit(0);
		$r = MMIFP_Rollback::rollbackBatch($db, $user, $conf, $bid);
		if ($r['status'] === 'blocked') {
			$bb = !empty($r['blocking_batches']) ? implode(', #', $r['blocking_batches']) : '';
			setEventMessages('Annulation refusée : '.count($r['blocked']).' ligne(s) du lot #'.$bid
				.' ont reçu un lot plus récent par-dessus'.($bb ? ' (lot #'.$bb.')' : '')
				.'. Annulez d\'abord le lot le plus récent (ordre LIFO). Rien n\'a été modifié.', null, 'errors');
		} else {
			$msg = 'Lot #'.$bid.' : '.$r['reverted'].' ligne(s) annulée(s)'
				.($r['protected'] ? ' (dont '.$r['protected'].' avec PV retouché protégé)' : '')
				.', '.$r['errors'].' erreur(s). Run d\'annulation #'.$r['group'].'.';
			if (!empty($r['samples'])) {
				$msg .= ' — '.implode(' ; ', array_slice($r['samples'], 0, 3));
			}
			setEventMessages($msg, null, $r['errors'] ? 'warnings' : 'mesgs');
		}
	}
}

// Annulation d'une seule ligne (tete de pile).
if ($action == 'rollback_line' && $canwrite) {
	$aid = GETPOST('application_id', 'int');
	if ($aid > 0) {
		$r = MMIFP_Rollback::rollbackLine($db, $user, $conf, $aid, null);
		if ($r['status'] === 'reverted' || $r['status'] === 'protected') {
			$m = 'Application #'.$aid.' annulée (achat restauré'
				.($r['sell_restored'] ? ' + prix de vente restauré' : '').').';
			if (!empty($r['warnings'])) {
				$m .= ' ⚠ '.implode(' ', $r['warnings']);
			}
			setEventMessages($m, null, 'mesgs');
		} elseif ($r['status'] === 'blocked') {
			setEventMessages('Annulation refusée (ordre LIFO) : '.$r['error'], null, 'errors');
		} else {
			setEventMessages('Échec de l\'annulation : '.$r['error'], null, 'errors');
		}
	}
}

llxHeader('', 'Historique & rollback des tarifs');

$titlebuttons = '<a class="button" href="'.dol_buildpath('/custom/mmifournisseurprice/mmifp_overview.php', 1).'">← Pilotage</a>';
print load_fiche_titre('Historique & rollback des applications de tarif', $titlebuttons, 'object_product');

print '<div class="opacitymedium" style="margin-bottom:10px;">Annuler l\'application d\'un tarif restaure '
	.'le prix d\'achat <strong>et</strong> le prix de vente à l\'identique. On n\'annule que la dernière '
	.'application d\'une ligne (ordre LIFO) : si une grille plus récente a été posée par-dessus, l\'annuler '
	.'d\'abord. La ré-application se fait depuis le journal (chaîne gardée).</div>';

// Filtre fournisseur
print '<form method="GET" action="'.$_SERVER['PHP_SELF'].'" class="inline-block">';
print 'Fournisseur '.$form->select_company($socid, 'socid', 's.client IN (0,1,2,3) OR s.fournisseur=1', 'Tous', 0, 0, array(), 0, 'maxwidth300');
print ' <button type="submit" class="button button-search">Filtrer</button>';
print '</form><br><br>';

$socfilter = $socid > 0 ? ' AND b.fk_soc = '.((int) $socid) : '';

// ---------------------------------------------------------------------------
// Bloc 1 — Vue synthetique : un lot appliqué = une ligne
// ---------------------------------------------------------------------------
print load_fiche_titre('Lots appliqués', '', '');
print '<div class="div-table-responsive"><table class="liste centpercent">';
print '<tr class="liste_titre">';
print '<th>Lot</th><th>Fournisseur</th><th>Grille</th><th>Dernière appli.</th>';
print '<th class="right" title="lignes encore appliquées">Actives</th>';
print '<th class="right" title="lignes annulées">Annulées</th>';
print '<th class="right" title="dont impact prix de vente">PV</th>';
print '<th class="right">Δ moyen</th><th>Statut</th><th></th>';
print '</tr>';

$sqlA = "SELECT j.fk_batch, b.grid_label, b.fk_soc, s.nom,
	SUM(j.entry_type='APPLY') nb_apply,
	SUM(j.entry_type='APPLY' AND j.status='APPLIED') nb_active,
	SUM(j.entry_type='APPLY' AND j.status='REVERTED') nb_reverted,
	SUM(j.entry_type='APPLY' AND j.status='APPLIED' AND j.sell_changed=1) nb_sell,
	MAX(CASE WHEN j.entry_type='APPLY' THEN j.datec END) last_apply,
	AVG(CASE WHEN j.entry_type='APPLY' AND j.status='APPLIED' THEN j.delta_pct END) avg_delta
	FROM ".$P."mmifp_price_application j
	JOIN ".$P."mmifp_crawl_batch b ON b.rowid = j.fk_batch
	LEFT JOIN ".$P."societe s ON s.rowid = b.fk_soc
	WHERE j.fk_batch IS NOT NULL".$socfilter."
	GROUP BY j.fk_batch, b.grid_label, b.fk_soc, s.nom
	HAVING nb_apply > 0
	ORDER BY last_apply DESC";
$resA = $db->query($sqlA);
$nA = 0;
while ($resA && ($o = $db->fetch_object($resA))) {
	$nA++;
	$active = (int) $o->nb_active;
	$reverted = (int) $o->nb_reverted;
	if ($active == 0 && $reverted > 0) {
		$statut = '<span class="badge badge-status8 badge-status">annulé</span>';
	} elseif ($active > 0 && $reverted > 0) {
		$statut = '<span class="badge badge-status1 badge-status">partiellement annulé</span>';
	} else {
		$statut = '<span class="badge badge-status4 badge-status">appliqué</span>';
	}
	$avg = is_null($o->avg_delta) ? '' : (($o->avg_delta > 0 ? '+' : '').price($o->avg_delta, 0, '', 0, 0, 1).' %');
	$avgcls = (!is_null($o->avg_delta) && $o->avg_delta > 0) ? ' style="color:#c0392b;"' : ((!is_null($o->avg_delta) && $o->avg_delta < 0) ? ' style="color:#27ae60;"' : '');

	print '<tr class="oddeven">';
	print '<td><a href="'.$_SERVER['PHP_SELF'].'?detail_batch='.((int) $o->fk_batch).($socid ? '&socid='.((int) $socid) : '').'">#'.((int) $o->fk_batch).'</a></td>';
	print '<td>'.dol_escape_htmltag($o->nom ? $o->nom : ('#'.$o->fk_soc)).'</td>';
	print '<td class="tdoverflowmax200" title="'.dol_escape_htmltag($o->grid_label).'">'.dol_escape_htmltag($o->grid_label).'</td>';
	print '<td class="nowrap">'.dol_print_date($db->jdate($o->last_apply), 'dayhour').'</td>';
	print '<td class="right"><strong>'.$active.'</strong></td>';
	print '<td class="right">'.($reverted ? '<span style="color:#c0392b;">'.$reverted.'</span>' : '<span class="opacitymedium">0</span>').'</td>';
	print '<td class="right">'.((int) $o->nb_sell ?: '<span class="opacitymedium">0</span>').'</td>';
	print '<td class="right"'.$avgcls.'>'.$avg.'</td>';
	print '<td>'.$statut.'</td>';
	print '<td class="right nowrap">';
	print '<a class="button small" href="'.$_SERVER['PHP_SELF'].'?detail_batch='.((int) $o->fk_batch).($socid ? '&socid='.((int) $socid) : '').'">Détail</a> ';
	if ($canwrite && $active > 0) {
		print '<form method="POST" action="'.$_SERVER['PHP_SELF'].($socid ? '?socid='.((int) $socid) : '').'" class="inline-block">';
		print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="rollback_batch">';
		print '<input type="hidden" name="fk_batch" value="'.((int) $o->fk_batch).'">';
		print '<button type="submit" class="button small button-cancel" onclick="return confirm(\'Annuler l\\\'application du lot #'.((int) $o->fk_batch).' sur '.$active.' ligne(s) ? Le prix d\\\'achat et le prix de vente seront restaurés à l\\\'identique.\');">Annuler le lot</button>';
		print '</form> ';
	}
	print '<a class="button small" href="'.$journalurl.'?search_batch='.((int) $o->fk_batch).'" title="Ré-appliquer via le journal (chaîne gardée)">Ré-appliquer</a>';
	print '</td>';
	print '</tr>';
}
if (!$nA) {
	print '<tr><td colspan="10" class="opacitymedium center">Aucune application de tarif'.($socid ? ' pour ce fournisseur' : '').'.</td></tr>';
}
print '</table></div><br>';

// ---------------------------------------------------------------------------
// Bloc 2 — Detail par lot : la pile par ligne tarif
// ---------------------------------------------------------------------------
if ($detail_batch > 0) {
	$bo = null;
	$rbo = $db->query("SELECT b.grid_label, b.fk_soc, s.nom FROM ".$P."mmifp_crawl_batch b
		LEFT JOIN ".$P."societe s ON s.rowid = b.fk_soc WHERE b.rowid = ".((int) $detail_batch));
	if ($rbo) {
		$bo = $db->fetch_object($rbo);
	}
	print load_fiche_titre('Détail du lot #'.((int) $detail_batch).($bo ? ' — '.dol_escape_htmltag($bo->nom).' — '.dol_escape_htmltag($bo->grid_label) : ''), '', '');

	// Regroupement par LIGNE LOGIQUE (produit, fournisseur, ref) : le rowid de la ligne
	// tarif n'est pas stable (update_buyprice le realloue), le triplet l'est.
	$sqlD = "SELECT j.*, p.ref pref, p.label plabel
		FROM ".$P."mmifp_price_application j
		LEFT JOIN ".$P."product p ON p.rowid = j.fk_product
		WHERE j.fk_batch = ".((int) $detail_batch)."
		ORDER BY j.fk_product, j.ref_fourn, j.rowid";
	$resD = $db->query($sqlD);
	$byLine = array();
	while ($resD && ($o = $db->fetch_object($resD))) {
		$key = ((int) $o->fk_product).'|'.((int) $o->fk_soc).'|'.$o->ref_fourn;
		if (!isset($byLine[$key])) {
			$byLine[$key] = array();
		}
		$byLine[$key][] = $o;
	}

	print '<div class="div-table-responsive"><table class="liste centpercent">';
	print '<tr class="liste_titre"><th>Produit</th><th>Réf. fourn.</th><th>Événement</th><th>Qualification</th>';
	print '<th class="right">Achat HT</th><th class="right">Vente HT</th><th>Date</th><th></th></tr>';
	$nD = 0;
	foreach ($byLine as $pfp => $rows) {
		// Tete = derniere APPLY encore APPLIED de cette pile.
		$headId = 0;
		foreach ($rows as $rr) {
			if ($rr->entry_type === 'APPLY' && $rr->status === 'APPLIED') {
				$headId = (int) $rr->rowid;
			}
		}
		foreach ($rows as $rr) {
			$nD++;
			$isRollback = ($rr->entry_type === 'ROLLBACK');
			$reverted = ($rr->status === 'REVERTED');
			$rowstyle = $isRollback ? ' style="background:#f6f0ff;"' : ($reverted ? ' style="opacity:0.55;"' : '');
			$prodlink = $rr->fk_product
				? '<a href="'.dol_buildpath('/product/card.php', 1).'?id='.((int) $rr->fk_product).'">'.dol_escape_htmltag($rr->pref ? $rr->pref : ('#'.$rr->fk_product)).'</a>'
				: '—';
			$evt = $isRollback
				? '<span class="badge badge-status8 badge-status">↩ annulation</span>'
				: ($reverted ? '<span class="badge badge-status badge-status0">application (annulée)</span>' : '<span class="badge badge-status4 badge-status">application</span>');
			$buy = (is_null($rr->old_price_ht) ? '<span class="opacitymedium">∅</span>' : price($rr->old_price_ht)).' → <strong>'.price($rr->new_price_ht).'</strong>';
			$sell = ((int) $rr->sell_changed === 1)
				? ((is_null($rr->old_sell_ht) ? '∅' : price($rr->old_sell_ht)).' → '.(is_null($rr->new_sell_ht) ? '∅' : price($rr->new_sell_ht)))
				: '<span class="opacitymedium">—</span>';

			print '<tr class="oddeven"'.$rowstyle.'>';
			print '<td class="tdoverflowmax200" title="'.dol_escape_htmltag($rr->plabel).'">'.$prodlink.'</td>';
			print '<td>'.dol_escape_htmltag($rr->ref_fourn).'</td>';
			print '<td>'.$evt.'</td>';
			print '<td class="tdoverflowmax300" title="'.dol_escape_htmltag($rr->source_label).'">'.dol_escape_htmltag($rr->source_label).'</td>';
			print '<td class="right nowrap">'.$buy.'</td>';
			print '<td class="right nowrap">'.$sell.'</td>';
			print '<td class="nowrap">'.dol_print_date($db->jdate($rr->datec), 'dayhour').'</td>';
			print '<td class="right">';
			if ($canwrite && !$isRollback && !$reverted && (int) $rr->rowid === $headId) {
				print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'?detail_batch='.((int) $detail_batch).($socid ? '&socid='.((int) $socid) : '').'" class="inline-block">';
				print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="rollback_line">';
				print '<input type="hidden" name="application_id" value="'.((int) $rr->rowid).'">';
				print '<button type="submit" class="button small button-cancel" onclick="return confirm(\'Annuler cette application (ligne) ? Achat et vente restaurés à l\\\'identique.\');">Annuler</button>';
				print '</form>';
			} elseif (!$isRollback && !$reverted && (int) $rr->rowid !== $headId && $headId > 0) {
				print '<span class="opacitymedium small" title="une application plus récente est au-dessus">verrouillé (LIFO)</span>';
			}
			print '</td>';
			print '</tr>';
		}
	}
	if (!$nD) {
		print '<tr><td colspan="8" class="opacitymedium center">Aucun mouvement pour ce lot.</td></tr>';
	}
	print '</table></div><br>';
}

// ---------------------------------------------------------------------------
// Bloc 3 — Historique des annulations de masse (runs)
// ---------------------------------------------------------------------------
print load_fiche_titre('Historique des annulations', '', '');
print '<div class="div-table-responsive"><table class="liste centpercent">';
print '<tr class="liste_titre"><th>Run</th><th>Date</th><th>Par</th><th class="right">Lignes</th><th>Lot(s) concerné(s)</th></tr>';
$sqlR = "SELECT j.fk_rollback_group grp, MIN(j.datec) dt, COUNT(*) nb,
	GROUP_CONCAT(DISTINCT j.fk_batch ORDER BY j.fk_batch) batches,
	MAX(j.fk_user) usr, MAX(u.lastname) lastname, MAX(u.firstname) firstname
	FROM ".$P."mmifp_price_application j
	LEFT JOIN ".$P."user u ON u.rowid = j.fk_user
	WHERE j.entry_type = 'ROLLBACK' AND j.fk_rollback_group IS NOT NULL AND j.fk_rollback_group > 0
	GROUP BY j.fk_rollback_group
	ORDER BY j.fk_rollback_group DESC ".$db->plimit(30, 0);
$resR = $db->query($sqlR);
$nR = 0;
while ($resR && ($o = $db->fetch_object($resR))) {
	$nR++;
	$who = trim(($o->firstname ? $o->firstname.' ' : '').$o->lastname);
	print '<tr class="oddeven">';
	print '<td>#'.((int) $o->grp).'</td>';
	print '<td class="nowrap">'.dol_print_date($db->jdate($o->dt), 'dayhour').'</td>';
	print '<td>'.dol_escape_htmltag($who ? $who : ('user #'.$o->usr)).'</td>';
	print '<td class="right">'.((int) $o->nb).'</td>';
	print '<td>#'.dol_escape_htmltag(str_replace(',', ', #', (string) $o->batches)).'</td>';
	print '</tr>';
}
if (!$nR) {
	print '<tr><td colspan="5" class="opacitymedium center">Aucune annulation de masse enregistrée.</td></tr>';
}
print '</table></div>';

llxFooter();
$db->close();
