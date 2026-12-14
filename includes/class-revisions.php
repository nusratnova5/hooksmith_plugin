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

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Custom table, read only by the admin screens.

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
	 *
	 * @return bool Whether the table exists now.
	 */
	public static function install(): bool {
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

		$suppressed = $wpdb->suppress_errors( true );
		$exists     = (bool) $wpdb->get_results( $wpdb->prepare( 'DESCRIBE %i', $table ) );
		$wpdb->suppress_errors( $suppressed );
		return $exists;
	}

	/**
	 * Keep a version after a successful save, when the save changed what the snippet runs: its code, type or
	 * placements. A snippet saved before revisions existed first keeps its previous version, as "Before history".
	 * Then only the newest KEEP versions stay.
	 *
	 * @param array<string,mixed>|null $previous Row before the save; null for a new snippet.
	 * @param array<string,mixed>      $row      Row after the save, as Store::get() returns it.
	 * @return bool False when a version couldn't be stored. A failed prune is not reported.
	 */
	public static function record( ?array $previous, array $row ): bool {
		if ( $previous && ! self::changed( $previous, $row ) ) {
			return true;
		}
		global $wpdb;
		$snippet_id = (int) $row['id'];
		$suppressed = $wpdb->suppress_errors( true );
		try {
			$stored = true;
			if ( $previous && null === $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE snippet_id = %d LIMIT 1', self::table(), $snippet_id ) ) ) {
				$stored = self::insert( $snippet_id, $previous, 0, (string) $previous['updated_at'] );
			}
			$stored = self::insert( $snippet_id, $row, get_current_user_id(), current_time( 'mysql', true ) ) && $stored;

			$oldest_kept = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE snippet_id = %d ORDER BY id DESC LIMIT 1 OFFSET %d', self::table(), $snippet_id, self::KEEP - 1 ) );
			if ( null !== $oldest_kept ) {
				$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE snippet_id = %d AND id < %d', self::table(), $snippet_id, (int) $oldest_kept ) );
			}
			return $stored;
		} catch ( \Throwable $e ) {
			// A db.php drop-in or mysqli_report() may throw instead of returning false: still only a warning.
			return false;
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}
	}

	/**
	 * A snippet's revisions, newest first, without code or placements.
	 *
	 * @param int $snippet_id Snippet id.
	 * @return array<int,array<string,mixed>> Empty when there are none or the table can't be read.
	 */
	public static function for_snippet( int $snippet_id ): array {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		$rows       = $wpdb->get_results( $wpdb->prepare( 'SELECT id, snippet_id, type, user_id, created_at FROM %i WHERE snippet_id = %d ORDER BY id DESC LIMIT %d', self::table(), $snippet_id, self::KEEP ), ARRAY_A );
		$wpdb->suppress_errors( $suppressed );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * One revision with its code and placements, only when it belongs to that snippet.
	 *
	 * @param int $snippet_id  Snippet id.
	 * @param int $revision_id Revision id.
	 * @return array<string,mixed>|null
	 */
	public static function get( int $snippet_id, int $revision_id ): ?array {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		$row        = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d AND snippet_id = %d', self::table(), $revision_id, $snippet_id ), ARRAY_A );
		$wpdb->suppress_errors( $suppressed );
		if ( ! is_array( $row ) ) {
			return null;
		}
		$placements        = json_decode( (string) $row['placements'], true );
		$row['placements'] = Snippets::normalize_placements( is_array( $placements ) ? $placements : array() );
		return $row;
	}

	/**
	 * Whether a version holds exactly what a snippet holds now.
	 *
	 * @param array<string,mixed> $version Revision with code and placements.
	 * @param array<string,mixed> $row     Snippet row.
	 */
	public static function matches( array $version, array $row ): bool {
		return ! self::changed( $version, $row );
	}

	/**
	 * Whether a save changed the code, type or placements, compared in their stored form.
	 *
	 * @param array<string,mixed> $a Row.
	 * @param array<string,mixed> $b Row.
	 */
	private static function changed( array $a, array $b ): bool {
		return (string) $a['type'] !== (string) $b['type']
			|| (string) $a['code'] !== (string) $b['code']
			|| self::placements_json( $a['placements'] ) !== self::placements_json( $b['placements'] );
	}

	/**
	 * Placements in their stored JSON form.
	 *
	 * @param mixed $placements Placements.
	 */
	private static function placements_json( $placements ): string {
		return (string) wp_json_encode( Snippets::normalize_placements( (array) $placements ) );
	}

	/**
	 * Store one version.
	 *
	 * @param int                 $snippet_id Snippet id.
	 * @param array<string,mixed> $version    Row holding type, code and placements.
	 * @param int                 $user_id    Author, 0 for the version kept from before history started.
	 * @param string              $created_at UTC datetime.
	 */
	private static function insert( int $snippet_id, array $version, int $user_id, string $created_at ): bool {
		global $wpdb;
		return (bool) $wpdb->insert(
			self::table(),
			array(
				'snippet_id' => $snippet_id,
				'type'       => (string) $version['type'],
				'code'       => (string) $version['code'],
				'placements' => self::placements_json( $version['placements'] ),
				'user_id'    => $user_id,
				'created_at' => $created_at,
			),
			array( '%d', '%s', '%s', '%s', '%d', '%s' )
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
