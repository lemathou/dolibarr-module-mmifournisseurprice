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

ALTER TABLE llx_mmifp_crawl_staging ADD INDEX idx_mmifp_staging_batch (batch_id);
ALTER TABLE llx_mmifp_crawl_staging ADD INDEX idx_mmifp_staging_soc (fk_soc);
ALTER TABLE llx_mmifp_crawl_staging ADD INDEX idx_mmifp_staging_match_status (match_status);
ALTER TABLE llx_mmifp_crawl_staging ADD INDEX idx_mmifp_staging_ref_fourn (fk_soc, ref_fourn);
ALTER TABLE llx_mmifp_crawl_staging ADD INDEX idx_mmifp_staging_ean (ean);
ALTER TABLE llx_mmifp_crawl_staging ADD UNIQUE INDEX uk_mmifp_staging_line_hash (batch_id, line_hash);
