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
-- Pipeline d'ingestion tarifs fournisseurs (RM1800) : prix net negocie
-- article-par-article (conditions commerciales). Prioritaire sur la remise
-- famille car il integre les remises en cascade (remise 2) et les deals
-- specifiques a une reference. Une ligne = un article negocie pour une annee.

CREATE TABLE llx_mmifp_negotiated_price(
	rowid             integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity            integer DEFAULT 1 NOT NULL,
	datec             datetime NOT NULL,
	tms               timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP NOT NULL,
	fk_soc            integer NOT NULL COMMENT 'fournisseur (llx_societe.rowid)',
	supplier_code     varchar(16) NULL COMMENT 'code court fournisseur (ex: FCF)',
	valid_year        integer NOT NULL COMMENT 'millesime des conditions (ex: 2026)',
	ref_fourn         varchar(128) NOT NULL COMMENT 'reference article fournisseur',
	code_famille      varchar(32) NULL COMMENT 'code famille fournisseur (ex: CN04C)',
	price_catalog_ht  decimal(15,5) NULL COMMENT 'prix catalogue HT du document conditions',
	remise1           decimal(7,4) NULL COMMENT 'remise 1 (0-1)',
	remise2           decimal(7,4) NULL COMMENT 'remise 2 en cascade (0-1)',
	price_net_ht      decimal(15,5) NOT NULL COMMENT 'prix net negocie HT (apres cascade)',
	source_file       varchar(255) NULL COMMENT 'document source des conditions',
	note              varchar(255) NULL
) ENGINE=innodb DEFAULT CHARSET=utf8mb4;
