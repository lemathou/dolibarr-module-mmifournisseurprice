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
-- Pipeline d'ingestion tarifs fournisseurs (RM1800) : regles de marge pour le
-- prix de vente. Un coefficient multiplicateur par categorie produit Dolibarr
-- (fk_categorie=0 = regle par defaut). PV_HT = cost_price x coef, puis arrondi.

CREATE TABLE llx_mmifp_margin_rule(
	rowid          integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity         integer DEFAULT 1 NOT NULL,
	datec          datetime NOT NULL,
	tms            timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP NOT NULL,
	fk_categorie   integer NOT NULL DEFAULT 0 COMMENT 'categorie produit (0 = regle par defaut)',
	label          varchar(128) NULL COMMENT 'libelle categorie (cache lisible)',
	coef           decimal(8,4) NOT NULL COMMENT 'coefficient multiplicateur PV = cost x coef',
	rounding       varchar(8) DEFAULT '90' NOT NULL COMMENT 'arrondi : 90 | 99 | 95 | none',
	note           varchar(255) NULL
) ENGINE=innodb DEFAULT CHARSET=utf8mb4;
