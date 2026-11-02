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
-- Pipeline d'ingestion tarifs fournisseurs (RM1800) : taxonomie famille/gamme.
-- Notion REUTILISABLE et decouplee des ingestions : une famille fournisseur
-- (ex. FLUIDRA "CN04C / RACCORDS", gamme "C / Construction") porte son taux de
-- remise negocie par annee. Reutilisee par chaque crawl du meme fournisseur.

CREATE TABLE llx_mmifp_supplier_famille(
	rowid           integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity          integer DEFAULT 1 NOT NULL,
	datec           datetime NOT NULL,
	tms             timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP NOT NULL,
	fk_soc          integer NOT NULL COMMENT 'fournisseur (llx_societe.rowid)',
	supplier_code   varchar(16) NULL COMMENT 'code court fournisseur (ex: FCF)',
	valid_year      integer NOT NULL COMMENT 'millesime du bareme (ex: 2026)',
	code_famille    varchar(32) NOT NULL COMMENT 'code famille fournisseur (ex: CN04C)',
	label_famille   varchar(128) NULL COMMENT 'libelle famille (ex: RACCORDS)',
	gamme_code      varchar(16) NULL COMMENT 'code gamme commerciale (ex: C)',
	gamme_label     varchar(128) NULL COMMENT 'libelle gamme (ex: Construction)',
	remise          decimal(7,4) NULL COMMENT 'taux de remise base 0-1 ; NULL = a arbitrer',
	fk_categorie    integer NULL COMMENT 'pont optionnel vers categorie produit Dolibarr',
	source_file     varchar(255) NULL COMMENT 'document source du bareme',
	note            varchar(255) NULL
) ENGINE=innodb DEFAULT CHARSET=utf8mb4;
