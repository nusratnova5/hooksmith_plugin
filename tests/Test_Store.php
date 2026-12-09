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
			$this->assertSame( array( 'id', 'type', 'placements', 'hash' ), array_keys( $entry ) );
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
}
