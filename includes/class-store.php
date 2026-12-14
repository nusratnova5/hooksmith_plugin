<?php
/**
 * Snippet storage: custom table, CRUD and the runtime manifest.
 *
 * @package Hooksmith
 */

namespace Hooksmith;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Custom table; the runtime reads the autoloaded manifest, not this table.

/**
 * Table CRUD and manifest.
 */
final class Store {

	const DB_VERSION = '7';

	/**
	 * Columns of a snippet without its code, for lists and search.
	 */
	private const LIST_COLUMNS = 'id, title, description, type, placements, enabled, file_hash, error_message, error_line, error_at, created_at, updated_at, folder_id, tags, conditions, output';

	/**
	 * Columns insert() and update() accept, with their wpdb formats.
	 *
	 * @var array<string,string>
	 */
	private const FIELDS = array(
		'title'         => '%s',
		'description'   => '%s',
		'type'          => '%s',
		'code'          => '%s',
		'placements'    => '%s',
		'enabled'       => '%d',
		'file_hash'     => '%s',
		'error_message' => '%s',
		'error_line'    => '%d',
		'error_at'      => '%s',
		'folder_id'     => '%d',
		'tags'          => '%s',
		'conditions'    => '%s',
		'output'        => '%s',
	);

	/**
	 * Full table name for the current site.
	 */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'hksm_snippets';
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
  title varchar(255) NOT NULL DEFAULT '',
  description text NOT NULL,
  type varchar(10) NOT NULL DEFAULT 'php',
  code longtext NOT NULL,
  placements longtext NOT NULL,
  enabled tinyint(1) NOT NULL DEFAULT 0,
  file_hash char(64) NOT NULL DEFAULT '',
  error_message text NOT NULL,
  error_line int(11) NOT NULL DEFAULT 0,
  error_at datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  folder_id bigint(20) unsigned NOT NULL DEFAULT 0,
  tags text NOT NULL,
  conditions longtext NOT NULL,
  output varchar(10) NOT NULL DEFAULT 'inline',
  PRIMARY KEY  (id),
  KEY enabled (enabled),
  KEY folder_id (folder_id)
) {$charset};"
		);

		update_option( 'hksm_db_version', self::DB_VERSION, true );
	}

	/**
	 * Insert a snippet.
	 *
	 * @param array<string,mixed> $data Snippet fields.
	 * @return int New id, 0 on failure.
	 */
	public static function insert( array $data ): int {
		global $wpdb;
		$now                   = current_time( 'mysql', true );
		$data                  = array_merge(
			array(
				'title'         => '',
				'description'   => '',
				'type'          => 'php',
				'code'          => '',
				'placements'    => array(),
				'enabled'       => false,
				'file_hash'     => '',
				'error_message' => '',
				'folder_id'     => 0,
				'tags'          => array(),
				'conditions'    => Conditions::DEFAULTS,
				'output'        => 'inline',
			),
			$data
		);
		list( $row, $formats ) = self::to_db( $data );

		$row['created_at'] = $now;
		$row['updated_at'] = $now;
		$formats[]         = '%s';
		$formats[]         = '%s';

		return $wpdb->insert( self::table(), $row, $formats ) ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Update a snippet.
	 *
	 * @param int                 $id   Snippet id.
	 * @param array<string,mixed> $data Any subset of the fields.
	 */
	public static function update( int $id, array $data ): bool {
		global $wpdb;
		list( $row, $formats ) = self::to_db( $data );

		$row['updated_at'] = current_time( 'mysql', true );
		$formats[]         = '%s';

		return false !== $wpdb->update( self::table(), $row, array( 'id' => $id ), $formats, array( '%d' ) );
	}

	/**
	 * Point a snippet at a recompiled file, only if it still points at $from: a save that replaced the file
	 * meanwhile wins. Leaves updated_at alone, since the snippet itself did not change.
	 *
	 * @param int    $id   Snippet id.
	 * @param string $from Hash the caller compiled from.
	 * @param string $to   New hash.
	 * @return bool Whether the row was changed.
	 */
	public static function swap_hash( int $id, string $from, string $to ): bool {
		global $wpdb;
		return 1 === $wpdb->update(
			self::table(),
			array( 'file_hash' => $to ),
			array(
				'id'        => $id,
				'file_hash' => $from,
			),
			array( '%s' ),
			array( '%d', '%s' )
		);
	}

	/**
	 * Get one snippet.
	 *
	 * @param int $id Snippet id.
	 * @return array<string,mixed>|null
	 */
	public static function get( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A );
		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * All snippets without their code, oldest first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function all(): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT ' . self::LIST_COLUMNS . ' FROM %i ORDER BY id ASC', self::table() ), // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- LIST_COLUMNS is a constant.
			ARRAY_A
		);
		return array_map( array( self::class, 'hydrate' ), $rows ? $rows : array() );
	}

	/**
	 * Snippets whose title, description, tags or code contain a term, without their code, oldest first.
	 * Matching ignores case through the table's collation; the term matches literally. Tags are stored as one JSON
	 * list, so a row found only there is kept only when a tag itself holds the term.
	 *
	 * @param string $term Search term.
	 * @return array<int,array<string,mixed>>
	 */
	public static function search( string $term ): array {
		global $wpdb;
		$like = '%' . $wpdb->esc_like( $term ) . '%';
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT ' . self::LIST_COLUMNS . ', ( title LIKE %s OR description LIKE %s OR code LIKE %s ) AS hit FROM %i WHERE title LIKE %s OR description LIKE %s OR tags LIKE %s OR code LIKE %s ORDER BY id ASC', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- LIST_COLUMNS is a constant.
				$like,
				$like,
				$like,
				self::table(),
				$like,
				$like,
				$like,
				$like
			),
			ARRAY_A
		);

		// A match only in the tags may be in the list's punctuation alone, which only such a term can hit. Other
		// terms keep the database's answer, which also ignores accents.
		$punctuated = false !== strpbrk( $term, '"\\[],' );
		$found      = array();
		foreach ( $rows ? $rows : array() as $row ) {
			$hit = (bool) (int) $row['hit'];
			unset( $row['hit'] );
			$row = self::hydrate( $row );
			if ( $hit || ! $punctuated || array_filter( $row['tags'], static fn( string $tag ): bool => false !== mb_stripos( $tag, $term ) ) ) {
				$found[] = $row;
			}
		}
		return $found;
	}

	/**
	 * Move every snippet in a folder to "No folder". Leaves updated_at alone: the snippets didn't change.
	 *
	 * @param int $folder_id Folder id.
	 * @return int Rows moved.
	 */
	public static function clear_folder( int $folder_id ): int {
		global $wpdb;
		return (int) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET folder_id = 0 WHERE folder_id = %d', self::table(), $folder_id ) );
	}

	/**
	 * Total bytes of code of the given snippets.
	 *
	 * @param int[] $ids Snippet ids.
	 */
	public static function code_bytes( array $ids ): int {
		global $wpdb;
		$ids = self::ids( $ids );
		if ( ! $ids ) {
			return 0;
		}
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COALESCE( SUM( LENGTH( code ) ), 0 ) FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One %d per id.
				array_merge( array( self::table() ), $ids )
			)
		);
	}

	/**
	 * Full snippets, with code, ordered by id. Missing ids are skipped.
	 *
	 * @param int[] $ids Snippet ids.
	 * @return array<int,array<string,mixed>>
	 */
	public static function get_many( array $ids ): array {
		global $wpdb;
		$ids = self::ids( $ids );
		if ( ! $ids ) {
			return array();
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY id ASC', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One %d per id.
				array_merge( array( self::table() ), $ids )
			),
			ARRAY_A
		);
		return array_map( array( self::class, 'hydrate' ), $rows ? $rows : array() );
	}

	/**
	 * Positive, unique integer ids.
	 *
	 * @param array<int,mixed> $ids Ids.
	 * @return int[]
	 */
	private static function ids( array $ids ): array {
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
	}

	/**
	 * Enabled PHP snippets with their code, for the name-clash check on save.
	 *
	 * @param int $except Snippet id to leave out (0 for none).
	 * @return array<int,array{id:int,title:string,code:string}>
	 */
	public static function enabled_php( int $except ): array {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT id, title, code FROM %i WHERE enabled = %d AND type = %s AND id <> %d ORDER BY id ASC', self::table(), 1, 'php', $except ),
			ARRAY_A
		);
		return array_map(
			static function ( array $row ): array {
				return array(
					'id'    => (int) $row['id'],
					'title' => (string) $row['title'],
					'code'  => (string) $row['code'],
				);
			},
			$rows ? $rows : array()
		);
	}

	/**
	 * Delete a snippet row.
	 *
	 * @param int $id Snippet id.
	 */
	public static function delete( int $id ): bool {
		global $wpdb;
		$deleted = (bool) $wpdb->delete( self::table(), array( 'id' => $id ), array( '%d' ) );
		if ( $deleted && in_array( $id, self::disabled_ids(), true ) ) {
			self::set_disabled_ids( array_diff( self::disabled_ids(), array( $id ) ) );
		}
		if ( $deleted ) {
			Review::forget( $id );
			Revisions::delete_for( $id );
		}
		return $deleted;
	}

	/**
	 * Record an error on a snippet, optionally switching it off. Writes only when something changes; every write
	 * rebuilds the manifest, so its error hash stays current, and a switched-off snippet joins hksm_disabled_ids.
	 *
	 * @param int    $id      Snippet id.
	 * @param string $message Error message.
	 * @param int    $line    Editor line, or 0.
	 * @param bool   $disable Switch the snippet off.
	 * @return bool Whether anything was written.
	 */
	public static function record_error( int $id, string $message, int $line, bool $disable ): bool {
		global $wpdb;
		$current = $wpdb->get_row(
			$wpdb->prepare( 'SELECT enabled, error_message, error_line FROM %i WHERE id = %d', self::table(), $id ),
			ARRAY_A
		);
		if ( ! $current ) {
			return false;
		}
		$same = $current['error_message'] === $message && (int) $current['error_line'] === $line;
		if ( $same && ! ( $disable && (int) $current['enabled'] ) ) {
			return false;
		}

		$data = array(
			'error_message' => $message,
			'error_line'    => $line,
			'error_at'      => current_time( 'mysql', true ),
		);
		if ( $disable ) {
			$data['enabled'] = false;
		}
		self::update( $id, $data );
		if ( $disable ) {
			self::set_disabled_ids( array_merge( self::disabled_ids(), array( $id ) ) );
		}
		self::rebuild_manifest();
		return true;
	}

	/**
	 * Identity of a stored error, kept in the manifest so a repeated one needs no database read. A snippet that
	 * stays on can raise the same error with new text on every request, so the text is mostly left out: a warning
	 * is its label and line, anything else its line (a PHP condition's line is at the start of its message). Only
	 * an error without a line is told apart by its text. A warning's identity starts with "w".
	 *
	 * @param string $message Error message.
	 * @param int    $line    Editor line.
	 */
	public static function error_hash( string $message, int $line ): string {
		if ( '' === $message ) {
			return '';
		}
		if ( preg_match( '/\A[^\n]{0,80}?\b(Warning|Notice|Deprecated): /', $message, $m ) ) {
			return 'w' . substr( hash( 'sha256', $m[0] . "\n" . $line ), 0, 11 );
		}
		if ( $line ) {
			$where = (string) $line;
		} else {
			$where = preg_match( '/\A[^\n]{0,80}?\d+\): /', $message, $m ) ? $m[0] : $message;
		}
		return substr( hash( 'sha256', "\n" . $where ), 0, 12 );
	}

	/**
	 * Ids of snippets switched off by an error (read by the admin notices).
	 *
	 * @return int[]
	 */
	public static function disabled_ids(): array {
		return array_map( 'intval', (array) get_option( 'hksm_disabled_ids', array() ) );
	}

	/**
	 * Replace the list of snippets switched off by an error.
	 *
	 * @param int[] $ids Snippet ids.
	 */
	public static function set_disabled_ids( array $ids ): void {
		update_option( 'hksm_disabled_ids', array_values( array_unique( array_map( 'intval', $ids ) ) ), true );
	}

	/**
	 * Rebuild hksm_disabled_ids from the table: snippets that are off and carry an error.
	 */
	public static function rebuild_disabled_ids(): void {
		global $wpdb;
		$ids = $wpdb->get_col(
			$wpdb->prepare( "SELECT id FROM %i WHERE enabled = %d AND error_message <> ''", self::table(), 0 )
		);
		self::set_disabled_ids( array_map( 'intval', (array) $ids ) );
	}

	/**
	 * Add the snippets table to the tables dropped with a deleted site.
	 *
	 * @param string[] $tables Table names.
	 * @return string[]
	 */
	public static function drop_tables( $tables ): array {
		$tables   = (array) $tables;
		$tables[] = self::table();
		return $tables;
	}

	/**
	 * Name of the database lock rebuilds take turns on. Lock names are server-wide, so the database is part of
	 * it; md5 keeps it under MySQL's 64-character limit.
	 */
	public static function manifest_lock(): string {
		return 'hksm_manifest_' . md5( DB_NAME . '.' . self::table() );
	}

	/**
	 * Rebuild the autoloaded manifest: enabled snippets with a compiled file, in run order.
	 */
	public static function rebuild_manifest(): void {
		global $wpdb;
		// Requests that rebuild at once (an admin save and a front-end auto-disable) take turns, so each reads the
		// table after the previous one wrote and an older list never lands last. MySQL frees the lock if the
		// request dies. Without it (timed out, or unsupported) the rebuild runs anyway, as before. Some databases
		// reject GET_LOCK (Percona XtraDB Cluster in its default strict mode): that must not log or print an error
		// on every rebuild, or end up inside a REST response when WP_DEBUG_DISPLAY is on.
		$lock       = self::manifest_lock();
		$suppressed = $wpdb->suppress_errors( true );
		$locked     = '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $lock, 5 ) );
		$wpdb->suppress_errors( $suppressed );
		try {
			self::write_manifest();
		} finally {
			if ( $locked ) {
				$suppressed = $wpdb->suppress_errors( true );
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
				$wpdb->suppress_errors( $suppressed );
			}
		}
	}

	/**
	 * Read the enabled snippets and write the manifest.
	 */
	private static function write_manifest(): void {
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, type, placements, file_hash, error_message, error_line, conditions, output FROM %i WHERE enabled = %d AND file_hash <> ''",
				self::table(),
				1
			),
			ARRAY_A
		);
		if ( '' !== $wpdb->last_error ) {
			return; // The table isn't upgraded yet (or the read failed): keep the manifest that runs now.
		}

		$list = array();
		foreach ( $rows ? $rows : array() as $row ) {
			$placements = self::decode_placements( (string) $row['placements'] );
			$entry      = array(
				'id'         => (int) $row['id'],
				'type'       => (string) $row['type'],
				'placements' => $placements,
				'hash'       => (string) $row['file_hash'],
				'err'        => self::error_hash( (string) $row['error_message'], (int) $row['error_line'] ),
			);
			// Only snippets with conditions carry them, so the manifest of the others is unchanged.
			$cond = Conditions::for_manifest( Conditions::from_db( (string) $row['conditions'] ) );
			if ( null !== $cond ) {
				$entry['cond'] = $cond;
			}
			if ( 'file' === $row['output'] ) {
				$entry['file'] = true;
			}
			$list[] = $entry;
		}

		usort(
			$list,
			static function ( array $a, array $b ): int {
				return array( self::min_priority( $a['placements'] ), $a['id'] ) <=> array( self::min_priority( $b['placements'] ), $b['id'] );
			}
		);

		update_option( 'hksm_manifest', $list, true );
	}

	/**
	 * The manifest of enabled snippets (autoloaded, so no query).
	 *
	 * @return array<int,array{id:int,type:string,placements:array<int,array<string,mixed>>,hash:string}>
	 */
	public static function manifest(): array {
		$manifest = get_option( 'hksm_manifest' );
		// No compiler version: the site was never set up (the first activation loads the plugin before it creates
		// the table), so there is nothing to read.
		if ( ! is_array( $manifest ) && false !== get_option( 'hksm_compiler_version' ) ) {
			// Missing or damaged (a database restore or migration without it): rebuild once rather than run nothing.
			self::rebuild_manifest();
			$manifest = get_option( 'hksm_manifest' );
		}
		return is_array( $manifest ) ? $manifest : array();
	}

	/**
	 * Lowest priority among placements.
	 *
	 * @param array<int,array<string,mixed>> $placements Placements.
	 */
	private static function min_priority( array $placements ): int {
		$priorities = array_map( 'intval', array_column( $placements, 'priority' ) );
		return $priorities ? min( $priorities ) : PHP_INT_MAX;
	}

	/**
	 * Decode the placements column.
	 *
	 * @param string $json JSON text.
	 * @return array<int,array<string,mixed>>
	 */
	private static function decode_placements( string $json ): array {
		$placements = json_decode( $json, true );
		return is_array( $placements ) ? $placements : array();
	}

	/**
	 * Convert accepted fields to a DB row plus formats.
	 *
	 * @param array<string,mixed> $data Fields.
	 * @return array{0:array<string,mixed>,1:array<int,string>}
	 */
	private static function to_db( array $data ): array {
		$row     = array();
		$formats = array();
		foreach ( array_intersect_key( $data, self::FIELDS ) as $key => $value ) {
			if ( 'placements' === $key ) {
				$value = wp_json_encode( array_values( (array) $value ) );
			} elseif ( 'conditions' === $key ) {
				// An older release reads only where/who/pages/urls. The empty urls list makes it run nothing
				// instead of running a snippet with groups everywhere.
				if ( ! empty( $value['groups'] ) ) {
					$value['urls'] = array();
				}
				$value = wp_json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			} elseif ( 'tags' === $key ) {
				$value = wp_json_encode( array_values( (array) $value ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			} elseif ( 'folder_id' === $key ) {
				$value = (int) $value;
			} elseif ( 'enabled' === $key ) {
				$value = $value ? 1 : 0;
			}
			$row[ $key ] = $value;
			$formats[]   = self::FIELDS[ $key ];
		}
		return array( $row, $formats );
	}

	/**
	 * Type a DB row.
	 *
	 * @param array<string,mixed> $row DB row.
	 * @return array<string,mixed>
	 */
	private static function hydrate( array $row ): array {
		$row['id']         = (int) $row['id'];
		$row['enabled']    = (bool) (int) $row['enabled'];
		$row['error_line'] = (int) $row['error_line'];
		$row['placements'] = self::decode_placements( (string) $row['placements'] );
		$row['folder_id']  = (int) ( $row['folder_id'] ?? 0 );
		$tags              = json_decode( (string) ( $row['tags'] ?? '' ), true );
		$row['tags']       = is_array( $tags ) ? array_values( array_filter( $tags, 'is_string' ) ) : array();
		$row['conditions'] = Conditions::from_db( (string) ( $row['conditions'] ?? '' ) );
		return $row;
	}
}
