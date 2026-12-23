#!/bin/php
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
 * \file    scripts/mmifp_selftest.php
 * \ingroup mmifournisseurprice
 * \brief   Tests unitaires des fonctions pures du module (RM1800).
 *
 * Sans dependance : ni PHPUnit, ni composer, ni base de donnees, ni Dolibarr.
 * Les classes testees ici se chargent en PHP nu, c'est ce qui rend ces tests
 * possibles et rapides. Tout ce qui exige $db/$user/$conf n'a pas sa place ici.
 *
 *   php scripts/mmifp_selftest.php          tout
 *   php scripts/mmifp_selftest.php num      un groupe
 *
 * Sortie : une ligne par echec, un resume. Code de sortie 1 si un test echoue,
 * pour un usage en pre-commit ou en integration.
 */

require_once __DIR__.'/../class/mmifp_generic_xlsx_parser.class.php';
require_once __DIR__.'/../class/mmifp_price_journal.class.php';
require_once __DIR__.'/../class/mmifp_staging_item.class.php';

$only = isset($argv[1]) ? $argv[1] : '';
$ok = 0;
$failures = array();
$group = '';

/**
 * Compare deux valeurs et enregistre le resultat.
 *
 * @param  string $what     Ce qui est teste
 * @param  mixed  $expected Attendu
 * @param  mixed  $actual   Obtenu
 * @return void
 */
function check($what, $expected, $actual)
{
	global $ok, $failures, $group;
	// Comparaison stricte : distinguer null (vide) de false (illisible) est
	// precisement l'objet du correctif A4.
	$same = ($expected === $actual)
		|| (is_float($expected) && is_float($actual) && abs($expected - $actual) < 0.000001);
	if ($same) {
		$ok++;
		return;
	}
	$fmt = function ($v) {
		if ($v === null)  { return 'null'; }
		if ($v === false) { return 'false (illisible)'; }
		if ($v === true)  { return 'true'; }
		if (is_string($v)) { return "'".$v."'"; }
		return (string) $v;
	};
	$failures[] = $group.' : '.$what."\n      attendu ".$fmt($expected)."  obtenu ".$fmt($actual);
}

// ---------------------------------------------------------------------------
// num() — conversion des cellules prix / remise
// C'est la fonction du bug A4 : une cellule illisible retombait sur null, la
// remise etait tenue pour absente, et le prix CATALOGUE partait comme prix net.
// ---------------------------------------------------------------------------
if ($only === '' || $only === 'num') {
	$group = 'num()';
	$N = array('MMIFP_GenericXlsxParser', 'num');

	// Cellule vide -> null (absence legitime)
	check('chaine vide',            null, call_user_func($N, ''));
	check('null',                   null, call_user_func($N, null));
	check('espaces seuls',          null, call_user_func($N, '   '));

	// Cellule renseignee mais illisible -> false (a signaler, JAMAIS degrader)
	check('#N/A (CF GROUP)',        false, call_user_func($N, '#N/A'));
	check('#REF!',                  false, call_user_func($N, '#REF!'));
	check('"Pa Net" (POOLSTAR)',    false, call_user_func($N, 'Pa Net'));
	check('texte libre',            false, call_user_func($N, 'nous consulter'));
	check('tiret',                  false, call_user_func($N, '-'));

	// Nombres au format francais
	check('decimal virgule',        123.45, call_user_func($N, '123,45'));
	check('decimal point',          123.45, call_user_func($N, '123.45'));
	check('entier',                 42.0,   call_user_func($N, '42'));
	check('milliers espace',        1234.56, call_user_func($N, '1 234,56'));
	check('insecable U+00A0',       1234.56, call_user_func($N, "1\xc2\xa0234,56"));
	check('insecable etroit U+202F', 1234.56, call_user_func($N, "1\xe2\x80\xaf234,56"));

	// Symboles
	check('euro colle',             99.9,  call_user_func($N, '99,9€'));
	check('euro espace',            99.9,  call_user_func($N, '99,9 €'));
	check('mention EUR',            99.9,  call_user_func($N, '99,9 EUR'));
	check('pourcentage litteral',   42.0,  call_user_func($N, '42%'));

	// Format anglo-saxon
	check('milliers virgule',       1234.56, call_user_func($N, '1,234.56'));
	check('milliers virgule long',  1234567.0, call_user_func($N, '1,234,567'));

	// Negatifs
	check('negatif signe',          -0.45, call_user_func($N, '-0,45'));
	check('negatif parentheses',    -0.45, call_user_func($N, '(0,45)'));

	// Zero : une valeur, pas une absence
	check('zero',                   0.0,   call_user_func($N, '0'));
	check('zero decimal',           0.0,   call_user_func($N, '0,00'));
}

