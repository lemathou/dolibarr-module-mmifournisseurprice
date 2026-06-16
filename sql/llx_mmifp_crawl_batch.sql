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
-- Pipeline d'ingestion tarifs fournisseurs (RM1800) : un lot d'ingestion
-- (un fichier catalogue parsé pour un fournisseur donné).

CREATE TABLE llx_mmifp_crawl_batch(
	rowid               integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity              integer DEFAULT 1 NOT NULL,
	datec               datetime NOT NULL,
	tms                 timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP NOT NULL,
	fk_soc              integer NOT NULL,
	source_files        text NOT NULL,
	status              varchar(16) DEFAULT 'CREATED' NOT NULL,
	grid_kind           varchar(12) DEFAULT 'ABSOLUTE' NOT NULL COMMENT 'nature de l''import : ABSOLUTE (grille de prix) | DELTA (grille de modification)',
	apply_mode          varchar(16) DEFAULT 'REPLACE_STALE' NOT NULL COMMENT 'REPLACE_STALE | REPLACE_ALL | FILL | INCREMENT',
	valid_year          integer NULL COMMENT 'millesime de la grille (ex: 2026)',
	effective_date      date NULL COMMENT 'date d''effet de la grille/hausse',
	auto_apply          tinyint(1) DEFAULT 0 NOT NULL COMMENT 'grille a projeter automatiquement a effective_date (opt-in)',
	auto_applied_at     datetime NULL COMMENT 'horodatage de la projection auto par le cron (NULL = pas encore)',
	grid_label          varchar(128) NULL COMMENT 'libelle lisible de la grille (ex: FLUIDRA tarif mars 2026)',
	nb_items_parsed     integer DEFAULT 0 NOT NULL,
	nb_items_matched    integer DEFAULT 0 NOT NULL,
	nb_items_ambiguous  integer DEFAULT 0 NOT NULL,
	nb_items_unmatched  integer DEFAULT 0 NOT NULL,
	nb_items_projected  integer DEFAULT 0 NOT NULL,
	triggered_by        integer NOT NULL,
	log                 mediumtext
) ENGINE=innodb DEFAULT CHARSET=utf8mb4;
