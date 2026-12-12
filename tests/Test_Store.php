<?php
/**
 * Store tests.
 *
 * @package Hooksmith
 */

use Hooksmith\Store;

class Test_Store extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		\Hooksmith\setup_site();
	}

	private function row( array $o = array() ): array {
		return array_merge(
			array(
				'title'       => 'T',
				'description' => '',
				'type'        => 'php',
				'code'        => 'echo 1;',
				'placements'  => array( array( 'hook' => 'init', 'priority' => 10, 'shortcode' => '' ) ),
				'enabled'     => true,
				'file_hash'   => str_repeat( 'a', 64 ),
			),
			$o
		);
	}

	public function test_insert_get_roundtrip() {
		$placements = array( array( 'hook' => 'init', 'priority' => 5, 'shortcode' => '' ) );
		$id         = Store::insert( $this->row( array( 'placements' => $placements ) ) );
		$row        = Store::get( $id );
		$this->assertIsInt( $row['id'] );
		$this->assertSame( $id, $row['id'] );
		$this->assertSame( $placements, $row['placements'] );
		$this->assertTrue( $row['enabled'] );
		$this->assertSame( 'echo 1;', $row['code'] );
	}

	public function test_all_omits_code() {
		Store::insert( $this->row() );
		$all = Store::all();
		$this->assertCount( 1, $all );
		$this->assertArrayNotHasKey( 'code', $all[0] );
	}

	public function test_record_error_dedupes() {
		global $wpdb;
		$id = Store::insert( $this->row() );
		Store::record_error( $id, 'Boom', 3, false );
		$q = $wpdb->num_queries;
		Store::record_error( $id, 'Boom', 3, false );
		$this->assertSame( $q + 1, $wpdb->num_queries );
	}

	public function test_record_error_disables() {
		$id = Store::insert( $this->row() );
		Store::record_error( $id, 'Boom', 3, true );
		$row = Store::get( $id );
		$this->assertFalse( $row['enabled'] );
		$this->assertSame( 3, $row['error_line'] );
		$this->assertSame( 'Boom', $row['error_message'] );
		$this->assertNotEmpty( $row['error_at'] );
	}

	public function test_manifest_order_and_shape() {
		$p = static function ( $prio ) {
			return array( array( 'hook' => 'init', 'priority' => $prio, 'shortcode' => '' ) );
		};
		$c = Store::insert( $this->row( array( 'placements' => array_merge( $p( 20 ), $p( 30 ) ) ) ) );
		$a = Store::insert( $this->row( array( 'placements' => array_merge( $p( 50 ), $p( 5 ) ) ) ) );
		$b = Store::insert( $this->row( array( 'placements' => $p( 5 ) ) ) );
		$d = Store::insert( $this->row( array( 'enabled' => false ) ) );
		$e = Store::insert( $this->row( array( 'file_hash' => '' ) ) );
		Store::rebuild_manifest();
		$manifest = Store::manifest();
		$this->assertSame( array( $a, $b, $c ), wp_list_pluck( $manifest, 'id' ) );
		foreach ( $manifest as $entry ) {
			$this->assertSame( array( 'id', 'type', 'placements', 'hash', 'err' ), array_keys( $entry ) );
		}
		$this->assertNotContains( $d, wp_list_pluck( $manifest, 'id' ) );
		$this->assertNotContains( $e, wp_list_pluck( $manifest, 'id' ) );
	}

	public function test_manifest_is_autoloaded() {
		global $wpdb;
		Store::rebuild_manifest();
		$autoload = $wpdb->get_var( "SELECT autoload FROM {$wpdb->options} WHERE option_name = 'hksm_manifest'" );
		$this->assertContains( $autoload, array( 'yes', 'on' ) );
	}

	/**
	 * Two requests rebuilding at once, such as a front-end auto-disable and an admin save. If the admin's rebuild
	 * can run between the other's read of the table and its write, the older list lands last and a disabled
	 * snippet keeps running. A second database session plays the concurrent request: it must not get the lock
	 * at either point, and gets it once the rebuild is done.
	 *
	 * (The table itself can't be shared with that session: the test suite makes it a temporary table.)
	 */
	public function test_concurrent_rebuild_cannot_run_between_read_and_write() {
		Store::insert( $this->row() );
		$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
		$lock  = Store::manifest_lock();
		$try   = static function () use ( $other, $lock ): bool {
			$got = '1' === (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK( %s, 0 )', $lock ) );
			if ( $got ) {
				$other->query( $other->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
			}
			return $got;
		};
		$during = array();
		$read   = static function ( $query ) use ( $try, &$during ) {
			if ( 0 === strpos( ltrim( (string) $query ), 'SELECT id, type, placements, file_hash, error_message, error_line, conditions FROM' ) ) {
				$during['read'] = $try();
			}
			return $query;
		};
		$write  = static function ( $value ) use ( $try, &$during ) {
			$during['write'] = $try();
			return $value;
		};
		add_filter( 'query', $read );
		add_filter( 'pre_update_option_hksm_manifest', $write );
		try {
			Store::rebuild_manifest();
		} finally {
			remove_filter( 'query', $read );
			remove_filter( 'pre_update_option_hksm_manifest', $write );
		}

		$this->assertSame(
			array(
				'read'  => false,
				'write' => false,
			),
			$during,
			'Another request could rebuild between this read and write.'
		);
		$this->assertTrue( $try(), 'The lock is released once the manifest is written.' );
		$this->assertCount( 1, Store::manifest() );
		$other->close();
	}

	/**
	 * Percona XtraDB Cluster's default strict mode rejects GET_LOCK. Stand in for it with a query MySQL rejects.
	 */
	public function test_rebuild_without_lock_support_runs_silently() {
		global $wpdb;
		Store::insert( $this->row() );
		$reject = static function ( $query ) {
			return 0 === strpos( (string) $query, 'SELECT GET_LOCK(' ) ? 'SELECT HKSM_NO_SUCH_LOCK_FUNCTION()' : $query;
		};
		$logged = array();
		$log    = static function ( $query ) use ( &$logged ) {
			$logged[] = $query;
			return $query;
		};
		$shown = $wpdb->show_errors( true );
		add_filter( 'query', $reject );
		add_filter( 'query', $log, 20 );
		ob_start();
		try {
			Store::rebuild_manifest();
		} finally {
			$printed = ob_get_clean();
			remove_filter( 'query', $reject );
			remove_filter( 'query', $log, 20 );
			$wpdb->show_errors( $shown );
		}

		$this->assertSame( '', $printed, 'No database error is printed.' );
		$this->assertContains( 'SELECT HKSM_NO_SUCH_LOCK_FUNCTION()', $logged, 'The lock query did run and fail.' );
		$this->assertEmpty( preg_grep( '/RELEASE_LOCK/', $logged ), 'A lock never taken is not released.' );
		$this->assertCount( 1, Store::manifest(), 'The manifest is still rebuilt.' );
		$this->assertFalse( $wpdb->suppress_errors, 'Error suppression is restored.' );
	}

	public function test_swap_hash_only_replaces_the_expected_hash() {
		$id = Store::insert( array_merge( $this->row(), array( 'file_hash' => str_repeat( 'a', 64 ) ) ) );
		global $wpdb;
		$wpdb->update( Store::table(), array( 'updated_at' => '2020-01-01 00:00:00' ), array( 'id' => $id ) );

		$this->assertFalse( Store::swap_hash( $id, str_repeat( 'c', 64 ), str_repeat( 'b', 64 ) ), 'Another request already replaced it.' );
		$this->assertSame( str_repeat( 'a', 64 ), Store::get( $id )['file_hash'] );

		$this->assertTrue( Store::swap_hash( $id, str_repeat( 'a', 64 ), str_repeat( 'b', 64 ) ) );
		$this->assertSame( str_repeat( 'b', 64 ), Store::get( $id )['file_hash'] );
		$this->assertSame( '2020-01-01 00:00:00', Store::get( $id )['updated_at'] );
	}

	public function test_setup_site_creates_key() {
		$key = get_option( 'hksm_safe_mode_key' );
		$this->assertSame( 32, strlen( $key ) );
		\Hooksmith\setup_site();
		$this->assertSame( $key, get_option( 'hksm_safe_mode_key' ) );
	}

	public function test_update_and_delete() {
		$id = Store::insert( $this->row() );
		$this->assertTrue( Store::update( $id, array( 'title' => 'New', 'enabled' => false ) ) );
		$this->assertSame( 'New', Store::get( $id )['title'] );
		$this->assertFalse( Store::get( $id )['enabled'] );
		$this->assertTrue( Store::delete( $id ) );
		$this->assertNull( Store::get( $id ) );
	}

	public function test_insert_defaults_folder_and_tags() {
		$row = Store::get( Store::insert( $this->row() ) );
		$this->assertSame( 0, $row['folder_id'] );
		$this->assertSame( array(), $row['tags'] );
	}

	public function test_tags_roundtrip_unicode() {
		global $wpdb;
		$id = Store::insert( $this->row( array( 'tags' => array( 'Café', 'woo' ) ) ) );
		$this->assertSame( array( 'Café', 'woo' ), Store::get( $id )['tags'] );
		$raw = $wpdb->get_var( $wpdb->prepare( 'SELECT tags FROM %i WHERE id = %d', Store::table(), $id ) );
		$this->assertStringContainsString( 'Café', $raw );
	}

	public function test_all_and_search_share_columns() {
		Store::insert( $this->row( array( 'title' => 'x marks' ) ) );
		$all    = Store::all();
		$search = Store::search( 'x' );
		$this->assertSame( array_keys( $all[0] ), array_keys( $search[0] ) );
		$this->assertArrayNotHasKey( 'code', $search[0] );
		$this->assertArrayHasKey( 'folder_id', $all[0] );
		$this->assertArrayHasKey( 'tags', $all[0] );
	}

	public function test_search_matches_each_field() {
		$ids   = array();
		$ids[] = Store::insert( $this->row( array( 'title' => 'has needle' ) ) );
		$ids[] = Store::insert( $this->row( array( 'description' => 'a needle here' ) ) );
		$ids[] = Store::insert( $this->row( array( 'tags' => array( 'needle' ) ) ) );
		$ids[] = Store::insert( $this->row( array( 'code' => 'echo "needle";' ) ) );
		Store::insert( $this->row( array( 'title' => 'other' ) ) );
		$this->assertSame( $ids, array_column( Store::search( 'needle' ), 'id' ) );
	}

	public function test_search_is_literal_and_case_insensitive() {
		$literal = Store::insert( $this->row( array( 'code' => 'echo "50%_off";' ) ) );
		Store::insert( $this->row( array( 'code' => 'echo "50 percent off";' ) ) );
		$cafe = Store::insert( $this->row( array( 'title' => 'café menu' ) ) );
		$this->assertSame( array( $literal ), array_column( Store::search( '50%_off' ), 'id' ) );
		$this->assertSame( array( $cafe ), array_column( Store::search( 'CAFÉ' ), 'id' ) );
	}

	public function test_search_selects_no_code() {
		Store::insert( $this->row() );
		$queries = array();
		$capture = static function ( $query ) use ( &$queries ) {
			$queries[] = $query;
			return $query;
		};
		add_filter( 'query', $capture );
		Store::search( 'echo' );
		remove_filter( 'query', $capture );
		$this->assertCount( 1, $queries );
		$select = substr( $queries[0], 0, stripos( $queries[0], ' FROM ' ) );
		$this->assertDoesNotMatchRegularExpression( '/\bcode\b/', $select );
	}

	public function test_clear_folder_keeps_updated_at() {
		global $wpdb;
		$a     = Store::insert( $this->row( array( 'folder_id' => 3 ) ) );
		$b     = Store::insert( $this->row( array( 'folder_id' => 3 ) ) );
		$other = Store::insert( $this->row( array( 'folder_id' => 4 ) ) );
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET updated_at = '2020-01-01 00:00:00'", Store::table() ) );
		$this->assertSame( 2, Store::clear_folder( 3 ) );
		foreach ( array( $a, $b ) as $id ) {
			$row = Store::get( $id );
			$this->assertSame( 0, $row['folder_id'] );
			$this->assertSame( '2020-01-01 00:00:00', $row['updated_at'] );
		}
		$this->assertSame( 4, Store::get( $other )['folder_id'] );
	}

	public function test_code_bytes_and_get_many() {
		$a = Store::insert( $this->row( array( 'code' => 'echo "é";' ) ) );
		$b = Store::insert( $this->row( array( 'code' => 'echo 22;' ) ) );
		$this->assertSame( strlen( 'echo "é";' ) + strlen( 'echo 22;' ), Store::code_bytes( array( $a, $b ) ) );
		$this->assertSame( 0, Store::code_bytes( array( 999999 ) ) );
		$rows = Store::get_many( array( $b, $a, 999999 ) );
		$this->assertSame( array( $a, $b ), array_column( $rows, 'id' ) );
		$this->assertSame( 'echo 22;', $rows[1]['code'] );
		$this->assertSame( array(), Store::get_many( array() ) );
	}
}
