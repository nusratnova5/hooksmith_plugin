<?php
/**
 * Bulk actions.
 *
 * @package Hooksmith
 */

use Hooksmith\Folders;
use Hooksmith\Store;

class Test_Bulk extends HKSM_TestCase {

	public function set_up() {
		parent::set_up();
		$this->login_admin();
	}

	private function bulk( array $body ): WP_REST_Response {
		return $this->rest( 'POST', '/snippets/bulk', $body );
	}

	private function off( array $o = array() ): int {
		return $this->make_snippet( array_merge( array( 'enabled' => false ), $o ) );
	}

	private function count_rebuilds( callable $fn ): int {
		$count = 0;
		$watch = static function ( $query ) use ( &$count ) {
			if ( 0 === strpos( ltrim( (string) $query ), 'SELECT id, type, placements, file_hash, error_message, error_line, conditions FROM' ) ) {
				++$count;
			}
			return $query;
		};
		add_filter( 'query', $watch );
		$fn();
		remove_filter( 'query', $watch );
		return $count;
	}

	public function test_enable_clash_first_by_id_wins() {
		$a = $this->off( array( 'code' => 'function hk_bulk_same() {}' ) );
		$b = $this->off( array( 'code' => 'function hk_bulk_same() {}' ) );
		$data = $this->bulk( array( 'ids' => array( $b, $a ), 'action' => 'enable' ) )->get_data();
		$this->assertSame( array( $a ), $data['done'] );
		$this->assertSame( $b, $data['failed'][0]['id'] );
		$this->assertSame( 'hksm_redeclare', $data['failed'][0]['code'] );
		$this->assertNotSame( '', $data['failed'][0]['message'] );
		$this->assertTrue( Store::get( $a )['enabled'] );
		$this->assertFalse( Store::get( $b )['enabled'] );
	}

	public function test_enable_shortcode_clash_reported() {
		$shortcode = array( array( 'hook' => '@shortcode', 'priority' => 10, 'shortcode' => 'promo' ) );
		$a         = $this->off( array( 'type' => 'html', 'code' => '<b>A</b>', 'placements' => $shortcode ) );
		$b         = $this->off( array( 'type' => 'html', 'code' => '<b>B</b>', 'placements' => $shortcode ) );
		$data      = $this->bulk( array( 'ids' => array( $a, $b ), 'action' => 'enable' ) )->get_data();
		$this->assertSame( array( $a ), $data['done'] );
		$this->assertSame( 'hksm_shortcode_taken', $data['failed'][0]['code'] );
	}

	public function test_disable_move_tags() {
		$id     = $this->make_snippet( array( 'code' => 'echo 1;', 'tags' => array( 'keep' ) ) );
		$folder = Folders::create( 'Box' );

		$this->assertSame( array( $id ), $this->bulk( array( 'ids' => array( $id ), 'action' => 'disable' ) )->get_data()['done'] );
		$this->assertFalse( Store::get( $id )['enabled'] );

		$this->bulk( array( 'ids' => array( $id ), 'action' => 'move', 'folder_id' => $folder['id'] ) );
		$this->assertSame( $folder['id'], Store::get( $id )['folder_id'] );
		$this->bulk( array( 'ids' => array( $id ), 'action' => 'move', 'folder_id' => 0 ) );
		$this->assertSame( 0, Store::get( $id )['folder_id'] );

		$this->bulk( array( 'ids' => array( $id ), 'action' => 'add_tag', 'tag' => 'woo' ) );
		$this->bulk( array( 'ids' => array( $id ), 'action' => 'add_tag', 'tag' => ' WOO ' ) );
		$this->assertSame( array( 'keep', 'woo' ), Store::get( $id )['tags'] );

		$this->bulk( array( 'ids' => array( $id ), 'action' => 'remove_tag', 'tag' => 'WOO' ) );
		$this->assertSame( array( 'keep' ), Store::get( $id )['tags'] );
	}

