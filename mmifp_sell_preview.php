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
 * \file    mmifp_sell_preview.php
 * \ingroup mmifournisseurprice
 * \brief   Apercu des prix de vente suggeres (cout x coef, arrondi) vs prix actuel (RM1800).
 */

require_once 'main_load.inc.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/custom/mmifournisseurprice/class/mmifp_sell_pricing.class.php';

$langs->loadLangs(array('main', 'products'));

if (!$user->hasRight('mmifournisseurprice', 'ingest', 'read')) {
	accessforbidden();
}

$form = new Form($db);
$P = MAIN_DB_PREFIX;

$search_ref     = GETPOST('search_ref', 'alpha');
$search_label   = GETPOST('search_label', 'alpha');
$search_socid   = GETPOST('search_socid', 'int');
$search_categ   = GETPOST('search_categ', 'int');
$search_famille = GETPOST('search_famille', 'alpha');
$limit  = GETPOST('limit', 'int') ? GETPOST('limit', 'int') : $conf->liste_limit;
$page   = GETPOST('page', 'int');
if (empty($page) || $page < 0) {
	$page = 0;
}
$offset = $limit * $page;

$default = MMIFP_SellPricing::getDefaultRule($db, $conf);

$sqlwhere = " WHERE p.tosell=1 AND p.cost_price > 0";
if ($search_ref) {
	$sqlwhere .= " AND p.ref LIKE '%".$db->escape($db->escapeforlike($search_ref))."%'";
}
if ($search_label) {
	$sqlwhere .= " AND p.label LIKE '%".$db->escape($db->escapeforlike($search_label))."%'";
}
// Rubrique = 3 axes cumulables : fournisseur, categorie produit Dolibarr, famille
// tarifaire fournisseur (discount_category du staging). EXISTS pour rester combinable.
if ($search_socid > 0) {
	$sqlwhere .= " AND EXISTS (SELECT 1 FROM ".$P."product_fournisseur_price pfp
		WHERE pfp.fk_product = p.rowid AND pfp.fk_soc = ".((int) $search_socid).")";
}
if ($search_categ > 0) {
	$sqlwhere .= " AND EXISTS (SELECT 1 FROM ".$P."categorie_product cp
		WHERE cp.fk_product = p.rowid AND cp.fk_categorie = ".((int) $search_categ).")";
}
if ($search_famille !== '') {
	$sqlwhere .= " AND EXISTS (SELECT 1 FROM ".$P."mmifp_crawl_staging st
		WHERE st.fk_product = p.rowid AND st.discount_category = '".$db->escape($search_famille)."')";
}

