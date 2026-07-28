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
 * \file    class/mmifp_supplier_config.class.php
 * \ingroup mmifournisseurprice
 * \brief   Registre des configs fournisseurs pour le parser XLSX generique (RM1800).
 *
 * Chaque config decrit comment lire le fichier d'un fournisseur de la famille
 * "net par ligne" (MMIFP_GenericXlsxParser) : selection de feuille, mapping des
 * colonnes par mots-cles, report de sections, categorie de remise. Ajouter un
 * fournisseur de cette famille = ajouter une entree ici (zero code).
 *
 * Format d'une config :
 *   'parser_name'              => identifiant du parser (trace dans le staging)
 *   'supplier_code'            => code court fournisseur
 *   'sheet'                    => array('mode'=>'first'|'all'|'title', 'title'=>'...')
 *   'section_carry'            => bool (lignes ref-seule = sous-titres reportes)
 *   'carry_fields'             => array de champs qui se propagent vers le bas
 *   'discount_category_field'  => champ servant de cle de remise (ou null)
 *   'fields'                   => map champ => regles d'en-tete. Champs reconnus :
 *       ref, net, catalog, remise, ean, label (coeur) ; eco, weight/weight_net,
 *       weight_gross, customs (proprietes dediees) ; tout autre => attributs.
 *       Regle : array('equals'=>'X') ou array('has'=>array(...),'not'=>array(...)).
 *       Plusieurs regles par champ = OU logique.
 */

class MMIFP_SupplierConfig
{
	/**
	 * Retourne la config d'un fournisseur (code en majuscules), ou null si absente.
	 *
	 * @param  string $supplierCode
	 * @return array|null
	 */
	public static function get($supplierCode)
	{
		$all = self::all();
		$key = strtoupper(trim($supplierCode));
		return isset($all[$key]) ? $all[$key] : null;
	}

	/**
	 * Liste des codes fournisseurs pilotes par config.
	 *
	 * @return array
	 */
	public static function codes()
	{
		return array_keys(self::all());
	}