	public function test_add_tag_over_limit_fails_that_id() {
		$full = $this->off( array( 'tags' => array_map( static fn( $i ) => "t$i", range( 1, 20 ) ) ) );
		$ok   = $this->off();
		$data = $this->bulk( array( 'ids' => array( $full, $ok ), 'action' => 'add_tag', 'tag' => 'new' ) )->get_data();
		$this->assertSame( array( $ok ), $data['done'] );
		$this->assertSame( array( $full ), array_column( $data['failed'], 'id' ) );
		$this->assertSame( 'hksm_bad_tags', $data['failed'][0]['code'] );
		$this->assertCount( 20, Store::get( $full )['tags'] );
	}

	public function test_delete_removes_rows_and_files() {
		$a     = $this->make_snippet( array( 'code' => 'echo 1;' ) );
		$b     = $this->make_snippet( array( 'code' => 'echo 2;' ) );
		$paths = array( $this->snippet_path( $a ), $this->snippet_path( $b ) );
		$data  = $this->bulk( array( 'ids' => array( $a, $b ), 'action' => 'delete' ) )->get_data();
		$this->assertSame( array( $a, $b ), $data['done'] );
		$this->assertNull( Store::get( $a ) );
		$this->assertNull( Store::get( $b ) );
		foreach ( $paths as $path ) {
			$this->assertFileDoesNotExist( $path );
		}
		$this->assertSame( array(), Store::manifest() );
	}

	public function test_delete_with_unknown_id() {
		$a    = $this->make_snippet( array( 'code' => 'echo 1;' ) );
		$data = $this->bulk( array( 'ids' => array( $a, 999999 ), 'action' => 'delete' ) )->get_data();
		$this->assertSame( array( $a ), $data['done'] );
		$this->assertSame(
			array(
				array(
					'id'      => 999999,
					'code'    => 'hksm_not_found',
					'message' => 'No longer exists.',
				),
			),
			$data['failed']
		);
	}

	public function test_bulk_dedupes_ids() {
		$low  = $this->off();
		$high = $this->off();
		$data = $this->bulk( array( 'ids' => array( $high, $high, $low ), 'action' => 'enable' ) )->get_data();
		$this->assertSame( array( $low, $high ), $data['done'] );
		$this->assertSame( array(), $data['failed'] );
	}

	public function test_manifest_rebuilt_exactly_once() {
		$ids = array( $this->off(), $this->off(), $this->off() );
		$this->assertSame(
			1,
			$this->count_rebuilds(
				function () use ( $ids ) {
					$this->assertSame( 200, $this->bulk( array( 'ids' => $ids, 'action' => 'enable' ) )->get_status() );
				}
			)
		);
		$this->assertSame( $ids, array_column( Store::manifest(), 'id' ) );
	}

	public function test_bad_request_changes_nothing() {
		$id = $this->off();
		$this->assertSame( 'hksm_bad_folder', $this->bulk( array( 'ids' => array( $id ), 'action' => 'move' ) )->get_data()['code'] );
		$this->assertSame( 'hksm_bad_folder', $this->bulk( array( 'ids' => array( $id ), 'action' => 'move', 'folder_id' => 999 ) )->get_data()['code'] );
		$this->assertSame( 'hksm_bad_tags', $this->bulk( array( 'ids' => array( $id ), 'action' => 'add_tag', 'tag' => '  ' ) )->get_data()['code'] );
		$this->assertSame( 400, $this->bulk( array( 'ids' => range( 1, 501 ), 'action' => 'disable' ) )->get_status() );
		$this->assertSame( 400, $this->bulk( array( 'ids' => array(), 'action' => 'disable' ) )->get_status() );
		$this->assertSame( 400, $this->bulk( array( 'ids' => array( $id ), 'action' => 'export' ) )->get_status() );
		$this->assertSame( 400, $this->bulk( array( 'ids' => array( $id ), 'action' => 'move' ) )->get_status() );
		$this->assertNotNull( Store::get( $id ) );
	}

	public function test_permissions() {
		$id = $this->off();
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->bulk( array( 'ids' => array( $id ), 'action' => 'delete' ) )->get_status() );
		$this->login_refused();
		$this->assertSame( 403, $this->bulk( array( 'ids' => array( $id ), 'action' => 'delete' ) )->get_status() );
		$this->assertNotNull( Store::get( $id ) );
	}
}
