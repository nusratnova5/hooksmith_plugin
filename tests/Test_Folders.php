<?php
/**
 * Folder storage and routes.
 *
 * @package Hooksmith
 */

use Hooksmith\Folders;
use Hooksmith\Store;

class Test_Folders extends HKSM_TestCase {

	private function names(): array {
		return array_column( Folders::all(), 'name' );
	}

	private function code( WP_REST_Response $response ): string {
		return (string) ( $response->get_data()['code'] ?? '' );
	}

	public function test_create_rename_delete_roundtrip() {
		$this->login_admin();
		$created = $this->rest( 'POST', '/folders', array( 'name' => 'Woo' ) );
		$this->assertSame( 201, $created->get_status() );
		$this->assertSame( array( 'id' => 1, 'name' => 'Woo' ), $created->get_data() );

		$renamed = $this->rest( 'PUT', '/folders/1', array( 'name' => 'Shop' ) );
		$this->assertSame( 200, $renamed->get_status() );
		$this->assertSame( array( array( 'id' => 1, 'name' => 'Shop' ) ), $this->rest( 'GET', '/folders' )->get_data() );

		$deleted = $this->rest( 'DELETE', '/folders/1' );
		$this->assertSame( array( 'deleted' => true, 'id' => 1 ), $deleted->get_data() );
		$this->assertSame( array(), $this->rest( 'GET', '/folders' )->get_data() );
	}

	public function test_names_sorted_ignoring_case() {
		foreach ( array( 'beta', 'Alpha', 'gamma' ) as $name ) {
			Folders::create( $name );
		}
		$this->assertSame( array( 'Alpha', 'beta', 'gamma' ), $this->names() );
	}

	public function test_name_rules() {
		$this->assertSame( 'hksm_bad_folder_name', Folders::create( '' )->get_error_code() );
		$this->assertSame( 'hksm_bad_folder_name', Folders::create( '   ' )->get_error_code() );
		$this->assertSame( 'hksm_bad_folder_name', Folders::create( str_repeat( 'a', 65 ) )->get_error_code() );
		$this->assertIsArray( Folders::create( str_repeat( 'é', 64 ) ) );
		$woo = Folders::create( 'Woo' );
		$this->assertSame( 'hksm_folder_exists', Folders::create( 'woo' )->get_error_code() );
		$this->assertSame( 400, Folders::create( 'woo' )->get_error_data()['status'] );
		$this->assertSame( array( 'id' => $woo['id'], 'name' => 'WOO' ), Folders::rename( $woo['id'], 'WOO' ) );
		$this->assertSame( 'hksm_folder_exists', Folders::rename( $woo['id'], str_repeat( 'é', 64 ) )->get_error_code() );
		$this->assertSame( 'Trimmed', Folders::create( '  Trimmed  ' )['name'] );
	}

	public function test_ids_never_reused() {
		$a = Folders::create( 'A' );
		Folders::delete( $a['id'] );
		$b = Folders::create( 'B' );
		$this->assertSame( $a['id'] + 1, $b['id'] );
	}

	public function test_delete_moves_snippets_and_deletes_none() {
		$folder = Folders::create( 'Box' );
		$a      = $this->make_snippet( array( 'folder_id' => $folder['id'] ) );
		$b      = $this->make_snippet( array( 'folder_id' => $folder['id'] ) );
		$this->login_admin();
		$this->assertSame( 200, $this->rest( 'DELETE', '/folders/' . $folder['id'] )->get_status() );
		$this->assertSame( 0, Store::get( $a )['folder_id'] );
		$this->assertSame( 0, Store::get( $b )['folder_id'] );
	}

	public function test_unknown_folder_404() {
		$this->login_admin();
		$put = $this->rest( 'PUT', '/folders/99', array( 'name' => 'X' ) );
		$this->assertSame( 404, $put->get_status() );
		$this->assertSame( 'hksm_folder_not_found', $this->code( $put ) );
		$delete = $this->rest( 'DELETE', '/folders/99' );
		$this->assertSame( 404, $delete->get_status() );
		$this->assertSame( 'hksm_folder_not_found', $this->code( $delete ) );
	}

	public function test_route_errors_are_400() {
		$this->login_admin();
		$this->rest( 'POST', '/folders', array( 'name' => 'Woo' ) );
		$dupe = $this->rest( 'POST', '/folders', array( 'name' => 'WOO' ) );
		$this->assertSame( 400, $dupe->get_status() );
		$this->assertSame( 'hksm_folder_exists', $this->code( $dupe ) );
		$this->assertSame( 400, $this->rest( 'POST', '/folders', array() )->get_status() );
	}

	public function test_option_not_autoloaded() {
		Folders::create( 'A' );
		wp_cache_delete( 'alloptions', 'options' );
		$this->assertArrayNotHasKey( Folders::OPTION, wp_load_alloptions() );
	}

	public function test_id_for_name() {
		$this->assertSame( 0, Folders::id_for_name( '' ) );
		$this->assertSame( 0, Folders::id_for_name( '   ' ) );
		$woo = Folders::create( 'Woo' );
		$this->assertSame( $woo['id'], Folders::id_for_name( ' woo ' ) );
		$new = Folders::id_for_name( 'New' );
		$this->assertSame( array( 'New', 'Woo' ), $this->names() );
		$this->assertTrue( Folders::exists( $new ) );
		$this->assertFalse( Folders::exists( 0 ) );
		$this->assertFalse( Folders::exists( 999 ) );
	}

	public function test_permissions() {
		$routes = array(
			array( 'GET', '/folders', array() ),
			array( 'POST', '/folders', array( 'name' => 'X' ) ),
			array( 'PUT', '/folders/1', array( 'name' => 'X' ) ),
			array( 'DELETE', '/folders/1', array() ),
		);
		Folders::create( 'Keep' );
		foreach ( $routes as list( $method, $route, $body ) ) {
			wp_set_current_user( 0 );
			$this->assertSame( 401, $this->rest( $method, $route, $body )->get_status(), "$method $route anonymous" );
			$this->login_refused();
			$this->assertSame( 403, $this->rest( $method, $route, $body )->get_status(), "$method $route refused" );
		}
		$this->assertSame( array( 'Keep' ), $this->names() );
	}
}
