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
-- Pipeline d'ingestion tarifs fournisseurs (RM1800) : journal qualifie des
-- applications de prix d'achat sur les tarifs reels (llx_product_fournisseur_price).
-- Un enregistrement = une modification de prix tracee (ancien -> nouveau), avec
-- sa cause (bareme/hausse/negocie/manuel), son lot d'origine, et une empreinte
-- d'idempotence (rejouer une grille deja appliquee = no-op).

CREATE TABLE llx_mmifp_price_application(
	rowid                          integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity                         integer DEFAULT 1 NOT NULL,
	datec                          datetime NOT NULL COMMENT 'date d''application',
	fk_soc                         integer NOT NULL COMMENT 'fournisseur',
	fk_product                     integer NOT NULL COMMENT 'produit Dolibarr',
	fk_product_fournisseur_price   integer NULL COMMENT 'ligne tarif fournisseur impactee',
	fk_batch                       integer NULL COMMENT 'lot d''ingestion source',
	fk_staging                     integer NULL COMMENT 'ligne staging source',
	ref_fourn                      varchar(128) NULL,
	source_type                    varchar(16) NOT NULL COMMENT 'NEGOTIATED|GRID|CATALOG|MANUAL|CREATE',
	source_label                   varchar(255) NULL COMMENT 'qualification lisible de la modif',
	valid_year                     integer NULL COMMENT 'millesime du bareme applique (legacy, derive de effective_date)',
	effective_date                 date NULL COMMENT 'date d''effet de la grille appliquee (provenance par date)',
	hike_date                      date NULL COMMENT 'date d''effet de la hausse appliquee',
	old_price_ht                   decimal(15,5) NULL COMMENT 'prix d''achat avant',
	new_price_ht                   decimal(15,5) NOT NULL COMMENT 'prix d''achat apres',
	delta_pct                      decimal(9,4) NULL COMMENT 'variation % vs ancien',
	fingerprint                    char(40) NOT NULL COMMENT 'empreinte idempotence (millesime|hausse|prix)',
	fk_user                        integer NULL COMMENT 'auteur',
	note                           varchar(255) NULL,
	-- R1 : historique reversible (rollback). Le ledger EST l'historique ; une
	-- annulation est un enregistrement de plus (entry_type=ROLLBACK) et marque
	-- l'application annulee status=REVERTED. Snapshot du PV pour restaurer a
	-- l'identique (achat <-> vente lies).
	entry_type                     varchar(12) DEFAULT 'APPLY' NOT NULL COMMENT 'R1 : APPLY|ROLLBACK',
	status                         varchar(12) DEFAULT 'APPLIED' NOT NULL COMMENT 'R1 : APPLIED|REVERTED (application annulee)',
	fk_reverts                     integer NULL COMMENT 'R1 : pour une ligne ROLLBACK, rowid de l''application annulee',
	fk_rollback_group              integer NULL COMMENT 'R1 : regroupe les lignes d''un rollback de masse (1 run)',
	old_sell_ht                    decimal(15,5) NULL COMMENT 'R1 : PV de base avant l''application (snapshot)',
	new_sell_ht                    decimal(15,5) NULL COMMENT 'R1 : PV de base apres l''application',
	sell_changed                   tinyint(1) DEFAULT 0 NOT NULL COMMENT 'R1 : 1 si l''application a bouge un PV',
	sell_snapshot                  text NULL COMMENT 'R1 : JSON multi-niveaux {level:{old,new}} si multiprice, sinon NULL'
) ENGINE=innodb DEFAULT CHARSET=utf8mb4;
