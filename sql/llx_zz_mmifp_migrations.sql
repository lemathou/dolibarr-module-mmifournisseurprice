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
-- ============================================================================
-- Migrations de schema du module (RM1800)
--
-- POURQUOI CE FICHIER
-- A l'activation d'un module, Dolibarr rejoue tous les sql/llx_*.sql, mais
-- run_sql() TOLERE l'erreur "table deja existante" (admin.lib.php, liste
-- $okerrors) : sur une base ou la table existe deja, le CREATE TABLE est donc
-- saute en silence et les colonnes ajoutees depuis n'arrivent JAMAIS.
-- Verifie par simulation le 2026-07-21 : table d'avant T6 en place, module
-- reactive -> 0 colonne sur 3 ajoutee.
--
-- Les ALTER ci-dessous comblent cet ecart. Ils sont idempotents sans aucune
-- precaution : "colonne deja existante" (DB_ERROR_COLUMN_ALREADY_EXISTS) et
-- "table inexistante" (DB_ERROR_NOSUCHTABLE) font partie des erreurs tolerees.
-- Une base neuve les traverse donc sans effet, une base intermediaire est
-- rattrapee.
--
-- NOMMAGE : le fichier DOIT commencer par "llx_" -- DolibarrModules::_load_tables
-- ignore tout le reste (substr($file,0,4) == 'llx_'). Le "zz" le fait passer
-- APRES les CREATE TABLE, les fichiers etant joues par ordre alphabetique.
--
-- CONVENTION : toute colonne ajoutee a une table existante doit etre reportee
-- ici EN MEME TEMPS que dans son fichier de creation. Le fichier de creation
-- sert les installations neuves, celui-ci les installations existantes.
-- ============================================================================


-- --- 2026-06-16 (T6) : provenance par date d'application + projection auto ---

ALTER TABLE llx_mmifp_crawl_batch
	ADD COLUMN auto_apply tinyint(1) DEFAULT 0 NOT NULL COMMENT 'grille a projeter automatiquement a effective_date (opt-in)';

ALTER TABLE llx_mmifp_crawl_batch
	ADD COLUMN auto_applied_at datetime NULL COMMENT 'horodatage de la projection auto par le cron (NULL = pas encore)';

ALTER TABLE llx_mmifp_price_application
	ADD COLUMN effective_date date NULL COMMENT 'date d''effet de la grille appliquee (provenance par date)';

-- Reprise de l'existant : la provenance des lignes deja journalisees sous
-- l'ancien modele (millesime seul) est ramenee au 1er janvier de ce millesime.
-- Approximation assumee et documentee : c'est la seule information disponible.
-- Ne touche que les lignes sans date, donc rejouable sans dommage.
UPDATE llx_mmifp_price_application
	SET effective_date = MAKEDATE(valid_year, 1)
	WHERE effective_date IS NULL AND valid_year IS NOT NULL;


-- --- 2026-07-28 (H2) : garde-fou "pipeline fournisseur non finalise" a la projection ---

ALTER TABLE llx_mmifp_supplier_profile
	ADD COLUMN pipeline_ready tinyint(1) DEFAULT 0 NOT NULL COMMENT 'H2 : pipeline finalise/valide pour la prod (0=non finalise)';

ALTER TABLE llx_mmifp_supplier_profile
	ADD COLUMN pipeline_note varchar(255) NULL COMMENT 'H2 : note de validation du pipeline';

ALTER TABLE llx_mmifp_supplier_profile
	ADD COLUMN pipeline_validated_by integer NULL COMMENT 'H2 : utilisateur ayant marque le pipeline pret';

ALTER TABLE llx_mmifp_supplier_profile
	ADD COLUMN pipeline_validated_at datetime NULL COMMENT 'H2 : date de mise a pret du pipeline';


-- --- 2026-07-30 (R1) : historique reversible / rollback des applications de tarif ---
-- Le ledger llx_mmifp_price_application devient une pile reversible : une annulation
-- y est un enregistrement de plus (entry_type=ROLLBACK) qui marque l'application
-- annulee (status=REVERTED). Snapshot du PV pour restaurer achat ET vente a l'identique.

ALTER TABLE llx_mmifp_price_application
	ADD COLUMN entry_type varchar(12) DEFAULT 'APPLY' NOT NULL COMMENT 'R1 : APPLY|ROLLBACK';

ALTER TABLE llx_mmifp_price_application
	ADD COLUMN status varchar(12) DEFAULT 'APPLIED' NOT NULL COMMENT 'R1 : APPLIED|REVERTED (application annulee)';

ALTER TABLE llx_mmifp_price_application
	ADD COLUMN fk_reverts integer NULL COMMENT 'R1 : pour une ligne ROLLBACK, rowid de l''application annulee';

ALTER TABLE llx_mmifp_price_application
	ADD COLUMN fk_rollback_group integer NULL COMMENT 'R1 : regroupe les lignes d''un rollback de masse (1 run)';

ALTER TABLE llx_mmifp_price_application
	ADD COLUMN old_sell_ht decimal(15,5) NULL COMMENT 'R1 : PV de base avant l''application (snapshot)';

ALTER TABLE llx_mmifp_price_application
	ADD COLUMN new_sell_ht decimal(15,5) NULL COMMENT 'R1 : PV de base apres l''application';

ALTER TABLE llx_mmifp_price_application
	ADD COLUMN sell_changed tinyint(1) DEFAULT 0 NOT NULL COMMENT 'R1 : 1 si l''application a bouge un PV';

ALTER TABLE llx_mmifp_price_application
	ADD COLUMN sell_snapshot text NULL COMMENT 'R1 : JSON multi-niveaux {level:{old,new}} si multiprice, sinon NULL';
