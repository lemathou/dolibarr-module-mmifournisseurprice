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
-- Pipeline d'ingestion tarifs fournisseurs (RM1800) : regles de hausse tarifaire.
-- Une regle = un taux de hausse applicable a une date d'effet, sur un perimetre
-- (defaut fournisseur, une gamme, ou une famille). La resolution sur une ligne
-- prend la regle la plus specifique : FAMILLE > GAMME > DEFAULT.

CREATE TABLE llx_mmifp_supplier_hike(
	rowid           integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity          integer DEFAULT 1 NOT NULL,
	datec           datetime NOT NULL,
	tms             timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP NOT NULL,
	fk_soc          integer NOT NULL COMMENT 'fournisseur (llx_societe.rowid)',
	supplier_code   varchar(16) NULL COMMENT 'code court fournisseur (ex: FCF)',
	effective_date  date NOT NULL COMMENT 'date d''application de la hausse',
	scope_type      varchar(12) NOT NULL COMMENT 'DEFAULT|GAMME|FAMILLE',
	scope_value     varchar(32) NOT NULL DEFAULT '' COMMENT 'code gamme/famille ; vide si DEFAULT',
	hike_pct        decimal(7,4) NOT NULL COMMENT 'taux de hausse en pourcent (ex: 3.5, 15, 0)',
	label           varchar(128) NULL COMMENT 'libelle source (ex: Electrolyseurs)',
	source_file     varchar(255) NULL COMMENT 'document source de la hausse',
	note            varchar(255) NULL
) ENGINE=innodb DEFAULT CHARSET=utf8mb4;
