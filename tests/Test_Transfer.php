<?php
/**
 * Export and import.
 *
 * @package Hooksmith
 */

use Hooksmith\Admin;
use Hooksmith\Folders;
use Hooksmith\Store;
use Hooksmith\Transfer;

class Test_Transfer extends HKSM_TestCase {

	public function set_up() {
		parent::set_up();
		$this->login_admin();
	}

	private function export( string $ids ): WP_REST_Response {
		return $this->rest( 'GET', '/snippets/export', array(), array( 'ids' => $ids ) );
	}

	private function import( array $snippets, array $override = array() ): WP_REST_Response {
		return $this->rest(
			'POST',
			'/snippets/import',
			array_merge(
				array(
					'format'   => 'hooksmith-snippets',
					'version'  => 1,
					'snippets' => $snippets,
				),
				$override
			)
		);
	}

	private function import_raw( string $body ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/hooksmith/v1/snippets/import' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( $body );
		return rest_do_request( $request );
	}

	private function item( array $o = array() ): array {
		return array_merge(
			array(
				'title'       => 'Item',
				'description' => '',
				'type'        => 'css',
				'code'        => 'a{}',
				'placements'  => array( array( 'hook' => 'wp_head', 'priority' => 10, 'shortcode' => '' ) ),
				'folder'      => '',
				'tags'        => array(),
			),
			$o
		);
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

	public function test_import_request_max() {
		$this->assertSame( 6710886, Transfer::import_request_max( '8M' ) );
		$this->assertSame( 8388608, Transfer::import_request_max( '1G' ) );
		$this->assertSame( 8388608, Transfer::import_request_max( '0' ) );
		$this->assertSame( 1677721, Transfer::import_request_max( '2M' ) );
		$this->assertIsInt( Transfer::import_request_max() );
	}

	public function test_export_shape_has_no_secrets() {
		$folder = Folders::create( 'Box' );
		$id     = $this->make_snippet(
			array(
				'title'     => 'One',
				'code'      => 'echo 1;',
				'folder_id' => $folder['id'],
				'tags'      => array( 'woo' ),
			)
		);
		Store::record_error( $id, 'Boom', 1, false );
		$response = $this->export( (string) $id );
		$this->assertSame( 200, $response->get_status() );
		$doc = $response->get_data();
		$this->assertSame( array( 'format', 'version', 'exported_at', 'snippets' ), array_keys( $doc ) );
		$this->assertSame( 'hooksmith-snippets', $doc['format'] );
		$this->assertSame( 2, $doc['version'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $doc['exported_at'] );
		$this->assertSame( array( 'title', 'description', 'type', 'code', 'placements', 'folder', 'tags' ), array_keys( $doc['snippets'][0] ) );
		$this->assertSame( 'Box', $doc['snippets'][0]['folder'] );
		$this->assertSame( array( 'woo' ), $doc['snippets'][0]['tags'] );
		$this->assertStringNotContainsString( (string) get_option( 'hksm_safe_mode_key' ), wp_json_encode( $doc ) );
	}

	public function test_export_requires_ids() {
		$id = $this->make_snippet( array( 'code' => 'echo 1;' ) );
		$this->assertSame( 400, $this->rest( 'GET', '/snippets/export' )->get_status() );
		$this->assertSame( 400, $this->export( 'a,b' )->get_status() );
		$this->assertSame( 'hksm_bad_ids', $this->export( implode( ',', range( 1, 501 ) ) )->get_data()['code'] );
		$this->assertCount( 1, $this->export( "$id,$id,999999" )->get_data()['snippets'] );
		$this->assertSame( 200, $this->export( '999999' )->get_status() );
		$this->assertSame( array(), $this->export( '999999' )->get_data()['snippets'] );
	}

	public function test_export_size_guard_loads_no_code() {
		$ids = array();
		for ( $i = 0; $i < 11; $i++ ) {
			$ids[] = Store::insert( array( 'type' => 'css', 'code' => str_repeat( 'a', 1000000 ) ) );
		}
		$loaded  = false;
		$watch   = static function ( $query ) use ( &$loaded ) {
			if ( preg_match( '/^\s*SELECT\s+\*/i', (string) $query ) ) {
				$loaded = true;
			}
			return $query;
		};
		add_filter( 'query', $watch );
		$response = $this->export( implode( ',', $ids ) );
		remove_filter( 'query', $watch );
		$this->assertSame( 413, $response->get_status() );
		$this->assertSame( 'hksm_export_too_large', $response->get_data()['code'] );
		$this->assertFalse( $loaded );
	}

	public function test_import_creates_everything_off() {
		$response = $this->import( array( $this->item( array( 'enabled' => true, 'id' => 5 ) ) ) );
		$this->assertSame( 200, $response->get_status() );
		$id = $response->get_data()['created'][0]['id'];
		$this->assertFalse( Store::get( $id )['enabled'] );
		$this->assertNotSame( '', Store::get( $id )['file_hash'] );
	}

	public function test_import_reports_per_item() {
		$data = $this->import(
			array(
				$this->item( array( 'type' => 'php', 'code' => 'echo 1;' ) ),
				$this->item( array( 'type' => 'php', 'code' => 'echo ;;(' ) ),
				$this->item( array( 'title' => 'Third' ) ),
			)
		)->get_data();
		$this->assertSame( array( 0, 2 ), array_column( $data['created'], 'index' ) );
		$this->assertSame( 1, $data['failed'][0]['index'] );
		$this->assertSame( 'hksm_syntax_error', $data['failed'][0]['code'] );
		$this->assertNotSame( '', $data['failed'][0]['message'] );
		$this->assertCount( 2, Store::all() );
	}

	/**
	 * The browser matches imported titles against stored ones using the same file (src/transfer.test.js).
	 */
	public function test_import_stores_titles_as_the_shared_fixture_says() {
		$cases = json_decode( (string) file_get_contents( __DIR__ . '/fixtures/sanitized-titles.json' ), true );
		$items = array_map(
			function ( array $c ): array {
				return $this->item( array( 'title' => $c[0] ) );
			},
			$cases
		);
		$data = $this->import( $items )->get_data();
		$this->assertSame( array(), $data['failed'] );
		foreach ( $data['created'] as $created ) {
			$this->assertSame( $cases[ $created['index'] ][1], Store::get( $created['id'] )['title'], 'Case ' . $created['index'] );
		}
		$this->assertCount( count( $cases ), $data['created'] );
	}

	public function test_import_failure_carries_line() {
		$data = $this->import( array( $this->item( array( 'type' => 'php', 'code' => "echo 1;\n\$x = ;\n" ) ) ) )->get_data();
		$this->assertSame( 'hksm_syntax_error', $data['failed'][0]['code'] );
		$this->assertSame( 2, $data['failed'][0]['line'] );
	}

	public function test_import_rejects_invalid_item() {
		$data = $this->import(
			array(
				$this->item( array( 'type' => 'scss' ) ),
				$this->item( array( 'code' => str_repeat( 'a', 1048577 ) ) ),
				$this->item( array( 'tags' => array( str_repeat( 'a', 33 ) ) ) ),
				$this->item( array( 'folder' => str_repeat( 'a', 65 ) ) ),
				array( 'title' => 'no code' ),
				'not an object',
			)
		)->get_data();
		$this->assertSame( array(), $data['created'] );
		$this->assertSame( array( 0, 1, 2, 3, 4, 5 ), array_column( $data['failed'], 'index' ) );
		$this->assertSame( array(), Store::all() );
	}

	public function test_import_creates_missing_folder_once() {
		$this->import( array( $this->item( array( 'folder' => 'New' ) ), $this->item( array( 'folder' => 'New' ) ) ) );
		$folders = Folders::all();
		$this->assertSame( array( 'New' ), array_column( $folders, 'name' ) );
		$this->assertSame( array( $folders[0]['id'], $folders[0]['id'] ), array_column( Store::all(), 'folder_id' ) );
	}

	public function test_import_reuses_folder_ignoring_case() {
		$woo = Folders::create( 'WooCommerce' );
		$id  = $this->import( array( $this->item( array( 'folder' => ' woocommerce ' ) ) ) )->get_data()['created'][0]['id'];
		$this->assertCount( 1, Folders::all() );
		$this->assertSame( $woo['id'], Store::get( $id )['folder_id'] );
	}

	public function test_import_keeps_existing_titles() {
		$this->make_snippet( array( 'title' => 'Same', 'code' => 'echo 1;' ) );
		$this->import( array( $this->item( array( 'title' => 'Same' ) ) ) );
		$this->assertSame( array( 'Same', 'Same' ), array_column( Store::all(), 'title' ) );
	}

	public function test_import_rejects_bad_requests() {
		$this->assertSame( 'hksm_bad_format', $this->import( array( $this->item() ), array( 'format' => 'other' ) )->get_data()['code'] );
		$this->assertSame( 'hksm_bad_format', $this->import( array( $this->item() ), array( 'version' => 3 ) )->get_data()['code'] );
		$this->assertSame( 400, $this->import( array( $this->item() ), array( 'version' => 3 ) )->get_status() );
		$too_many = $this->import( array_fill( 0, 201, $this->item() ) );
		$this->assertSame( 400, $too_many->get_status() );
		$this->assertSame( 'hksm_import_too_many', $too_many->get_data()['code'] );
		$big = $this->import( array( $this->item( array( 'description' => str_repeat( 'a', 8388608 ) ) ) ) );
		$this->assertSame( 413, $big->get_status() );
		$this->assertSame( 'hksm_import_too_large', $big->get_data()['code'] );
		$this->assertSame( 400, $this->import_raw( 'not json' )->get_status() );
		$this->assertSame( array(), Store::all() );
		$this->assertSame( 200, $this->import( array( $this->item() ), array( 'version' => 2 ) )->get_status() );
	}

	public function test_import_rebuilds_manifest_once() {
		$this->assertSame(
			1,
			$this->count_rebuilds(
				function () {
					$this->import( array( $this->item(), $this->item(), $this->item() ) );
				}
			)
		);
	}

	public function test_import_minimal_item_gets_defaults() {
		$id  = $this->import( array( array( 'type' => 'css', 'code' => 'a{}' ) ) )->get_data()['created'][0]['id'];
		$row = Store::get( $id );
		$this->assertSame( '', $row['title'] );
		$this->assertSame( array( array( 'hook' => 'wp_head', 'priority' => 10, 'shortcode' => '' ) ), $row['placements'] );
		$this->assertSame( 0, $row['folder_id'] );
		$this->assertSame( array(), $row['tags'] );
		$this->assertFalse( $row['enabled'] );
	}

	public function test_export_import_round_trip_is_byte_exact() {
		$awkward = "</script> \\ / 😀 \u{2028} end";
		$codes   = array(
			'html' => "<p>$awkward</p>\r\n<b>x</b>",
			'js'   => "var a = '</script> \\\\ / 😀';\r\nvar b = 1;",
			'css'  => "/* $awkward */\r\na{color:red}",
			'php'  => "echo '</script> \\\\ / 😀 \u{2028}';\r\necho 2;",
		);
		$ids = array();
		foreach ( $codes as $type => $code ) {
			$ids[] = $this->make_snippet( array( 'type' => $type, 'code' => $code, 'title' => "T $type", 'enabled' => false ) );
		}
		$doc  = $this->export( implode( ',', $ids ) )->get_data();
		$body = wp_json_encode( $doc );
		$data = $this->import_raw( $body )->get_data();
		$this->assertSame( array(), $data['failed'] );
		$this->assertCount( 4, $data['created'] );
		foreach ( $data['created'] as $created ) {
			$row = Store::get( $created['id'] );
			$this->assertSame( $codes[ $row['type'] ], $row['code'], $row['type'] );
		}
	}

	public function test_admin_data_has_import_limit() {
		if ( ! file_exists( HKSM_DIR . 'build/index.asset.php' ) ) {
			$this->markTestSkipped( 'Run npm run build first.' );
		}
		Admin::enqueue( 'toplevel_page_hooksmith' );
		$before = implode( '', (array) wp_scripts()->get_data( 'hooksmith-admin', 'before' ) );
		$this->assertStringContainsString( '"importRequestMax":' . Transfer::import_request_max(), $before );
		$this->assertStringContainsString( '"blogId":' . get_current_blog_id(), $before );
	}

	public function test_permissions() {
		$id = $this->make_snippet( array( 'code' => 'echo 1;' ) );
		foreach ( array( 0, -1 ) as $who ) {
			if ( 0 === $who ) {
				wp_set_current_user( 0 );
				$status = 401;
			} else {
				$this->login_refused();
				$status = 403;
			}
			$this->assertSame( $status, $this->export( (string) $id )->get_status() );
			$this->assertSame( $status, $this->import( array( $this->item() ) )->get_status() );
		}
		$this->assertCount( 1, Store::all() );
	}
}
