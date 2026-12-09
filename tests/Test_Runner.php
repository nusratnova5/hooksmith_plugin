<?php
/**
 * Runner tests.
 *
 * @package Hooksmith
 */

use Hooksmith\Runner;
use Hooksmith\Store;

class Test_Runner extends HKSM_TestCase {

	public function tear_down() {
		unset( $_GET['hksm_safe_mode'], $_COOKIE['hksm_safe_mode'], $_GET['rest_route'], $_POST['rest_route'], $_GET['page'] );
		$_SERVER['REQUEST_URI'] = '';
		$this->set_compiling( null );
		parent::tear_down();
	}

	private function set_compiling( ?array $value ): void {
		$prop = new ReflectionProperty( \Hooksmith\Compiler::class, 'compiling' );
		$prop->setValue( null, $value );
	}

	private function on( string $hook, int $priority = 10, string $shortcode = '' ): array {
		return array(
			array(
				'hook'      => $hook,
				'priority'  => $priority,
				'shortcode' => $shortcode,
			),
		);
	}

	private function capture( callable $fn ): string {
		ob_start();
		$fn();
		return (string) ob_get_clean();
	}

	public function test_php_on_custom_hook_gets_args() {
		$this->make_snippet( array( 'code' => 'echo $args[0] + $args[1];', 'placements' => $this->on( 'hksm_t1' ) ) );
		Runner::run( Store::manifest() );
		$this->assertSame( '5', $this->capture( fn() => do_action( 'hksm_t1', 2, 3 ) ) );
	}

	public function test_root_runs_immediately() {
		$this->make_snippet( array( 'code' => 'update_option("hksm_t_root",1);', 'placements' => $this->on( '@root' ) ) );
		Runner::run( Store::manifest() );
		$this->assertSame( 1, (int) get_option( 'hksm_t_root' ) );
	}

	public function test_error_disables_and_records_line() {
		$id = $this->make_snippet( array( 'code' => "\n\nundefined_fn_xyz();", 'placements' => $this->on( 'hksm_t2' ) ) );
		Runner::run( Store::manifest() );
		do_action( 'hksm_t2' );
		$row = Store::get( $id );
		$this->assertFalse( $row['enabled'] );
		$this->assertSame( 3, $row['error_line'] );
		$this->assertStringContainsString( 'undefined_fn_xyz', $row['error_message'] );
		$this->assertNotContains( $id, wp_list_pluck( Store::manifest(), 'id' ) );
	}

	public function test_error_in_nested_function_maps_line() {
		$id = $this->make_snippet( array( 'code' => "function hksm_t_nested() {\n\tundefined_fn_abc();\n}\nhksm_t_nested();", 'placements' => $this->on( 'hksm_t2b' ) ) );
		Runner::run( Store::manifest() );
		do_action( 'hksm_t2b' );
		$this->assertSame( 2, Store::get( $id )['error_line'] );
	}

	public function test_exception_records_but_stays_enabled() {
		$id = $this->make_snippet( array( 'code' => "\nthrow new Exception('nope');", 'placements' => $this->on( 'hksm_t3' ) ) );
		Runner::run( Store::manifest() );
		do_action( 'hksm_t3' );
		$row = Store::get( $id );
		$this->assertTrue( $row['enabled'] );
		$this->assertSame( 'nope', $row['error_message'] );
		$this->assertSame( 2, $row['error_line'] );
		$this->assertContains( $id, wp_list_pluck( Store::manifest(), 'id' ) );
	}

	public function test_repeated_exception_writes_once() {
		global $wpdb;
		$this->make_snippet( array( 'code' => 'echo "ok"; throw new Exception("again");', 'placements' => $this->on( 'hksm_t4' ) ) );
		Runner::run( Store::manifest() );
		$out = $this->capture( fn() => do_action( 'hksm_t4' ) );
		$q   = $wpdb->num_queries;
		for ( $i = 0; $i < 4; $i++ ) {
			$out .= $this->capture( fn() => do_action( 'hksm_t4' ) );
		}
		$this->assertLessThanOrEqual( $q + 2, $wpdb->num_queries );
		$this->assertSame( str_repeat( 'ok', 5 ), $out );
	}

