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
 * \file    class/mmifp_sell_pricing.class.php
 * \ingroup mmifournisseurprice
 * \brief   Calcul du prix de vente suggere : PV_HT = cost_price x coef, arrondi (RM1800).
 *
 * Le coefficient vient d'une regle de marge : par categorie produit Dolibarr,
 * sinon la regle par defaut (fk_categorie=0). Signal concurrentiel : a venir.
 */
class MMIFP_SellPricing
{
	/**
	 * Arrondi psychologique d'un prix.
	 *
	 * @param  float  $price
	 * @param  string $mode  90 | 99 | 95 | none
	 * @return float
	 */
	public static function roundPsy($price, $mode)
	{
		$price = (float) $price;
		if ($price <= 0) {
			return 0.0;
		}
		switch ($mode) {
			case '90':
				return round($price - 0.90) + 0.90;
			case '99':
				return round($price - 0.99) + 0.99;
			case '95':
				return round($price - 0.95) + 0.95;
			case 'none':
			default:
				return round($price, 2);
		}
	}

	/**
	 * Regle de marge par defaut (fk_categorie=0).
	 *
	 * @param  DoliDB $db
	 * @param  object $conf
	 * @return array  array('coef'=>float, 'rounding'=>string) ; coef 1.0 si absente
	 */
	public static function getDefaultRule($db, $conf)
	{
		$res = $db->query("SELECT coef, rounding FROM ".MAIN_DB_PREFIX."mmifp_margin_rule
			WHERE entity = ".((int) $conf->entity)." AND fk_categorie = 0 LIMIT 1");
		if ($res && ($o = $db->fetch_object($res))) {
			return array('coef' => (float) $o->coef, 'rounding' => $o->rounding);
		}
		return array('coef' => 1.0, 'rounding' => '90');
	}

	/**
	 * Resout le coefficient applicable a un produit (categorie sinon defaut).
	 * En cas de categories multiples avec regle, prend le coef le plus eleve
	 * (prudent) ; flag 'ambiguous' a vrai.
	 *
	 * @param  DoliDB $db
	 * @param  object $conf
	 * @param  int    $fk_product
	 * @param  array  $default  Regle par defaut (getDefaultRule)
	 * @return array  array('coef','rounding','source','fk_categorie','ambiguous')
	 */
	public static function resolveCoefForProduct($db, $conf, $fk_product, $default)
	{
		$sql = "SELECT m.coef, m.rounding, m.label, m.fk_categorie
			FROM ".MAIN_DB_PREFIX."categorie_product cp
			JOIN ".MAIN_DB_PREFIX."mmifp_margin_rule m
				ON m.fk_categorie = cp.fk_categorie AND m.entity = ".((int) $conf->entity)."
			WHERE cp.fk_product = ".((int) $fk_product)."
			ORDER BY m.coef DESC";
		$res = $db->query($sql);
		$rows = array();
		while ($res && ($o = $db->fetch_object($res))) {
			$rows[] = $o;
		}
		if (!empty($rows)) {
			$r = $rows[0];
			return array(
				'coef'         => (float) $r->coef,
				'rounding'     => $r->rounding,
				'source'       => 'Catégorie : '.$r->label,
				'fk_categorie' => (int) $r->fk_categorie,
				'ambiguous'    => count($rows) > 1,
			);
		}
		return array(
			'coef'         => (float) $default['coef'],
			'rounding'     => $default['rounding'],
			'source'       => 'Coef par défaut',
			'fk_categorie' => 0,
			'ambiguous'    => false,
		);
	}

	/**
	 * Prix de vente HT suggere a partir d'un cout et d'un coef.
	 *
	 * @param  float  $cost
	 * @param  float  $coef
	 * @param  string $rounding
	 * @return float
	 */
	public static function suggest($cost, $coef, $rounding)
	{
		return self::roundPsy((float) $cost * (float) $coef, $rounding);
	}
}
