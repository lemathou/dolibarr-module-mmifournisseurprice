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
-- Pipeline d'ingestion tarifs fournisseurs (RM1800) : etage de pre-integration.
-- Une ligne = une ligne de catalogue fournisseur parsee, en attente de matching
-- puis de projection vers llx_product_fournisseur_price.

CREATE TABLE llx_mmifp_crawl_staging(
	rowid                          integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity                         integer DEFAULT 1 NOT NULL,
	datec                          datetime NOT NULL,
	tms                            timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP NOT NULL,
	-- Acquisition / parsing
	source_file_path               varchar(512) NOT NULL COMMENT 'chemin Nextcloud',
	source_file_hash               char(40) NOT NULL COMMENT 'SHA1 du fichier source',
	parser_name                    varchar(64) NOT NULL COMMENT 'ex: MMIFPParserFluidraPoolXlsx',
	parser_version                 varchar(16) NOT NULL,
	batch_id                       integer NOT NULL COMMENT 'fk vers llx_mmifp_crawl_batch',
	line_in_source                 integer NULL COMMENT 'n de ligne dans le source (debug)',
	-- Identite produit cote fournisseur
	fk_soc                         integer NOT NULL COMMENT 'fournisseur (llx_societe.rowid)',
	ref_fourn                      varchar(128) NULL,
	ean                            varchar(20) NULL,
	label_raw                      varchar(255) NULL,
	label_normalized               varchar(255) NULL COMMENT 'uppercase, sans accents, espace simple',
	-- Donnees tarifaires brutes
	price_catalog_ht               decimal(15,5) NULL COMMENT 'PVR catalogue HT (modele A/D)',
	price_net_ht                   decimal(15,5) NULL COMMENT 'prix net negocie HT (modele B/C)',
	currency                       varchar(3) DEFAULT 'EUR' NOT NULL,
	vat_code                       varchar(10) NULL,
	discount_pct                   decimal(7,4) NULL,
	discount_category              varchar(64) NULL COMMENT 'code famille fournisseur (ex: CN04C)',
	price_net_source               varchar(12) NULL COMMENT 'origine prix net : NEGOTIATED|GRID|NULL',
	pricing_valid_year             integer NULL COMMENT 'millesime du bareme ayant produit le net',
	hike_pct                       decimal(7,4) NULL COMMENT 'taux de hausse applique (pourcent)',
	hike_reference                 varchar(128) NULL COMMENT 'libelle/perimetre de la hausse appliquee',
	price_net_ht_post_hike         decimal(15,5) NULL COMMENT 'prix net HT apres hausse = net x (1 + hike_pct/100)',
	packaging                      varchar(64) NULL,
	delivery_days                  integer NULL,
	-- Logistique & dimensions (inputs calcul transport, communs a tous fournisseurs)
	weight_net_kg                  decimal(12,4) NULL,
	weight_gross_kg                decimal(12,4) NULL,
	volume_m3                      decimal(12,5) NULL,
	length_m                       decimal(10,4) NULL,
	width_m                        decimal(10,4) NULL,
	height_m                       decimal(10,4) NULL,
	-- Eco-contributions (reglementaire)
	deee_code                      varchar(32) NULL,
	deee_amount                    decimal(12,5) NULL,
	rep_code                       varchar(32) NULL,
	rep_amount                     decimal(12,5) NULL,
	-- Classification / origine
	customs_code                   varchar(32) NULL COMMENT 'nomenclature douaniere',
	country_origin                 varchar(64) NULL,
	-- Transport specifique fournisseur (regles/grilles)
	shipping_json                  text NULL COMMENT 'regles transport specifiques (JSON)',
	-- Couche 2 : attributs specifiques fournisseur, exploitables (JSON)
	attributes_json                text NULL COMMENT 'attributs normalises propres au fournisseur',
	-- Couche 3 : ligne source verbatim (audit, jamais requete)
	raw_blob                       text NULL COMMENT 'JSON ligne brute source pour audit',
	line_hash                      char(40) NOT NULL COMMENT 'SHA1 normalise pour idempotence',
	-- Workflow matching : PENDING|MATCHED|AMBIGUOUS|UNMATCHED|IGNORED|PROJECTED|ERROR
	match_status                   varchar(12) DEFAULT 'PENDING' NOT NULL,
	match_score                    decimal(5,4) NULL COMMENT '0-1 si fuzzy',
	match_strategy                 varchar(32) NULL COMMENT 'EAN, REF_FOURN, FUZZY_LABEL',
	fk_product                     integer NULL COMMENT 'produit Dolibarr matche',
	fk_product_fournisseur_price   integer NULL COMMENT 'ligne tarif projetee',
	needs_review                   tinyint DEFAULT 0 NOT NULL,
	reviewer_user_id               integer NULL,
	reviewed_at                    datetime NULL,
	review_note                    text NULL
) ENGINE=innodb DEFAULT CHARSET=utf8mb4;