	public function test_tampered_file_not_run_and_restored() {
		$id   = $this->make_snippet( array( 'code' => 'echo "fine";', 'placements' => $this->on( 'hksm_t5' ) ) );
		$path = $this->snippet_path( $id );
		file_put_contents( $path, str_replace( 'echo "fine";', 'echo "PWNED";', file_get_contents( $path ) ) );
		Runner::run( Store::manifest() );
		$out = $this->capture( fn() => do_action( 'hksm_t5' ) );
		$this->assertStringNotContainsString( 'PWNED', $out );
		$this->assertSame( 'fine', $out );
		$this->assertSame( Store::get( $id )['file_hash'], hash_file( 'sha256', $path ) );
		$this->assertContains( $id, get_option( 'hksm_restored' ) );
	}

	public function test_missing_file_restored_and_runs() {
		$id = $this->make_snippet( array( 'code' => 'echo "back";', 'placements' => $this->on( 'hksm_t6' ) ) );
		unlink( $this->snippet_path( $id ) );
		Runner::run( Store::manifest() );
		$this->assertSame( 'back', $this->capture( fn() => do_action( 'hksm_t6' ) ) );
		$this->assertFileExists( $this->snippet_path( $id ) );
	}

	public function test_missing_file_unwritable_dir_skips_and_records() {
		$this->skip_if_root();
		$id = $this->make_snippet( array( 'code' => 'echo "x";', 'placements' => $this->on( 'hksm_t7' ) ) );
		unlink( $this->snippet_path( $id ) );
		chmod( \Hooksmith\Compiler::dir(), 0555 );
		try {
			Runner::run( Store::manifest() );
			$this->assertSame( '', $this->capture( fn() => do_action( 'hksm_t7' ) ) );
			$this->assertNotEmpty( Store::get( $id )['error_message'] );
		} finally {
			chmod( \Hooksmith\Compiler::dir(), 0755 );
		}
	}

	public function test_shortcode_placement() {
		$this->make_snippet( array( 'type' => 'html', 'code' => '<b>[hksm_inner]</b>', 'placements' => $this->on( '@shortcode', 10, 'hksm_box' ) ) );
		$this->make_snippet( array( 'code' => 'echo "x" . ( $args[0]["n"] ?? "" );', 'placements' => $this->on( '@shortcode', 10, 'hksm_inner' ) ) );
		Runner::run( Store::manifest() );
		$this->assertSame( '<b>x</b>', do_shortcode( '[hksm_box]' ) );
		$this->assertSame( 'x7', do_shortcode( '[hksm_inner n="7"]' ) );
	}

	public function test_css_group_single_tag() {
		$this->make_snippet( array( 'type' => 'css', 'code' => '.a{color:red}' ) );
		$this->make_snippet( array( 'type' => 'css', 'code' => '.b{color:blue}' ) );
		remove_all_actions( 'wp_head' );
		Runner::run( Store::manifest() );
		$out = $this->capture( fn() => do_action( 'wp_head' ) );
		$this->assertSame( 1, substr_count( $out, '<style id="hooksmith-css-wp_head-10">' ) );
		$this->assertSame( 1, substr_count( $out, '<style' ) );
		$this->assertStringContainsString( '.a{color:red}', $out );
		$this->assertStringContainsString( '.b{color:blue}', $out );
	}

	public function test_css_group_neutralizes_closing_tag() {
		$this->make_snippet( array( 'type' => 'css', 'code' => "a{content:'🚀\\''} </style><script>x</STYLE>" ) );
		remove_all_actions( 'wp_head' );
		Runner::run( Store::manifest() );
		$out = $this->capture( fn() => do_action( 'wp_head' ) );
		$this->assertStringContainsString( "a{content:'🚀\\''} <\\/style><script>x<\\/STYLE>", $out );
		$this->assertStringNotContainsString( '</style><script>', $out );
	}

	public function test_js_uses_inline_script_tag() {
		$this->make_snippet( array( 'type' => 'js', 'code' => 'var s = "</script><b>";', 'placements' => $this->on( 'wp_footer' ) ) );
		remove_all_actions( 'wp_footer' );
		Runner::run( Store::manifest() );
		$out = $this->capture( fn() => do_action( 'wp_footer' ) );
		$this->assertMatchesRegularExpression( '/<script[^>]* id="hooksmith-js-wp_footer-10"/', $out );
		$this->assertStringContainsString( '<\/script', $out );
		$this->assertSame( 1, substr_count( strtolower( $out ), '</script' ) );
	}

