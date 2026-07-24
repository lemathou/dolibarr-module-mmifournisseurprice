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
 * \file    mmifp_hike_admin.php
 * \ingroup mmifournisseurprice
 * \brief   Administration des regles de hausse tarifaire fournisseur (RM1800).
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

$socid = GETPOST('socid', 'int');
$year  = GETPOST('year', 'int') ? GETPOST('year', 'int') : (int) dol_print_date(dol_now(), '%Y');
$batchid = GETPOST('batchid', 'int');

$scopeTypes = array('DEFAULT' => 'Défaut (tout)', 'GAMME' => 'Gamme', 'FAMILLE' => 'Famille');

// Fournisseurs presents (table hausse ou famille)
$socoptions = array();
$rs = $db->query("SELECT DISTINCT x.fk_soc, s.nom FROM (
		SELECT fk_soc FROM ".$P."mmifp_supplier_hike
		UNION SELECT fk_soc FROM ".$P."mmifp_supplier_famille) x
	LEFT JOIN ".$P."societe s ON s.rowid = x.fk_soc ORDER BY s.nom");
while ($rs && ($o = $db->fetch_object($rs))) {
	$socoptions[$o->fk_soc] = $o->nom;
}
if (empty($socid) && $socoptions) {
	$socid = array_key_first($socoptions);
}

$supplier_code = '';
$rsc = $db->query("SELECT supplier_code FROM ".$P."mmifp_supplier_hike WHERE fk_soc = ".((int) $socid)." AND supplier_code <> '' LIMIT 1");
if ($rsc && ($oc = $db->fetch_object($rsc))) {
	$supplier_code = $oc->supplier_code;
}

// --- Enregistrement (maj + suppression + ajout) ---
if ($action == 'save' && $canwrite) {
	$pct    = GETPOST('hike_pct', 'array');
	$stype  = GETPOST('scope_type', 'array');
	$sval   = GETPOST('scope_value', 'array');
	$edate  = GETPOST('effective_date', 'array');
	$label  = GETPOST('label', 'array');
	$delete = GETPOST('delete', 'array');
	$nbu = 0; $nbd = 0;
	$db->begin();
	foreach ($pct as $rowid => $v) {
		$rowid = (int) $rowid;
		if (!empty($delete[$rowid])) {
			// B2 (RM1800) : contraint la suppression au fournisseur affiche et a l'entite
			// courante. Un rowid appartenant a un autre fournisseur/entite est un no-op.
			$db->query("DELETE FROM ".$P."mmifp_supplier_hike WHERE rowid = ".$rowid
				." AND fk_soc = ".((int) $socid)." AND entity = ".((int) $conf->entity));
			$nbd++;
			continue;
		}
		$st = isset($stype[$rowid]) && isset($scopeTypes[$stype[$rowid]]) ? $stype[$rowid] : 'DEFAULT';
		$sv = ($st === 'DEFAULT') ? '' : trim(isset($sval[$rowid]) ? $sval[$rowid] : '');
		$hp = trim(str_replace(',', '.', $v));
		if ($hp === '' || !is_numeric($hp)) {
			$hp = 0;
		}
		$ed = isset($edate[$rowid]) ? trim($edate[$rowid]) : '';
		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ed)) {
			continue; // date invalide -> on saute
		}
		$lb = isset($label[$rowid]) ? trim($label[$rowid]) : '';
		// B2 (RM1800) : maj contrainte au fournisseur affiche et a l'entite courante.
		$sql = "UPDATE ".$P."mmifp_supplier_hike SET scope_type='".$db->escape($st)."',
			scope_value='".$db->escape($sv)."', hike_pct=".((float) $hp).",
			effective_date='".$db->escape($ed)."', label=".($lb === '' ? 'NULL' : "'".$db->escape($lb)."'").",
			tms=CURRENT_TIMESTAMP WHERE rowid=".$rowid
			." AND fk_soc = ".((int) $socid)." AND entity = ".((int) $conf->entity);
		if ($db->query($sql)) {
			$nbu++;
		}
	}
	// Nouvelle regle
	$nst = GETPOST('new_scope_type', 'aZ09');
	$nsv = GETPOST('new_scope_value', 'alpha');
	$nhp = trim(str_replace(',', '.', GETPOST('new_hike_pct', 'alpha')));
	$ned = GETPOST('new_effective_date', 'alpha');
	$nlb = GETPOST('new_label', 'restricthtml');
	if ($nhp !== '' && is_numeric($nhp) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $ned) && isset($scopeTypes[$nst])) {
		$nsv = ($nst === 'DEFAULT') ? '' : trim($nsv);
		$ins = "INSERT INTO ".$P."mmifp_supplier_hike
			(entity, datec, fk_soc, supplier_code, effective_date, scope_type, scope_value, hike_pct, label, source_file)
			VALUES (".((int) $conf->entity).", '".$db->idate(dol_now())."', ".((int) $socid).",
			'".$db->escape($supplier_code)."', '".$db->escape($ned)."', '".$db->escape($nst)."',
			'".$db->escape($nsv)."', ".((float) $nhp).", ".($nlb === '' ? 'NULL' : "'".$db->escape($nlb)."'").", '(saisie admin)')
			ON DUPLICATE KEY UPDATE hike_pct=VALUES(hike_pct), label=VALUES(label), tms=CURRENT_TIMESTAMP";
		if ($db->query($ins)) {
			$nbu++;
		} else {
			setEventMessages('Ajout impossible : '.$db->lasterror(), null, 'errors');
		}
	}
	$db->commit();
	setEventMessages($nbu.' règle(s) enregistrée(s), '.$nbd.' supprimée(s).', null, 'mesgs');
}

