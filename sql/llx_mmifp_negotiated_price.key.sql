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

ALTER TABLE llx_mmifp_negotiated_price ADD UNIQUE INDEX uk_mmifp_negprice (fk_soc, valid_year, ref_fourn);
ALTER TABLE llx_mmifp_negotiated_price ADD INDEX idx_mmifp_negprice_soc (fk_soc);
ALTER TABLE llx_mmifp_negotiated_price ADD INDEX idx_mmifp_negprice_ref (fk_soc, ref_fourn);