	public function test_html_runs_shortcodes() {
		add_shortcode( 'hksm_year', fn() => '2026' );
		$this->make_snippet( array( 'type' => 'html', 'code' => '<p>[hksm_year]</p>', 'placements' => $this->on( 'wp_footer' ) ) );
		remove_all_actions( 'wp_footer' );
		Runner::run( Store::manifest() );
		$this->assertSame( '<p>2026</p>', $this->capture( fn() => do_action( 'wp_footer' ) ) );
	}

	public function test_handle_fatal_attributes_current() {
		$id = $this->make_snippet( array( 'code' => 'echo 1;', 'placements' => $this->on( 'hksm_t8' ) ) );
		Runner::run( Store::manifest() );
		$path    = $this->snippet_path( $id );
		$handled = null;
		Runner::call(
			$id,
			function () use ( $path, &$handled ) {
				$this->assertSame( Runner::current(), Runner::current() );
				$handled = Runner::handle_fatal( array( 'type' => E_ERROR, 'message' => 'm', 'file' => $path, 'line' => 5 ) );
			},
			array()
		);
		$this->assertSame( $id, $handled );
		$row = Store::get( $id );
		$this->assertFalse( $row['enabled'] );
		$this->assertSame( 1, $row['error_line'] );
		$this->assertSame( 'm', $row['error_message'] );
		$this->assertNull( Runner::current() );
	}

	public function test_handle_fatal_ignores_when_no_snippet_running() {
		$this->assertNull( Runner::handle_fatal( array( 'type' => E_ERROR, 'message' => 'm', 'file' => 'x', 'line' => 5 ) ) );
	}

	public function test_handle_fatal_ignores_non_fatal_types() {
		$id = $this->make_snippet( array( 'code' => 'echo 1;', 'placements' => $this->on( 'hksm_t9' ) ) );
		Runner::run( Store::manifest() );
		$handled = null;
		Runner::call(
			$id,
			function () use ( &$handled ) {
				$handled = Runner::handle_fatal( array( 'type' => E_WARNING, 'message' => 'w', 'file' => 'x', 'line' => 1 ) );
			},
			array()
		);
		$this->assertNull( $handled );
		$this->assertTrue( Store::get( $id )['enabled'] );
	}

	public function test_fatal_message_names_snippet_not_key() {
		$id = $this->make_snippet( array( 'code' => 'echo 1;', 'placements' => $this->on( 'hksm_t10' ) ) );
		Runner::run( Store::manifest() );
		$message = '';
		Runner::call(
			$id,
			function () use ( &$message ) {
				$message = \Hooksmith\on_fatal_message( '<p>critical</p>', array( 'type' => E_ERROR, 'message' => 'm', 'file' => 'x', 'line' => 1 ) );
			},
			array()
		);
		$this->assertStringContainsString( '<p>critical</p>', $message );
		$this->assertStringContainsString( '#' . $id, $message );
		$this->assertStringNotContainsString( get_option( 'hksm_safe_mode_key' ), $message );
		$this->assertFalse( Store::get( $id )['enabled'] );
	}

	public function test_fatal_args_untouched_outside_compile() {
		$this->assertSame( 500, \Hooksmith\on_fatal_args( array( 'response' => 500 ), array() )['response'] );
	}

	public function test_safe_mode_query_key() {
		$key = get_option( 'hksm_safe_mode_key' );
		$this->assertFalse( Runner::is_safe_mode() );
		$_GET['hksm_safe_mode'] = $key;
		$this->assertTrue( Runner::is_safe_mode() );
		$_GET['hksm_safe_mode'] = 'wrong';
		$this->assertFalse( Runner::is_safe_mode() );
		unset( $_GET['hksm_safe_mode'] );
		$_COOKIE['hksm_safe_mode'] = Runner::safe_mode_cookie_value();
		$this->assertTrue( Runner::is_safe_mode() );
		$_COOKIE['hksm_safe_mode'] = $key;
		$this->assertFalse( Runner::is_safe_mode() );
		$_COOKIE['hksm_safe_mode'] = Runner::safe_mode_cookie_value();
		$_GET['hksm_safe_mode']    = 'off';
		$this->assertFalse( Runner::is_safe_mode() );
	}