	/**
	 * Toutes les configs connues.
	 *
	 * @return array<string,array>
	 */
	public static function all()
	{
		return array(
			'ACWA' => array(
				'parser_name'             => 'acwa_xlsx',
				'supplier_code'           => 'ACWA',
				'societe_like'            => 'ACWA%',
				'supports_regex'          => '/acwa|grilletarifaire|bio.?pool/i',
				'sheet'                   => array('mode' => 'first'),
				'section_carry'           => false,
				'discount_category_field' => 'fam_code',
				'fields' => array(
					'ref'            => array(array('has' => array('CODE ARTICLE'), 'not' => array('VOTRE'))),
					'net'            => array(array('has' => array('PRIX NET'))),
					'catalog'        => array(array('has' => array('PRIX PUBLIC'))),
					'remise'         => array(array('equals' => 'REMISE')),
					'label'          => array(array('has' => array('DESIGNATION'))),
					'ean'            => array(array('has' => array('EAN'), 'not' => array('SPECIFIQUE'))),
					'fam_code'       => array(array('equals' => 'CODE')),
					'fam_label'      => array(array('has' => array('FAMILLE TARIFAIRE'))),
					'marque'         => array(array('equals' => 'MARQUE')),
					'grande_famille' => array(array('has' => array('GRANDE FAMILLE'))),
					'weight'         => array(array('has' => array('POIDS'))),
					'customs'        => array(array('has' => array('HS CODE'))),
					'date_debut'     => array(array('has' => array('DATE DEBUT'))),
					'date_fin'       => array(array('has' => array('DATE DE FIN'))),
				),
			),

			'APF' => array(
				'parser_name'             => 'apf_xlsx',
				'supplier_code'           => 'APF',
				'societe_like'            => 'APF%',
				'supports_regex'          => '/apf|pool.?design/i',
				'sheet'                   => array('mode' => 'first'),
				'section_carry'           => false,
				'discount_category_field' => 'fam_code',
				'fields' => array(
					'ref'            => array(array('has' => array('REFERENCE'))),
					'net'            => array(array('has' => array('PRIX REMISE'))),
					'catalog'        => array(array('has' => array('PRIX PUBLIC'))),
					'remise'         => array(array('equals' => 'REMISE')),
					'label'          => array(array('has' => array('DESIGNATION'))),
					'fam_code'       => array(array('has' => array('CODE FAMILLE'))),
					'grande_famille' => array(array('has' => array('CENTRALISATRICE'))),
					'fam_label'      => array(array('equals' => 'FAMILLE')),
					'weight_gross'   => array(array('has' => array('POIDS BRUT'))),
					'weight_net'     => array(array('has' => array('POIDS NET'))),
					'unite'          => array(array('equals' => 'UNITE')),
				),
			),

			// APF "update" (fichier UPDATE-APF-...) : MEME structure que le catalogue APF, mais
			// avec une colonne M "Prix majore" en plus = nouveau prix d'achat (formule =K x taux,
			// confirme par Yann : base sur le prix d'achat). Le seul changement vs 'APF' est donc
			// le NET, lu en colonne M au lieu de K ("Prix remise"). Code alphanumerique (page web).
			'APFUPDATE' => array(
				'parser_name'             => 'apf_update_xlsx',
				'supplier_code'           => 'APF',
				'societe_like'            => 'APF%',
				'supports_regex'          => '/apf.*(update|maj)|update.*apf/i',
				'sheet'                   => array('mode' => 'first'),
				'section_carry'           => false,
				'discount_category_field' => 'fam_code',
				'fields' => array(
					'ref'            => array(array('has' => array('REFERENCE'))),
					'net'            => array(array('has' => array('PRIX MAJORE'))),
					'catalog'        => array(array('has' => array('PRIX PUBLIC'))),
					'remise'         => array(array('equals' => 'REMISE')),
					'label'          => array(array('has' => array('DESIGNATION'))),
					'fam_code'       => array(array('has' => array('CODE FAMILLE'))),
					'grande_famille' => array(array('has' => array('CENTRALISATRICE'))),
					'fam_label'      => array(array('equals' => 'FAMILLE')),
					'weight_gross'   => array(array('has' => array('POIDS BRUT'))),
					'weight_net'     => array(array('has' => array('POIDS NET'))),
					'unite'          => array(array('equals' => 'UNITE')),
				),
			),

			'HYDRALIANS' => array(
				'parser_name'             => 'hydralians_xlsx',
				'supplier_code'           => 'HYDRALIANS',
				'societe_like'            => 'HYDRALIANS%',
				'supports_regex'          => '/hydralians|ldd|alkor|hayward|pentair|soprema/i',
				'sheet'                   => array('mode' => 'title', 'title' => 'Export'),
				'section_carry'           => true,
				'skip_zero_price'         => true,
				'discount_category_field' => null,
				'fields' => array(
					'ref'              => array(array('equals' => 'CODAG')),
					'net'              => array(array('has' => array('PX', 'NET'))),
					'ean'              => array(array('has' => array('GENCOD'))),
					'label'            => array(array('has' => array('DESIGNATION'))),
					'ref_constructeur' => array(array('has' => array('REF', 'FOURN'))),
					'transport'        => array(array('has' => array('TRANSPORT'))),
				),
			),

			'FILTRINOV' => array(
				'parser_name'    => 'filtrinov_pdf',
				'supplier_code'  => 'FILTRINOV',
				'societe_like'   => 'FILTRINOV%',
				'supports_regex' => '/\.pdf$/i',
				'parser_class'   => 'MMIFP_PdfFiltrinovParser',
				'parser_file'    => 'mmifp_parser_filtrinov_pdf.class.php',
			),

			// ASCOMAT : catalogue PDF (prix PUBLIC HT/TTC) x remise (Conditions2024.pdf).
			// Parser dedie : extraction ref/HT + remise par famille (defaut 42 %). La justesse
			// de la remise par produit est a valider sur donnees reelles (cf. divergence dev/prod).
			'ASCOMAT' => array(
				'parser_name'    => 'ascomat_pdf',
				'supplier_code'  => 'ASCOMAT',
				'societe_like'   => 'ASCOMAT%',
				'supports_regex' => '/ascomat|catalogue.*(pro|piscine)/i',
				'parser_class'   => 'MMIFP_PdfAscomatParser',
				'parser_file'    => 'mmifp_parser_ascomat_pdf.class.php',
				'default_remise' => 42,
			),

			'JM' => array(
				'parser_name'             => 'jm_xlsx',
				'supplier_code'           => 'JM',
				'societe_like'            => 'JM%',
				'supports_regex'          => '/\.xls[xm]?$/i',
				'sheet'                   => array('mode' => 'all'),
				'section_carry'           => true,
				'skip_zero_price'         => true,
				'discount_category_field' => null,
				'fields' => array(
					'ref'     => array(array('equals' => 'REFERENCE')),
					'label'   => array(array('has' => array('DESIGNATION'))),
					'catalog' => array(array('has' => array('PRIX PUBLIC'))),
					'net'     => array(array('has' => array('PRIX NET'))),
					'remise'  => array(array('has' => array('REMISE'))),
				),
			),

			'CF GROUP' => array(
				'parser_name'             => 'cfgroup_xlsx',
				'supplier_code'           => 'CFGROUP',
				'societe_like'            => 'CF GROUP%',
				'supports_regex'          => '/cf.?group|conditions.*commerciales|dercya/i',
				'sheet'                   => array('mode' => 'title', 'title' => 'prix net'),
				'section_carry'           => true,
				'skip_zero_price'         => true,
				'discount_category_field' => null,
				'fields' => array(
					'ref'        => array(array('equals' => 'REF')),
					'net'        => array(array('has' => array('PRIX NET'))),
					'catalog'    => array(array('has' => array('TARIF'), 'not' => array('NET'))),
					'remise'     => array(array('equals' => 'REMISE')),
					'label'      => array(array('has' => array('LIBELLE'))),
					'ean'        => array(array('has' => array('BARRE'))),
					'weight'     => array(array('has' => array('POIDS'))),
					'transport'  => array(array('has' => array('PORT'))),
					'ref_equiv'  => array(array('has' => array('EQUIVALENTE'))),
				),
			),

			// CF GROUP a 4 divisions aux structures DIFFERENTES (pas un clone de DEL) :
			// DEL (ci-dessus) ; AQX et SUR MESURE = net-par-ligne mais feuilles/colonnes
			// distinctes -> une config par division, toutes resolues sur la meme societe
			// via societe_like. CAB = matrice configurateur (hors net-par-ligne) : non
			// traite ici, decision Yann. Codes alphanumeriques (compat page web GETPOST aZ09).
			'CFGROUPAQX' => array(
				'parser_name'             => 'cfgroup_aqx_xlsx',
				'supplier_code'           => 'CFGROUP',
				'societe_like'            => 'CF GROUP%',
				'supports_regex'          => '/aqualux|aqx|equipement/i',
				'sheet'                   => array('mode' => 'title', 'title' => 'Equipement'),
				'section_carry'           => true,
				'skip_zero_price'         => true,
				'discount_category_field' => null,
				'fields' => array(
					'ref'       => array(array('has' => array('REFERENCE'))),
					'ean'       => array(array('equals' => 'EAN')),
					'label'     => array(array('has' => array('LIBELLE'))),
					'catalog'   => array(array('has' => array('PRIX BRUT'))),
					'remise'    => array(array('equals' => 'REMISE')),
					'net'       => array(array('has' => array('PRIX NET'))),
					'transport' => array(array('has' => array('PORT'))),
				),
			),

			'CFGROUPSM' => array(
				'parser_name'             => 'cfgroup_sm_xlsx',
				'supplier_code'           => 'CFGROUP',
				'societe_like'            => 'CF GROUP%',
				'supports_regex'          => '/sur.?mesure|outillage/i',
				'sheet'                   => array('mode' => 'title', 'title' => 'prix net'),
				'section_carry'           => false,
				'skip_zero_price'         => true,
				'discount_category_field' => null,
				'fields' => array(
					'ref'   => array(array('has' => array('REFERENCE'))),
					'label' => array(array('has' => array('DESIGNATION'))),
					'net'   => array(array('has' => array('PRIX NET'))),
				),
			),

			'POOLSTAR' => array(
				'parser_name'             => 'poolstar_xlsx',
				'supplier_code'           => 'POOLSTAR',
				'societe_like'            => 'POOLSTAR%',
				'supports_regex'          => '/poolstar|tarif.*general/i',
				'sheet'                   => array('mode' => 'title', 'title' => 'TARIF'),
				'section_carry'           => true,
				'carry_fields'            => array('fam_remise'),
				'discount_category_field' => null,
				'fields' => array(
					'ref'           => array(array('has' => array('REFERENCE'))),
					'catalog'       => array(array('has' => array('TARIF', 'HT'), 'not' => array('TTC'))),
					'remise'        => array(array('has' => array('REMISE', '2026'), 'not' => array('QUANT', '2025'))),
					'ean'           => array(array('has' => array('EAN'))),
					'label'         => array(array('has' => array('DESIGNATION'))),
					'eco'           => array(array('has' => array('DEEE'))),
					'fam_remise'    => array(array('has' => array('FAMILLE', 'REMISE'))),
					'fam_transport' => array(array('has' => array('FAMILLE', 'TRANSPORT'))),
				),
			),
		);
	}
}
