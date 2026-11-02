-- Copyright (C) 2026 Mathieu Moulin <mathieu@iprospective.fr>
--
-- This program is free software: you can redistribute it and/or modify
-- it under the terms of the GNU General Public License as published by
-- the Free Software Foundation, either version 3 of the License, or
-- (at your option) any later version.
--
-- This program is distributed in the hope that it will be useful,
-- but WITHOUT ANY WARRANTY; without even the implied warranty of
-- MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
-- GNU General Public License for more details.
--
-- You should have received a copy of the GNU General Public License
-- along with this program.  If not, see <https://www.gnu.org/licenses/>.
--
-- Pipeline d'ingestion tarifs fournisseurs (RM1800) : profil par fournisseur.
-- Declare la politique d'import par defaut d'un fournisseur (nature du catalogue,
-- mode d'application, modele de hausse). Surchargeable au cas par cas sur le lot
-- (llx_mmifp_crawl_batch). Un profil = une ligne par fk_soc.

CREATE TABLE llx_mmifp_supplier_profile(
	rowid              integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity             integer DEFAULT 1 NOT NULL,
	datec              datetime NOT NULL,
	tms                timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP NOT NULL,
	fk_soc             integer NOT NULL COMMENT 'fournisseur (llx_societe.rowid)',
	supplier_code      varchar(16) NULL COMMENT 'code court fournisseur (ex: FLUIDRA, CCEI)',
	catalog_kind       varchar(12) DEFAULT 'ABSOLUTE' NOT NULL COMMENT 'nature du catalogue : ABSOLUTE (grille de prix) | DELTA (grille de modification)',
	catalog_period     varchar(12) DEFAULT 'ANNUAL' NOT NULL COMMENT 'periodicite : ANNUAL | ADHOC',
	default_apply_mode varchar(16) DEFAULT 'REPLACE_STALE' NOT NULL COMMENT 'REPLACE_STALE | REPLACE_ALL | FILL | INCREMENT',
	hike_model         varchar(16) DEFAULT 'DELTA_SCOPE' NOT NULL COMMENT 'modele de hausse : DELTA_SCOPE (% par DEFAULT/GAMME/FAMILLE)',
	net_model          varchar(16) DEFAULT 'GRID' NOT NULL COMMENT 'resolution du net : GRID | NEGOTIATED | MIXED',
	pipeline_ready         tinyint(1) DEFAULT 0 NOT NULL COMMENT 'H2 : pipeline finalise/valide pour la prod (0=non finalise -> avertissement a la projection)',
	pipeline_note          varchar(255) NULL COMMENT 'H2 : note de validation du pipeline',
	pipeline_validated_by  integer NULL COMMENT 'H2 : utilisateur ayant marque le pipeline pret',
	pipeline_validated_at  datetime NULL COMMENT 'H2 : date de mise a pret du pipeline',
	label              varchar(128) NULL COMMENT 'libelle lisible du profil',
	note               varchar(255) NULL
) ENGINE=innodb DEFAULT CHARSET=utf8mb4;
