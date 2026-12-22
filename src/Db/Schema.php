<?php
/**
 * Database schema.
 *
 * @package Anchormender
 */

namespace Anchormender\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Creates and upgrades the custom tables.
 */
final class Schema {

	const VERSION = '1.1.0';

	/**
	 * Table name.
	 *
	 * @param string $name Short name.
	 */
	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'anchormender_' . $name;
	}

	/**
	 * All tables.
	 *
	 * @return string[]
	 */
	public static function tables(): array {
		return array( self::table( 'docs' ), self::table( 'terms' ), self::table( 'postings' ), self::table( 'links' ), self::table( 'skips' ), self::table( 'bulk_jobs' ), self::table( 'ai_usage' ), self::table( 'keywords' ) );
	}

	/**
	 * Install.
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset  = $wpdb->get_charset_collate();
		$docs     = self::table( 'docs' );
		$terms    = self::table( 'terms' );
		$postings = self::table( 'postings' );
		$links    = self::table( 'links' );
		$skips    = self::table( 'skips' );
		$jobs     = self::table( 'bulk_jobs' );
		$usage    = self::table( 'ai_usage' );
		$keywords = self::table( 'keywords' );
		// Binary collation on the normalised phrase, so "cafe" and "café" are different keys.
		$bin = $wpdb->charset ? ' CHARACTER SET ' . $wpdb->charset . ' COLLATE ' . $wpdb->charset . '_bin' : '';

		dbDelta(
			"CREATE TABLE {$docs} (
  post_id bigint(20) unsigned NOT NULL,
  lang varchar(10) NOT NULL DEFAULT '',
  title_terms text NOT NULL,
  doc_vector mediumtext NOT NULL,
  norm double NOT NULL DEFAULT 0,
  word_count int(10) unsigned NOT NULL DEFAULT 0,
  content_hash char(32) NOT NULL DEFAULT '',
  indexed_at datetime NOT NULL,
  PRIMARY KEY  (post_id),
  KEY lang (lang)
) {$charset};
CREATE TABLE {$terms} (
  term varchar(64) NOT NULL,
  df int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (term)
) {$charset};
CREATE TABLE {$postings} (
  term varchar(64) NOT NULL,
  post_id bigint(20) unsigned NOT NULL,
  weight float NOT NULL DEFAULT 0,
  PRIMARY KEY  (term, post_id),
  KEY post (post_id)
) {$charset};
CREATE TABLE {$links} (
  source_id bigint(20) unsigned NOT NULL,
  target_id bigint(20) unsigned NOT NULL,
  anchor varchar(255) NOT NULL DEFAULT '',
  added_by varchar(20) NOT NULL DEFAULT 'existing',
  created_at datetime NOT NULL,
  PRIMARY KEY  (source_id, target_id, anchor(100)),
  KEY target (target_id)
) {$charset};
CREATE TABLE {$skips} (
  post_id bigint(20) unsigned NOT NULL,
  target_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (post_id, target_id)
) {$charset};
CREATE TABLE {$jobs} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  status varchar(10) NOT NULL DEFAULT 'pending',
  total int(10) unsigned NOT NULL DEFAULT 0,
  done int(10) unsigned NOT NULL DEFAULT 0,
  items longtext NULL,
  results longtext NULL,
  created_at datetime NOT NULL,
  finished_at datetime NULL,
  PRIMARY KEY  (id),
  KEY status (status)
) {$charset};
CREATE TABLE {$usage} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  feature varchar(40) NOT NULL,
  tokens_in int(10) unsigned NOT NULL DEFAULT 0,
  tokens_out int(10) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY created (created_at)
) {$charset};
CREATE TABLE {$keywords} (
  post_id bigint(20) unsigned NOT NULL,
  phrase varchar(80) NOT NULL DEFAULT '',
  phrase_norm varchar(80){$bin} NOT NULL DEFAULT '',
  lang varchar(10) NOT NULL DEFAULT '',
  position tinyint(3) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (post_id, phrase_norm),
  KEY lang (lang)
) {$charset};"
		);
		update_option( 'anchormender_db_version', self::VERSION );
	}

	/**
	 * Upgrade if needed.
	 */
	public static function maybe_upgrade(): void {
		if ( get_option( 'anchormender_db_version' ) !== self::VERSION ) {
			self::install();
		}
	}
}