// ---------------------------------------------------------------------------
// fingerprint() — idempotence de l'application d'un bareme
// Regression connue : un cast en int ecrasait la date ((int)'2026-06-16' = 2026),
// deux grilles d'une meme annee devenaient indiscernables.
// ---------------------------------------------------------------------------
if ($only === '' || $only === 'fingerprint') {
	$group = 'fingerprint()';
	$F = array('MMIFP_PriceJournal', 'fingerprint');

	$a = call_user_func($F, '2026-06-16', null, 100.0);
	$b = call_user_func($F, '2026-11-02', null, 100.0);
	check('deux grilles de la meme annee different', true, $a !== $b);

	check('meme entree, meme empreinte', $a, call_user_func($F, '2026-06-16', null, 100.0));
	check('espaces sans effet',          $a, call_user_func($F, ' 2026-06-16 ', null, 100.0));

	$c = call_user_func($F, '2026-06-16', null, 100.01);
	check('un prix different change l empreinte', true, $a !== $c);

	$d = call_user_func($F, '2026-06-16', '2026-05-01', 100.0);
	check('une hausse change l empreinte', true, $a !== $d);

	check('centimes distingues', true,
		call_user_func($F, '2026-01-01', null, 10.10) !== call_user_func($F, '2026-01-01', null, 10.11));
}

// ---------------------------------------------------------------------------
// buildLabel() — qualification lisible portee au journal
// Regression connue : le prefixe etait le litteral 'FLUIDRA', quel que soit
// le fournisseur du lot.
// ---------------------------------------------------------------------------
if ($only === '' || $only === 'label') {
	$group = 'buildLabel()';
	$B = array('MMIFP_PriceJournal', 'buildLabel');

	$negocie = (object) array('price_net_source' => 'NEGOTIATED', 'discount_category' => null,
		'discount_pct' => null, 'hike_pct' => null, 'pricing_valid_year' => 2026);
	check('le prefixe est le vrai fournisseur',
		'JM COVER 17/06/2026 — prix négocié',
		call_user_func($B, $negocie, 'JM COVER', '2026-06-17'));

	check('sans date, repli sur le millesime',
		'JM COVER 2026 — prix négocié',
		call_user_func($B, $negocie, 'JM COVER', null));

	$grille = (object) array('price_net_source' => 'GRID', 'discount_category' => 'FI03F',
		'discount_pct' => 42.0, 'hike_pct' => null, 'pricing_valid_year' => 2026);
	check('remise par famille',
		'ACWA 01/01/2026 — remise FI03F 42 %',
		call_user_func($B, $grille, 'ACWA', '2026-01-01'));

	$avecHausse = (object) array('price_net_source' => 'NEGOTIATED', 'discount_category' => null,
		'discount_pct' => null, 'hike_pct' => 3.5, 'pricing_valid_year' => 2026);
	check('hausse mentionnee',
		'FLUIDRA 01/05/2026 — prix négocié + hausse +3.5 %',
		call_user_func($B, $avecHausse, 'FLUIDRA', '2026-05-01'));
}

// ---------------------------------------------------------------------------
// normalizeEan() — code-barres
// ---------------------------------------------------------------------------
if ($only === '' || $only === 'ean') {
	$group = 'normalizeEan()';
	$E = array('MMIFP_StagingItem', 'normalizeEan');

	check('EAN13 nominal', '3487000012345', call_user_func($E, '3487000012345'));
	check('espaces retires', '3487000012345', call_user_func($E, ' 3487000012345 '));
	check('vide -> null',    null, call_user_func($E, ''));
	check('texte -> null',   null, call_user_func($E, 'sans code'));
}

// ---------------------------------------------------------------------------
// Resume
// ---------------------------------------------------------------------------
$total = $ok + count($failures);
print "\n";
if (empty($failures)) {
	print "OK — ".$total." assertions\n";
	exit(0);
}
print "ECHECS (".count($failures)." sur ".$total.") :\n\n";
foreach ($failures as $f) {
	print "  - ".$f."\n";
}
print "\n";
exit(1);
