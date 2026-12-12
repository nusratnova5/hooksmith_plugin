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

	private static function at( string $hook, int $priority = 10, string $shortcode = '' ): array {
		return array(
			'hook'      => $hook,
			'priority'  => $priority,
			'shortcode' => $shortcode,
		);
	}

	private function create( array $body = array() ): WP_REST_Response {
		return $this->rest(
			'POST',
			'/snippets',
			array_merge(
				array(
					'title'      => 'R',
					'type'       => 'css',
					'code'       => 'a{}',
					'placements' => array( self::at( 'wp_head' ) ),
					'enabled'    => true,
				),
				$body
			)
		);
	}

	private function created_id( array $body = array() ): int {
		$response = $this->create( $body );
		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
		return (int) $response->get_data()['id'];
	}

	private function put( int $id, array $body ): WP_REST_Response {
		return $this->rest( 'PUT', "/snippets/$id", $body );
	}

	private function notices( WP_REST_Response $response ): array {
		return (array) ( $response->get_data()['notices'] ?? array() );
	}

	public function test_H01_create_keeps_one_revision() {
		$user = get_current_user_id();
		$id   = $this->created_id();
		$rows = $this->revision_rows( $id );
		$row  = Store::get( $id );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'css', $rows[0]['type'] );
		$this->assertSame( 'a{}', $rows[0]['code'] );
		$this->assertSame( $row['placements'], json_decode( $rows[0]['placements'], true ) );
		$this->assertSame( $user, (int) $rows[0]['user_id'] );
	}

	public function test_H02_code_change_keeps_new_revision() {
		$id = $this->created_id();
		$this->assertSame( 200, $this->put( $id, array( 'code' => 'b{}' ) )->get_status() );
		$rows = $this->revision_rows( $id );
		$this->assertCount( 2, $rows );
		$this->assertSame( 'b{}', $rows[0]['code'] );
		$this->assertSame( 'a{}', $rows[1]['code'] );
	}

	public function test_H03_type_or_placements_change_keeps_revision() {
		$id = $this->created_id();
		$this->put( $id, array( 'placements' => array( self::at( 'wp_footer' ) ) ) );
		$this->assertCount( 2, $this->revision_rows( $id ) );
		$this->put(
			$id,
			array(
				'type' => 'js',
				'code' => 'x();',
			)
		);
		$rows = $this->revision_rows( $id );
		$this->assertCount( 3, $rows );
		$this->assertSame( 'js', $rows[0]['type'] );
	}

	public function test_H04_meta_changes_keep_none() {
		$id     = $this->created_id();
		$folder = $this->rest( 'POST', '/folders', array( 'name' => 'F' ) )->get_data()['id'];
		foreach ( array(
			array( 'title' => 'New' ),
			array( 'description' => 'D' ),
			array( 'folder_id' => $folder ),
			array( 'tags' => array( 'x' ) ),
			array( 'enabled' => false ),
		) as $body ) {
			$this->assertSame( 200, $this->put( $id, $body )->get_status() );
		}
		$this->assertCount( 1, $this->revision_rows( $id ) );
	}

	public function test_H05_same_content_keeps_none() {
		$id  = $this->created_id();
		$row = Store::get( $id );
		$this->put(
			$id,
			array(
				'type'       => $row['type'],
				'code'       => $row['code'],
				'placements' => $row['placements'],
			)
		);
		$this->assertCount( 1, $this->revision_rows( $id ) );
	}

	public function test_H05b_equal_placements_in_another_shape_keep_none() {
		$id = $this->created_id();
		$this->put(
			$id,
			array(
				'placements' => array(
					array(
						'shortcode' => '',
						'priority'  => '10',
						'hook'      => 'wp_head',
					),
				),
			)
		);
		$this->assertCount( 1, $this->revision_rows( $id ) );
	}

	public function test_H06_pre_2b_snippet_keeps_original_then_new() {
		$id      = $this->make_snippet( array( 'type' => 'css', 'code' => 'old{}' ) );
		$updated = Store::get( $id )['updated_at'];
		$this->assertSame( array(), $this->revision_rows( $id ) );

		$this->put( $id, array( 'code' => 'new{}' ) );

		$rows = $this->revision_rows( $id );
		$this->assertCount( 2, $rows );
		$this->assertSame( 'new{}', $rows[0]['code'] );
		$this->assertSame( get_current_user_id(), (int) $rows[0]['user_id'] );
		$this->assertSame( 'old{}', $rows[1]['code'] );
		$this->assertSame( 0, (int) $rows[1]['user_id'] );
		$this->assertSame( $updated, $rows[1]['created_at'] );
	}

	public function test_H07_prune_keeps_newest_20() {
		$id = $this->created_id( array( 'code' => 'v1{}' ) );
		for ( $i = 2; $i <= 25; $i++ ) {
			$this->put( $id, array( 'code' => "v$i{}" ) );
		}
		$rows = $this->revision_rows( $id );
		$this->assertCount( Revisions::KEEP, $rows );
		$this->assertSame( 20, Revisions::KEEP );
		$this->assertSame( 'v25{}', $rows[0]['code'] );
		$this->assertSame( 'v6{}', $rows[19]['code'] );
	}

	public function test_H08_prune_is_per_snippet() {
		$b = $this->created_id( array( 'code' => 'b1{}' ) );
		$this->put( $b, array( 'code' => 'b2{}' ) );
		$this->put( $b, array( 'code' => 'b3{}' ) );
		$a = $this->created_id();
		for ( $i = 2; $i <= 25; $i++ ) {
			$this->put( $a, array( 'code' => "v$i{}" ) );
		}
		$this->assertCount( 3, $this->revision_rows( $b ) );
	}

	public function test_H09_revision_holds_unwrapped_code() {
		$id = $this->created_id( array( 'code' => '<style>a{}</style>' ) );
		$this->assertSame( 'a{}', $this->revision_rows( $id )[0]['code'] );
	}

	public function test_H10_refused_save_keeps_none() {
		$php = $this->created_id(
			array(
				'type'       => 'php',
				'code'       => 'echo 1;',
				'placements' => array( self::at( 'init' ) ),
			)
		);
		$this->assertSame( 422, $this->put( $php, array( 'code' => 'echo (;' ) )->get_status() ); // Syntax errors are 422.
		$this->assertCount( 1, $this->revision_rows( $php ) );

		$css = $this->created_id();
		$this->assertSame( 400, $this->put( $css, array( 'placements' => array( self::at( 'init' ) ) ) )->get_status() );
		$this->assertCount( 1, $this->revision_rows( $css ) );
	}

	public function test_H11_duplicate_starts_its_own_history() {
		$id = $this->created_id();
		$this->put( $id, array( 'code' => 'b{}' ) );
		$this->put( $id, array( 'code' => 'c{}' ) );
		$copy = $this->rest( 'POST', "/snippets/$id/duplicate" );
		$this->assertSame( 201, $copy->get_status() );
		$rows = $this->revision_rows( (int) $copy->get_data()['id'] );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'c{}', $rows[0]['code'] );
		$this->assertCount( 3, $this->revision_rows( $id ) );
	}

	private function import( int $count ): WP_REST_Response {
		$snippets = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$snippets[] = array(
				'title'       => "Item $i",
				'description' => '',
				'type'        => 'css',
				'code'        => "i$i{}",
				'placements'  => array( self::at( 'wp_head' ) ),
				'folder'      => '',
				'tags'        => array(),
			);
		}
		return $this->rest(
			'POST',
			'/snippets/import',
			array(
				'format'   => 'hooksmith-snippets',
				'version'  => 1,
				'snippets' => $snippets,
			)
		);
	}

	public function test_H12_import_keeps_one_each_by_importer() {
		$user    = get_current_user_id();
		$created = $this->import( 2 )->get_data()['created'];
		$this->assertCount( 2, $created );
		foreach ( $created as $item ) {
			$rows = $this->revision_rows( (int) $item['id'] );
			$this->assertCount( 1, $rows );
			$this->assertSame( $user, (int) $rows[0]['user_id'] );
			$this->assertArrayNotHasKey( 'history_failed', $item );
		}
	}

	public function test_H13_bulk_actions_keep_none() {
		$id     = $this->created_id();
		$folder = $this->rest( 'POST', '/folders', array( 'name' => 'F' ) )->get_data()['id'];
		foreach ( array(
			array( 'action' => 'disable' ),
			array( 'action' => 'enable' ),
			array(
				'action'    => 'move',
				'folder_id' => $folder,
			),
			array(
				'action' => 'add_tag',
				'tag'    => 'woo',
			),
		) as $body ) {
			$this->assertSame( 200, $this->rest( 'POST', '/snippets/bulk', array_merge( array( 'ids' => array( $id ) ), $body ) )->get_status() );
		}
		$this->assertCount( 1, $this->revision_rows( $id ) );
	}

	public function test_H15_history_failure_still_saves_with_warning() {
		$this->break_history( 'all' );
		$created = $this->create();
		$this->assertSame( 201, $created->get_status() );
		$this->assertContains( 'history_failed', $this->notices( $created ) );
		$id = (int) $created->get_data()['id'];
		$this->assertFileExists( $this->snippet_path( $id ) );

		$hash   = Store::get( $id )['file_hash'];
		$edited = $this->put( $id, array( 'code' => 'b{}' ) );
		$this->assertSame( 200, $edited->get_status() );
		$this->assertContains( 'history_failed', $this->notices( $edited ) );
		$this->assertSame( 'b{}', Store::get( $id )['code'] );
		$this->assertNotSame( $hash, Store::get( $id )['file_hash'] );
		$this->assertStringContainsString( 'b{}', (string) file_get_contents( $this->snippet_path( $id ) ) );
	}

	public function test_H15b_off_and_title_saves_never_warn() {
		$id = $this->created_id();
		$this->break_history( 'all' );
		foreach ( array( array( 'enabled' => false ), array( 'title' => 'T' ), array( 'enabled' => true ) ) as $body ) {
			$response = $this->put( $id, $body );
			$this->assertSame( 200, $response->get_status() );
			$this->assertNotContains( 'history_failed', $this->notices( $response ) );
		}
		$bulk = $this->rest(
			'POST',
			'/snippets/bulk',
			array(
				'ids'    => array( $id ),
				'action' => 'disable',
			)
		);
		$this->assertSame( array( $id ), $bulk->get_data()['done'] );
		$this->assertFalse( Store::get( $id )['enabled'] );
	}

	public function test_H15c_original_failure_warns_prune_failure_does_not() {
		$old = $this->make_snippet( array( 'type' => 'css', 'code' => 'old{}' ) );
		$this->break_history( 'first_insert' );
		$response = $this->put( $old, array( 'code' => 'new{}' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertContains( 'history_failed', $this->notices( $response ) );
		$rows = $this->revision_rows( $old );
		$this->assertCount( 1, $rows );
		$this->assertSame( 'new{}', $rows[0]['code'] );
	}

	public function test_H15c_prune_failure_does_not_warn() {
		$id = $this->created_id( array( 'code' => 'v1{}' ) );
		for ( $i = 2; $i <= 20; $i++ ) {
			$this->put( $id, array( 'code' => "v$i{}" ) );
		}
		$this->break_history( 'delete' );
		$response = $this->put( $id, array( 'code' => 'v21{}' ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertNotContains( 'history_failed', $this->notices( $response ) );
		$this->assertCount( 21, $this->revision_rows( $id ) );
	}

	public function test_H15d_no_database_error_text() {
		global $wpdb;
		$shown = $wpdb->show_errors( true );
		$this->break_history( 'all' );
		ob_start();
		$created = $this->create();
		$edited  = $this->put( (int) $created->get_data()['id'], array( 'code' => 'b{}' ) );
		$output  = (string) ob_get_clean();
		$wpdb->show_errors( $shown );
		$this->assertSame( '', $output );
		foreach ( array( $created, $edited ) as $response ) {
			$json = (string) wp_json_encode( $response->get_data() );
			$this->assertStringNotContainsString( '_broken', $json );
			$this->assertStringNotContainsString( 'database error', $json );
		}
	}

	public function test_H25_import_reports_history_failures() {
		$this->break_history( 'all' );
		$data = $this->import( 2 )->get_data();
		$this->assertCount( 2, $data['created'] );
		$this->assertSame( array(), $data['failed'] );
		foreach ( $data['created'] as $item ) {
			$this->assertTrue( $item['history_failed'] );
			$this->assertNotNull( Store::get( (int) $item['id'] ) );
		}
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
