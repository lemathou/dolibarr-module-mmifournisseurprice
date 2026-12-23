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
 * \file    mmifp_margin_admin.php
 * \ingroup mmifournisseurprice
 * \brief   Administration des regles de marge (coef de vente par categorie) (RM1800).
 */

// B1 (RM1800) : force le controle de jeton CSRF meme si MAIN_SECURITY_CSRF_WITH_TOKEN=0 cote
// instance. Des lors, toute requete portant 'action'/'massaction' (POST ou GET) exige un jeton
// valide (voir main.inc.php:553 et 584). Les formulaires du module emettent deja newToken().
if (!defined('CSRFCHECK_WITH_TOKEN')) {
	define('CSRFCHECK_WITH_TOKEN', '1');
}
require_once 'main_load.inc.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';

$langs->loadLangs(array('main', 'products', 'categories'));

if (!$user->hasRight('mmifournisseurprice', 'ingest', 'read')) {
	accessforbidden();
}
$canwrite = $user->hasRight('mmifournisseurprice', 'ingest', 'write');

$form = new Form($db);
$action = GETPOST('action', 'aZ09');
$P = MAIN_DB_PREFIX;
$roundopts = array('90' => '.90', '99' => '.99', '95' => '.95', 'none' => 'aucun');

// --- Enregistrement ---
if ($action == 'save' && $canwrite) {
	$coefs  = GETPOST('coef', 'array');
	$rounds = GETPOST('rounding', 'array');
	$labels = GETPOST('catlabel', 'array');
	$now = $db->idate(dol_now());
	$nb = 0;
	$db->begin();
	foreach ($coefs as $fk_cat => $val) {
		$fk_cat = (int) $fk_cat;
		$val = trim(str_replace(',', '.', $val));
		$round = (isset($rounds[$fk_cat]) && isset($roundopts[$rounds[$fk_cat]])) ? $rounds[$fk_cat] : '90';
		$label = isset($labels[$fk_cat]) ? trim($labels[$fk_cat]) : '';
		// coef vide sur une categorie (>0) = pas de regle (retour au defaut)
		if ($val === '' || !is_numeric($val) || (float) $val <= 0) {
			if ($fk_cat > 0) {
				$db->query("DELETE FROM ".$P."mmifp_margin_rule WHERE entity=".((int) $conf->entity)." AND fk_categorie=".$fk_cat);
			}
			continue;
		}
		$sql = "INSERT INTO ".$P."mmifp_margin_rule (entity, datec, fk_categorie, label, coef, rounding)
			VALUES (".((int) $conf->entity).", '".$now."', ".$fk_cat.",
			".($label === '' ? 'NULL' : "'".$db->escape($label)."'").", ".((float) $val).", '".$db->escape($round)."')
			ON DUPLICATE KEY UPDATE coef=VALUES(coef), rounding=VALUES(rounding), label=VALUES(label), tms=CURRENT_TIMESTAMP";
		if ($db->query($sql)) {
			$nb++;
		}
	}
	$db->commit();
	setEventMessages($nb.' règle(s) de marge enregistrée(s).', null, 'mesgs');
}

// Regle par defaut (toujours presente)
$defcoef = ''; $defround = '90';
$rd = $db->query("SELECT coef, rounding FROM ".$P."mmifp_margin_rule WHERE entity=".((int) $conf->entity)." AND fk_categorie=0");
if ($rd && ($o = $db->fetch_object($rd))) {
	$defcoef = rtrim(rtrim(number_format((float) $o->coef, 4, '.', ''), '0'), '.');
	$defround = $o->rounding;
}

// Filtres : rubrique (libelle categorie) + fournisseur (categories contenant au
// moins un produit de ce fournisseur). La page de marge n'a pas d'axe fournisseur
// natif (regles par categorie) : le filtre fournisseur restreint la liste affichee.
$search_categ = GETPOST('search_categ', 'alpha');
$search_socid = GETPOST('search_socid', 'int');

$socoptions = array();
$rso = $db->query("SELECT DISTINCT s.rowid, s.nom FROM ".$P."societe s
	JOIN ".$P."product_fournisseur_price pfp ON pfp.fk_soc = s.rowid
	WHERE s.entity IN (".getEntity('societe').") ORDER BY s.nom");
while ($rso && ($o = $db->fetch_object($rso))) {
	$socoptions[$o->rowid] = $o->nom;
}

$catwhere = " WHERE c.type=0";
if ($search_categ !== '') {
	$catwhere .= " AND c.label LIKE '%".$db->escape($db->escapeforlike($search_categ))."%'";
}
if ($search_socid > 0) {
	$catwhere .= " AND EXISTS (SELECT 1 FROM ".$P."categorie_product cp2
		JOIN ".$P."product_fournisseur_price pfp ON pfp.fk_product = cp2.fk_product
		WHERE cp2.fk_categorie = c.rowid AND pfp.fk_soc = ".((int) $search_socid).")";
}

