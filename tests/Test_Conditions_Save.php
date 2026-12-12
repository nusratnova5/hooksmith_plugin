<?php
/**
 * Step 2: storing conditions and checking them on save.
 *
 * @package Hooksmith
 */

use Hooksmith\Conditions;
use Hooksmith\Store;

class Test_Conditions_Save extends HKSM_TestCase {

	public function set_up() {
		parent::set_up();
		$this->login_admin();
	}

	public function tear_down() {
		unregister_post_type( 'hksm_viewable' );
		parent::tear_down();
	}

	private static function at( string $hook ): array {
		return array(
			'hook'      => $hook,
			'priority'  => 10,
			'shortcode' => '',
		);
	}

	private function create( array $body = array() ): WP_REST_Response {
		return $this->rest(
			'POST',
			'/snippets',
			array_merge(
				array(
					'title'      => 'C',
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

	private function get( int $id ): array {
		return $this->rest( 'GET', "/snippets/$id" )->get_data();
	}

	private function page( string $title = 'About us' ): int {
		return self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_title'  => $title,
				'post_status' => 'publish',
			)
		);
	}

	private function assert_refused( WP_REST_Response $response, string $code, string $message ): void {
		$this->assertSame( 400, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( $code, $response->get_data()['code'] );
		$this->assertSame( $message, $response->get_data()['message'] );
	}

	private function with_pages( array $ids ): array {
		return array(
			'pages' => array_map(
				static function ( int $id ): array {
					return array( 'id' => $id );
				},
				$ids
			),
		);
	}

	public function test_C01_default_on_create() {
		$id = $this->created_id();
		$this->assertSame( Conditions::DEFAULTS, $this->get( $id )['conditions'] );
		$this->assertSame( Conditions::DEFAULTS, Store::get( $id )['conditions'] );
	}

	public function test_C02_round_trip() {
		$p        = $this->page();
		$response = $this->create(
			array(
				'conditions' => array(
					'where' => 'front',
					'who'   => 'out',
					'pages' => array( array( 'id' => $p ) ),
					'urls'  => array( '/Shop/', '/shop' ),
				),
			)
		);
		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$data = $this->get( (int) $response->get_data()['id'] );
		$this->assertSame(
			array(
				'where' => 'front',
				'who'   => 'out',
				'pages' => array( array( 'id' => $p ) ),
				'urls'  => array( '/shop' ),
			),
			$data['conditions']
		);
		$this->assertSame( 'About us', $data['page_labels'][ $p ] );
	}

	public function test_C02b_partial_update_keeps_other_keys() {
		$id = $this->created_id( array( 'conditions' => array( 'urls' => array( '/a' ) ) ) );
		$this->assertSame( 200, $this->put( $id, array( 'conditions' => array( 'who' => 'in' ) ) )->get_status() );
		$c = $this->get( $id )['conditions'];
		$this->assertSame( 'in', $c['who'] );
		$this->assertSame( array( '/a' ), $c['urls'] );
	}

	public function test_C02c_list_carries_conditions() {
		$id   = $this->created_id( array( 'conditions' => array( 'where' => 'admin' ) ) );
		$list = $this->rest( 'GET', '/snippets' )->get_data();
		$row  = array_values( array_filter( $list, static fn( $r ) => $r['id'] === $id ) )[0];
		$this->assertSame( 'admin', $row['conditions']['where'] );
		$this->assertArrayNotHasKey( 'page_labels', $row );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'who_early' )]
	public function test_C10_who_refused_on_early( string $hook, string $label ) {
		$response = $this->create(
			array(
				'type'       => 'php',
				'code'       => '',
				'placements' => array( self::at( $hook ) ),
				'conditions' => array( 'who' => 'in' ),
			)
		);
		$this->assert_refused(
			$response,
			'hksm_condition_placement',
			"Logged in / Logged out can't be used with $label: WordPress hasn't identified the visitor yet. Use Init or a later placement."
		);
	}

	public static function who_early(): array {
		return array(
			'root'              => array( '@root', 'Root' ),
			'muplugins_loaded'  => array( 'muplugins_loaded', 'muplugins_loaded' ),
			'plugins_loaded'    => array( 'plugins_loaded', 'Plugins loaded' ),
			'setup_theme'       => array( 'setup_theme', 'setup_theme' ),
			'after_setup_theme' => array( 'after_setup_theme', 'After setup theme' ),
		);
	}

	public function test_C10b_who_allowed_on_init_and_later() {
		foreach ( array( 'init', 'set_current_user', 'wp_head' ) as $hook ) {
			$this->created_id(
				array(
					'type'       => 'php',
					'code'       => '',
					'placements' => array( self::at( $hook ) ),
					'conditions' => array( 'who' => 'out' ),
				)
			);
		}
	}

	public function test_C10c_early_placements_unchanged_without_who() {
		foreach ( array( '@root', 'plugins_loaded', 'after_setup_theme' ) as $hook ) {
			$this->created_id(
				array(
					'type'       => 'php',
					'code'       => '',
					'placements' => array( self::at( $hook ) ),
					'conditions' => array( 'urls' => array( '/x' ) ),
				)
			);
		}
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'pages_early' )]
	public function test_C13_pages_refused_on_early( string $hook, string $label ) {
		$response = $this->create(
			array(
				'type'       => 'php',
				'code'       => '',
				'placements' => array( self::at( $hook ) ),
				'conditions' => $this->with_pages( array( $this->page() ) ),
			)
		);
		$this->assert_refused(
			$response,
			'hksm_condition_placement',
			"Specific pages can't be used with $label: WordPress doesn't know the page yet. Use a later placement such as Frontend head."
		);
	}

	public static function pages_early(): array {
		$labels = array(
			'@root'             => 'Root',
			'plugins_loaded'    => 'Plugins loaded',
			'after_setup_theme' => 'After setup theme',
			'init'              => 'Init',
		);
		$cases  = array();
		foreach ( array_merge( Conditions::EARLY_HOOKS, array( 'wp_ajax_x', 'admin_post_x', 'rest_x' ) ) as $hook ) {
			$cases[ $hook ] = array( $hook, $labels[ $hook ] ?? $hook );
		}
		return $cases;
	}

	public function test_C13b_pages_allowed_from_wp_on() {
		$p = $this->page();
		foreach ( array( 'wp', 'template_redirect', 'wp_head', 'my_custom_hook' ) as $hook ) {
			$this->created_id(
				array(
					'type'       => 'php',
					'code'       => '',
					'placements' => array( self::at( $hook ) ),
					'conditions' => $this->with_pages( array( $p ) ),
				)
			);
		}
	}

	public function test_C14_pages_with_admin_only_refused() {
		$conditions          = $this->with_pages( array( $this->page() ) );
		$conditions['where'] = 'admin';
		$this->assert_refused(
			$this->create( array( 'conditions' => $conditions ) ),
			'hksm_condition_placement',
			"Specific pages can't be used with Admin only: no page is viewed in the admin."
		);
	}

	public function test_C15_page_must_exist_and_be_viewable() {
		register_post_type( 'hksm_hidden', array( 'public' => false ) );
		$hidden  = self::factory()->post->create( array( 'post_type' => 'hksm_hidden' ) );
		$trashed = $this->page( 'Gone' );
		wp_trash_post( $trashed );
		foreach ( array( 999999, $trashed, $hidden ) as $bad ) {
			$this->assert_refused(
				$this->create( array( 'conditions' => $this->with_pages( array( $bad ) ) ) ),
				'hksm_bad_condition',
				"Page $bad doesn't exist or can't be viewed."
			);
		}
		unregister_post_type( 'hksm_hidden' );
	}

	public function test_C15b_drafts_and_posts_accepted() {
		$draft = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'draft' ) );
		$post  = self::factory()->post->create( array( 'post_type' => 'post' ) );
		$this->created_id( array( 'conditions' => $this->with_pages( array( $draft, $post ) ) ) );
	}

	public function test_C16_limits() {
		$pages = array_fill( 0, Conditions::MAX_PAGES + 1, array( 'missing' => array( 'type' => 'page', 'path' => 'x' ) ) );
		$this->assert_refused( $this->create( array( 'conditions' => array( 'pages' => $pages ) ) ), 'hksm_bad_condition', 'At most 100 pages.' );
		$urls = array();
		for ( $i = 0; $i <= Conditions::MAX_RULES; $i++ ) {
			$urls[] = "/p$i";
		}
		$this->assert_refused( $this->create( array( 'conditions' => array( 'urls' => $urls ) ) ), 'hksm_bad_condition', 'At most 50 URL rules.' );
		$this->created_id( array( 'conditions' => array( 'urls' => array_slice( $urls, 0, 50 ) ) ) );
	}

	public function test_C16b_bad_rule_message() {
		$this->assert_refused(
			$this->create( array( 'conditions' => array( 'urls' => array( '/ok', 'shop' ) ) ) ),
			'hksm_bad_condition',
			'URL rule "shop" can\'t be used: it must start with / or *.'
		);
	}

	public function test_C19_deleted_page_label() {
		$p  = $this->page();
		$id = $this->created_id( array( 'conditions' => $this->with_pages( array( $p ) ) ) );
		wp_delete_post( $p, true );
		$data = $this->get( $id );
		$this->assertSame( '(deleted page)', $data['page_labels'][ $p ] );
		$this->assertSame( array( array( 'id' => $p ) ), $data['conditions']['pages'] );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'gone_ways' )]
	public function test_C19b_save_with_deleted_page_succeeds( string $how ) {
		register_post_type( 'hksm_viewable', array( 'public' => true ) );
		$p          = self::factory()->post->create( array( 'post_type' => 'page' === $how ? 'page' : 'hksm_viewable' ) );
		$conditions = $this->with_pages( array( $p ) );
		$id         = $this->created_id( array( 'conditions' => $conditions ) );
		if ( 'deleted' === $how ) {
			wp_delete_post( $p, true );
		} elseif ( 'trashed' === $how ) {
			wp_trash_post( $p );
		} else {
			unregister_post_type( 'hksm_viewable' );
			register_post_type( 'hksm_viewable', array( 'public' => false ) );
		}
		$draft = $this->get( $id );

		$this->assertSame( 200, $this->put( $id, array( 'title' => 'Renamed' ) )->get_status() );
		$resend = $this->put(
			$id,
			array(
				'title'      => $draft['title'],
				'type'       => $draft['type'],
				'code'       => $draft['code'],
				'placements' => $draft['placements'],
				'conditions' => $draft['conditions'],
				'enabled'    => true,
			)
		);
		$this->assertSame( 200, $resend->get_status(), wp_json_encode( $resend->get_data() ) );
		$this->assertSame( array( array( 'id' => $p ) ), Store::get( $id )['conditions']['pages'] );
		$off = $this->put(
			$id,
			array(
				'placements' => $draft['placements'],
				'conditions' => $draft['conditions'],
				'enabled'    => false,
			)
		);
		$this->assertSame( 200, $off->get_status() );
		$this->assertSame( 200, $this->put( $id, array( 'enabled' => true ) )->get_status() );
		$bulk = $this->rest( 'POST', '/snippets/bulk', array( 'ids' => array( $id ), 'action' => 'disable' ) )->get_data();
		$this->assertSame( array( $id ), $bulk['done'] );
	}

	public static function gone_ways(): array {
		return array(
			'deleted'          => array( 'deleted' ),
			'trashed'          => array( 'trashed' ),
			'type not visible' => array( 'unviewable' ),
		);
	}

	public function test_C19c_new_deleted_id_refused() {
		$p  = $this->page();
		$id = $this->created_id( array( 'conditions' => $this->with_pages( array( $p ) ) ) );
		wp_delete_post( $p, true );
		$this->assert_refused(
			$this->put( $id, array( 'conditions' => $this->with_pages( array( $p, 888888 ) ) ) ),
			'hksm_bad_condition',
			"Page 888888 doesn't exist or can't be viewed."
		);
	}

	public function test_C19d_clash_check_only_on_change() {
		$p  = $this->page();
		$q  = $this->page( 'Other' );
		$id = $this->created_id(
			array(
				'type'       => 'php',
				'code'       => '',
				'placements' => array( self::at( 'wp' ) ),
				'conditions' => $this->with_pages( array( $p ) ),
			)
		);
		// A clashing state no save can create.
		Store::update( $id, array( 'placements' => array( self::at( 'init' ) ) ) );
		$draft = $this->get( $id );

		$this->assertSame( 200, $this->put( $id, array( 'title' => 'T' ) )->get_status() );
		$off = $this->put(
			$id,
			array(
				'title'      => 'T',
				'type'       => 'php',
				'code'       => '',
				'placements' => $draft['placements'],
				'conditions' => $draft['conditions'],
				'enabled'    => false,
			)
		);
		$this->assertSame( 200, $off->get_status(), wp_json_encode( $off->get_data() ) );
		$this->assertSame( 200, $this->put( $id, array( 'enabled' => true ) )->get_status() );
		$this->assertSame( array( $id ), $this->rest( 'POST', '/snippets/bulk', array( 'ids' => array( $id ), 'action' => 'disable' ) )->get_data()['done'] );

		$this->assertSame( 'hksm_condition_placement', $this->put( $id, array( 'conditions' => $this->with_pages( array( $p, $q ) ) ) )->get_data()['code'] );
		$this->assertSame( 'hksm_condition_placement', $this->put( $id, array( 'placements' => array( self::at( 'wp_loaded' ) ) ) )->get_data()['code'] );
	}

	public function test_C21_empty_lists_refused() {
		$this->assert_refused(
			$this->create( array( 'conditions' => array( 'pages' => array() ) ) ),
			'hksm_bad_condition',
			'Choose at least one page, or remove the Specific pages condition.'
		);
		$this->assert_refused(
			$this->create( array( 'conditions' => array( 'urls' => array() ) ) ),
			'hksm_bad_condition',
			'Add at least one URL rule, or remove the Specific URLs condition.'
		);
	}

	public function test_C21b_null_removes_a_condition() {
		$id = $this->created_id( array( 'conditions' => array( 'urls' => array( '/a' ) ) ) );
		$this->assertSame( 200, $this->put( $id, array( 'conditions' => array( 'urls' => null ) ) )->get_status() );
		$this->assertNull( $this->get( $id )['conditions']['urls'] );
	}

	public function test_C22_bad_values() {
		$this->assert_refused( $this->create( array( 'conditions' => array( 'where' => 'x' ) ) ), 'hksm_bad_condition', 'Where must be Everywhere, Front end only or Admin only.' );
		$this->assert_refused( $this->create( array( 'conditions' => array( 'who' => 'x' ) ) ), 'hksm_bad_condition', 'Who must be Everyone, Logged in or Logged out.' );
		$this->assertSame( 400, $this->create( array( 'conditions' => array( 'pages' => array( array( 'id' => 'x' ) ) ) ) )->get_status() );
		$this->assertSame( 400, $this->create( array( 'conditions' => array( 'urls' => array( array( 'x' ) ) ) ) )->get_status() );
		$this->assertSame( 400, $this->create( array( 'conditions' => 'x' ) )->get_status() );
	}

	public function test_C49_duplicate_and_restore_keep_conditions() {
		$p  = $this->page();
		$id = $this->created_id(
			array(
				'type'       => 'php',
				'code'       => '',
				'placements' => array( self::at( 'wp_head' ) ),
				'conditions' => array_merge( $this->with_pages( array( $p ) ), array( 'urls' => array( '/a' ) ) ),
			)
		);
		wp_delete_post( $p, true );
		$copy = $this->rest( 'POST', "/snippets/$id/duplicate" );
		$this->assertSame( 201, $copy->get_status(), wp_json_encode( $copy->get_data() ) );
		$this->assertSame( Store::get( $id )['conditions'], Store::get( (int) $copy->get_data()['id'] )['conditions'] );

		$restore = $this->put(
			$id,
			array(
				'type'       => 'php',
				'code'       => '',
				'placements' => array( self::at( 'init' ) ),
			)
		);
		$this->assertSame( 'hksm_condition_placement', $restore->get_data()['code'] );
	}

	public function test_C49b_missing_entries_accepted() {
		$p  = $this->page();
		$id = $this->created_id(
			array(
				'conditions' => array(
					'pages' => array(
						array( 'missing' => array( 'type' => 'page', 'path' => 'x/y' ) ),
						array( 'id' => $p ),
					),
				),
			)
		);
		$this->assertContains( 'pages_missing', $this->get( $id )['review'] );
		$this->assertSame( array( 1, 2 ), Conditions::missing_count( Store::get( $id )['conditions'] ) );
		$this->assertSame( 200, $this->put( $id, array( 'conditions' => $this->with_pages( array( $p ) ) ) )->get_status() );
		$this->assertNotContains( 'pages_missing', $this->get( $id )['review'] );
	}

	public function test_C49c_bad_missing_entry_refused() {
		$this->assertSame( 400, $this->create( array( 'conditions' => array( 'pages' => array( array( 'missing' => 'x' ) ) ) ) )->get_status() );
	}
}
