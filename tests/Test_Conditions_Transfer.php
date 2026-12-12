<?php
/**
 * Step 2: conditions in export and import.
 *
 * @package Hooksmith
 */

use Hooksmith\Conditions;
use Hooksmith\Store;

class Test_Conditions_Transfer extends HKSM_TestCase {

	public function set_up() {
		parent::set_up();
		$this->login_admin();
	}

	private function export( array $ids ): array {
		return $this->rest( 'GET', '/snippets/export', array(), array( 'ids' => implode( ',', $ids ) ) )->get_data();
	}

	private function import( array $snippets, int $version = 2 ): array {
		return $this->rest(
			'POST',
			'/snippets/import',
			array(
				'format'   => 'hooksmith-snippets',
				'version'  => $version,
				'snippets' => $snippets,
			)
		)->get_data();
	}

	private function item( ?array $conditions = null ): array {
		$item = array(
			'title'      => 'Item',
			'type'       => 'css',
			'code'       => 'a{}',
			'placements' => array( array( 'hook' => 'wp_head', 'priority' => 10, 'shortcode' => '' ) ),
		);
		if ( null !== $conditions ) {
			$item['conditions'] = $conditions;
		}
		return $item;
	}

	private function team(): int {
		$about = self::factory()->post->create( array( 'post_type' => 'page', 'post_name' => 'about' ) );
		return self::factory()->post->create( array( 'post_type' => 'page', 'post_name' => 'team', 'post_parent' => $about ) );
	}

	private function snippet( array $conditions ): int {
		return $this->make_snippet( array( 'type' => 'css', 'code' => 'a{}', 'conditions' => array_merge( Conditions::DEFAULTS, $conditions ) ) );
	}

	public function test_C48_export_pages_by_type_and_path() {
		$team = $this->team();
		$gone = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$id   = $this->snippet(
			array(
				'where' => 'front',
				'pages' => array(
					array( 'id' => $team ),
					array( 'missing' => array( 'type' => 'page', 'path' => 'x/y' ) ),
					array( 'id' => $gone ),
				),
				'urls'  => array( '/a' ),
			)
		);
		wp_delete_post( $gone, true );
		$plain = $this->make_snippet( array( 'type' => 'css', 'code' => 'b{}' ) );

		$doc = $this->export( array( $id, $plain ) );
		$this->assertSame( 2, $doc['version'] );
		$this->assertSame(
			array(
				'where' => 'front',
				'who'   => 'any',
				'pages' => array(
					array( 'type' => 'page', 'path' => 'about/team' ),
					array( 'type' => 'page', 'path' => 'x/y' ),
					array( 'type' => '', 'path' => '' ),
				),
				'urls'  => array( '/a' ),
			),
			$doc['snippets'][0]['conditions']
		);
		$this->assertArrayNotHasKey( 'conditions', $doc['snippets'][1] );
	}

	public function test_C48_same_site_round_trip_keeps_ids() {
		$team = $this->team();
		$id   = $this->snippet( array( 'pages' => array( array( 'id' => $team ) ), 'who' => 'out' ) );
		$data = $this->import( $this->export( array( $id ) )['snippets'] );
		$this->assertSame( array(), $data['failed'] );
		$row = Store::get( (int) $data['created'][0]['id'] );
		$this->assertSame( array( array( 'id' => $team ) ), $row['conditions']['pages'] );
		$this->assertSame( 'out', $row['conditions']['who'] );
		$this->assertFalse( $row['enabled'] );
	}

	public function test_C48_unknown_path_becomes_missing_with_note() {
		$team = $this->team();
		$data = $this->import(
			array(
				$this->item(
					array(
						'pages' => array(
							array( 'type' => 'page', 'path' => 'about/team' ),
							array( 'type' => 'page', 'path' => 'nope' ),
							array( 'type' => 'hksm_no_such_type', 'path' => 'about/team' ),
						),
					)
				),
			)
		);
		$id  = (int) $data['created'][0]['id'];
		$row = Store::get( $id );
		$this->assertSame(
			array(
				array( 'id' => $team ),
				array( 'missing' => array( 'type' => 'page', 'path' => 'nope' ) ),
				array( 'missing' => array( 'type' => 'hksm_no_such_type', 'path' => 'about/team' ) ),
			),
			$row['conditions']['pages']
		);
		$this->assertSame( array( 2, 3 ), Conditions::missing_count( $row['conditions'] ) );
		$this->assertContains( 'pages_missing', $this->rest( 'GET', "/snippets/$id" )->get_data()['review'] );
	}

	public function test_C48_all_deleted_never_matches_after_import() {
		$gone = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$id   = $this->snippet( array( 'pages' => array( array( 'id' => $gone ) ) ) );
		wp_delete_post( $gone, true );
		$data = $this->import( $this->export( array( $id ) )['snippets'] );
		$new  = (int) $data['created'][0]['id'];
		$this->assertSame( array( array( 'missing' => array( 'type' => '', 'path' => '' ) ) ), Store::get( $new )['conditions']['pages'] );
		$this->assertSame( 200, $this->rest( 'PUT', "/snippets/$new", array( 'enabled' => true ) )->get_status() );
		$entry = array_values( array_filter( Store::manifest(), static fn( $e ) => $e['id'] === $new ) )[0];
		$this->assertSame( array( 'p' => array() ), $entry['cond'] );
	}

	public function test_C48b_same_path_other_type_is_missing() {
		self::factory()->post->create( array( 'post_type' => 'post', 'post_name' => 'about' ) );
		$data = $this->import( array( $this->item( array( 'pages' => array( array( 'type' => 'page', 'path' => 'about' ) ) ) ) ) );
		$row  = Store::get( (int) $data['created'][0]['id'] );
		$this->assertSame( array( array( 'missing' => array( 'type' => 'page', 'path' => 'about' ) ) ), $row['conditions']['pages'] );
	}

	public function test_C48_v1_file_imports_without_conditions() {
		$data = $this->import( array( $this->item() ), 1 );
		$this->assertCount( 1, $data['created'] );
		$this->assertSame( Conditions::DEFAULTS, Store::get( (int) $data['created'][0]['id'] )['conditions'] );
	}

	public function test_C48_v3_refused() {
		$this->assertSame( 'hksm_bad_format', $this->import( array( $this->item() ), 3 )['code'] );
	}

	public function test_C48_bad_rule_fails_only_that_snippet() {
		$data = $this->import( array( $this->item( array( 'urls' => array( 'shop' ) ) ), $this->item( array( 'urls' => array( '/shop' ) ) ) ) );
		$this->assertCount( 1, $data['created'] );
		$this->assertSame( 1, $data['created'][0]['index'] );
		$this->assertSame( 0, $data['failed'][0]['index'] );
		$this->assertSame( 'URL rule "shop" can\'t be used: it must start with / or *.', $data['failed'][0]['message'] );
	}

	public function test_C48_bad_page_entry_fails_that_snippet() {
		$data = $this->import( array( $this->item( array( 'pages' => array( array( 'path' => 5 ) ) ) ) ) );
		$this->assertSame( array(), $data['created'] );
		$this->assertSame( 'Specific pages must be a list of pages.', $data['failed'][0]['message'] );
	}
}
