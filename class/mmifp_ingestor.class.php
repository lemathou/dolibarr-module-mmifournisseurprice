<?php
/* Copyright (C) 2026 Mathieu Moulin <mathieu@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    class/mmifp_ingestor.class.php
 * \ingroup mmifournisseurprice
 * \brief   Coeur d'ingestion d'un tarif fournisseur, partage CLI + web (RM1800).
 *
 * Factorise la logique historiquement dans scripts/mmifp_ingest.php :
 *   - buildParser()    : instancie le parser (generique XLSX ou classe dediee/PDF)
 *   - resolveSupplier(): resout le fournisseur (rowid + nom) depuis societe_like
 *   - previewFile()    : parse SANS ecrire, renvoie compteurs + echantillon (apercu)
 *   - ingestFile()     : cree le lot + peuple staging + negotiated_price
 *
 * Le script CLI et la page d'import web s'appuient sur les memes methodes : un seul
 * comportement d'ingestion a maintenir.
 */

require_once dirname(__FILE__).'/mmifp_generic_xlsx_parser.class.php';
require_once dirname(__FILE__).'/mmifp_supplier_config.class.php';

class MMIFP_Ingestor
{
	/**
	 * Instancie le parser pour une config : classe dediee declaree (parser_class)
	 * sinon parser XLSX generique.
	 *
	 * @param  array $cfg Config fournisseur (MMIFP_SupplierConfig)
	 * @return MMIFP_SupplierParser
	 */
	public static function buildParser(array $cfg)
	{
		if (!empty($cfg['parser_class'])) {
			if (!empty($cfg['parser_file'])) {
				require_once dirname(__FILE__).'/'.$cfg['parser_file'];
			}
			$parserClass = $cfg['parser_class'];
			return new $parserClass($cfg);
		}
		return new MMIFP_GenericXlsxParser($cfg);
	}

	/**
	 * Resout le fournisseur (rowid + nom) a partir du societe_like de la config.
	 *
	 * @param  DoliDB $db
	 * @param  object $conf
	 * @param  array  $cfg
	 * @param  string $code
	 * @return array|null  ['fk_soc'=>int,'nom'=>string] ou null si introuvable
	 */
	public static function resolveSupplier($db, $conf, array $cfg, $code)
	{
		$P = MAIN_DB_PREFIX;
		$like = !empty($cfg['societe_like']) ? $cfg['societe_like'] : (strtoupper($code).'%');
		$sql = "SELECT rowid, nom FROM ".$P."societe
			WHERE fournisseur = 1 AND entity IN (".getEntity('societe').")
			AND nom LIKE '".$db->escape($like)."' ORDER BY rowid LIMIT 1";
		$res = $db->query($sql);
		if ($res && ($o = $db->fetch_object($res))) {
			return array('fk_soc' => (int) $o->rowid, 'nom' => $o->nom);
		}
		return null;
	}

	/**
	 * Apercu : parse le fichier SANS ecrire en base. Renvoie les compteurs et un
	 * echantillon des premieres lignes, pour validation humaine avant ingestion.
	 *
	 * @param  array  $cfg
	 * @param  string $filePath
	 * @param  int    $sampleSize
	 * @return array  ['meta'=>array,'total'=>int,'with_net'=>int,'with_ean'=>int,'skipped'=>int,'sample'=>array]
	 */
	public static function previewFile(array $cfg, $filePath, $sampleSize = 20)
	{
		$parser = self::buildParser($cfg);
		$out = array(
			'meta'     => $parser->getMetadata(),
			'total'    => 0,
			'with_net' => 0,
			'with_ean' => 0,
			'skipped'  => 0,
			'rejected' => array(),
			'sample'   => array(),
		);
		foreach ($parser->parse($filePath) as $item) {
			$out['total']++;
			$hasNet = (!is_null($item->price_net_ht) && $item->ref_fourn !== null && $item->ref_fourn !== '');
			if ($hasNet) {
				$out['with_net']++;
			}
			if (!is_null($item->ean)) {
				$out['with_ean']++;
			}
			if (count($out['sample']) < $sampleSize) {
				$out['sample'][] = array(
					'line'    => $item->line_in_source,
					'ref'     => $item->ref_fourn,
					'ean'     => $item->ean,
					'label'   => $item->label_raw,
					'catalog' => $item->price_catalog_ht,
					'remise'  => $item->discount_pct,
					'net'     => $item->price_net_ht,
					'cat'     => $item->discount_category,
				);
			}
		}
		// Lignes ecartees faute de valeur exploitable (cellule prix illisible, remise
		// absente chez un fournisseur dont le net en depend). Remontees telles quelles :
		// une anomalie de tarif doit se voir AVANT la validation, pas se deviner apres.
		if (method_exists($parser, 'rejectedLines')) {
			$out['rejected'] = $parser->rejectedLines();
		}
		return $out;
	}

