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
 * \file    mmifp_upload.php
 * \ingroup mmifournisseurprice
 * \brief   Import guide d'un tarif fournisseur : apercu puis validation (RM1800).
 *
 * Etape 1 : choix du fournisseur + depot du fichier (XLSX/XLS/XLSM/PDF).
 * Etape 2 : apercu (compteurs + echantillon) SANS ecriture en base.
 * Etape 3 : validation -> ingestion (lot + staging + negotiated) + matching, puis
 *           redirection vers le journal du lot. Le fichier transite par le repertoire
 *           temp du module ; il n'est jamais execute. Cf. MMIFP_Ingestor.
 */

// B1 (RM1800) : force le controle de jeton CSRF meme si MAIN_SECURITY_CSRF_WITH_TOKEN=0 cote
// instance. Des lors, toute requete portant 'action'/'massaction' (POST ou GET) exige un jeton
// valide (voir main.inc.php:553 et 584). Les formulaires du module emettent deja newToken().
if (!defined('CSRFCHECK_WITH_TOKEN')) {
	define('CSRFCHECK_WITH_TOKEN', '1');
}
require_once 'main_load.inc.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';
require_once DOL_DOCUMENT_ROOT.'/custom/mmifournisseurprice/class/mmifp_supplier_registry.class.php';
require_once DOL_DOCUMENT_ROOT.'/custom/mmifournisseurprice/class/mmifp_ingestor.class.php';
require_once DOL_DOCUMENT_ROOT.'/custom/mmifournisseurprice/class/mmifp_matcher.class.php';
require_once DOL_DOCUMENT_ROOT.'/custom/mmifournisseurprice/class/mmifp_pricing.class.php';
require_once DOL_DOCUMENT_ROOT.'/custom/mmifournisseurprice/class/mmifp_projector.class.php';

$langs->loadLangs(array('main', 'companies', 'products'));

if (!$user->hasRight('mmifournisseurprice', 'ingest', 'read')) {
	accessforbidden();
}
$canwrite = $user->hasRight('mmifournisseurprice', 'ingest', 'write');

$form = new Form($db);
$action = GETPOST('action', 'aZ09');

$allowedExt = array('xlsx', 'xls', 'xlsm', 'pdf');
$maxsize = 30 * 1024 * 1024; // 30 Mo
$tempdir = !empty($conf->mmifournisseurprice->dir_temp) ? $conf->mmifournisseurprice->dir_temp : DOL_DATA_ROOT.'/mmifournisseurprice/temp';

// Housekeeping : purge best-effort des apercus abandonnes (> 6 h) pour ne pas
// laisser s'accumuler les fichiers deposes mais jamais confirmes.
if (is_dir($tempdir)) {
	$cutoff = dol_now() - 6 * 3600;
	foreach ((array) glob($tempdir.'/upload_*') as $old) {
		if (is_file($old) && @filemtime($old) < $cutoff) {
			@dol_delete_file($old, 0, 1, 1);
		}
	}
}

$codes = MMIFP_SupplierRegistry::codes();
$codeoptions = array();
foreach ($codes as $c) {
	$codeoptions[$c] = $c;
}
$journalurl = dol_buildpath('/custom/mmifournisseurprice/mmifp_price_journal.php', 1);

/**
 * Resout un nom de fichier stocke (basename only) en chemin sur dans le temp dir.
 * Empeche toute traversee de repertoire.
 *
 * @param  string $tempdir
 * @param  string $stored
 * @return string|null
 */
function mmifp_safe_temp_path($tempdir, $stored)
{
	$base = basename($stored);
	if ($base === '' || $base !== $stored) {
		return null;
	}
	$path = $tempdir.'/'.$base;
	if (!is_file($path)) {
		return null;
	}
	return $path;
}

