<?php
/**
 * Phase 2b: revisions.
 *
 * @package Hooksmith
 */

use Hooksmith\Revisions;
use Hooksmith\Store;

class Test_Revisions extends HKSM_TestCase {

	public function set_up() {
		parent::set_up();
		$this->login_admin();
	}

	private function insert_revision( int $snippet_id, string $code = 'a{}' ): void {
		global $wpdb;
		$wpdb->insert(
			Revisions::table(),
			array(
				'snippet_id' => $snippet_id,
				'type'       => 'css',
				'code'       => $code,
				'placements' => '[]',
				'user_id'    => 1,
				'created_at' => '2026-12-12 00:00:00',
			)
		);
	}

	public function test_H22_upgrade_from_db_v2_creates_table_and_keeps_snippets() {
		global $wpdb;
		$a      = $this->make_snippet( array( 'code' => 'echo 1;' ) );
		$b      = $this->make_snippet( array( 'type' => 'css', 'code' => 'a{}' ) );
		$before = array( Store::get( $a ), Store::get( $b ) );
		$files  = array( file_get_contents( $this->snippet_path( $a ) ), file_get_contents( $this->snippet_path( $b ) ) );
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Revisions::table() ) );
		$this->assertFalse( $this->has_table( Revisions::table() ) );
		update_option( 'hksm_db_version', '2' );

		\Hooksmith\maybe_upgrade();

		$this->assertSame( '3', get_option( 'hksm_db_version' ) );
		$this->assertTrue( $this->has_table( Revisions::table() ) );
		foreach ( array( $a, $b ) as $i => $id ) {
			$row = Store::get( $id );
			$this->assertSame( $before[ $i ]['code'], $row['code'] );
			$this->assertSame( $before[ $i ]['file_hash'], $row['file_hash'] );
			$this->assertSame( $files[ $i ], file_get_contents( $this->snippet_path( $id ) ) );
			$this->assertSame( array(), $this->revision_rows( $id ) );
		}
	}

	public function test_H14_delete_removes_revisions() {
		$a = $this->make_snippet( array( 'type' => 'css', 'code' => 'a{}' ) );
		$b = $this->make_snippet( array( 'type' => 'css', 'code' => 'b{}' ) );
		$this->insert_revision( $a );
		$this->insert_revision( $a );
		$this->insert_revision( $b );

		Store::delete( $a );

		$this->assertCount( 0, $this->revision_rows( $a ) );
		$this->assertCount( 1, $this->revision_rows( $b ) );
	}

	public function test_H24b_new_site_gets_table() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		// New sites are set up by wp_initialize_site only while Hooksmith is network-active.
		update_site_option( 'active_sitewide_plugins', array( plugin_basename( HKSM_FILE ) => time() ) );
		$site = self::factory()->blog->create();
		switch_to_blog( $site );
		$exists = $this->has_table( Revisions::table() );
		restore_current_blog();
		$this->assertTrue( $exists );
	}
}
