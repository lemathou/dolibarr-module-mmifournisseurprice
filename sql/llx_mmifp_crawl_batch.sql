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
	nb_items_parsed     integer DEFAULT 0 NOT NULL,
	nb_items_matched    integer DEFAULT 0 NOT NULL,
	nb_items_ambiguous  integer DEFAULT 0 NOT NULL,
	nb_items_unmatched  integer DEFAULT 0 NOT NULL,
	nb_items_projected  integer DEFAULT 0 NOT NULL,
	triggered_by        integer NOT NULL,
	log                 mediumtext
) ENGINE=innodb DEFAULT CHARSET=utf8mb4;
