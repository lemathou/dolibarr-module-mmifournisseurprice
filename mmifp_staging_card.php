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
 * \file    mmifp_staging_card.php
 * \ingroup mmifournisseurprice
 * \brief   Fiche de revue d'une ligne de staging : arbitrage matching + creation produit + projection tarif (RM1800).
 */

require_once 'main_load.inc.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.class.php';
require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.product.class.php';
require_once DOL_DOCUMENT_ROOT.'/custom/mmifournisseurprice/class/mmifp_price_journal.class.php';

$langs->loadLangs(array('main', 'products', 'companies'));

// Securite
if (!$user->hasRight('mmifournisseurprice', 'ingest', 'read')) {
	accessforbidden();
}
$canwrite = $user->hasRight('mmifournisseurprice', 'ingest', 'write');

$id = GETPOST('id', 'int');
$action = GETPOST('action', 'aZ09');
$listurl = dol_buildpath('/custom/mmifournisseurprice/mmifp_staging.php', 1);

$form = new Form($db);

/**
 * Charge une ligne de staging.
 *
 * @param  DoliDB $db
 * @param  int    $id
 * @return stdClass|null
 */
function mmifp_load_staging($db, $id)
{
	$sql = "SELECT s.*, soc.nom as socname FROM ".MAIN_DB_PREFIX."mmifp_crawl_staging s
		LEFT JOIN ".MAIN_DB_PREFIX."societe soc ON soc.rowid = s.fk_soc
		WHERE s.rowid = ".((int) $id);
	$res = $db->query($sql);
	return ($res && $db->num_rows($res)) ? $db->fetch_object($res) : null;
}

$item = mmifp_load_staging($db, $id);
if (!$item) {
	accessforbidden('Ligne de staging introuvable');
}

/*
 * Actions (ecriture)
 */
if ($canwrite && $action == 'do_ignore') {
	$db->query("UPDATE ".MAIN_DB_PREFIX."mmifp_crawl_staging SET match_status='IGNORED' WHERE rowid=".((int) $id));
	setEventMessages('Ligne ignorée.', null, 'mesgs');
	$item = mmifp_load_staging($db, $id);
}

if ($canwrite && $action == 'do_reset') {
	$db->query("UPDATE ".MAIN_DB_PREFIX."mmifp_crawl_staging SET match_status='PENDING', match_strategy=NULL, match_score=NULL, needs_review=0, review_note=NULL WHERE rowid=".((int) $id));
	setEventMessages('Ligne remise en attente.', null, 'mesgs');
	$item = mmifp_load_staging($db, $id);
}

if ($canwrite && $action == 'do_link') {
	$fk_product = GETPOST('fk_product', 'int');
	if ($fk_product > 0) {
		// lien ligne tarif existante eventuelle
		$pfpid = 'NULL';
		$resp = $db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."product_fournisseur_price WHERE fk_product=".((int) $fk_product)." AND fk_soc=".((int) $item->fk_soc)." LIMIT 1");
		if ($resp && ($op = $db->fetch_object($resp))) {
			$pfpid = (int) $op->rowid;
		}
		$db->query("UPDATE ".MAIN_DB_PREFIX."mmifp_crawl_staging SET match_status='MATCHED', match_strategy='MANUAL', fk_product=".((int) $fk_product).", fk_product_fournisseur_price=".$pfpid.", needs_review=0, reviewer_user_id=".((int) $user->id).", reviewed_at='".$db->idate(dol_now())."' WHERE rowid=".((int) $id));
		setEventMessages('Ligne rapprochée du produit #'.$fk_product.'.', null, 'mesgs');
		$item = mmifp_load_staging($db, $id);
	}
}