// Categories produit + coef eventuel
$cats = array();
$rc = $db->query("SELECT c.rowid, c.label,
	(SELECT COUNT(*) FROM ".$P."categorie_product cp WHERE cp.fk_categorie=c.rowid) nbprod,
	m.coef, m.rounding
	FROM ".$P."categorie c
	LEFT JOIN ".$P."mmifp_margin_rule m ON m.fk_categorie=c.rowid AND m.entity=".((int) $conf->entity).
	$catwhere." ORDER BY c.label");
while ($rc && ($o = $db->fetch_object($rc))) {
	$cats[] = $o;
}

llxHeader('', 'Règles de marge (prix de vente)');
print load_fiche_titre('Règles de marge — coefficient de vente', '', 'object_product');
print '<span class="opacitymedium">Prix de vente HT suggéré = coût de revient (cost_price) × coefficient, puis arrondi. Le coefficient par catégorie s\'applique aux produits rattachés à cette catégorie produit Dolibarr ; sinon le coefficient par défaut.</span><br><br>';

$nocat = true;
foreach ($cats as $c) {
	if ($c->nbprod > 0) {
		$nocat = false;
		break;
	}
}
if ($nocat) {
	print '<div class="warning">⚠️ Aucun produit n\'est rattaché à une catégorie produit Dolibarr aujourd\'hui (catégorisation côté PrestaShop, non synchronisée). Les coefficients par catégorie sont donc <strong>inertes</strong> : c\'est le coefficient par défaut qui s\'applique partout, tant que la catégorisation n\'est pas peuplée.</div><br>';
}

// Barre de filtres (GET) : rubrique + fournisseur
print '<form method="GET" action="'.$_SERVER['PHP_SELF'].'">';
print '<div class="div-table-responsive-no-min" style="margin-bottom:8px;">';
print 'Fournisseur '.$form->selectarray('search_socid', $socoptions, $search_socid, 1, 0, 0, '', 0, 0, 0, '', 'maxwidth150');
print ' &nbsp; Rubrique (catégorie) <input type="text" class="flat maxwidth150" name="search_categ" value="'.dol_escape_htmltag($search_categ).'" placeholder="libellé catégorie">';
print ' <button type="submit" class="button button-search"><span class="fa fa-search"></span></button>';
if ($search_categ !== '' || $search_socid > 0) {
	print ' <a class="button button-cancel" href="'.$_SERVER['PHP_SELF'].'">Réinitialiser</a>';
}
print '</div></form>';

print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="save">';

// Defaut
print '<div class="div-table-responsive-no-min"><table class="border centpercent">';
print '<tr class="liste_titre"><td colspan="3">Coefficient par défaut (s\'applique à tout produit sans règle de catégorie)</td></tr>';
print '<tr><td class="titlefield">Coefficient</td><td><input type="text" name="coef[0]" value="'.dol_escape_htmltag($defcoef).'" class="width50 right"'.($canwrite ? '' : ' disabled').'> <span class="opacitymedium">PV = coût × coef</span></td>';
print '<td>Arrondi '.$form->selectarray('rounding[0]', $roundopts, $defround, 0, 0, 0, '', 0, 0, !$canwrite).'</td></tr>';
print '</table></div><br>';

// Par categorie
print '<div class="div-table-responsive"><table class="liste centpercent">';
print '<tr class="liste_titre"><th>Catégorie produit</th><th class="right">Produits</th><th class="right">Coefficient</th><th>Arrondi</th></tr>';
if (!$cats) {
	print '<tr><td colspan="4" class="opacitymedium center">Aucune catégorie produit définie.</td></tr>';
}
foreach ($cats as $c) {
	$cv = is_null($c->coef) ? '' : rtrim(rtrim(number_format((float) $c->coef, 4, '.', ''), '0'), '.');
	$cr = is_null($c->rounding) ? '90' : $c->rounding;
	print '<tr class="oddeven">';
	print '<td>'.dol_escape_htmltag($c->label).'<input type="hidden" name="catlabel['.((int) $c->rowid).']" value="'.dol_escape_htmltag($c->label).'"></td>';
	print '<td class="right">'.((int) $c->nbprod).'</td>';
	print '<td class="right"><input type="text" name="coef['.((int) $c->rowid).']" value="'.dol_escape_htmltag($cv).'" class="width50 right" placeholder="défaut"'.($canwrite ? '' : ' disabled').'></td>';
	print '<td>'.$form->selectarray('rounding['.((int) $c->rowid).']', $roundopts, $cr, 0, 0, 0, '', 0, 0, !$canwrite).'</td>';
	print '</tr>';
}
print '</table></div>';
if ($canwrite) {
	print '<br><div class="center"><input type="submit" class="button" value="Enregistrer les coefficients"></div>';
}
print '</form>';

llxFooter();
$db->close();
