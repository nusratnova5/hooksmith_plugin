<?php
/**
 * Snippet fields added in Phase 2a: folder, tags, clear error, search, duplicate.
 *
 * @package Hooksmith
 */

use Hooksmith\Folders;
use Hooksmith\Rest;
use Hooksmith\Store;

class Test_Rest_Fields extends HKSM_TestCase {

	public function set_up() {
		parent::set_up();
		$this->login_admin();
	}

	private function create( array $body ): WP_REST_Response {
		return $this->rest( 'POST', '/snippets', array_merge( array( 'title' => 'S', 'type' => 'css', 'code' => 'a{}' ), $body ) );
	}

	private function code( WP_REST_Response $response ): string {
		return (string) ( $response->get_data()['code'] ?? '' );
	}

	private function ids( WP_REST_Response $response ): array {
		return array_column( $response->get_data(), 'id' );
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

	public function test_list_items_have_folder_and_tags_not_code() {
		$this->create( array( 'tags' => array( 'x' ) ) );
		$item = $this->rest( 'GET', '/snippets' )->get_data()[0];
		$this->assertSame( 0, $item['folder_id'] );
		$this->assertSame( array( 'x' ), $item['tags'] );
		$this->assertArrayNotHasKey( 'code', $item );
	}

	public function test_create_and_update_with_folder_and_tags() {
		$folder  = Folders::create( 'Box' );
		$created = $this->create(
			array(
				'folder_id' => $folder['id'],
				'tags'      => array( ' woo ', 'Woo', 'x' ),
			)
		);
		$this->assertSame( 201, $created->get_status() );
		$data = $created->get_data();
		$this->assertSame( $folder['id'], $data['folder_id'] );
		$this->assertSame( array( 'woo', 'x' ), $data['tags'] );

		$updated = $this->rest( 'PUT', '/snippets/' . $data['id'], array( 'folder_id' => 0 ) );
		$this->assertSame( 0, $updated->get_data()['folder_id'] );
		$this->assertSame( array( 'woo', 'x' ), $updated->get_data()['tags'] );
	}

	public function test_unknown_folder_rejected() {
		$created = $this->create( array( 'folder_id' => 999 ) );
		$this->assertSame( 400, $created->get_status() );
		$this->assertSame( 'hksm_bad_folder', $this->code( $created ) );
		$this->assertSame( array(), Store::all() );

		$id      = $this->create( array() )->get_data()['id'];
		$updated = $this->rest( 'PUT', '/snippets/' . $id, array( 'folder_id' => 999 ) );
		$this->assertSame( 'hksm_bad_folder', $this->code( $updated ) );
		$this->assertSame( 0, Store::get( $id )['folder_id'] );
	}

	public function test_tag_limits() {
		$tags = array_map( static fn( $i ) => "t$i", range( 1, 21 ) );
		$this->assertSame( 'hksm_bad_tags', $this->code( $this->create( array( 'tags' => $tags ) ) ) );
		$this->assertSame( 201, $this->create( array( 'tags' => array_slice( $tags, 0, 20 ) ) )->get_status() );
		$this->assertSame( 'hksm_bad_tags', $this->code( $this->create( array( 'tags' => array( str_repeat( 'a', 33 ) ) ) ) ) );
		$this->assertSame( 400, $this->create( array( 'tags' => array( str_repeat( 'a', 33 ) ) ) )->get_status() );
		$ok = $this->create( array( 'tags' => array( '', '  ', 'kept' ) ) );
		$this->assertSame( array( 'kept' ), $ok->get_data()['tags'] );
	}

	public function test_tag_length_counts_characters() {
		$this->assertSame( 201, $this->create( array( 'tags' => array( str_repeat( 'é', 32 ) ) ) )->get_status() );
		$this->assertSame( 400, $this->create( array( 'tags' => array( str_repeat( 'é', 33 ) ) ) )->get_status() );
		$this->assertSame( 201, $this->create( array( 'tags' => array( str_repeat( '😀', 32 ) ) ) )->get_status() );
	}

	public function test_folder_and_tags_do_not_recompile() {
		$id     = $this->make_snippet( array( 'code' => 'echo 1;' ) );
		$hash   = Store::get( $id )['file_hash'];
		$path   = $this->snippet_path( $id );
		$folder = Folders::create( 'Box' );
		$this->rest( 'PUT', '/snippets/' . $id, array( 'folder_id' => $folder['id'], 'tags' => array( 'a' ) ) );
		$row = Store::get( $id );
		$this->assertSame( $hash, $row['file_hash'] );
		$this->assertSame( $folder['id'], $row['folder_id'] );
		$this->assertFileExists( $path );
	}

	public function test_clear_error_changes_only_error() {
		$id     = $this->make_snippet( array( 'code' => 'echo 1;' ) );
		$before = Store::get( $id );
		Store::record_error( $id, 'Boom', 3, true );
		$response = $this->rest( 'PUT', '/snippets/' . $id, array( 'clear_error' => true ) );
		$this->assertNull( $response->get_data()['error'] );
		$row = Store::get( $id );
		$this->assertSame( '', $row['error_message'] );
		$this->assertSame( 0, $row['error_line'] );
		$this->assertNull( $row['error_at'] );
		$this->assertFalse( $row['enabled'] );
		$this->assertSame( $before['code'], $row['code'] );
		$this->assertSame( $before['file_hash'], $row['file_hash'] );
	}

	public function test_search_param() {
		$in_code = $this->create( array( 'title' => 'One', 'code' => '.needle{}' ) )->get_data()['id'];
		$literal = $this->create( array( 'title' => '50%_off deal' ) )->get_data()['id'];
		$this->create( array( 'title' => '50 percent off' ) );
		$this->assertSame( array( $in_code ), $this->ids( $this->rest( 'GET', '/snippets', array(), array( 'search' => 'needle' ) ) ) );
		$this->assertSame( array( $in_code ), $this->ids( $this->rest( 'GET', '/snippets', array(), array( 'search' => '  needle  ' ) ) ) );
		$this->assertSame( array( $literal ), $this->ids( $this->rest( 'GET', '/snippets', array(), array( 'search' => '50%_off' ) ) ) );
		$this->assertCount( 3, $this->rest( 'GET', '/snippets', array(), array( 'search' => '   ' ) )->get_data() );
		$this->assertSame( 400, $this->rest( 'GET', '/snippets', array(), array( 'search' => str_repeat( 'a', 201 ) ) )->get_status() );
		$this->assertSame( 200, $this->rest( 'GET', '/snippets', array(), array( 'search' => str_repeat( 'a', 200 ) ) )->get_status() );
	}

	public function test_search_matches_non_ascii_tag() {
		$id = $this->create( array( 'tags' => array( 'Café' ) ) )->get_data()['id'];
		$this->create( array( 'tags' => array( 'other' ) ) );
		$this->assertSame( array( $id ), $this->ids( $this->rest( 'GET', '/snippets', array(), array( 'search' => 'café' ) ) ) );
	}

	public function test_save_without_rebuild_skips_manifest() {
		$id  = $this->make_snippet( array( 'code' => 'echo 1;', 'enabled' => false ) );
		$row = Store::get( $id );
		$this->assertSame(
			0,
			$this->count_rebuilds(
				function () use ( $row ) {
					$this->assertIsArray( Rest::save( $row, array( 'enabled' => true ), false ) );
				}
			)
		);
		$this->assertNotContains( $id, array_column( Store::manifest(), 'id' ) );
		Store::rebuild_manifest();
		$this->assertContains( $id, array_column( Store::manifest(), 'id' ) );
	}

	public function test_duplicate_is_off_compiled_with_own_file() {
		$id = $this->make_snippet( array( 'code' => 'echo 1;' ) );
		Store::record_error( $id, 'Boom', 2, false );
		$source_path = $this->snippet_path( $id );

		$response = $this->rest( 'POST', "/snippets/$id/duplicate" );
		$this->assertSame( 201, $response->get_status() );
		$copy = $response->get_data();
		$this->assertNotSame( $id, $copy['id'] );
		$this->assertFalse( $copy['enabled'] );
		$this->assertNull( $copy['error'] );
		$this->assertSame( 'echo 1;', $copy['code'] );
		$row = Store::get( $copy['id'] );
		$this->assertSame( $copy['id'] . '-' . substr( $row['file_hash'], 0, 12 ) . '.php', basename( $this->snippet_path( $copy['id'] ) ) );
		$this->assertFileExists( $this->snippet_path( $copy['id'] ) );
		$this->assertFileExists( $source_path );
		$this->assertSame( 'Boom', Store::get( $id )['error_message'] );
	}

	public function test_duplicate_copies_fields_and_prefixes_title() {
		$folder     = Folders::create( 'Box' );
		$placements = array( array( 'hook' => 'wp_footer', 'priority' => 7, 'shortcode' => '' ) );
		$id         = $this->make_snippet(
			array(
				'title'       => 'Original',
				'type'        => 'css',
				'code'        => 'a{color:red}',
				'placements'  => $placements,
				'folder_id'   => $folder['id'],
				'tags'        => array( 'woo', 'x' ),
				'description' => 'Desc',
			)
		);
		$copy = $this->rest( 'POST', "/snippets/$id/duplicate" )->get_data();
		$this->assertSame( 'Copy of Original', $copy['title'] );
		$this->assertSame( 'Desc', $copy['description'] );
		$this->assertSame( 'css', $copy['type'] );
		$this->assertSame( $placements, $copy['placements'] );
		$this->assertSame( $folder['id'], $copy['folder_id'] );
		$this->assertSame( array( 'woo', 'x' ), $copy['tags'] );

		$long = $this->make_snippet( array( 'title' => str_repeat( 'é', 255 ) ) );
		$this->assertSame( 255, mb_strlen( $this->rest( 'POST', "/snippets/$long/duplicate" )->get_data()['title'] ) );
	}

	public function test_duplicate_with_shortcode_does_not_clash() {
		$id = $this->make_snippet(
			array(
				'type'       => 'html',
				'code'       => '<b>Promo</b>',
				'placements' => array( array( 'hook' => '@shortcode', 'priority' => 10, 'shortcode' => 'promo' ) ),
			)
		);
		$this->assertSame( 201, $this->rest( 'POST', "/snippets/$id/duplicate" )->get_status() );
	}

	public function test_duplicate_unknown_404() {
		$response = $this->rest( 'POST', '/snippets/999999/duplicate' );
		$this->assertSame( 404, $response->get_status() );
		$this->assertSame( 'hksm_not_found', $this->code( $response ) );
	}

	public function test_duplicate_permissions() {
		$id = $this->make_snippet( array( 'code' => 'echo 1;' ) );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->rest( 'POST', "/snippets/$id/duplicate" )->get_status() );
		$this->login_refused();
		$this->assertSame( 403, $this->rest( 'POST', "/snippets/$id/duplicate" )->get_status() );
		$this->assertCount( 1, Store::all() );
	}

	public function test_stale_stored_folder_does_not_block_saves() {
		$id = $this->make_snippet( array( 'type' => 'css', 'code' => 'a{}' ) );
		\Hooksmith\Store::update( $id, array( 'folder_id' => 999 ) );

		$response = $this->rest( 'PUT', "/snippets/$id", array( 'enabled' => false ) );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( 0, $response->get_data()['folder_id'] );

		$sent = $this->rest( 'PUT', "/snippets/$id", array( 'folder_id' => 999 ) );
		$this->assertSame( 'hksm_bad_folder', $sent->get_data()['code'] );
	}

	public function test_search_finds_tag_with_slash() {
		$id = $this->make_snippet( array( 'type' => 'css', 'code' => 'a{}' ) );
		$this->rest( 'PUT', "/snippets/$id", array( 'tags' => array( 'woo/checkout' ) ) );
		$this->make_snippet( array( 'type' => 'css', 'code' => 'b{}' ) );

		$found = $this->rest( 'GET', '/snippets', array(), array( 'search' => 'woo/checkout' ) );
		$this->assertSame( array( $id ), array_column( $found->get_data(), 'id' ) );
	}
}