// --- Recalcul d'un lot ---
if ($action == 'recalc' && $canwrite && $batchid > 0) {
	$r = MMIFP_Pricing::applyToBatch($db, $batchid, $year, true);
	if ($r['ok']) {
		$parts = array();
		foreach ($r['hike'] as $h) {
			$parts[] = '+'.rtrim(rtrim((string) $h['pct'], '0'), '.').'% ('.$h['n'].')';
		}
		setEventMessages('Lot #'.$batchid.' recalculé. Hausses : '.($parts ? implode(', ', $parts) : 'aucune').'.', null, 'mesgs');
	} else {
		setEventMessages('Echec du recalcul : '.$r['error'], null, 'errors');
	}
}

// --- Chargement des regles ---
// B3 (RM1800) : la liste filtre l'entite, comme la contrainte d'ecriture -> ce qui est
// affiche est exactement ce qui est modifiable.
$sql = "SELECT rowid, effective_date, scope_type, scope_value, hike_pct, label
	FROM ".$P."mmifp_supplier_hike WHERE fk_soc = ".((int) $socid)."
	AND entity IN (".getEntity('societe').")
	ORDER BY effective_date DESC, FIELD(scope_type,'FAMILLE','GAMME','DEFAULT'), scope_value";
$resql = $db->query($sql);