if ($canwrite && ($action == 'do_create' || $action == 'do_project')) {
	$buyprice = price2num(GETPOST('buyprice', 'alpha'));
	$tva = price2num(GETPOST('tva_tx', 'alpha'));
	if ($tva === '' || $tva === false) {
		$tva = 20;
	}
	$ref_fourn = (string) $item->ref_fourn;

	$db->begin();
	$error = 0;
	$product = new ProductFournisseur($db); // etend Product : porte add_fournisseur()/update_buyprice()

	if ($action == 'do_create') {
		$ref = GETPOST('ref', 'alpha');
		$label = GETPOST('label', 'alphanohtml');
		if ($ref === '' || $label === '') {
			setEventMessages('Référence et libellé obligatoires.', null, 'errors');
			$error++;
		} else {
			$product->ref = $ref;
			$product->label = $label;
			$product->type = Product::TYPE_PRODUCT;
			$product->status = 1;       // en vente
			$product->status_buy = 1;   // en achat
			$product->price_base_type = 'HT';
			$product->tva_tx = $tva;
			if (!empty($item->ean)) {
				$product->barcode = $item->ean;
				$product->fk_barcode_type = 2; // EAN13
			}
			$resid = $product->create($user);
			if ($resid <= 0) {
				setEventMessages($product->error, $product->errors, 'errors');
				$error++;
			}
		}
	} else {
		// do_project : produit deja matche
		if (empty($item->fk_product) || $product->fetch($item->fk_product) <= 0) {
			setEventMessages('Aucun produit rapproché à projeter.', null, 'errors');
			$error++;
		}
	}

	// Contexte de tracabilite : qualification + empreinte d'idempotence
	$validYear = !empty($item->pricing_valid_year) ? (int) $item->pricing_valid_year : (int) dol_print_date(dol_now(), '%Y');
	$hikeDate = null;
	$rh = $db->query("SELECT MAX(effective_date) d FROM ".MAIN_DB_PREFIX."mmifp_supplier_hike
		WHERE fk_soc = ".((int) $item->fk_soc)." AND effective_date <= '".$db->idate(dol_now())."'");
	if ($rh && ($oh = $db->fetch_object($rh)) && $oh->d) {
		$hikeDate = $oh->d;
	}
	$srcType = in_array($item->price_net_source, array('NEGOTIATED', 'GRID')) ? $item->price_net_source : ($action == 'do_create' ? 'CREATE' : 'MANUAL');
	$srcLabel = MMIFP_PriceJournal::buildLabel($item);
	$newFingerprint = MMIFP_PriceJournal::fingerprint($validYear, $hikeDate, $buyprice);

	// Ligne tarif existante (pour ancien prix + idempotence)
	$existingPfp = 0;
	$oldPrice = null;
	if (!$error && $action == 'do_project') {
		$rq = $db->query("SELECT rowid, price FROM ".MAIN_DB_PREFIX."product_fournisseur_price
			WHERE fk_product = ".((int) $product->id)." AND fk_soc = ".((int) $item->fk_soc)."
			AND ref_fourn = '".$db->escape($ref_fourn)."' ORDER BY rowid LIMIT 1");
		if ($rq && ($op = $db->fetch_object($rq))) {
			$existingPfp = (int) $op->rowid;
			$oldPrice = is_null($op->price) ? null : (float) $op->price;
		}
	}
	$skipWrite = false;
	if (!$error && $existingPfp > 0) {
		$lastFp = MMIFP_PriceJournal::lastFingerprint($db, $existingPfp);
		if ($lastFp !== null && $lastFp === $newFingerprint) {
			$skipWrite = true; // ce bareme a deja ete applique a l'identique : no-op
		}
	}

	if (!$error && !$skipWrite) {
		// Association fournisseur + prix d'achat
		$ret = $product->add_fournisseur($user, $item->fk_soc, $ref_fourn, 1);
		if ($ret < 0 && $ret != -3) {
			setEventMessages($product->error, $product->errors, 'errors');
			$error++;
		}
		if (!$error) {
			$supplier = new Fournisseur($db);
			$supplier->fetch($item->fk_soc);
			$ret = $product->update_buyprice(1, $buyprice, $user, 'HT', $supplier, 0, $ref_fourn, $tva, 0, 0, 0, 0, 0, '', array(), '', 0, 'HT', 1, '', '', (string) $item->ean, !empty($item->ean) ? 2 : '');
			if ($ret < 0) {
				setEventMessages($product->error, $product->errors, 'errors');
				$error++;
			}
		}
	}

	if (!$error) {
		$pfpid = $skipWrite ? $existingPfp : (int) $product->product_fourn_price_id;
		// Journal qualifie (sauf no-op idempotent)
		if (!$skipWrite) {
			MMIFP_PriceJournal::record($db, $user, array(
				'entity'       => (int) $conf->entity,
				'fk_soc'       => (int) $item->fk_soc,
				'fk_product'   => (int) $product->id,
				'fk_pfp'       => $pfpid,
				'fk_batch'     => (int) $item->batch_id,
				'fk_staging'   => (int) $item->rowid,
				'ref_fourn'    => $ref_fourn,
				'source_type'  => $srcType,
				'source_label' => $srcLabel,
				'valid_year'   => $validYear,
				'hike_date'    => $hikeDate,
				'old_price'    => $oldPrice,
				'new_price'    => $buyprice,
				'fingerprint'  => $newFingerprint,
			));
		}
		$db->query("UPDATE ".MAIN_DB_PREFIX."mmifp_crawl_staging
			SET match_status='PROJECTED', fk_product=".((int) $product->id).",
				fk_product_fournisseur_price=".($pfpid > 0 ? $pfpid : 'NULL').",
				match_strategy=".($action == 'do_create' ? "'CREATED'" : "match_strategy").",
				reviewer_user_id=".((int) $user->id).", reviewed_at='".$db->idate(dol_now())."'
			WHERE rowid=".((int) $id));
		$db->commit();
		if ($skipWrite) {
			setEventMessages('Barème déjà appliqué à l\'identique (empreinte inchangée) : tarif non réécrit, ligne marquée PROJECTED.', null, 'mesgs');
		} else {
			setEventMessages(($action == 'do_create' ? 'Produit créé' : 'Tarif projeté').' et tracé au journal (produit #'.$product->id.').', null, 'mesgs');
		}
		$item = mmifp_load_staging($db, $id);
	} else {
		$db->rollback();
	}
}

/*
 * Affichage
 */
llxHeader('', 'Revue ligne staging #'.$id);

print '<a href="'.$listurl.'?search_batch='.((int) $item->batch_id).'">&laquo; Retour à la liste</a>';
print '<br><br>';

$statuses = array('PENDING'=>'En attente', 'MATCHED'=>'Rapproché', 'AMBIGUOUS'=>'Ambigu', 'UNMATCHED'=>'Non rapproché', 'IGNORED'=>'Ignoré', 'PROJECTED'=>'Projeté', 'ERROR'=>'Erreur');
$statuslabel = isset($statuses[$item->match_status]) ? $statuses[$item->match_status] : $item->match_status;

print load_fiche_titre('Ligne de catalogue #'.$id.' — '.dol_escape_htmltag($item->socname).' (batch #'.((int) $item->batch_id).')', '', 'product');

print '<div class="fichecenter"><div class="fichehalfleft">';
print '<table class="border centpercent tableforfield">';
print '<tr><td class="titlefield">Statut</td><td><strong>'.dol_escape_htmltag($statuslabel).'</strong>';
if (!is_null($item->match_strategy)) print ' <span class="opacitymedium">('.dol_escape_htmltag($item->match_strategy).(is_null($item->match_score) ? '' : ' '.round($item->match_score, 2)).')</span>';
print '</td></tr>';
print '<tr><td>Réf. fournisseur</td><td>'.dol_escape_htmltag($item->ref_fourn).'</td></tr>';
print '<tr><td>EAN</td><td>'.dol_escape_htmltag($item->ean).'</td></tr>';
print '<tr><td>Libellé</td><td>'.dol_escape_htmltag($item->label_raw).'</td></tr>';
print '<tr><td>Prix catalogue HT</td><td>'.(is_null($item->price_catalog_ht) ? '' : price($item->price_catalog_ht)).'</td></tr>';
if (is_null($item->price_net_ht)) {
	$netcell = '<span class="opacitymedium">— (famille sans remise négociée, à arbitrer)</span>';
} else {
	$src = ($item->price_net_source == 'NEGOTIATED') ? 'prix négocié article' : (($item->price_net_source == 'GRID') ? 'remise famille '.round($item->discount_pct).' %' : '');
	$netcell = '<strong>'.price($item->price_net_ht).'</strong>'.($src ? ' <span class="opacitymedium small">('.$src.')</span>' : '');
}
print '<tr><td>Prix net HT (janvier)</td><td>'.$netcell.'</td></tr>';
// Net apres hausse (cout d'achat reel actuel si la hausse est en vigueur)
if (!is_null($item->hike_pct)) {
	$hiketxt = '+'.rtrim(rtrim(number_format((float) $item->hike_pct, 2, ',', ''), '0'), ',').' % — '.dol_escape_htmltag($item->hike_reference);
	$posttxt = is_null($item->price_net_ht_post_hike) ? '<span class="opacitymedium">—</span>' : '<strong>'.price($item->price_net_ht_post_hike).'</strong>';
	print '<tr><td>Prix net HT après hausse</td><td>'.$posttxt.' <span class="opacitymedium small">('.$hiketxt.')</span></td></tr>';
}
// Libelle famille/gamme depuis la taxonomie
$famlabel = dol_escape_htmltag($item->discount_category);
if (!empty($item->discount_category)) {
	$rf = $db->query("SELECT label_famille, gamme_label FROM ".MAIN_DB_PREFIX."mmifp_supplier_famille
		WHERE fk_soc=".((int) $item->fk_soc)." AND code_famille='".$db->escape($item->discount_category)."' ORDER BY valid_year DESC LIMIT 1");
	if ($rf && ($of = $db->fetch_object($rf))) {
		$famlabel .= ' <span class="opacitymedium small">'.dol_escape_htmltag(trim($of->gamme_label.' / '.$of->label_famille, ' /')).'</span>';
	}
}
print '<tr><td>Famille / gamme</td><td>'.$famlabel.'</td></tr>';
print '<tr><td>Poids net / volume</td><td>'.($item->weight_net_kg ?: '—').' kg / '.($item->volume_m3 ?: '—').' m³</td></tr>';
print '</table>';
print '</div><div class="fichehalfright">';

// Produit rapproché actuel
print '<table class="border centpercent tableforfield">';
if (!empty($item->fk_product)) {
	$pmatched = new Product($db);
	$pmatched->fetch($item->fk_product);
	print '<tr><td class="titlefield">Produit rapproché</td><td>'.$pmatched->getNomUrl(1).' — '.dol_escape_htmltag($pmatched->label).'</td></tr>';
	if (!empty($item->fk_product_fournisseur_price)) {
		print '<tr><td>Ligne tarif fournisseur</td><td>#'.((int) $item->fk_product_fournisseur_price).' (existante)</td></tr>';
	}
} else {
	print '<tr><td class="titlefield">Produit rapproché</td><td><span class="opacitymedium">aucun</span></td></tr>';
}
if (!is_null($item->review_note)) {
	print '<tr><td>Note de revue</td><td>'.dol_escape_htmltag($item->review_note).'</td></tr>';
}
print '</table>';
print '</div></div>';
print '<div class="clearboth"></div><br>';

if (!$canwrite) {
	print '<div class="opacitymedium">Lecture seule (droit d\'écriture ingestion requis pour agir).</div>';
	llxFooter();
	$db->close();
	exit;
}

// Cout d'achat prerempli : net apres hausse (cout reel actuel) > net janvier > catalogue
if (!is_null($item->price_net_ht_post_hike)) {
	$defaultbuy = $item->price_net_ht_post_hike;
} elseif (!is_null($item->price_net_ht)) {
	$defaultbuy = $item->price_net_ht;
} else {
	$defaultbuy = $item->price_catalog_ht;
}

print '<div class="fichecenter"><div class="fichehalfleft">';

// --- Action : creer le produit + tarif ---
if (empty($item->fk_product)) {
	print '<div class="div-table-responsive-no-min"><table class="border centpercent"><tr class="liste_titre"><td colspan="2">Créer le produit + tarif fournisseur</td></tr>';
	print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'?id='.((int) $id).'">';
	print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="do_create">';
	print '<tr><td class="titlefield">Référence</td><td><input type="text" name="ref" value="'.dol_escape_htmltag($item->ref_fourn).'" class="minwidth200"></td></tr>';
	print '<tr><td>Libellé</td><td><input type="text" name="label" value="'.dol_escape_htmltag($item->label_raw).'" class="minwidth300"></td></tr>';
	$buyhint = !is_null($item->price_net_ht_post_hike) ? 'net après hausse (coût réel actuel)' : (!is_null($item->price_net_ht) ? 'net négocié' : 'catalogue (famille sans remise)');
	print '<tr><td>Prix d\'achat HT</td><td><input type="text" name="buyprice" value="'.dol_escape_htmltag($defaultbuy).'" class="width75"> <span class="opacitymedium">('.$buyhint.')</span></td></tr>';
	print '<tr><td>TVA %</td><td><input type="text" name="tva_tx" value="20" class="width50"></td></tr>';
	print '<tr><td colspan="2" class="center"><input type="submit" class="button" value="Créer le produit + tarif"></td></tr>';
	print '</form></table></div><br>';
} else {
	// --- Action : projeter le tarif sur le produit rapproche ---
	print '<div class="div-table-responsive-no-min"><table class="border centpercent"><tr class="liste_titre"><td colspan="2">Projeter le tarif sur le produit rapproché</td></tr>';
	print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'?id='.((int) $id).'">';
	print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="do_project">';
	print '<tr><td class="titlefield">Prix d\'achat HT</td><td><input type="text" name="buyprice" value="'.dol_escape_htmltag($defaultbuy).'" class="width75"></td></tr>';
	print '<tr><td>TVA %</td><td><input type="text" name="tva_tx" value="20" class="width50"></td></tr>';
	print '<tr><td colspan="2" class="center"><input type="submit" class="button" value="Projeter le tarif (créer/MAJ la ligne fournisseur)"></td></tr>';
	print '</form></table></div><br>';
}

// --- Action : ignorer / reset ---
print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'?id='.((int) $id).'" class="inline-block">';
print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="do_ignore">';
print '<input type="submit" class="button button-cancel" value="Ignorer cette ligne"></form> ';
print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'?id='.((int) $id).'" class="inline-block">';
print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="do_reset">';
print '<input type="submit" class="button button-cancel" value="Remettre en attente"></form>';

print '</div><div class="fichehalfright">';

// --- Action : lier a un produit existant (recherche) ---
$squery = GETPOST('squery', 'alphanohtml');
print '<div class="div-table-responsive-no-min"><table class="border centpercent"><tr class="liste_titre"><td colspan="2">Lier à un produit existant</td></tr>';
print '<form method="GET" action="'.$_SERVER['PHP_SELF'].'"><input type="hidden" name="id" value="'.((int) $id).'">';
print '<tr><td colspan="2"><input type="text" name="squery" value="'.dol_escape_htmltag($squery).'" placeholder="réf, libellé ou EAN" class="minwidth300"> <input type="submit" class="button smallpaddingimp" value="Rechercher"></td></tr>';
print '</form>';
if ($squery !== '') {
	$like = "%".$db->escape($squery)."%";
	$rs = $db->query("SELECT rowid, ref, label, barcode FROM ".MAIN_DB_PREFIX."product
		WHERE entity IN (".getEntity('product').") AND (ref LIKE '".$like."' OR label LIKE '".$like."' OR barcode LIKE '".$like."')
		ORDER BY label LIMIT 20");
	if ($rs && $db->num_rows($rs)) {
		while ($p = $db->fetch_object($rs)) {
			print '<tr><td>'.dol_escape_htmltag($p->ref).' — '.dol_escape_htmltag($p->label).'</td><td class="right">';
			print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'?id='.((int) $id).'" class="inline-block">';
			print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="do_link"><input type="hidden" name="fk_product" value="'.((int) $p->rowid).'">';
			print '<input type="submit" class="button smallpaddingimp" value="Lier"></form></td></tr>';
		}
	} else {
		print '<tr><td colspan="2" class="opacitymedium">Aucun produit trouvé.</td></tr>';
	}
}
print '</table></div>';

print '</div></div>';

llxFooter();
$db->close();