// ---------------------------------------------------------------------------
// Etape 3 : validation -> ingestion + matching (redirection avant tout output)
// ---------------------------------------------------------------------------
if ($action == 'ingest' && $canwrite) {
	$code    = strtoupper(GETPOST('code', 'aZ09'));
	$effDate = GETPOST('effective_date', 'alpha');
	if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $effDate)) {
		$effDate = dol_print_date(dol_now(), '%Y-%m-%d');
	}
	$autoApply = GETPOST('auto_apply', 'int') ? 1 : 0;
	$source = GETPOST('source', 'alphanohtml');
	$stored = GETPOST('stored', 'alphanohtml');

	$cfg = MMIFP_SupplierRegistry::get($code);
	$path = mmifp_safe_temp_path($tempdir, $stored);
	if ($cfg === null || $path === null) {
		setEventMessages('Import impossible : config ou fichier temporaire introuvable.', null, 'errors');
		header('Location: '.$_SERVER['PHP_SELF']);
		exit;
	}

	$soc = MMIFP_Ingestor::resolveSupplier($db, $conf, $cfg, $code);
	if ($soc === null) {
		setEventMessages('Fournisseur introuvable pour la config '.$code.' (societe_like).', null, 'errors');
		header('Location: '.$_SERVER['PHP_SELF']);
		exit;
	}

	@set_time_limit(0);
	@ini_set('memory_limit', '2048M');
	try {
		$r = MMIFP_Ingestor::ingestFile($db, $conf, $user, $cfg, $soc['fk_soc'], $soc['nom'], $path, $effDate, ($source !== '' ? $source : basename($path)), $autoApply);
	} catch (\Throwable $e) {
		setEventMessages('Echec du parsing : '.$e->getMessage(), null, 'errors');
		header('Location: '.$_SERVER['PHP_SELF']);
		exit;
	}
	if (!empty($r['error'])) {
		setEventMessages('Echec de l\'ingestion : '.$r['error'], null, 'errors');
		header('Location: '.$_SERVER['PHP_SELF']);
		exit;
	}

	// Matching dans la foulee (la PROJECTION, elle, n'est jamais faite a l'import :
	// elle est manuelle, ou automatique via le cron a la date d'application).
	$matcher = new MMIFP_Matcher($db);
	$mstats = $matcher->matchBatch($r['batch_id']);
	$matched = (int) $mstats['EAN'] + (int) $mstats['REF_FOURN'] + (int) $mstats['SUPPLIER_REF'] + (int) $mstats['FUZZY_MATCH'];

	// D5 (RM1800) : l'import UI faisait ingest + match mais SAUTAIT l'etape pricing que
	// mene la chaine complete. Consequences : la source du net n'etait pas qualifiee
	// (price_net_source NULL -> journal etiquete "catalogue" pour un net negocie) et la
	// hausse en vigueur n'etait jamais repercutee (price_net_ht_post_hike NULL). On la
	// mene ici, sans reset (les nets ecrits a l'ingestion sont conserves, la source est
	// posee et la hausse active appliquee). La projection reste differee (manuelle/cron).
	// L'annee de retarification est celle du lot (garde-fou D6 dans applyToBatch).
	$pr = MMIFP_Pricing::applyToBatch($db, $r['batch_id'], (int) substr($effDate, 0, 4), false);
	if (empty($pr['ok'])) {
		setEventMessages('Tarification partielle : '.$pr['error'], null, 'warnings');
	}

	@dol_delete_file($path); // le fichier temporaire a joue son role
	dol_syslog('mmifp_upload: import '.$code.' lot #'.$r['batch_id'].' (effet '.$effDate.', auto='.$autoApply.') par user '.$user->id, LOG_INFO);

	$hikeMsg = '';
	if (!empty($pr['hike'])) {
		$hn = 0;
		foreach ($pr['hike'] as $h) { $hn += (int) $h['n']; }
		if ($hn > 0) { $hikeMsg = ', hausse en vigueur appliquée sur '.$hn.' ligne(s)'; }
	}
	$msg = 'Import '.$soc['nom'].' (lot #'.$r['batch_id'].', application '.$effDate.') : '.$r['inserted'].' ligne(s), '
		.$r['neg'].' prix négocié(s), '.$matched.' rapproché(s)'.($mstats['AMBIGUOUS'] ? ', '.$mstats['AMBIGUOUS'].' à arbitrer' : '').$hikeMsg.'. ';
	$msg .= $autoApply
		? 'Projection automatique programmée le '.$effDate.' (lignes rapprochées) — non appliquée pour l\'instant.'
		: 'À projeter manuellement depuis le journal.';
	setEventMessages($msg, null, 'mesgs');
	header('Location: '.$journalurl.'?search_batch='.((int) $r['batch_id']));
	exit;
}

llxHeader('', 'Importer un tarif fournisseur');
print load_fiche_titre('Importer un tarif fournisseur', '', 'object_product');

