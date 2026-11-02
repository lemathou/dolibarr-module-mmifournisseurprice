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
 * \file    class/mmifp_supplier_parser.class.php
 * \ingroup mmifournisseurprice
 * \brief   Interface commune des parseurs de catalogues fournisseurs (pipeline d'ingestion, RM1800).
 */

/**
 * Contrat que chaque adaptateur de catalogue fournisseur doit implementer.
 * Un parseur transforme un fichier source (XLSX/CSV/PDF...) en une suite de
 * MMIFP_StagingItem prets a etre inseres dans llx_mmifp_crawl_staging.
 */
interface MMIFP_SupplierParser
{
	/**
	 * Ce parseur sait-il traiter ce fichier ?
	 *
	 * @param  string $filePath  Chemin local du fichier source
	 * @return bool
	 */
	public function supports($filePath);

	/**
	 * Parse le fichier et produit les lignes de staging une a une (generateur, faible empreinte memoire).
	 *
	 * @param  string $filePath  Chemin local du fichier source
	 * @return \Generator         Suite de MMIFP_StagingItem
	 */
	public function parse($filePath);

	/**
	 * Metadonnees du parseur (nom, version, code fournisseur cible).
	 *
	 * @return array
	 */
	public function getMetadata();
}
