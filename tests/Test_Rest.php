<?php
/**
 * REST API tests.
 *
 * @package Hooksmith
 */

use Hooksmith\Compiler;
use Hooksmith\Store;

class Test_Rest extends HKSM_TestCase {

	private static $admin;
	private static $editor;

	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ) {
		self::$admin  = $factory->user->create( array( 'role' => 'administrator' ) );
		self::$editor = $factory->user->create( array( 'role' => 'editor' ) );
		if ( is_multisite() ) {
			grant_super_admin( self::$admin );
		}
	}

	public function tear_down() {
		unset( $GLOBALS['wp_rest_auth_cookie'] );
		parent::tear_down();
	}

	private function request( string $method, string $route, array $body = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/hooksmith/v1' . $route );
		if ( $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( wp_json_encode( $body ) );
		}
		return rest_do_request( $request );
	}

	private function as_admin(): void {
		wp_set_current_user( self::$admin );
	}

	private function snippet_files(): array {
		return glob( Compiler::dir() . '/[0-9]*' );
	}

	public function test_routes_registered() {
		$routes = rest_get_server()->get_routes( 'hooksmith/v1' );
		$this->assertArrayHasKey( '/hooksmith/v1/snippets', $routes );
		$this->assertArrayHasKey( '/hooksmith/v1/snippets/(?P<id>\d+)', $routes );
		$this->assertArrayHasKey( '/hooksmith/v1/safe-mode-key', $routes );
	}

	public function test_permissions() {
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->request( 'GET', '/snippets' )->get_status() );
		$this->assertSame( 401, $this->request( 'POST', '/snippets', array( 'code' => 'echo 1;' ) )->get_status() );
		wp_set_current_user( self::$editor );
		$this->assertSame( 403, $this->request( 'GET', '/snippets' )->get_status() );
		$this->assertSame( 403, $this->request( 'DELETE', '/snippets/1' )->get_status() );
		$this->as_admin();
		$this->assertSame( 200, $this->request( 'GET', '/snippets' )->get_status() );
	}

	public function test_cookie_auth_without_nonce_is_anonymous() {
		$this->as_admin();
		$GLOBALS['wp_rest_auth_cookie'] = true;
		rest_cookie_check_errors( null );
		$this->assertSame( 401, $this->request( 'GET', '/snippets' )->get_status() );
	}

	public function test_create_php_returns_201_and_file() {
		$this->as_admin();
		$response = $this->request( 'POST', '/snippets', array( 'title' => 'A', 'type' => 'php', 'code' => 'echo 1;' ) );
		$this->assertSame( 201, $response->get_status() );
		$data = $response->get_data();
		$this->assertSame( 'echo 1;', $data['code'] );
		$this->assertTrue( $data['enabled'] );
		$this->assertNull( $data['error'] );
		$this->assertSame( array( array( 'hook' => 'plugins_loaded', 'priority' => 10, 'shortcode' => '' ) ), $data['placements'] );
		$this->assertFileExists( $this->snippet_path( $data['id'] ) );
		$this->assertContains( $data['id'], wp_list_pluck( Store::manifest(), 'id' ) );
	}

	public function test_create_css_defaults_to_wp_head() {
		$this->as_admin();
		$data = $this->request( 'POST', '/snippets', array( 'type' => 'css', 'code' => 'a{}' ) )->get_data();
		$this->assertSame( 'wp_head', $data['placements'][0]['hook'] );
	}

	public function test_syntax_error_422_stores_nothing() {
		$this->as_admin();
		$response = $this->request( 'POST', '/snippets', array( 'title' => 'A', 'type' => 'php', 'code' => 'echo ;' ) );
		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( 'hksm_syntax_error', $response->get_data()['code'] );
		$this->assertSame( 1, $response->get_data()['data']['line'] );
		$this->assertSame( array(), Store::all() );
		$this->assertSame( array(), $this->snippet_files() );
	}

	public function test_create_with_syntax_error_inserts_nothing() {
		global $wpdb;
		$this->as_admin();
		$inserts = 0;
		$count   = static function ( $sql ) use ( &$inserts ) {
			if ( 0 === stripos( ltrim( $sql ), 'INSERT INTO `' . Store::table() ) || 0 === stripos( ltrim( $sql ), 'INSERT INTO ' . Store::table() ) ) {
				++$inserts;
			}
			return $sql;
		};
		add_filter( 'query', $count );
		$this->assertSame( 422, $this->request( 'POST', '/snippets', array( 'code' => 'echo ;' ) )->get_status() );
		remove_filter( 'query', $count );
		$this->assertSame( 0, $inserts );
	}

	public function test_old_file_removed_only_after_manifest_rebuilt() {
		$this->as_admin();
		$id       = $this->make_snippet( array( 'code' => 'echo 1;' ) );
		$old      = $this->snippet_path( $id );
		$existed  = null;
		$observer = static function () use ( $old, &$existed ) {
			$existed = file_exists( $old );
		};
		add_action( 'update_option_hksm_manifest', $observer );
		$this->request( 'PUT', '/snippets/' . $id, array( 'code' => 'echo 2;' ) );
		remove_action( 'update_option_hksm_manifest', $observer );
		$this->assertTrue( $existed );
		$this->assertFileDoesNotExist( $old );
	}

	public function test_validation_400s() {
		$this->as_admin();
		$bad = array(
			array( 'type' => 'py' ),
			array( 'title' => str_repeat( 'a', 256 ) ),
			array( 'code' => str_repeat( 'a', 1048577 ) ),
			array( 'placements' => array( array( 'hook' => 'bad hook', 'priority' => 1, 'shortcode' => '' ) ) ),
			array( 'placements' => array( array( 'hook' => 'init', 'priority' => 'high', 'shortcode' => '' ) ) ),
			array( 'placements' => array( array( 'hook' => '@shortcode', 'priority' => 10, 'shortcode' => 'Bad Name' ) ) ),
			array( 'placements' => array() ),
			array( 'enabled' => 'maybe' ),
		);
		foreach ( $bad as $body ) {
			$response = $this->request( 'POST', '/snippets', $body + array( 'code' => '' ) );
			$this->assertSame( 400, $response->get_status(), wp_json_encode( $body ) );
		}
		$this->assertSame( array(), Store::all() );
	}

	public function test_code_limit_counts_bytes() {
		$this->as_admin();
		$code = '/*' . str_repeat( '🚀', 262144 ) . '*/';
		$this->assertSame( 400, $this->request( 'POST', '/snippets', array( 'code' => $code ) )->get_status() );
	}

	public function test_root_only_for_php() {
		$this->as_admin();
		$response = $this->request( 'POST', '/snippets', array( 'type' => 'css', 'code' => 'a{}', 'placements' => array( array( 'hook' => '@root', 'priority' => 10, 'shortcode' => '' ) ) ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'hksm_bad_placement', $response->get_data()['code'] );
	}

	public function test_shortcode_placement_rules() {
		$this->as_admin();
		$sc = static function ( $name ) {
			return array( array( 'hook' => '@shortcode', 'priority' => 10, 'shortcode' => $name ) );
		};
		$this->assertSame( 'hksm_bad_placement', $this->request( 'POST', '/snippets', array( 'type' => 'js', 'code' => '', 'placements' => $sc( 'box' ) ) )->get_data()['code'] );
		$this->assertSame( 'hksm_bad_placement', $this->request( 'POST', '/snippets', array( 'type' => 'php', 'code' => '', 'placements' => $sc( '' ) ) )->get_data()['code'] );
	}

	public function test_shortcode_taken() {
		$this->as_admin();
		$body = array(
			'type'       => 'html',
			'code'       => 'x',
			'placements' => array( array( 'hook' => '@shortcode', 'priority' => 10, 'shortcode' => 'box' ) ),
		);
		$first = $this->request( 'POST', '/snippets', $body + array( 'enabled' => false ) );
		$this->assertSame( 201, $first->get_status() );
		$this->assertSame( 201, $this->request( 'POST', '/snippets', $body )->get_status() );
		$third = $this->request( 'POST', '/snippets', $body );
		$this->assertSame( 400, $third->get_status() );
		$this->assertSame( 'hksm_shortcode_taken', $third->get_data()['code'] );
		// Turning the disabled one on is blocked too.
		$toggle = $this->request( 'PUT', '/snippets/' . $first->get_data()['id'], array( 'enabled' => true ) );
		$this->assertSame( 'hksm_shortcode_taken', $toggle->get_data()['code'] );
	}

	public function test_toggle_does_not_recompile_and_clears_error() {
		$this->as_admin();
		$id   = $this->make_snippet( array( 'code' => 'echo 1;' ) );
		$hash = Store::get( $id )['file_hash'];
		Store::record_error( $id, 'Boom', 2, true );
		$response = $this->request( 'PUT', '/snippets/' . $id, array( 'enabled' => true ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertNull( $response->get_data()['error'] );
		$this->assertTrue( $response->get_data()['enabled'] );
		$this->assertSame( $hash, Store::get( $id )['file_hash'] );
		$this->assertContains( $id, wp_list_pluck( Store::manifest(), 'id' ) );
	}

	public function test_disable_keeps_file_and_leaves_manifest() {
		$this->as_admin();
		$id   = $this->make_snippet( array( 'code' => 'echo 1;' ) );
		$path = $this->snippet_path( $id );
		$this->request( 'PUT', '/snippets/' . $id, array( 'enabled' => false ) );
		$this->assertFileExists( $path );
		$this->assertNotContains( $id, wp_list_pluck( Store::manifest(), 'id' ) );
	}

	public function test_update_code_swaps_file() {
		$this->as_admin();
		$id       = $this->make_snippet( array( 'code' => 'echo 1;' ) );
		$old      = $this->snippet_path( $id );
		$response = $this->request( 'PUT', '/snippets/' . $id, array( 'code' => 'echo 2;' ) );
		$this->assertSame( 200, $response->get_status() );
		$new = $this->snippet_path( $id );
		$this->assertNotSame( $old, $new );
		$this->assertFileExists( $new );
		$this->assertFileDoesNotExist( $old );
		$this->assertSame( 'echo 2;', $response->get_data()['code'] );
		$this->assertSame( array( $new ), $this->snippet_files() );
	}

	public function test_update_with_syntax_error_changes_nothing() {
		$this->as_admin();
		$id   = $this->make_snippet( array( 'code' => 'echo 1;' ) );
		$path = $this->snippet_path( $id );
		$this->assertSame( 422, $this->request( 'PUT', '/snippets/' . $id, array( 'code' => 'echo ;', 'title' => 'Changed' ) )->get_status() );
		$row = Store::get( $id );
		$this->assertSame( 'echo 1;', $row['code'] );
		$this->assertSame( 'Snippet', $row['title'] );
		$this->assertSame( array( $path ), $this->snippet_files() );
	}

	public function test_update_and_get_404() {
		$this->as_admin();
		$this->assertSame( 404, $this->request( 'GET', '/snippets/999' )->get_status() );
		$this->assertSame( 'hksm_not_found', $this->request( 'PUT', '/snippets/999', array( 'title' => 'x' ) )->get_data()['code'] );
		$this->assertSame( 404, $this->request( 'DELETE', '/snippets/999' )->get_status() );
	}

	public function test_get_single_includes_code() {
		$this->as_admin();
		$id = $this->make_snippet( array( 'code' => 'echo 3;' ) );
		$this->assertSame( 'echo 3;', $this->request( 'GET', '/snippets/' . $id )->get_data()['code'] );
	}

	public function test_delete_removes_row_file_manifest() {
		$this->as_admin();
		$id   = $this->make_snippet( array( 'code' => 'echo 1;' ) );
		$path = $this->snippet_path( $id );
		$this->assertSame( 200, $this->request( 'DELETE', '/snippets/' . $id )->get_status() );
		$this->assertNull( Store::get( $id ) );
		$this->assertFileDoesNotExist( $path );
		$this->assertNotContains( $id, wp_list_pluck( Store::manifest(), 'id' ) );
	}

	public function test_list_omits_code() {
		$this->as_admin();
		$this->make_snippet( array( 'code' => 'echo 1;' ) );
		$data = $this->request( 'GET', '/snippets' )->get_data();
		$this->assertCount( 1, $data );
		$this->assertArrayNotHasKey( 'code', $data[0] );
		$this->assertSame( array( 'id', 'title', 'description', 'type', 'placements', 'enabled', 'error', 'updated_at', 'folder_id', 'tags', 'conditions', 'review' ), array_keys( $data[0] ) );
	}

	public function test_title_is_sanitized() {
		$this->as_admin();
		$data = $this->request( 'POST', '/snippets', array( 'title' => '<b>Bold</b>', 'code' => '' ) )->get_data();
		$this->assertSame( 'Bold', $data['title'] );
	}

	public function test_regenerate_key_admin_only() {
		wp_set_current_user( self::$editor );
		$this->assertSame( 403, $this->request( 'POST', '/safe-mode-key' )->get_status() );
		$this->as_admin();
		$old      = get_option( 'hksm_safe_mode_key' );
		$response = $this->request( 'POST', '/safe-mode-key' );
		$new      = get_option( 'hksm_safe_mode_key' );
		$this->assertNotSame( $old, $new );
		$this->assertSame( 32, strlen( $new ) );
		$this->assertStringContainsString( $new, $response->get_data()['url'] );
	}

	public function test_multisite_requires_super_admin() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$site_admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $site_admin );
		$this->assertSame( 403, $this->request( 'GET', '/snippets' )->get_status() );
	}

	public function test_existing_function_name_is_rejected_when_it_would_run() {
		$this->as_admin();
		$response = $this->request( 'POST', '/snippets', array( 'code' => 'function get_bloginfo() {}' ) );
		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( 'hksm_redeclare', $response->get_data()['code'] );
		$this->assertSame( array(), Store::all() );

		// A disabled snippet never runs, so it may be saved, but not switched on.
		$response = $this->request( 'POST', '/snippets', array( 'code' => 'function get_bloginfo() {}', 'enabled' => false ) );
		$this->assertSame( 201, $response->get_status() );
		$id = $response->get_data()['id'];
		$this->assertSame( 422, $this->request( 'PUT', '/snippets/' . $id, array( 'enabled' => true ) )->get_status() );
		$this->assertFalse( Store::get( $id )['enabled'] );
	}

	public function test_name_declared_by_another_enabled_snippet_is_rejected() {
		$this->as_admin();
		$this->assertSame( 201, $this->request( 'POST', '/snippets', array( 'title' => 'Helpers', 'code' => 'function hksm_t_rest_shared() {}' ) )->get_status() );

		$response = $this->request( 'POST', '/snippets', array( 'title' => 'Second', 'code' => "echo 1;\nfunction hksm_t_rest_shared() {}" ) );
		$this->assertSame( 422, $response->get_status() );
		$this->assertSame( 'hksm_redeclare', $response->get_data()['code'] );
		$this->assertSame( 2, $response->get_data()['data']['line'] );
		$this->assertStringContainsString( '"Helpers"', $response->get_data()['message'] );
		$this->assertCount( 1, Store::all() );
	}

	public function test_clash_with_another_snippet_blocks_enabling_until_it_is_off() {
		$this->as_admin();
		$first  = $this->request( 'POST', '/snippets', array( 'code' => 'class Hksm_T_Rest_C {}' ) )->get_data()['id'];
		$second = $this->request( 'POST', '/snippets', array( 'code' => 'class Hksm_T_Rest_C {}', 'enabled' => false ) );
		$this->assertSame( 201, $second->get_status(), 'A disabled snippet never runs, so it may be saved.' );
		$second = $second->get_data()['id'];

		$this->assertSame( 422, $this->request( 'PUT', '/snippets/' . $second, array( 'enabled' => true ) )->get_status() );
		$this->assertFalse( Store::get( $second )['enabled'] );

		$this->request( 'PUT', '/snippets/' . $first, array( 'enabled' => false ) );
		$this->assertSame( 200, $this->request( 'PUT', '/snippets/' . $second, array( 'enabled' => true ) )->get_status() );
	}

	public function test_snippet_does_not_clash_with_itself_or_guarded_copies() {
		$this->as_admin();
		$guarded = "if ( ! function_exists( 'hksm_t_rest_g' ) ) { function hksm_t_rest_g() {} }";
		$id      = $this->request( 'POST', '/snippets', array( 'code' => 'function hksm_t_rest_self() {}' ) )->get_data()['id'];
		$this->assertSame( 200, $this->request( 'PUT', '/snippets/' . $id, array( 'code' => "function hksm_t_rest_self() {}\n// edited" ) )->get_status() );
		$this->assertSame( 201, $this->request( 'POST', '/snippets', array( 'code' => $guarded ) )->get_status() );
		$this->assertSame( 201, $this->request( 'POST', '/snippets', array( 'code' => $guarded ) )->get_status() );
	}
}