// ---------------------------------------------------------------------------
// Etape 2 : apercu (depot recu) — aucune ecriture en base
// ---------------------------------------------------------------------------
$previewDone = false;
if ($action == 'preview' && $canwrite) {
	$code = strtoupper(GETPOST('code', 'aZ09'));
	$effDate = GETPOST('effective_date', 'alpha');
	if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $effDate)) {
		$effDate = dol_print_date(dol_now(), '%Y-%m-%d');
	}
	$autoApply = GETPOST('auto_apply', 'int') ? 1 : 0;
	$cfg = MMIFP_SupplierRegistry::get($code);

	$err = '';
	if ($cfg === null) {
		$err = 'Aucune config pour le code « '.dol_escape_htmltag($code).' ».';
	} elseif (empty($_FILES['tarif_file']) || empty($_FILES['tarif_file']['name']) || $_FILES['tarif_file']['error'] != 0) {
		$err = 'Aucun fichier reçu (ou erreur d\'upload).';
	} elseif ($_FILES['tarif_file']['size'] > $maxsize) {
		$err = 'Fichier trop volumineux (max '.round($maxsize / 1024 / 1024).' Mo).';
	} else {
		$origname = dol_sanitizeFileName($_FILES['tarif_file']['name']);
		$ext = strtolower(pathinfo($origname, PATHINFO_EXTENSION));
		if (!in_array($ext, $allowedExt, true)) {
			$err = 'Extension non autorisée (.'.dol_escape_htmltag($ext).'). Attendu : '.implode(', ', $allowedExt).'.';
		} else {
			dol_mkdir($tempdir);
			$stored = 'upload_'.$code.'_'.dol_print_date(dol_now(), '%Y%m%d%H%M%S').'_'.$origname;
			$dest = $tempdir.'/'.$stored;
			$moved = dol_move_uploaded_file($_FILES['tarif_file']['tmp_name'], $dest, 1, 0, 0, 0, 'tarif_file');
			if ($moved <= 0) {
				$err = 'Échec de l\'enregistrement du fichier temporaire.';
			} else {
				try {
					$pv = MMIFP_Ingestor::previewFile($cfg, $dest, 25);
				} catch (\Throwable $e) {
					@dol_delete_file($dest);
					$err = 'Échec du parsing : '.$e->getMessage();
				}
			}
		}
	}

	if ($err !== '') {
		print '<div class="error">'.$err.'</div><br>';
	} else {
		$previewDone = true;
		$soc = MMIFP_Ingestor::resolveSupplier($db, $conf, $cfg, $code);
		$socnom = $soc ? $soc['nom'] : '<span style="color:#c0392b;">fournisseur introuvable (societe_like '.dol_escape_htmltag(!empty($cfg['societe_like']) ? $cfg['societe_like'] : $code).')</span>';

		// Synthese : verdict d'aperçu + statut pipeline du fournisseur (avant toute écriture).
		$nbRejetsA = empty($pv['rejected']) ? 0 : count($pv['rejected']);
		$nbConflitsA = empty($pv['conflicts']) ? 0 : count($pv['conflicts']);
		$pipeA = $soc ? MMIFP_Projector::supplierPipeline($db, (int) $soc['fk_soc']) : array('ready' => false);
		$pipeBadge = $soc
			? ($pipeA['ready']
				? ' &nbsp; <span class="badge badge-status4 badge-status">✅ pipeline finalisé</span>'
				: ' &nbsp; <span class="badge badge-status8 badge-status" title="projection sous confirmation">⚠ pipeline non finalisé</span>')
			: '';

		print '<div class="div-table-responsive-no-min"><table class="border centpercent">';
		print '<tr><td class="titlefield">Fournisseur</td><td>'.$socnom.' &nbsp; <span class="opacitymedium">('.dol_escape_htmltag($code).')</span>'.$pipeBadge.'</td></tr>';
		print '<tr><td>Date d\'application</td><td><strong>'.dol_escape_htmltag($effDate).'</strong>'.($autoApply ? ' &nbsp; <span class="badge badge-status4 badge-status">projection auto le jour J</span>' : ' <span class="opacitymedium">(projection manuelle)</span>').'</td></tr>';
		print '<tr><td>Fichier</td><td>'.dol_escape_htmltag($origname).' — '.dol_print_size($_FILES['tarif_file']['size']).'</td></tr>';
		print '</table></div><br>';

		// Verdict d'aperçu : dit explicitement si l'ingestion est propre (0 écartée, 0 conflit).
		if ($nbRejetsA == 0 && $nbConflitsA == 0) {
			print '<div class="ok" style="border-left:4px solid #27ae60;padding:6px 10px;margin-bottom:10px;">'
				.'<strong>✅ Ingestion propre</strong> — '.((int) $pv['with_net']).' prix net(s), 0 ligne écartée, 0 conflit. '
				.'Le fichier peut être importé tel quel.</div>';
		} else {
			print '<div class="warning" style="margin-bottom:10px;">'
				.'<strong>⚠️ '.($nbRejetsA ? $nbRejetsA.' ligne(s) écartée(s)' : '').($nbRejetsA && $nbConflitsA ? ', ' : '').($nbConflitsA ? $nbConflitsA.' référence(s) en conflit' : '').'</strong> — '
				.'ces lignes ne seront <u>pas</u> importées ; les '.((int) $pv['with_net']).' prix net(s) valides, oui. Détail ci-dessous.</div>';
		}
		if ($soc && !$pipeA['ready']) {
			print '<div class="warning" style="margin-bottom:10px;">⚠ <strong>Pipeline de ce fournisseur non finalisé.</strong> '
				.'L\'import (staging) reste possible, mais la <u>projection</u> des prix demandera une confirmation explicite tant que le fournisseur n\'est pas marqué « prêt production ».</div>';
		}

		// Compteurs
		$cells = array(
			array('Lignes lues', $pv['total'], '#f0f4ff'),
			array('Avec prix net', $pv['with_net'], '#e8f6e8'),
			array('Avec EAN', $pv['with_ean'], '#f6f6f6'),
		);
		$nbRejets = empty($pv['rejected']) ? 0 : count($pv['rejected']);
		if ($nbRejets) {
			$cells[] = array('Écartées', $nbRejets, '#ffecec');
		}
		$nbConflits = empty($pv['conflicts']) ? 0 : count($pv['conflicts']);
		if ($nbConflits) {
			$cells[] = array('Réf. en conflit', $nbConflits, '#fff4e0');
		}
		if ($nbRejets) {
			print '<div class="warning" style="margin-bottom:8px;">';
			print '<b>'.$nbRejets.' ligne(s) écartée(s)</b> : le fichier contient des cellules de prix ou de remise '
				.'inexploitables. Ces lignes ne seront pas importées — un prix incertain vaut mieux absent '
				.'qu\'estimé au tarif catalogue.<br>';
			print '<table class="noborder centpercent" style="margin-top:6px;">';
			print '<tr class="liste_titre"><td>Ligne</td><td>Réf.</td><td>Motif</td></tr>';
			foreach (array_slice($pv['rejected'], 0, 25) as $rj) {
				print '<tr class="oddeven"><td>'.((int) $rj['line']).'</td><td>'
					.dol_escape_htmltag($rj['ref']).'</td><td>'.dol_escape_htmltag($rj['reason']).'</td></tr>';
			}
			print '</table>';
			if ($nbRejets > 25) {
				print '<span class="opacitymedium small">… et '.($nbRejets - 25).' autre(s).</span>';
			}
			print '</div>';
		}
		if ($nbConflits) {
			print '<div class="warning" style="margin-bottom:8px;">';
			print '<b>'.$nbConflits.' référence(s) présente(s) plusieurs fois avec des prix différents.</b><br>';
			print 'Impossible de savoir laquelle fait foi : <b>aucun prix négocié ne sera retenu</b> pour '
				.'ces références, et les lignes seront signalées pour arbitrage. Le tarif actuel reste inchangé.<br>';
			print '<table class="noborder centpercent" style="margin-top:6px;">';
			print '<tr class="liste_titre"><td>Réf.</td><td>Prix trouvés</td></tr>';
			foreach (array_slice($pv['conflicts'], 0, 25) as $cf) {
				print '<tr class="oddeven"><td>'.dol_escape_htmltag($cf['ref']).'</td><td>'
					.dol_escape_htmltag(implode(' / ', $cf['prix'])).' €</td></tr>';
			}
			print '</table>';
			if ($nbConflits > 25) {
				print '<span class="opacitymedium small">… et '.($nbConflits - 25).' autre(s).</span>';
			}
			print '</div>';
		}
		print '<div class="div-table-responsive-no-min"><table class="border centpercent"><tr class="liste_titre"><td colspan="'.count($cells).'">Aperçu — aucune écriture en base à ce stade</td></tr><tr>';
		foreach ($cells as $c) {
			print '<td class="center" style="background:'.$c[2].';"><span class="opacitymedium small">'.$c[0].'</span><br><span style="font-size:1.4em;">'.((int) $c[1]).'</span></td>';
		}
		print '</tr></table></div><br>';

		// Echantillon
		print '<div class="div-table-responsive"><table class="liste centpercent">';
		print '<tr class="liste_titre"><th>Ligne</th><th>Réf. fourn.</th><th>EAN</th><th>Désignation</th><th class="right">Catalogue</th><th class="right">Remise %</th><th class="right">Net HT</th><th>Famille</th></tr>';
		foreach ($pv['sample'] as $s) {
			print '<tr class="oddeven">';
			print '<td>'.(is_null($s['line']) ? '' : (int) $s['line']).'</td>';
			print '<td>'.dol_escape_htmltag($s['ref']).'</td>';
			print '<td>'.dol_escape_htmltag($s['ean']).'</td>';
			print '<td class="tdoverflowmax300" title="'.dol_escape_htmltag($s['label']).'">'.dol_escape_htmltag($s['label']).'</td>';
			print '<td class="right">'.(is_null($s['catalog']) ? '' : price($s['catalog'])).'</td>';
			print '<td class="right">'.(is_null($s['remise']) ? '' : price($s['remise'], 0, '', 0, 0, 2)).'</td>';
			print '<td class="right"><strong>'.(is_null($s['net']) ? '<span class="opacitymedium">—</span>' : price($s['net'])).'</strong></td>';
			print '<td>'.dol_escape_htmltag($s['cat']).'</td>';
			print '</tr>';
		}
		print '</table></div>';
		print '<span class="opacitymedium">'.count($pv['sample']).' première(s) ligne(s) affichée(s) sur '.((int) $pv['total']).'.</span><br><br>';

		// Confirmation
		print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
		print '<input type="hidden" name="token" value="'.newToken().'">';
		print '<input type="hidden" name="action" value="ingest">';
		print '<input type="hidden" name="code" value="'.dol_escape_htmltag($code).'">';
		print '<input type="hidden" name="effective_date" value="'.dol_escape_htmltag($effDate).'">';
		print '<input type="hidden" name="auto_apply" value="'.($autoApply ? 1 : 0).'">';
		print '<input type="hidden" name="source" value="'.dol_escape_htmltag($origname).'">';
		print '<input type="hidden" name="stored" value="'.dol_escape_htmltag($stored).'">';
		print '<input type="submit" class="button" value="Confirmer l\'import ('.((int) $pv['with_net']).' prix)"'.($soc ? '' : ' disabled title="fournisseur introuvable"').'>';
		print ' <a class="button button-cancel" href="'.$_SERVER['PHP_SELF'].'">Annuler</a>';
		print '</form>';
	}
}