	/**
	 * Ingestion : cree le lot qualifie (ABSOLUTE / REPLACE_STALE) puis peuple le
	 * staging et llx_mmifp_negotiated_price (net = prix negocie canonique).
	 *
	 * @param  DoliDB $db
	 * @param  object $conf
	 * @param  User   $user
	 * @param  array  $cfg
	 * @param  int    $fk_soc
	 * @param  string $supplierNom
	 * @param  string $filePath
	 * @param  string $effectiveDate  Date d'application de la grille (YYYY-MM-DD) = provenance
	 * @param  string $sourcePath
	 * @param  int    $autoApply      1 = projeter automatiquement a effective_date (cron)
	 * @return array  ['batch_id'=>int,'parsed'=>int,'inserted'=>int,'skipped'=>int,'neg'=>int,'with_ean'=>int,'error'=>string|null]
	 */
	public static function ingestFile($db, $conf, $user, array $cfg, $fk_soc, $supplierNom, $filePath, $effectiveDate, $sourcePath, $autoApply = 0)
	{
		$P = MAIN_DB_PREFIX;
		$res = array('batch_id' => 0, 'parsed' => 0, 'inserted' => 0, 'skipped' => 0, 'neg' => 0,
			'with_ean' => 0, 'rejected' => array(), 'error' => null);

		$effectiveDate = substr((string) $effectiveDate, 0, 10);
		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $effectiveDate)) {
			$effectiveDate = dol_print_date(dol_now(), '%Y-%m-%d'); // garde-fou : defaut aujourd'hui
		}
		$validYear = (int) substr($effectiveDate, 0, 4); // millesime derive (legacy)
		$autoApply = $autoApply ? 1 : 0;

		$parser = self::buildParser($cfg);
		$meta = $parser->getMetadata();
		$now = dol_now();
		$nowdb = $db->idate($now);
		$file_hash = sha1_file($filePath);
		$gridLabel = $supplierNom.' grille '.$effectiveDate;

		// Lot qualifie
		$db->begin();
		$sqlbatch = "INSERT INTO ".$P."mmifp_crawl_batch
			(entity, datec, fk_soc, source_files, status, grid_kind, apply_mode, valid_year, effective_date, auto_apply, grid_label, triggered_by)
			VALUES (".((int) $conf->entity).", '".$db->escape($nowdb)."', ".((int) $fk_soc).",
			'".$db->escape(json_encode(array($sourcePath)))."', 'PARSING', 'ABSOLUTE', 'REPLACE_STALE',
			".((int) $validYear).", '".$db->escape($effectiveDate)."', ".$autoApply.", '".$db->escape($gridLabel)."', ".((int) $user->id).")";
		if (!$db->query($sqlbatch)) {
			$res['error'] = 'Creation lot : '.$db->lasterror();
			$db->rollback();
			return $res;
		}
		$batch_id = (int) $db->last_insert_id($P."mmifp_crawl_batch");
		$db->commit();
		$res['batch_id'] = $batch_id;

		$db->begin();
		foreach ($parser->parse($filePath) as $item) {
			$res['parsed']++;
			$line_hash = $item->computeLineHash();
			$cols = array(
				'entity'            => (int) $conf->entity,
				'datec'             => "'".$db->escape($nowdb)."'",
				'source_file_path'  => "'".$db->escape($sourcePath)."'",
				'source_file_hash'  => "'".$db->escape($file_hash)."'",
				'parser_name'       => "'".$db->escape($meta['parser'])."'",
				'parser_version'    => "'".$db->escape($meta['version'])."'",
				'batch_id'          => $batch_id,
				'line_in_source'    => is_null($item->line_in_source) ? 'NULL' : (int) $item->line_in_source,
				'fk_soc'            => (int) $fk_soc,
				'ref_fourn'         => self::sqlstr($db, $item->ref_fourn),
				'ean'               => self::sqlstr($db, $item->ean),
				'label_raw'         => self::sqlstr($db, $item->label_raw),
				'label_normalized'  => self::sqlstr($db, $item->label_normalized),
				'price_catalog_ht'  => self::sqlnum($item->price_catalog_ht),
				'price_net_ht'      => self::sqlnum($item->price_net_ht),
				'currency'          => "'".$db->escape($item->currency)."'",
				'discount_pct'      => self::sqlnum($item->discount_pct),
				'discount_category' => self::sqlstr($db, $item->discount_category),
				'weight_net_kg'     => self::sqlnum($item->weight_net_kg),
				'weight_gross_kg'   => self::sqlnum($item->weight_gross_kg),
				'deee_amount'       => self::sqlnum($item->deee_amount),
				'customs_code'      => self::sqlstr($db, $item->customs_code),
				'attributes_json'   => self::sqlstr($db, is_null($item->attributes) ? null : json_encode($item->attributes, JSON_UNESCAPED_UNICODE)),
				'raw_blob'          => self::sqlstr($db, is_null($item->raw_blob) ? null : json_encode($item->raw_blob, JSON_UNESCAPED_UNICODE)),
				'line_hash'         => "'".$db->escape($line_hash)."'",
				'match_status'      => "'PENDING'",
			);
			$sql = "INSERT IGNORE INTO ".$P."mmifp_crawl_staging
				(".implode(', ', array_keys($cols)).") VALUES (".implode(', ', array_values($cols)).")";
			$rq = $db->query($sql);
			if (!$rq || $db->affected_rows($rq) <= 0) {
				$res['skipped']++;
				continue;
			}
			$res['inserted']++;
			if (!is_null($item->ean)) {
				$res['with_ean']++;
			}

			if (!is_null($item->price_net_ht) && $item->ref_fourn !== null && $item->ref_fourn !== '') {
				$sqlneg = "INSERT INTO ".$P."mmifp_negotiated_price
					(entity, datec, fk_soc, supplier_code, valid_year, ref_fourn, code_famille,
					 price_catalog_ht, remise1, price_net_ht, source_file)
					VALUES (".((int) $conf->entity).", '".$db->escape($nowdb)."', ".((int) $fk_soc).",
					'".$db->escape($meta['supplier_code'])."', ".((int) $validYear).", ".self::sqlstr($db, $item->ref_fourn).",
					".self::sqlstr($db, $item->discount_category).", ".self::sqlnum($item->price_catalog_ht).",
					".(is_null($item->discount_pct) ? 'NULL' : (string) ((float) $item->discount_pct / 100)).",
					".((float) $item->price_net_ht).", ".self::sqlstr($db, $sourcePath).")
					ON DUPLICATE KEY UPDATE price_net_ht = VALUES(price_net_ht),
						price_catalog_ht = VALUES(price_catalog_ht), remise1 = VALUES(remise1),
						code_famille = VALUES(code_famille), source_file = VALUES(source_file)";
				if ($db->query($sqlneg)) {
					$res['neg']++;
				}
			}
		}
		$db->commit();

		// Lignes ecartees faute de valeur exploitable : conservees dans le log du lot pour
		// que la trace survive a l'import (l'apercu, lui, les montre avant validation).
		$logSql = '';
		if (method_exists($parser, 'rejectedLines')) {
			$res['rejected'] = $parser->rejectedLines();
			if (!empty($res['rejected'])) {
				$lignes = array(count($res['rejected']).' ligne(s) écartée(s) faute de valeur exploitable :');
				foreach ($res['rejected'] as $rj) {
					$lignes[] = ' - ligne '.$rj['line'].' ('.$rj['ref'].') : '.$rj['reason'];
				}
				$logSql = ", log = ".self::sqlstr($db, implode("\n", $lignes));
			}
		}

		$db->query("UPDATE ".$P."mmifp_crawl_batch
			SET status = 'PARSED', nb_items_parsed = ".((int) $res['parsed']).$logSql."
			WHERE rowid = ".$batch_id);

		return $res;
	}

	/**
	 * Echappe une chaine pour SQL, ou retourne NULL.
	 *
	 * @param  DoliDB      $db
	 * @param  string|null $v
	 * @return string
	 */
	public static function sqlstr($db, $v)
	{
		if ($v === null || $v === '') {
			return 'NULL';
		}
		return "'".$db->escape($v)."'";
	}

	/**
	 * Formate un nombre pour SQL, ou NULL.
	 *
	 * @param  float|null $v
	 * @return string
	 */
	public static function sqlnum($v)
	{
		if ($v === null || $v === '') {
			return 'NULL';
		}
		return (string) ((float) $v);
	}
}
