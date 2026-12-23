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

ALTER TABLE llx_mmifp_price_application ADD INDEX idx_mmifp_priceapp_pfp (fk_product_fournisseur_price);
ALTER TABLE llx_mmifp_price_application ADD INDEX idx_mmifp_priceapp_product (fk_product);
ALTER TABLE llx_mmifp_price_application ADD INDEX idx_mmifp_priceapp_batch (fk_batch);
ALTER TABLE llx_mmifp_price_application ADD INDEX idx_mmifp_priceapp_soc (fk_soc);
-- R1 : historique / rollback
ALTER TABLE llx_mmifp_price_application ADD INDEX idx_mmifp_priceapp_group (fk_rollback_group);
ALTER TABLE llx_mmifp_price_application ADD INDEX idx_mmifp_priceapp_reverts (fk_reverts);
