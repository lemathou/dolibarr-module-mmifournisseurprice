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

ALTER TABLE llx_mmifp_supplier_famille ADD UNIQUE INDEX uk_mmifp_famille (fk_soc, valid_year, code_famille);
ALTER TABLE llx_mmifp_supplier_famille ADD INDEX idx_mmifp_famille_soc (fk_soc);
ALTER TABLE llx_mmifp_supplier_famille ADD INDEX idx_mmifp_famille_gamme (fk_soc, gamme_code);
