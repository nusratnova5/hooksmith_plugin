<?php
/**
 * Snippet revisions: the newest versions of each snippet's code, type and placements.
 *
 * @package Hooksmith
 */

namespace Hooksmith;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Custom table, read only by the admin's REST routes.

/**
 * Revision storage. History is secondary: nothing here may stop a snippet from being saved, so database errors
 * are suppressed and reported to the caller instead.
 */
final class Revisions {

	/**
	 * Revisions kept per snippet.
	 */
	const KEEP = 20;

	/**
	 * Full table name for the current site.
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'hksm_revisions';
	}

	/**
	 * Create or upgrade the table.
	 */
	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		dbDelta(
			"CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  snippet_id bigint(20) unsigned NOT NULL,
  type varchar(10) NOT NULL,
  code longtext NOT NULL,
  placements longtext NOT NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY snippet_id (snippet_id,id)
) {$charset};"
		);
	}

	/**
	 * Delete a snippet's revisions.
	 *
	 * @param int $snippet_id Snippet id.
	 */
	public static function delete_for( int $snippet_id ): void {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		$wpdb->delete( self::table(), array( 'snippet_id' => $snippet_id ), array( '%d' ) );
		$wpdb->suppress_errors( $suppressed );
	}

	/**
	 * Add the table to those dropped with a multisite site.
	 *
	 * @param mixed $tables Tables to drop.
	 * @return array<int|string,string>
	 */
	public static function drop_tables( $tables ): array {
		$tables   = (array) $tables;
		$tables[] = self::table();
		return $tables;
	}
}
