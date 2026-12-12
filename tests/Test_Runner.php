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

	/**
	 * Make an enabled PHP snippet on a filter hook and return what the filter gives back.
	 */
	private function filtered( string $code, string $hook = 'hksm_test_filter' ) {
		$this->make_snippet( array( 'code' => $code, 'placements' => $this->on( $hook ) ) );
		Runner::run( Store::manifest() );
		return apply_filters( $hook, 'original', 'a2', 'a3' );
	}

	private function table_queries( callable $fn ): int {
		$count = 0;
		$watch = static function ( $query ) use ( &$count ) {
			if ( false !== strpos( (string) $query, Store::table() ) ) {
				++$count;
			}
			return $query;
		};
		add_filter( 'query', $watch );
		$fn();
		remove_filter( 'query', $watch );
		return $count;
	}

	public function test_F01_return_replaces() {
		$this->assertSame( 'changed', $this->filtered( "return 'changed';" ) );
	}

	public function test_F02_the_content_append() {
		// Priority 1: before core's formatting, which then wraps the changed text.
		$this->make_snippet( array( 'code' => "return \$args[0] . '!';", 'placements' => $this->on( 'the_content', 1 ) ) );
		Runner::run( Store::manifest() );
		$this->assertSame( '<p>Hi!</p>', trim( apply_filters( 'the_content', 'Hi' ) ) );
	}

	public function test_F03_return_false_replaces() {
		// Regression (spec 7.1.2): before Phase 2c the return value was dropped and this stayed 'original'.
		$this->assertFalse( $this->filtered( 'return false;' ) );
	}

	public function test_F04_early_exit_blanks_content() {
		// Priority 100: after core's own content filters, so false is what the theme receives.
		$this->make_snippet( array( 'code' => "if ( true ) {\n\treturn false;\n}\nreturn \$args[0];", 'placements' => $this->on( 'the_content', 100 ) ) );
		Runner::run( Store::manifest() );
		$content = apply_filters( 'the_content', 'Hi' );
		$this->assertFalse( $content );
		$this->assertSame( '', $this->capture( static function () use ( $content ) { echo $content; } ) ); // phpcs:ignore
	}

	public function test_F05_comments_open_false() {
		$post = self::factory()->post->create( array( 'comment_status' => 'open' ) );
		$this->assertTrue( comments_open( $post ) );
		$this->make_snippet( array( 'code' => 'return false;', 'placements' => $this->on( 'comments_open' ) ) );
		Runner::run( Store::manifest() );
		$this->assertFalse( comments_open( $post ) );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'replacing_values' )]
	public function test_F06_values_replace( string $code, $expected ) {
		$this->assertSame( $expected, $this->filtered( $code ) );
	}

	public static function replacing_values(): array {
		return array(
			'true'        => array( 'return true;', true ),
			'zero'        => array( 'return 0;', 0 ),
			'empty'       => array( "return '';", '' ),
			'empty array' => array( 'return array();', array() ),
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'unchanged_codes' )]
	public function test_F07_null_leaves_value( string $code ) {
		$this->assertSame( 'original', $this->filtered( $code ) );
	}

	public static function unchanged_codes(): array {
		return array(
			'bare return' => array( 'return;' ),
			'no return'   => array( '$x = 1;' ),
			'null'        => array( 'return null;' ),
		);
	}

	public function test_F08_return_first_arg() {
		$this->assertSame( 'original', $this->filtered( 'return $args[0];' ) );
	}

	public function test_F09_exception_leaves_value_records() {
		$this->assertSame( 'original', $this->filtered( "throw new \\Exception( 'x' );" ) );
		$row = Store::get( (int) Store::manifest()[0]['id'] );
		$this->assertTrue( $row['enabled'] );
		$this->assertSame( 'x', $row['error_message'] );
	}

	public function test_F10_error_switches_off_leaves_value() {
		$this->assertSame( 'original', $this->filtered( 'undefined_function_xyz();' ) );
		$this->assertSame( array(), Store::manifest() );
	}

	public function test_F11_switched_off_not_called_again() {
		$this->filtered( "update_option( 'hksm_f11', (int) get_option( 'hksm_f11' ) + 1 );\nundefined_function_xyz();" );
		$this->assertSame( 'original', apply_filters( 'hksm_test_filter', 'original' ) );
		$this->assertSame( 1, (int) get_option( 'hksm_f11' ) );
	}

	public function test_F12_snippets_chain_by_priority() {
		$this->make_snippet( array( 'code' => "return \$args[0] . 'B';", 'placements' => $this->on( 'hksm_test_filter', 20 ) ) );
		$this->make_snippet( array( 'code' => "return \$args[0] . 'A';", 'placements' => $this->on( 'hksm_test_filter', 10 ) ) );
		Runner::run( Store::manifest() );
		$this->assertSame( 'originalAB', apply_filters( 'hksm_test_filter', 'original' ) );
	}

	public function test_F13_chains_with_plain_callbacks() {
		add_filter(
			'hksm_test_filter',
			static function ( $v ) {
				return $v . 'P';
			},
			20
		);
		$this->assertSame( 'SP', $this->filtered( "return 'S';" ) );
	}

	public function test_F14_all_args_reach_args() {
		$this->assertSame( 'original,a2,a3', $this->filtered( "return implode( ',', \$args );" ) );
	}

	public function test_F15_action_return_ignored() {
		$id = $this->make_snippet( array( 'code' => "return 'x';", 'placements' => $this->on( 'hksm_test_action' ) ) );
		Runner::run( Store::manifest() );
		do_action( 'hksm_test_action' );
		$this->assertSame( '', Store::get( $id )['error_message'] );
	}

	public function test_F16_root_return_ignored() {
		$id = $this->make_snippet( array( 'code' => 'return false;', 'placements' => $this->on( '@root' ) ) );
		Runner::run( Store::manifest() );
		$row = Store::get( $id );
		$this->assertTrue( $row['enabled'] );
		$this->assertSame( '', $row['error_message'] );
	}

	public function test_F17_two_hooks_same_snippet() {
		$this->make_snippet( array( 'code' => "return 'changed';", 'placements' => array_merge( $this->on( 'hksm_test_filter' ), $this->on( 'hksm_test_filter_2' ) ) ) );
		Runner::run( Store::manifest() );
		$this->assertSame( 'changed', apply_filters( 'hksm_test_filter', 'original' ) );
		$this->assertSame( 'changed', apply_filters( 'hksm_test_filter_2', 'original' ) );
	}

	public function test_N11_repeat_exception_no_query() {
		$this->filtered( "throw new \\Exception( 'x' );" );
		remove_all_filters( 'hksm_test_filter' );
		Runner::reset();
		Runner::run( Store::manifest() );
		$this->assertSame( 0, $this->table_queries( fn() => apply_filters( 'hksm_test_filter', 'original' ) ) );
	}

	/**
	 * Run code with a handler below Hooksmith's that swallows errors, so PHPUnit doesn't report the warnings the
	 * tests trigger on purpose. Returns how many errors reached that handler.
	 */
	private function quietly( callable $fn, int $level = E_ALL ): int {
		$seen = 0;
		$old  = error_reporting( $level ); // The test environment's default (245) leaves warnings out.
		set_error_handler(
			static function () use ( &$seen ) {
				++$seen;
				return true;
			}
		);
		try {
			$fn();
		} finally {
			restore_error_handler();
			error_reporting( $old );
		}
		return $seen;
	}

	private function top_handler() {
		$top = set_error_handler( static fn() => false );
		restore_error_handler();
		return $top;
	}

	private function warn_on( string $code, string $hook = 'hksm_tw' ): int {
		$id = $this->make_snippet( array( 'code' => $code, 'placements' => $this->on( $hook ) ) );
		Runner::run( Store::manifest() );
		$this->quietly( fn() => do_action( $hook ) );
		return $id;
	}

	public function test_N01_warning_recorded_snippet_on() {
		$id  = $this->warn_on( '$x = $undefined;' );
		$row = Store::get( $id );
		$this->assertSame( 'Warning: Undefined variable $undefined', $row['error_message'] );
		$this->assertSame( 1, $row['error_line'] );
		$this->assertTrue( $row['enabled'] );
	}

	public function test_N02_only_first_warning() {
		$id = $this->warn_on( "\$a = \$u1;\n\$b = \$u2;" );
		$this->assertSame( 'Warning: Undefined variable $u1', Store::get( $id )['error_message'] );
	}

	public function test_N03_same_warning_next_request_no_query() {
		$this->warn_on( '$x = $undefined;' );
		remove_all_actions( 'hksm_tw' );
		Runner::reset();
		Runner::run( Store::manifest() );
		$this->assertSame( 0, $this->table_queries( fn() => $this->quietly( fn() => do_action( 'hksm_tw' ) ) ) );
	}

	public function test_N04_changed_warning_recorded() {
		$id = $this->make_snippet( array( 'code' => '$x = $undefined;', 'placements' => $this->on( 'hksm_tw' ) ) );
		Store::record_error( $id, 'Warning: old', 1, false );
		Runner::run( Store::manifest() );
		$this->quietly( fn() => do_action( 'hksm_tw' ) );
		$this->assertSame( 'Warning: Undefined variable $undefined', Store::get( $id )['error_message'] );
		$this->assertSame( Store::error_hash( 'Warning: Undefined variable $undefined', 1 ), Store::manifest()[0]['err'] );
	}

	public function test_N05_at_operator_ignored() {
		$id = $this->warn_on( "\$arr = array();\n\$v = @\$arr['missing'];" );
		$this->assertSame( '', Store::get( $id )['error_message'] );
	}

	public function test_N06_error_reporting_zero_ignored() {
		$id  = $this->make_snippet( array( 'code' => '$x = $undefined;', 'placements' => $this->on( 'hksm_tw' ) ) );
		Runner::run( Store::manifest() );
		$this->quietly( fn() => do_action( 'hksm_tw' ), 0 );
		$this->assertSame( '', Store::get( $id )['error_message'] );
	}

	public function test_N07_user_deprecation_traced_to_snippet() {
		$id  = $this->warn_on( "\$a = 1;\nhksm_test_user_deprecated();" );
		$row = Store::get( $id );
		$this->assertSame( 'Deprecated: Old thing', $row['error_message'] );
		$this->assertSame( 2, $row['error_line'] );
	}

	public function test_N08_other_code_not_blamed() {
		add_filter(
			'hksm_x',
			static function () {
				return $undefined_in_test; // phpcs:ignore
			}
		);
		$id = $this->warn_on( "apply_filters( 'hksm_x', 1 );" );
		$this->assertSame( '', Store::get( $id )['error_message'] );
	}

	public function test_N09_previous_handler_still_called() {
		$this->make_snippet( array( 'code' => '$x = $undefined;', 'placements' => $this->on( 'hksm_tw' ) ) );
		Runner::run( Store::manifest() );
		$this->assertSame( 1, $this->quietly( fn() => do_action( 'hksm_tw' ) ) );
	}

	public function test_N12_fatal_after_warning_replaces() {
		$id  = $this->warn_on( "\$x = \$u;\nundefined_function_xyz();" );
		$row = Store::get( $id );
		$this->assertFalse( $row['enabled'] );
		$this->assertStringContainsString( 'undefined_function_xyz', $row['error_message'] );
	}

	public function test_N13_handler_stack_restored() {
		$before = $this->top_handler();
		$this->make_snippet( array( 'code' => "throw new \\Exception( 'x' );", 'placements' => $this->on( 'hksm_tw' ) ) );
		Runner::run( Store::manifest() );
		do_action( 'hksm_tw' );
		$this->assertSame( $before, $this->top_handler() );
	}

	public function test_N14_root_warning_recorded() {
		$id = $this->make_snippet( array( 'code' => '$x = $u;', 'placements' => $this->on( '@root' ) ) );
		$this->quietly( fn() => Runner::run( Store::manifest() ) );
		$this->assertSame( 'Warning: Undefined variable $u', Store::get( $id )['error_message'] );
	}

	public function test_N15_snippet_handler_survives() {
		$GLOBALS['hksm_test_logged'] = 0;
		$id = $this->make_snippet( array( 'code' => "set_error_handler( 'hksm_test_logger' );", 'placements' => $this->on( 'hksm_tw' ) ) );
		Runner::run( Store::manifest() );
		do_action( 'hksm_tw' );
		$old = error_reporting( E_ALL );
		try {
			$this->assertSame( 'hksm_test_logger', $this->top_handler() );
			trigger_error( 'outside', E_USER_WARNING ); // phpcs:ignore
			$this->assertSame( 1, $GLOBALS['hksm_test_logged'] );
			$this->assertSame( '', Store::get( $id )['error_message'] );
		} finally {
			error_reporting( $old );
			restore_error_handler(); // The snippet's logger.
			if ( 'hksm_test_logger' !== $this->top_handler() && $this->top_handler() instanceof Closure ) {
				restore_error_handler(); // Hooksmith's handler, left below it and now inactive.
			}
		}
	}

	/**
	 * Make an enabled PHP snippet on a shortcode.
	 */
	private function sc( string $code, string $tag = 't' ): int {
		$id = $this->make_snippet( array( 'code' => $code, 'placements' => $this->on( '@shortcode', 10, $tag ) ) );
		Runner::run( Store::manifest() );
		return $id;
	}

	public function test_S04_exact_wordpress_values() {
		// Whatever WordPress passes a plain shortcode callback (7.2: an empty array and '' for "[r]"; older: '' and null).
		add_shortcode(
			'r',
			static function ( ...$a ) {
				return var_export( $a, true ); // phpcs:ignore
			}
		);
		$this->sc( 'return var_export( array( $atts, $content, $tag ), true );', 'r2' );
		foreach ( array( '', ' a="1"' ) as $attr ) {
			foreach ( array( "[r$attr]", "[r$attr]x[/r]" ) as $text ) {
				$expected = str_replace( "'r'", "'r2'", do_shortcode( $text ) );
				$this->assertSame( $expected, do_shortcode( str_replace( array( '[r', '[/r]' ), array( '[r2', '[/r2]' ), $text ) ) );
			}
		}
	}

	public function test_S05_atts_content_tag() {
		$this->sc( "return \$atts['a'] . \$content . \$tag;" );
		$this->assertSame( '1xt', do_shortcode( '[t a="1"]x[/t]' ) );
	}

	public function test_S06_shortcode_atts_accepts_empty() {
		$this->sc( "\$a = shortcode_atts( array( 'a' => 'd' ), \$atts );\nreturn \$a['a'];" );
		$this->assertSame( 'd', do_shortcode( '[t]' ) );
	}

	public function test_S07_echo_then_return() {
		$this->sc( "echo 'E';\nreturn 'R';" );
		$this->assertSame( 'ER', do_shortcode( '[t]' ) );
	}

	public function test_S08_echo_only() {
		$this->sc( "echo 'E';" );
		$this->assertSame( 'E', do_shortcode( '[t]' ) );
	}

	public function test_S09_scalars_and_stringable() {
		$this->sc( 'return 5;', 'i' );
		$this->sc( 'return 1.5;', 'f' );
		$this->sc( "return new \\Hksm_Test_Stringable();", 's' );
		$this->assertSame( '5|1.5|str', do_shortcode( '[i]|[f]|[s]' ) );
	}

	public function test_S10_bools_and_null_add_nothing() {
		$this->sc( "echo 'E';\nreturn true;", 'a' );
		$this->sc( "echo 'E';\nreturn false;", 'b' );
		$this->sc( "echo 'E';\nreturn null;", 'c' );
		$this->assertSame( 'E|E|E', do_shortcode( '[a]|[b]|[c]' ) );
	}

	public function test_S11_array_return_warns() {
		$id = $this->sc( 'return array( 1 );' );
		$this->assertSame( '', do_shortcode( '[t]' ) );
		$row = Store::get( $id );
		$this->assertSame( 'Shortcode [t] returned an array; only text is shown.', $row['error_message'] );
		$this->assertTrue( $row['enabled'] );
	}

	public function test_S11b_object_return_warns() {
		$id = $this->sc( 'return new \\stdClass();' );
		$this->assertSame( '', do_shortcode( '[t]' ) );
		$this->assertSame( 'Shortcode [t] returned an object; only text is shown.', Store::get( $id )['error_message'] );
	}

	public function test_S12_args_still_work() {
		$this->sc( "return \$args[0]['a'] . \$args[1];" );
		$this->assertSame( '1x', do_shortcode( '[t a="1"]x[/t]' ) );
	}

	public function test_S13_throw_keeps_echo() {
		$id = $this->sc( "echo 'E';\nthrow new \\Exception( 'x' );" );
		$this->assertSame( 'E', do_shortcode( '[t]' ) );
		$this->assertTrue( Store::get( $id )['enabled'] );
	}

	public function test_S14_atts_undefined_on_hooks() {
		$id = $this->warn_on( 'echo $atts;' );
		$this->assertSame( 'Warning: Undefined variable $atts', Store::get( $id )['error_message'] );
	}

	public function test_S15_flag_not_leaking_into_hooks() {
		$this->make_snippet( array( 'code' => "return isset( \$atts ) ? 'leak' : 'clean';", 'placements' => $this->on( 'hksm_s15' ) ) );
		$this->sc( "return apply_filters( 'hksm_s15', 'v' );" );
		$this->assertSame( 'clean', do_shortcode( '[t]' ) );
	}

	public function test_S16_flag_reset_after_nested_shortcode() {
		$this->make_snippet( array( 'code' => "echo do_shortcode( '[t]' );\nreturn \\Hooksmith\\Runner::in_shortcode() ? 'in' : 'out';", 'placements' => $this->on( 'hksm_s16' ) ) );
		$this->sc( 'return $tag;' );
		$result = null;
		$this->assertSame( 't', $this->capture( function () use ( &$result ) { $result = apply_filters( 'hksm_s16', 'x' ); } ) ); // phpcs:ignore
		$this->assertSame( 'out', $result );
		$this->assertFalse( Runner::in_shortcode() );
	}

	public function test_S17_html_shortcode_unchanged() {
		$this->make_snippet( array( 'type' => 'html', 'code' => '<b>hi</b>', 'placements' => $this->on( '@shortcode', 10, 'h' ) ) );
		Runner::run( Store::manifest() );
		$this->assertSame( '<b>hi</b>', do_shortcode( '[h]' ) );
	}

	public function test_S18_nested_shortcode_snippets() {
		$this->sc( "echo '<';\necho do_shortcode( \$content );\necho \$tag . '>';", 'outer' );
		$this->sc( "return \$atts['a'] . \$tag;", 'inner' );
		$this->assertSame( '<2innerouter>', do_shortcode( '[outer][inner a="2"][/outer]' ) );
	}

	public function test_K01_safe_mode_with_2c_rows() {
		$GLOBALS['hksm_u_ran'] = array();
		$this->make_2a_fixture();
		\Hooksmith\maybe_upgrade();
		Runner::reset();
		$handler = $this->top_handler();
		$writes  = 0;
		$watch   = static function ( $name ) use ( &$writes ) {
			$writes += 'active_plugins' === $name ? 1 : 0;
		};
		add_action( 'updated_option', $watch );
		$_GET['hksm_safe_mode'] = get_option( 'hksm_safe_mode_key' );
		try {
			Runner::boot();
			$this->assertStringContainsString( 'Hello', (string) apply_filters( 'the_content', 'Hello' ) ); // The return-false snippet didn't run.
			$this->assertSame( '[hksm_u_sc]', do_shortcode( '[hksm_u_sc]' ) );
		} finally {
			unset( $_GET['hksm_safe_mode'] );
			remove_action( 'updated_option', $watch );
		}
		$this->assertSame( array(), $GLOBALS['hksm_u_ran'] );
		$this->assertSame( $handler, $this->top_handler() );
		$this->assertSame( 0, $writes );
		unset( $GLOBALS['hksm_u_ran'] );
	}

	public function test_K02_tampered_file_restored_in_format_2() {
		$id   = $this->make_snippet( array( 'code' => 'echo "fine";', 'placements' => $this->on( 'hksm_k2' ) ) );
		$path = $this->snippet_path( $id );
		file_put_contents( $path, str_replace( 'echo "fine";', 'echo "PWNED";', file_get_contents( $path ) ) );
		Runner::run( Store::manifest() );
		$this->assertSame( 'fine', $this->capture( fn() => do_action( 'hksm_k2' ) ) );
		$this->assertStringContainsString( 'Runner::in_shortcode()', (string) file_get_contents( $path ) );
		$this->assertSame( Store::get( $id )['file_hash'], hash_file( 'sha256', $path ) );
	}

	public function test_K03_filter_type_error_switched_off() {
		$id = $this->make_snippet( array( 'code' => 'return strlen( array() );', 'placements' => $this->on( 'hksm_k3' ) ) );
		Runner::run( Store::manifest() );
		$this->assertSame( 'v', apply_filters( 'hksm_k3', 'v' ) );
		$row = Store::get( $id );
		$this->assertFalse( $row['enabled'] );
		$this->assertStringContainsString( 'strlen()', $row['error_message'] );
	}

	public function test_K04_fatal_in_shortcode_attributed() {
		$id = $this->make_snippet(
			array(
				'code'       => "\$GLOBALS['hksm_k4'] = \\Hooksmith\\Runner::handle_fatal( array( 'type' => E_ERROR, 'message' => 'Call to undefined function nope()', 'file' => __FILE__, 'line' => __LINE__ ) );",
				'placements' => $this->on( '@shortcode', 10, 'hksm_k4' ),
			)
		);
		Runner::run( Store::manifest() );
		do_shortcode( '[hksm_k4]' );
		$this->assertSame( $id, $GLOBALS['hksm_k4'] );
		$row = Store::get( $id );
		$this->assertFalse( $row['enabled'] );
		$this->assertSame( 1, $row['error_line'] );
		$this->assertSame( 'Call to undefined function nope()', $row['error_message'] );
		unset( $GLOBALS['hksm_k4'] );
	}

	public function test_N16_passes_errors_on_unchanged() {
		$seen = array();
		set_error_handler( // A site handler that returns nothing, so PHP treats every error as handled.
			static function ( $errno ) use ( &$seen ) {
				$seen[] = $errno;
			}
		);
		try {
			$this->make_snippet( array( 'code' => "\$GLOBALS['hksm_n16'] = set_error_handler( 'is_null' );\nrestore_error_handler();", 'placements' => $this->on( 'hksm_n16' ) ) );
			Runner::run( Store::manifest() );
			do_action( 'hksm_n16' );
			$hooksmith = $GLOBALS['hksm_n16'];
			$this->assertInstanceOf( Closure::class, $hooksmith );
			$this->assertNull( $hooksmith( E_WARNING, 'w', __FILE__, 1 ) );
			$this->assertNull( $hooksmith( E_USER_ERROR, 'e', __FILE__, 1 ) );
			$this->assertSame( array( E_WARNING, E_USER_ERROR ), $seen );
		} finally {
			restore_error_handler();
			unset( $GLOBALS['hksm_n16'] );
		}
	}

	public function test_V05_restore_without_tokenizer_keeps_snippet_on() {
		$id = $this->make_snippet( array( 'code' => 'echo "ran";', 'placements' => $this->on( 'hksm_tv5' ) ) );
		unlink( $this->snippet_path( $id ) );
		$prop = new ReflectionProperty( \Hooksmith\Compiler::class, 'tokenizer' );
		$prop->setValue( null, false );
		try {
			Runner::run( Store::manifest() );
		} finally {
			$prop->setValue( null, null );
		}
		$row = Store::get( $id );
		$this->assertTrue( $row['enabled'] );
		$this->assertNotSame( '', $row['error_message'] );
		$this->assertContains( $id, wp_list_pluck( Store::manifest(), 'id' ) );

		Runner::reset();
		Runner::run( Store::manifest() );
		$this->assertFileExists( $this->snippet_path( $id ) );
		$this->assertSame( 'ran', $this->capture( fn() => do_action( 'hksm_tv5' ) ) );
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

	public function test_declarations_survive_a_hook_firing_twice() {
		$id = $this->make_snippet(
			array(
				'code'       => "function hksm_t_twice() { return 'f'; }\nclass Hksm_T_Twice { const V = 'c'; }\necho hksm_t_twice() . Hksm_T_Twice::V;",
				'placements' => array_merge( $this->on( 'hksm_t2c' ), $this->on( 'hksm_t2d' ) ),
			)
		);
		Runner::run( Store::manifest() );
		$this->assertSame( 'fcfcfc', $this->capture( fn() => do_action( 'hksm_t2c' ) . do_action( 'hksm_t2c' ) . do_action( 'hksm_t2d' ) ) );
		$this->assertTrue( Store::get( $id )['enabled'] );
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
			// A write failure clears once the folder is writable again, so the snippet stays on.
			$this->assertTrue( Store::get( $id )['enabled'] );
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

	private function fatal_message_as( int $user_id ): string {
		wp_set_current_user( $user_id );
		$id = $this->make_snippet( array( 'code' => 'echo 1;', 'placements' => $this->on( 'hksm_t10b' ) ) );
		Runner::run( Store::manifest() );
		$message = '';
		Runner::call(
			$id,
			function () use ( &$message ) {
				$message = \Hooksmith\on_fatal_message( '<p>critical</p>', array( 'type' => E_ERROR, 'message' => 'm', 'file' => 'x', 'line' => 1 ) );
			},
			array()
		);
		return $message;
	}

	public function test_fatal_message_shows_safe_mode_link_to_admins() {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		$this->assertStringContainsString( 'href="' . esc_url( Runner::safe_mode_url() ) . '"', $this->fatal_message_as( $admin ) );
	}

	public function test_fatal_message_hides_safe_mode_link_from_other_users() {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->assertStringNotContainsString( get_option( 'hksm_safe_mode_key' ), $this->fatal_message_as( $editor ) );
		$this->assertStringNotContainsString( get_option( 'hksm_safe_mode_key' ), $this->fatal_message_as( 0 ) );
	}

	public function test_missing_manifest_is_rebuilt() {
		$id = $this->make_snippet( array( 'code' => 'echo 1;' ) );
		delete_option( 'hksm_manifest' );
		$this->assertSame( array( $id ), array_column( Store::manifest(), 'id' ) );
		$this->assertIsArray( get_option( 'hksm_manifest' ) );
	}

	public function test_damaged_manifest_is_rebuilt() {
		$id = $this->make_snippet( array( 'code' => 'echo 1;' ) );
		update_option( 'hksm_manifest', 'garbage' );
		$this->assertSame( array( $id ), array_column( Store::manifest(), 'id' ) );
	}

	public function test_snippet_that_cannot_be_restored_is_switched_off() {
		$id = $this->make_snippet( array( 'code' => 'echo "x";', 'placements' => $this->on( 'hksm_t7b' ) ) );
		unlink( $this->snippet_path( $id ) );
		// Code the compiler now rejects, as after a PHP upgrade or a database edit.
		Store::update( $id, array( 'code' => 'echo "x"' . "\n" . 'echo "y";' ) );
		Runner::run( Store::manifest() );
		$this->assertSame( '', $this->capture( fn() => do_action( 'hksm_t7b' ) ) );
		$row = Store::get( $id );
		$this->assertFalse( $row['enabled'] );
		$this->assertNotEmpty( $row['error_message'] );
		$this->assertNotContains( $id, array_column( Store::manifest(), 'id' ) );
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
		$trace = "Uncaught Error: m in /tmp/x.php:2\nStack trace:\n#0 /tmp/5-0123456789ab.php(3): f()\n#1 {main}\n  thrown";
		$this->assertNull( Runner::handle_fatal( array( 'type' => E_ERROR, 'message' => $trace, 'file' => '/tmp/x.php', 'line' => 2 ) ) );
	}

	public function test_handle_fatal_reads_frames_only_from_an_uncaught_throwable() {
		$id    = $this->make_snippet( array( 'code' => 'echo 1;', 'placements' => $this->on( 'hksm_t15' ) ) );
		$fake  = "Bad input\n#0 " . $this->snippet_path( $id ) . '(3): f()'; // Free text, such as a trigger_error() message.
		$error = array(
			'type'    => E_USER_ERROR,
			'message' => $fake,
			'file'    => '/tmp/x.php',
			'line'    => 2,
		);
		$this->assertNull( Runner::handle_fatal( $error ) );
		$this->assertTrue( Store::get( $id )['enabled'] );
	}

	public function test_fatal_notice_is_only_added_to_html_pages() {
		$this->assertTrue( Runner::prints_html() );

		add_filter( 'wp_doing_ajax', '__return_true' );
		$this->assertFalse( Runner::prints_html(), 'Ajax' );
		remove_filter( 'wp_doing_ajax', '__return_true' );

		add_filter( 'wp_doing_cron', '__return_true' );
		$this->assertFalse( Runner::prints_html(), 'Cron' );
		remove_filter( 'wp_doing_cron', '__return_true' );

		$_SERVER['HTTP_ACCEPT'] = 'application/json';
		try {
			$this->assertFalse( Runner::prints_html(), 'JSON' );
		} finally {
			unset( $_SERVER['HTTP_ACCEPT'] );
		}
		$this->assertTrue( Runner::prints_html() );
	}

	public function test_fatal_notice_follows_the_response_content_type() {
		$this->assertTrue( Runner::prints_html( array() ), 'No content type set: PHP sends text/html.' );
		$this->assertTrue( Runner::prints_html( array( 'X-Powered-By: PHP', 'Content-Type: text/html; charset=UTF-8' ) ) );
		$this->assertTrue( Runner::prints_html( array( 'content-type:TEXT/HTML' ) ) );
		$this->assertFalse( Runner::prints_html( array( 'X-Powered-By: PHP', 'Content-type: text/xml;charset=UTF-8' ) ), 'PHP spells it "Content-type".' );
		$this->assertFalse( Runner::prints_html( array( 'Content-Type: application/rss+xml; charset=UTF-8' ) ), 'Feed' );
		$this->assertFalse( Runner::prints_html( array( 'Content-Type: application/pdf' ) ), 'File download' );
		$this->assertFalse( Runner::prints_html( array( 'Content-Type: text/plain' ) ) );
		$this->assertTrue( Runner::prints_html( array( 'X-Content-Type-Options: nosniff' ) ), 'Only the Content-Type header counts.' );

		add_filter( 'wp_doing_ajax', '__return_true' );
		try {
			$this->assertFalse( Runner::prints_html( array( 'Content-Type: text/html' ) ), 'Ajax wins over an HTML content type.' );
		} finally {
			remove_filter( 'wp_doing_ajax', '__return_true' );
		}
	}

	/**
	 * Throws from outside any snippet file, like a core function given a bad argument.
	 */
	public static function boom(): void {
		throw new \TypeError( 'boom' );
	}

	public function test_handle_fatal_finds_the_snippet_in_the_stack_trace() {
		$id = $this->make_snippet(
			array(
				'code'       => "\n\nadd_action( 'hksm_t14_late', function () { Test_Runner::boom(); } );",
				'placements' => $this->on( '@root' ),
			)
		);
		Runner::run( Store::manifest() );
		$error = null;
		try {
			do_action( 'hksm_t14_late' ); // The snippet already returned: nothing marks it as running.
		} catch ( \TypeError $e ) {
			$error = array(
				'type'    => E_ERROR,
				'message' => 'Uncaught ' . $e, // What PHP reports for an uncaught throwable.
				'file'    => $e->getFile(),
				'line'    => $e->getLine(),
			);
		}
		$this->assertNotNull( $error );
		$this->assertSame( $id, Runner::handle_fatal( $error ) );
		$row = Store::get( $id );
		$this->assertFalse( $row['enabled'] );
		$this->assertSame( 3, $row['error_line'] );
	}

	public function test_stale_manifest_is_repaired_without_rewriting_the_file() {
		$id    = $this->make_snippet( array( 'code' => 'echo "old";', 'placements' => $this->on( 'hksm_t12' ) ) );
		$stale = Store::manifest();
		$new   = \Hooksmith\Compiler::compile( $id, 'php', 'echo "new";' );
		Store::update(
			$id,
			array(
				'code'      => 'echo "new";',
				'file_hash' => $new['hash'],
			)
		);
		Store::rebuild_manifest();
		\Hooksmith\Compiler::remove( $id, $stale[0]['hash'] );
		update_option( 'hksm_manifest', $stale, true ); // Written by a request that read the table before the save.
		$path = $this->snippet_path( $id );
		touch( $path, time() - 100 );
		clearstatcache();
		$mtime = filemtime( $path );

		Runner::run( Store::manifest() );

		$this->assertSame( 'new', $this->capture( fn() => do_action( 'hksm_t12' ) ) );
		$this->assertSame( $new['hash'], Store::manifest()[0]['hash'] );
		clearstatcache();
		$this->assertSame( $mtime, filemtime( $path ) );
		$this->assertFalse( get_option( 'hksm_restored' ), 'Nothing was changed outside Hooksmith.' );
	}

	public function test_stale_manifest_entry_for_a_disabled_or_deleted_snippet_is_dropped() {
		$off   = $this->make_snippet( array( 'code' => 'echo "off";', 'placements' => $this->on( 'hksm_t13' ) ) );
		$gone  = $this->make_snippet( array( 'code' => 'echo "gone";', 'placements' => $this->on( 'hksm_t13' ) ) );
		$stale = Store::manifest();
		unlink( $this->snippet_path( $off ) );
		unlink( $this->snippet_path( $gone ) );
		Store::update( $off, array( 'enabled' => false ) );
		Store::delete( $gone );
		update_option( 'hksm_manifest', $stale, true );

		Runner::run( Store::manifest() );

		$this->assertSame( '', $this->capture( fn() => do_action( 'hksm_t13' ) ) );
		$this->assertSame( array(), Store::manifest() );
		$this->assertFileDoesNotExist( $this->snippet_path( $off ) );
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
		$this->assertSame( $manifest, Store::manifest() ); // A healthy manifest is read from the autoloaded options.
		Runner::run( $manifest );
		$this->capture( fn() => do_action( 'wp_head' ) );
		$this->assertSame( $q, $wpdb->num_queries );
	}
}

/**
 * Raises a user deprecation from outside any snippet file (stands in for WordPress's _deprecated_function()).
 */
function hksm_test_user_deprecated(): void {
	trigger_error( 'Old thing', E_USER_DEPRECATED ); // phpcs:ignore
}

/**
 * An error handler a snippet installs and means to keep.
 */
function hksm_test_logger(): bool {
	++$GLOBALS['hksm_test_logged'];
	return true;
}

/**
 * A Stringable value a shortcode snippet can return.
 */
class Hksm_Test_Stringable {
	public function __toString(): string {
		return 'str';
	}
}