	public function test_safe_mode_check_runs_no_query_on_normal_requests() {
		global $wpdb;
		wp_cache_delete( 'hksm_safe_mode_key', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		$q = $wpdb->num_queries;
		$this->assertFalse( Runner::is_safe_mode() );
		$this->assertSame( $q, $wpdb->num_queries );
	}

	public function test_safe_mode_url_contains_key() {
		$this->assertStringContainsString( 'hksm_safe_mode=' . get_option( 'hksm_safe_mode_key' ), Runner::safe_mode_url() );
	}

	public function test_own_rest_request_skipped() {
		$_SERVER['REQUEST_URI'] = '/wp-json/hooksmith/v1/snippets';
		$this->assertTrue( Runner::is_own_request() );
		$_SERVER['REQUEST_URI'] = '/?rest_route=/hooksmith/v1/snippets';
		$_GET['rest_route']     = '/hooksmith/v1/snippets';
		$this->assertTrue( Runner::is_own_request() );
		unset( $_GET['rest_route'] );
		$_SERVER['REQUEST_URI'] = '/hello';
		$this->assertFalse( Runner::is_own_request() );
	}

	public function test_own_request_cannot_be_spoofed() {
		// The query string is not the route.
		$_SERVER['REQUEST_URI'] = '/wp-json/wp/v2/users?x=/wp-json/hooksmith/v1/';
		$this->assertFalse( Runner::is_own_request() );
		// rest_route wins over the path, as it does in WP::parse_request().
		$_SERVER['REQUEST_URI'] = '/wp-json/hooksmith/v1/snippets?rest_route=/wp/v2/users';
		$_GET['rest_route']     = '/wp/v2/users';
		$this->assertFalse( Runner::is_own_request() );
		unset( $_GET['rest_route'] );
		// page=hooksmith only counts on the plugin's own admin screen.
		$_SERVER['REQUEST_URI'] = '/hello?page=hooksmith';
		$_GET['page']           = 'hooksmith';
		$this->assertFalse( Runner::is_own_request() );
	}

	public function test_filter_placements_keep_the_filtered_value() {
		$this->make_snippet( array( 'code' => 'echo "";', 'placements' => $this->on( 'hksm_f1' ) ) );
		$this->make_snippet( array( 'type' => 'html', 'code' => '<i>h</i>', 'placements' => $this->on( 'hksm_f2' ) ) );
		$this->make_snippet( array( 'type' => 'css', 'code' => 'a{}', 'placements' => $this->on( 'hksm_f3' ) ) );
		Runner::run( Store::manifest() );
		ob_start();
		$this->assertSame( 'v1', apply_filters( 'hksm_f1', 'v1', 'extra' ) );
		$this->assertSame( 'v2', apply_filters( 'hksm_f2', 'v2' ) );
		$this->assertSame( 'v3', apply_filters( 'hksm_f3', 'v3' ) );
		ob_end_clean();
	}

	public function test_current_is_set_while_including_a_file() {
		$content = "<?php\n\$GLOBALS['hksm_seen'] = \\Hooksmith\\Runner::current();\nreturn '';\n";
		$hash    = hash( 'sha256', $content );
		\Hooksmith\Compiler::ensure_dir();
		file_put_contents( \Hooksmith\Compiler::path( \Hooksmith\Compiler::filename( 77, $hash ) ), $content );
		Runner::run( array( array( 'id' => 77, 'type' => 'css', 'placements' => $this->on( 'hksm_unused' ), 'hash' => $hash ) ) );
		$this->assertSame( 77, $GLOBALS['hksm_seen'] );
		$this->assertNull( Runner::current() );
	}

	public function test_handle_fatal_attributes_snippet_file_without_marker() {
		$id = $this->make_snippet( array( 'code' => "\nadd_filter('hksm_cb', function () { return 1; });", 'placements' => $this->on( 'hksm_t11' ) ) );
		$path = $this->snippet_path( $id );
		$this->assertSame( $id, Runner::handle_fatal( array( 'type' => E_ERROR, 'message' => 'late', 'file' => $path, 'line' => 6 ) ) );
		$row = Store::get( $id );
		$this->assertFalse( $row['enabled'] );
		$this->assertSame( 2, $row['error_line'] );
		$this->assertNotContains( $id, wp_list_pluck( Store::manifest(), 'id' ) );
	}

	public function test_handle_fatal_ignores_unrelated_files_in_other_dirs() {
		$this->assertNull( Runner::handle_fatal( array( 'type' => E_ERROR, 'message' => 'm', 'file' => '/tmp/5-0123456789ab.php', 'line' => 6 ) ) );
	}

	public function test_runtime_fatal_during_restore_is_attributed_not_reported_as_save() {
		$id = $this->make_snippet( array( 'code' => 'echo 1;', 'placements' => $this->on( 'hksm_t12' ) ) );
		$message = '';
		$args    = array();
		Runner::call(
			$id,
			function () use ( &$message, &$args ) {
				$this->set_compiling( array( 'tmp' => '/nonexistent/x.tmp' ) );
				$error   = array( 'type' => E_COMPILE_ERROR, 'message' => 'compile', 'file' => '/nonexistent/x.tmp', 'line' => 9 );
				$message = \Hooksmith\on_fatal_message( '<p>critical</p>', $error );
				$args    = \Hooksmith\on_fatal_args( array( 'response' => 500 ), $error );
			},
			array()
		);
		$this->assertStringContainsString( '#' . $id, $message );
		$this->assertStringNotContainsString( 'could not be saved', $message );
		$this->assertSame( 500, $args['response'] );
		$this->assertFalse( Store::get( $id )['enabled'] );
	}

	public function test_admin_page_detected_without_pagenow() {
		$pagenow = $GLOBALS['pagenow'] ?? null;
		unset( $GLOBALS['pagenow'] );
		set_current_screen( 'dashboard' );
		$script                 = $_SERVER['SCRIPT_NAME'] ?? '';
		$_SERVER['REQUEST_URI'] = '/wp-admin/admin.php?page=hooksmith';
		$_GET['page']           = 'hooksmith';
		try {
			$_SERVER['SCRIPT_NAME'] = '/wp-admin/admin.php';
			$this->assertTrue( Runner::is_own_request() );
			$_SERVER['SCRIPT_NAME'] = '/wp-admin/admin-ajax.php';
			$this->assertFalse( Runner::is_own_request() );
		} finally {
			$_SERVER['SCRIPT_NAME'] = $script;
			$GLOBALS['pagenow']     = $pagenow;
			set_current_screen( 'front' );
		}
	}

	public function test_own_request_respects_post_rest_route_and_anchors_path() {
		$_SERVER['REQUEST_URI'] = '/wp-json/hooksmith/v1/x';
		$_POST['rest_route']    = '/wp/v2/users';
		$this->assertFalse( Runner::is_own_request() );
		$_POST['rest_route'] = '/hooksmith/v1/snippets';
		$this->assertTrue( Runner::is_own_request() );
		unset( $_POST['rest_route'] );
		$_SERVER['REQUEST_URI'] = '/wp-json/wp/v2/templates/theme//wp-json/hooksmith/';
		$this->assertFalse( Runner::is_own_request() );
		$_SERVER['REQUEST_URI'] = '/index.php/wp-json/hooksmith/v1/snippets';
		$this->assertTrue( Runner::is_own_request() );
	}

	public function test_run_adds_zero_queries() {
		global $wpdb;
		for ( $i = 0; $i < 25; $i++ ) {
			$this->make_snippet( array( 'type' => 'css', 'code' => ".c$i{color:red}" ) );
			$this->make_snippet( array( 'code' => 'echo "";', 'placements' => $this->on( 'wp_head' ) ) );
		}
		$manifest = Store::manifest();
		$this->assertCount( 50, $manifest );
		remove_all_actions( 'wp_head' );
		$q = $wpdb->num_queries;
		Runner::run( $manifest );
		$this->capture( fn() => do_action( 'wp_head' ) );
		$this->assertSame( $q, $wpdb->num_queries );
	}
}
