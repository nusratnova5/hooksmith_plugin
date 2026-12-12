<?php
/**
 * Phase 2c save rules: output hooks, duplicate placements, shortcode names, save notices.
 *
 * @package Hooksmith
 */

use Hooksmith\Rest;
use Hooksmith\Runner;
use Hooksmith\Store;

class Test_Rules extends HKSM_TestCase {

	public function set_up() {
		parent::set_up();
		$this->login_admin();
	}

	private static function at( string $hook, int $priority = 10, string $shortcode = '' ): array {
		return array(
			'hook'      => $hook,
			'priority'  => $priority,
			'shortcode' => $shortcode,
		);
	}

	private function create( array $body ): WP_REST_Response {
		return $this->rest(
			'POST',
			'/snippets',
			array_merge(
				array(
					'title'   => 'R',
					'type'    => 'css',
					'code'    => 'a{}',
					'enabled' => true,
				),
				$body
			)
		);
	}

	/**
	 * An enabled (or not) CSS snippet on init, as a site upgraded from 2a may have it.
	 */
	private function legacy_css_on_init( bool $enabled = true ): int {
		return $this->make_snippet(
			array(
				'type'       => 'css',
				'code'       => 'body{color:red}',
				'enabled'    => $enabled,
				'placements' => array( self::at( 'init' ) ),
			)
		);
	}

	public function test_O00b_condition_hooks_match_fixture() {
		$fixture = json_decode( (string) file_get_contents( __DIR__ . '/fixtures/condition-hooks.json' ), true );
		$this->assertSame( $fixture['early'], \Hooksmith\Conditions::EARLY_HOOKS );
		$this->assertSame( $fixture['early_prefixes'], \Hooksmith\Conditions::EARLY_PREFIXES );
		$this->assertSame( $fixture['who_early'], \Hooksmith\Conditions::WHO_EARLY_HOOKS );
	}