// ---------------------------------------------------------------------------
// Etape 1 : formulaire de depot
// ---------------------------------------------------------------------------
if (!$previewDone) {
	if (!$canwrite) {
		print '<div class="warning">Droit d\'écriture requis pour importer un tarif.</div>';
	} else {
		print '<span class="opacitymedium">Déposez un fichier tarif fournisseur (XLSX / XLS / XLSM / PDF). Il sera analysé et vous verrez un aperçu avant toute écriture.</span><br><br>';
		print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'" enctype="multipart/form-data">';
		print '<input type="hidden" name="token" value="'.newToken().'">';
		print '<input type="hidden" name="action" value="preview">';
		print '<div class="div-table-responsive-no-min"><table class="border centpercent">';
		print '<tr><td class="titlefield fieldrequired">Fournisseur</td><td>'.$form->selectarray('code', $codeoptions, GETPOST('code', 'aZ09'), 1, 0, 0, '', 0, 0, 0, '', 'maxwidth200').'';
		print ' <span class="opacitymedium">codes pilotés par config</span></td></tr>';
		print '<tr><td class="fieldrequired">Date d\'application</td><td><input type="date" name="effective_date" value="'.dol_escape_htmltag(dol_print_date(dol_now(), '%Y-%m-%d')).'" class="width150"> <span class="opacitymedium">date d\'effet de la grille (= provenance ; remplace le millésime)</span></td></tr>';
		print '<tr><td>Appliquer automatiquement</td><td><label><input type="checkbox" name="auto_apply" value="1"> Projeter automatiquement les prix le jour de la date d\'application (cron), sur les produits rapprochés.</label><br><span class="opacitymedium small">Permet d\'anticiper une hausse : la grille tombe toute seule le jour J. Les retouches manuelles sont protégées.</span></td></tr>';
		print '<tr><td class="fieldrequired">Fichier tarif</td><td><input type="file" name="tarif_file" accept=".xlsx,.xls,.xlsm,.pdf"></td></tr>';
		print '</table></div><br>';
		print '<div class="center"><input type="submit" class="button" value="Analyser le fichier"></div>';
		print '</form>';
		print '<br><span class="opacitymedium small">Note : les tarifs PDF nécessitent poppler-utils (pdftotext) côté serveur. Codes disponibles : '.implode(', ', $codes).'.</span>';
	}
}

llxFooter();
$db->close();