$batchoptions = array();
$rb = $db->query("SELECT b.rowid, b.datec, s.nom FROM ".$P."mmifp_crawl_batch b
	LEFT JOIN ".$P."societe s ON s.rowid = b.fk_soc WHERE b.fk_soc = ".((int) $socid)." ORDER BY b.rowid DESC");
while ($rb && ($o = $db->fetch_object($rb))) {
	$batchoptions[$o->rowid] = '#'.$o->rowid.' '.$o->nom.' ('.dol_print_date($db->jdate($o->datec), 'day').')';
}

llxHeader('', 'Hausses tarifaires fournisseur');
print load_fiche_titre('Hausses tarifaires fournisseur', '', 'object_product');
print '<span class="opacitymedium">Une règle = un taux % à une date d\'effet sur un périmètre. Résolution la plus spécifique d\'abord : Famille > Gamme > Défaut. Le net après hausse = net × (1 + taux).</span><br><br>';

print '<form method="GET" action="'.$_SERVER['PHP_SELF'].'">';
print 'Fournisseur '.$form->selectarray('socid', $socoptions, $socid, 0, 0, 0, '', 0, 0, 0, '', 'maxwidth300');
print ' &nbsp; <button type="submit" class="button button-search">Afficher</button>';
print '</form><br>';

print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'?socid='.((int) $socid).'">';
print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="save">';
print '<div class="div-table-responsive"><table class="liste centpercent">';
print '<tr class="liste_titre"><th>Date d\'effet</th><th>Périmètre</th><th>Code (gamme/famille)</th><th class="right">Taux %</th><th>Libellé</th>'.($canwrite ? '<th class="center">Suppr.</th>' : '').'</tr>';
$i = 0;
while ($resql && ($o = $db->fetch_object($resql))) {
	$i++;
	$id = (int) $o->rowid;
	$pctval = rtrim(rtrim(number_format((float) $o->hike_pct, 4, '.', ''), '0'), '.');
	print '<tr class="oddeven">';
	if ($canwrite) {
		print '<td><input type="text" name="effective_date['.$id.']" value="'.dol_escape_htmltag($o->effective_date).'" class="width75"></td>';
		print '<td>'.$form->selectarray('scope_type['.$id.']', $scopeTypes, $o->scope_type, 0).'</td>';
		print '<td><input type="text" name="scope_value['.$id.']" value="'.dol_escape_htmltag($o->scope_value).'" class="width75"></td>';
		print '<td class="right"><input type="text" name="hike_pct['.$id.']" value="'.dol_escape_htmltag($pctval).'" class="width50 right"></td>';
		print '<td><input type="text" name="label['.$id.']" value="'.dol_escape_htmltag($o->label).'" class="quatrevingtpercent"></td>';
		print '<td class="center"><input type="checkbox" name="delete['.$id.']" value="1"></td>';
	} else {
		print '<td>'.dol_escape_htmltag($o->effective_date).'</td><td>'.dol_escape_htmltag($scopeTypes[$o->scope_type]).'</td>';
		print '<td>'.dol_escape_htmltag($o->scope_value).'</td><td class="right">'.$pctval.'</td><td>'.dol_escape_htmltag($o->label).'</td>';
	}
	print '</tr>';
}
if (!$i) {
	print '<tr><td colspan="6" class="opacitymedium center">Aucune règle pour ce fournisseur.</td></tr>';
}
// Ligne d'ajout
if ($canwrite) {
	print '<tr class="liste_titre"><td colspan="6">Ajouter une règle</td></tr>';
	print '<tr><td><input type="text" name="new_effective_date" value="'.dol_escape_htmltag(dol_print_date(dol_now(), '%Y-%m-%d')).'" class="width75"></td>';
	print '<td>'.$form->selectarray('new_scope_type', $scopeTypes, 'FAMILLE', 0).'</td>';
	print '<td><input type="text" name="new_scope_value" value="" class="width75" placeholder="ex: CN05C"></td>';
	print '<td class="right"><input type="text" name="new_hike_pct" value="" class="width50 right"></td>';
	print '<td><input type="text" name="new_label" value="" class="quatrevingtpercent" placeholder="libellé"></td><td></td></tr>';
}
print '</table></div>';
if ($canwrite) {
	print '<br><div class="center"><input type="submit" class="button" value="Enregistrer les hausses"></div>';
}
print '</form>';

if ($canwrite && $batchoptions) {
	print '<br><div class="div-table-responsive-no-min"><table class="border centpercent"><tr class="liste_titre"><td colspan="2">Répercuter sur un lot ingéré</td></tr>';
	print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'?socid='.((int) $socid).'">';
	print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="recalc">';
	print '<tr><td class="titlefield">Lot</td><td>'.$form->selectarray('batchid', $batchoptions, $batchid, 1).'</td></tr>';
	print '<tr><td colspan="2" class="center"><input type="submit" class="button" value="Recalculer les prix de ce lot"></td></tr>';
	print '</form></table></div>';
}

llxFooter();
$db->close();