// Options de filtres
$socoptions = array();
$rso = $db->query("SELECT DISTINCT s.rowid, s.nom FROM ".$P."societe s
	JOIN ".$P."product_fournisseur_price pfp ON pfp.fk_soc = s.rowid
	WHERE s.entity IN (".getEntity('societe').") ORDER BY s.nom");
while ($rso && ($o = $db->fetch_object($rso))) {
	$socoptions[$o->rowid] = $o->nom;
}
$catoptions = array();
$rca = $db->query("SELECT rowid, label FROM ".$P."categorie
	WHERE type = 0 AND entity IN (".getEntity('category').") ORDER BY label");
while ($rca && ($o = $db->fetch_object($rca))) {
	$catoptions[$o->rowid] = $o->label;
}
$famoptions = array();
$rfa = $db->query("SELECT DISTINCT discount_category FROM ".$P."mmifp_crawl_staging
	WHERE discount_category IS NOT NULL AND discount_category <> '' ORDER BY discount_category");
while ($rfa && ($o = $db->fetch_object($rfa))) {
	$famoptions[$o->discount_category] = $o->discount_category;
}

$nbtotal = 0;
$rc = $db->query("SELECT COUNT(*) nb FROM ".$P."product p".$sqlwhere);
if ($rc && ($o = $db->fetch_object($rc))) {
	$nbtotal = (int) $o->nb;
}

// Resume (approx, coef defaut, sans arrondi) : sens des variations
$up = 0; $down = 0;
$rs = $db->query("SELECT
	SUM(CASE WHEN p.cost_price*".((float) $default['coef'])." > p.price*1.001 THEN 1 ELSE 0 END) up,
	SUM(CASE WHEN p.cost_price*".((float) $default['coef'])." < p.price*0.999 THEN 1 ELSE 0 END) down
	FROM ".$P."product p".$sqlwhere);
if ($rs && ($o = $db->fetch_object($rs))) {
	$up = (int) $o->up; $down = (int) $o->down;
}

$sql = "SELECT p.rowid, p.ref, p.label, p.cost_price, p.price
	FROM ".$P."product p".$sqlwhere." ORDER BY p.ref";
$sql .= $db->plimit($limit, $offset);
$resql = $db->query($sql);

llxHeader('', 'Prix de vente suggérés');
print load_fiche_titre('Prix de vente suggérés (aperçu)', '', 'object_product');
print '<span class="opacitymedium">PV HT suggéré = cost_price × coefficient (défaut '.dol_escape_htmltag(rtrim(rtrim(number_format((float) $default['coef'], 4, '.', ''), '0'), '.')).'), arrondi .'.dol_escape_htmltag($default['rounding']).'. Aperçu seul — aucune écriture sur le prix public (projection à venir).</span><br><br>';

print '<div class="div-table-responsive-no-min"><table class="border centpercent"><tr class="liste_titre"><td colspan="3">Synthèse (coef défaut, approx.) — '.$nbtotal.' produits avec coût</td></tr><tr>';
print '<td class="center" style="background:#fdecea;"><span class="opacitymedium small">PV suggéré &gt; actuel</span><br><span style="font-size:1.4em;">'.$up.'</span></td>';
print '<td class="center" style="background:#e8f6e8;"><span class="opacitymedium small">PV suggéré &lt; actuel</span><br><span style="font-size:1.4em;">'.$down.'</span></td>';
print '<td class="center" style="background:#f6f6f6;"><span class="opacitymedium small">~ stable</span><br><span style="font-size:1.4em;">'.max(0, $nbtotal - $up - $down).'</span></td>';
print '</tr></table></div><br>';

$param = '&search_ref='.urlencode($search_ref).'&search_label='.urlencode($search_label)
	.'&search_socid='.((int) $search_socid).'&search_categ='.((int) $search_categ)
	.'&search_famille='.urlencode($search_famille);

// Barre de filtres : fournisseur + rubrique (categorie Dolibarr, famille tarifaire) + texte
print '<form method="GET" action="'.$_SERVER['PHP_SELF'].'" class="liste_titre">';
print '<div class="div-table-responsive-no-min" style="margin-bottom:6px;">';
print 'Fournisseur '.$form->selectarray('search_socid', $socoptions, $search_socid, 1, 0, 0, '', 0, 0, 0, '', 'maxwidth150');
print ' &nbsp; Catégorie '.$form->selectarray('search_categ', $catoptions, $search_categ, 1, 0, 0, '', 0, 0, 0, '', 'maxwidth150');
print ' &nbsp; Famille tarif. '.$form->selectarray('search_famille', $famoptions, $search_famille, 1, 0, 0, '', 0, 0, 0, '', 'maxwidth150');
print ' &nbsp; <input type="text" class="flat maxwidth100" name="search_ref" value="'.dol_escape_htmltag($search_ref).'" placeholder="Réf.">';
print ' <input type="text" class="flat maxwidth150" name="search_label" value="'.dol_escape_htmltag($search_label).'" placeholder="Libellé">';
print ' <button type="submit" class="button button-search"><span class="fa fa-search"></span></button>';
print '</div></form>';

print_barre_liste('Produits', $page, $_SERVER['PHP_SELF'], $param, '', '', '', $nbtotal, $nbtotal, 'product', 0, '', '', $limit);

print '<div class="div-table-responsive"><table class="liste centpercent">';
print '<tr class="liste_titre"><th>Réf.</th><th>Libellé</th><th class="right">Coût HT</th><th>Coefficient</th><th class="right">PV suggéré HT</th><th class="right">PV actuel HT</th><th class="right">Δ %</th></tr>';
$i = 0;
while ($resql && ($o = $db->fetch_object($resql))) {
	$i++;
	$r = MMIFP_SellPricing::resolveCoefForProduct($db, $conf, $o->rowid, $default);
	$suggested = MMIFP_SellPricing::suggest($o->cost_price, $r['coef'], $r['rounding']);
	$current = (float) $o->price;
	$delta = ($current > 0) ? round(($suggested / $current - 1) * 100, 1) : null;
	$dcls = (!is_null($delta) && $delta > 0.1) ? ' style="color:#c0392b;"' : ((!is_null($delta) && $delta < -0.1) ? ' style="color:#27ae60;"' : '');
	$coeftxt = rtrim(rtrim(number_format((float) $r['coef'], 4, '.', ''), '0'), '.').' <span class="opacitymedium small">'.dol_escape_htmltag($r['source']).($r['ambiguous'] ? ' ⚠' : '').'</span>';
	print '<tr class="oddeven">';
	print '<td><a href="'.dol_buildpath('/product/card.php', 1).'?id='.((int) $o->rowid).'">'.dol_escape_htmltag($o->ref).'</a></td>';
	print '<td class="tdoverflowmax250" title="'.dol_escape_htmltag($o->label).'">'.dol_escape_htmltag($o->label).'</td>';
	print '<td class="right">'.price($o->cost_price).'</td>';
	print '<td>'.$coeftxt.'</td>';
	print '<td class="right"><strong>'.price($suggested).'</strong></td>';
	print '<td class="right">'.price($current).'</td>';
	print '<td class="right"'.$dcls.'>'.(is_null($delta) ? '' : ($delta > 0 ? '+' : '').$delta.' %').'</td>';
	print '</tr>';
}
if (!$i) {
	print '<tr><td colspan="7" class="opacitymedium center">Aucun produit avec coût de revient.</td></tr>';
}
print '</table></div>';

llxFooter();
$db->close();
