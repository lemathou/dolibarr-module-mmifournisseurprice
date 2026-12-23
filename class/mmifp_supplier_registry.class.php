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
 * \file    class/mmifp_supplier_registry.class.php
 * \ingroup mmifournisseurprice
 * \brief   Registre des configs fournisseurs — VIDE par défaut (DEC1, découplage).
 *
 * Le moteur générique ne connaît AUCUN fournisseur en propre. Les configs (et les
 * parsers dédiés) sont fournies par un module tiers (ex. le module Pisceen
 * ylvfournisseurpricepiscine) qui les enregistre ici via le hook 'mmifpRegisterSuppliers'
 * (contexte 'mmifpsuppliers'). Ainsi le module reste mutualisable : sans module
 * d'alimentation, codes() est vide et le moteur est nu (mais fonctionnel).
 *
 * Format d'une config : cf. MMIFP_GenericXlsxParser (mapping de colonnes par mots-clés,
 * sélection de feuille, report de sections...) et l'option parser_class/parser_file pour
 * un parser dédié (PDF, layout spécifique).
 */
class MMIFP_SupplierRegistry
{
	/** @var array<string,array> Configs enregistrées (code majuscule => config). */
	protected static $configs = array();

	/** @var bool Amorçage effectué (hook déclenché une seule fois). */
	protected static $booted = false;

	/**
	 * Enregistre (ou écrase) la config d'un fournisseur. Appelé par les modules
	 * d'alimentation depuis le hook 'mmifpRegisterSuppliers'.
	 *
	 * @param  string $code Code fournisseur
	 * @param  array  $cfg  Config (format MMIFP_GenericXlsxParser / parser dédié)
	 * @return void
	 */
	public static function register($code, array $cfg)
	{
		self::$configs[strtoupper(trim((string) $code))] = $cfg;
	}

	/**
	 * Amorçage : déclenche une fois le hook qui laisse les modules tiers s'enregistrer.
	 * Idempotent. On pose le drapeau AVANT de déclencher le hook pour qu'un appel
	 * imbriqué (register -> get) ne relance pas l'amorçage.
	 *
	 * @param  DoliDB|null $db
	 * @return void
	 */
	public static function boot($db = null)
	{
		if (self::$booted) {
			return;
		}
		self::$booted = true;
		if ($db === null) {
			global $db;
		}
		if (empty($db)) {
			return; // hors contexte Dolibarr : rien à amorcer
		}
		require_once DOL_DOCUMENT_ROOT.'/core/class/hookmanager.class.php';
		$hm = new HookManager($db);
		$hm->initHooks(array('mmifpsuppliers'));
		$parameters = array();
		$object = null;
		$action = '';
		$hm->executeHooks('mmifpRegisterSuppliers', $parameters, $object, $action);
	}

	/**
	 * Config d'un fournisseur (code en majuscules), ou null si absente.
	 *
	 * @param  string $supplierCode
	 * @return array|null
	 */
	public static function get($supplierCode)
	{
		self::boot();
		$key = strtoupper(trim((string) $supplierCode));
		return isset(self::$configs[$key]) ? self::$configs[$key] : null;
	}

	/**
	 * Codes fournisseurs connus (après amorçage).
	 *
	 * @return array
	 */
	public static function codes()
	{
		self::boot();
		return array_keys(self::$configs);
	}

	/**
	 * Toutes les configs connues (après amorçage).
	 *
	 * @return array<string,array>
	 */
	public static function all()
	{
		self::boot();
		return self::$configs;
	}

	/**
	 * Réinitialise le registre (tests uniquement).
	 *
	 * @return void
	 */
	public static function reset()
	{
		self::$configs = array();
		self::$booted = false;
	}
}