	public function test_O00_constant_matches_fixture() {
		$fixture = json_decode( (string) file_get_contents( __DIR__ . '/fixtures/non-output-hooks.json' ), true );
		$this->assertSame( $fixture['hooks'], Rest::NON_OUTPUT_HOOKS );
		$this->assertSame( $fixture['prefixes'], Rest::NON_OUTPUT_PREFIXES );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'refused_hooks' )]
	public function test_O01_refused_on_create( string $type, string $hook ) {
		$before   = count( Store::all() );
		$response = $this->create(
			array(
				'type'       => $type,
				'code'       => 'html' === $type ? '<p>x</p>' : 'x',
				'placements' => array( self::at( $hook ) ),
			)
		);
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'hksm_output_hook', $response->get_data()['code'] );
		$label = array(
			'css'  => 'CSS',
			'js'   => 'JS',
			'html' => 'HTML',
		)[ $type ];
		$this->assertSame(
			"$label can't run on \"$hook\": it would print before the page starts and break redirects, REST and login. Choose a page hook such as Frontend head.",
			$response->get_data()['message']
		);
		$this->assertCount( $before, Store::all() );
	}

	public static function refused_hooks(): array {
		$hooks = json_decode( (string) file_get_contents( __DIR__ . '/fixtures/non-output-hooks.json' ), true )['hooks'];
		$hooks = array_merge( $hooks, array( 'wp_ajax_x', 'admin_post_x', 'rest_pre_serve_request' ) );
		$cases = array();
		foreach ( array( 'css', 'js', 'html' ) as $type ) {
			foreach ( $hooks as $hook ) {
				$cases[ "$type $hook" ] = array( $type, $hook );
			}
		}
		return $cases;
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'page_presets' )]
	public function test_O02_presets_allowed( string $type, string $hook ) {
		$response = $this->create(
			array(
				'type'       => $type,
				'code'       => 'html' === $type ? '<p>x</p>' : 'x',
				'placements' => array( self::at( $hook ) ),
			)
		);
		$this->assertSame( 201, $response->get_status() );
	}

	public static function page_presets(): array {
		$cases = array();
		foreach ( array( 'css', 'js', 'html' ) as $type ) {
			foreach ( array( 'wp_head', 'wp_body_open', 'wp_footer', 'admin_head', 'admin_footer', 'login_head', 'login_footer' ) as $hook ) {
				$cases[ "$type $hook" ] = array( $type, $hook );
			}
		}
		return $cases;
	}

	public function test_O03_custom_output_hook_allowed() {
		$this->assertSame( 201, $this->create( array( 'placements' => array( self::at( 'my_theme_after_header' ) ) ) )->get_status() );
	}

	public function test_O04_php_on_init_allowed() {
		$response = $this->create(
			array(
				'type'       => 'php',
				'code'       => 'echo 1;',
				'placements' => array( self::at( 'init' ) ),
			)
		);
		$this->assertSame( 201, $response->get_status() );
	}

	public function test_O05_title_only_save_allowed() {
		$id = $this->legacy_css_on_init();
		$this->assertSame( 200, $this->rest( 'PUT', "/snippets/$id", array( 'title' => 'New' ) )->get_status() );
	}

	public function test_O06_turn_off_allowed() {
		$id = $this->legacy_css_on_init();
		$this->assertSame( 200, $this->rest( 'PUT', "/snippets/$id", array( 'enabled' => false ) )->get_status() );
		$this->assertFalse( Store::get( $id )['enabled'] );
	}

	public function test_O07_turn_on_refused() {
		$id       = $this->legacy_css_on_init( false );
		$response = $this->rest( 'PUT', "/snippets/$id", array( 'enabled' => true ) );
		$this->assertSame( 'hksm_output_hook', $response->get_data()['code'] );
		$this->assertFalse( Store::get( $id )['enabled'] );
	}

	public function test_O08_bulk_enable_item_fails() {
		$bad  = $this->legacy_css_on_init( false );
		$good = $this->make_snippet( array( 'type' => 'css', 'code' => 'a{}', 'enabled' => false ) );
		$data = $this->rest(
			'POST',
			'/snippets/bulk',
			array(
				'ids'    => array( $bad, $good ),
				'action' => 'enable',
			)
		)->get_data();
		$this->assertSame( array( $good ), $data['done'] );
		$this->assertSame( 'hksm_output_hook', $data['failed'][0]['code'] );
	}

	public function test_O09_code_save_refused() {
		$id = $this->legacy_css_on_init();
		$this->assertSame( 400, $this->rest( 'PUT', "/snippets/$id", array( 'code' => 'b{}' ) )->get_status() );
		$this->assertSame( 'body{color:red}', Store::get( $id )['code'] );
	}

	public function test_O10_duplicate_refused() {
		$id     = $this->legacy_css_on_init();
		$before = count( Store::all() );
		$this->assertSame( 400, $this->rest( 'POST', "/snippets/$id/duplicate" )->get_status() );
		$this->assertCount( $before, Store::all() );
	}

	public function test_O11_import_item_failed() {
		$item = array(
			'title'       => 'I',
			'description' => '',
			'type'        => 'css',
			'code'        => 'a{}',
			'placements'  => array( self::at( 'wp_head' ) ),
			'folder'      => '',
			'tags'        => array(),
		);
		$data = $this->rest(
			'POST',
			'/snippets/import',
			array(
				'format'   => 'hooksmith-snippets',
				'version'  => 1,
				'snippets' => array( array_merge( $item, array( 'placements' => array( self::at( 'init' ) ) ) ), $item ),
			)
		)->get_data();
		$this->assertCount( 1, $data['created'] );
		$this->assertSame( 0, $data['failed'][0]['index'] );
		$this->assertSame( 'hksm_output_hook', $data['failed'][0]['code'] );
	}

	public function test_O12_existing_row_still_prints() {
		$this->legacy_css_on_init();
		Runner::run( Store::manifest() );
		ob_start();
		do_action( 'init' );
		$this->assertStringContainsString( 'body{color:red}', (string) ob_get_clean() );
	}

	private function editor_save( int $id, bool $enabled ): WP_REST_Response {
		$row = Store::get( $id );
		return $this->rest(
			'PUT',
			"/snippets/$id",
			array(
				'type'       => $row['type'],
				'code'       => $row['code'],
				'placements' => $row['placements'],
				'enabled'    => $enabled,
			)
		);
	}

	public function test_O13_editor_save_while_off_allowed() {
		$id = $this->legacy_css_on_init();
		$this->assertSame( 200, $this->editor_save( $id, false )->get_status() );
		$this->assertFalse( Store::get( $id )['enabled'] );
	}

	public function test_O14_editor_save_turning_on_refused() {
		$id = $this->legacy_css_on_init( false );
		$this->assertSame( 'hksm_output_hook', $this->editor_save( $id, true )->get_data()['code'] );
	}

	public function test_O15_editor_save_of_enabled_row_refused() {
		$id = $this->legacy_css_on_init();
		$this->assertSame( 'hksm_output_hook', $this->editor_save( $id, true )->get_data()['code'] );
	}

	public function test_V04b_save_without_tokenizer_is_clean_error() {
		$prop = new ReflectionProperty( \Hooksmith\Compiler::class, 'tokenizer' );
		$prop->setValue( null, false );
		try {
			// Without the extension token_get_all() doesn't exist, so the name check must stop before calling it.
			$names = \Hooksmith\Compiler::check_names( 'php', 'function hksm_v4b() {}' );
			$this->assertWPError( $names );
			$this->assertSame( 'hksm_missing_extension', $names->get_error_code() );
			$this->assertFalse( \Hooksmith\Compiler::returns_value( 'return 1;' ) );
			$response = $this->create(
				array(
					'type'       => 'php',
					'code'       => 'function hksm_v4b() {}',
					'placements' => array( self::at( 'plugins_loaded' ) ),
				)
			);
		} finally {
			$prop->setValue( null, null );
		}
		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'hksm_missing_extension', $response->get_data()['code'] );
	}

	public function test_W16_legacy_attribute_wrapper_can_be_turned_off() {
		$id = $this->make_snippet(
			array(
				'type'       => 'js',
				'code'       => '<script async>x()</script>',
				'placements' => array( self::at( 'wp_footer' ) ),
			)
		);
		$this->assertSame( 'hksm_wrapper_attributes', $this->editor_save( $id, true )->get_data()['code'] );
		$this->assertSame( 200, $this->editor_save( $id, false )->get_status() );
		$this->assertFalse( Store::get( $id )['enabled'] );
		$this->assertSame( '<script async>x()</script>', Store::get( $id )['code'] );
		$this->assertSame( 200, $this->editor_save( $id, false )->get_status() );
		$changed = $this->rest( 'PUT', "/snippets/$id", array( 'code' => '<script async>y()</script>' ) );
		$this->assertSame( 'hksm_wrapper_attributes', $changed->get_data()['code'] );
	}

	public function test_D01_same_hook_priority_merged() {
		$data = $this->create( array( 'placements' => array( self::at( 'wp_head' ), self::at( 'wp_head' ) ) ) )->get_data();
		$this->assertCount( 1, $data['placements'] );
		$this->assertSame( array( 'placements_merged' ), $data['notices'] );
	}

	public function test_D02_different_priority_kept() {
		$data = $this->create( array( 'placements' => array( self::at( 'wp_head' ), self::at( 'wp_head', 20 ) ) ) )->get_data();
		$this->assertCount( 2, $data['placements'] );
		$this->assertSame( array(), $data['notices'] );
	}

	public function test_D03_same_shortcode_merged() {
		$data = $this->create(
			array(
				'type'       => 'html',
				'code'       => '<b>x</b>',
				'placements' => array( self::at( '@shortcode', 10, 'hksm_d3' ), self::at( '@shortcode', 20, 'hksm_d3' ) ),
			)
		)->get_data();
		$this->assertCount( 1, $data['placements'] );
	}

	public function test_D04_root_twice_merged_first_kept() {
		$data = $this->create(
			array(
				'type'       => 'php',
				'code'       => 'echo "";',
				'placements' => array( self::at( '@root', 10 ), self::at( '@root', 5 ) ),
			)
		)->get_data();
		$this->assertSame( array( self::at( '@root', 10 ) ), $data['placements'] );
	}

	public function test_D05_order_kept() {
		$data = $this->create( array( 'placements' => array( self::at( 'wp_footer' ), self::at( 'wp_head' ), self::at( 'wp_footer' ) ) ) )->get_data();
		$this->assertSame( array( 'wp_footer', 'wp_head' ), wp_list_pluck( $data['placements'], 'hook' ) );
	}

	public function test_D06_prints_once() {
		$id = $this->create(
			array(
				'code'       => '.d6{}',
				'placements' => array( self::at( 'hksm_d6_hook' ), self::at( 'hksm_d6_hook' ) ),
			)
		)->get_data()['id'];
		$this->assertCount( 1, Store::get( $id )['placements'] );
		Runner::run( Store::manifest() );
		ob_start();
		do_action( 'hksm_d6_hook' );
		$this->assertSame( 1, substr_count( (string) ob_get_clean(), '.d6{}' ) );
	}

	private function shortcode_snippet( string $name, bool $enabled = true ): WP_REST_Response {
		return $this->create(
			array(
				'type'       => 'php',
				'code'       => 'echo 1;',
				'enabled'    => $enabled,
				'placements' => array( self::at( '@shortcode', 10, $name ) ),
			)
		);
	}

	public function test_C01_core_shortcode_refused() {
		$response = $this->shortcode_snippet( 'gallery' );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'hksm_shortcode_exists', $response->get_data()['code'] );
		$this->assertSame( '[gallery] is already registered by WordPress, the theme or another plugin. Choose another name.', $response->get_data()['message'] );
	}

	public function test_C02_plugin_shortcode_refused() {
		add_shortcode( 'hksm_other', '__return_empty_string' );
		$this->assertSame( 'hksm_shortcode_exists', $this->shortcode_snippet( 'hksm_other' )->get_data()['code'] );
	}

	public function test_C03_unused_name_saved() {
		$this->assertSame( 201, $this->shortcode_snippet( 'hksm_free_name' )->get_status() );
	}

	public function test_C04_disabled_saved() {
		$this->assertSame( 201, $this->shortcode_snippet( 'gallery', false )->get_status() );
	}

	public function test_C05_turn_on_refused() {
		$id       = $this->shortcode_snippet( 'gallery', false )->get_data()['id'];
		$response = $this->rest( 'PUT', "/snippets/$id", array( 'enabled' => true ) );
		$this->assertSame( 'hksm_shortcode_exists', $response->get_data()['code'] );
		$this->assertFalse( Store::get( $id )['enabled'] );
	}

	public function test_C06_snippet_to_snippet_message_unchanged() {
		$this->shortcode_snippet( 'hksm_mine' );
		$this->assertSame( 'hksm_shortcode_taken', $this->shortcode_snippet( 'hksm_mine' )->get_data()['code'] );
	}

	public function test_C08_title_only_allowed() {
		$id = $this->make_snippet(
			array(
				'code'       => 'echo 1;',
				'placements' => array( self::at( '@shortcode', 10, 'gallery' ) ),
			)
		);
		$this->assertSame( 200, $this->rest( 'PUT', "/snippets/$id", array( 'title' => 'T' ) )->get_status() );
	}

	public function test_C09_import_clash_arrives_off() {
		$data = $this->rest(
			'POST',
			'/snippets/import',
			array(
				'format'   => 'hooksmith-snippets',
				'version'  => 1,
				'snippets' => array(
					array(
						'title'       => 'G',
						'description' => '',
						'type'        => 'html',
						'code'        => '<b>g</b>',
						'placements'  => array( self::at( '@shortcode', 10, 'gallery' ) ),
						'folder'      => '',
						'tags'        => array(),
					),
				),
			)
		)->get_data();
		$this->assertCount( 1, $data['created'] );
		$this->assertFalse( Store::get( $data['created'][0]['id'] )['enabled'] );
	}

	public function test_R02_notices_on_write_routes() {
		$created = $this->create( array() );
		$this->assertSame( array(), $created->get_data()['notices'] );
		$id = $created->get_data()['id'];
		$this->assertSame( array(), $this->rest( 'PUT', "/snippets/$id", array( 'title' => 'x' ) )->get_data()['notices'] );
		$this->assertIsArray( $this->rest( 'POST', "/snippets/$id/duplicate" )->get_data()['notices'] );
	}
}
