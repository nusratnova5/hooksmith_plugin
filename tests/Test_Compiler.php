<?php
/**
 * Compiler tests.
 *
 * @package Hooksmith
 */

use Hooksmith\Compiler;

class Test_Compiler extends HKSM_TestCase {

	public function tear_down() {
		$prop = new ReflectionProperty( Compiler::class, 'tokenizer' );
		$prop->setValue( null, null );
		parent::tear_down();
	}

	public function test_V04_build_without_tokenizer() {
		$prop = new ReflectionProperty( Compiler::class, 'tokenizer' );
		$prop->setValue( null, false );
		$r = Compiler::build( 'php', 'echo 1;' );
		$this->assertWPError( $r );
		$this->assertSame( 'hksm_missing_extension', $r->get_error_code() );
		$this->assertSame( 500, $r->get_error_data()['status'] );
		$this->assertIsString( Compiler::build( 'css', 'a{}' ) );
	}

	public function test_S01_opening_line_and_line_mapping() {
		$lines = explode( "\n", Compiler::build( 'php', "echo 1;\necho 2;" ) );
		$this->assertStringContainsString( 'if ( \\Hooksmith\\Runner::in_shortcode() ) { [ $atts, $content, $tag ] = $args + array( \'\', null, \'\' ); }', $lines[3] );
		$this->assertSame( 'echo 1;', $lines[ Compiler::HEADER_LINES ] );
		$this->assertSame( 4, Compiler::HEADER_LINES );
		$error = Compiler::check( 'php', "echo 1;\necho 2;\nsyntax error(" );
		$this->assertWPError( $error );
		$this->assertSame( 3, $error->get_error_data()['line'] );
	}

	public function test_S02_guarded_declaration_same_line() {
		$lines = explode( "\n", Compiler::build( 'php', "function hksm_s02() {}\necho 1;" ) );
		$this->assertStringContainsString( '$hksm_declared', $lines[3] );
		$this->assertStringContainsString( 'in_shortcode()', $lines[3] );
		$this->assertIsArray( Compiler::compile( 902, 'php', "function hksm_s02() {}\necho 1;" ) );
	}

	public function test_S03_version_is_2() {
		$this->assertSame( '2', Compiler::VERSION );
	}

	public function test_ensure_dir_secures_storage() {
		$this->assertTrue( Compiler::ensure_dir() );
		$dir = Compiler::dir();
		$this->assertFileExists( $dir . '/index.php' );
		$this->assertStringContainsString( 'Require all denied', file_get_contents( $dir . '/.htaccess' ) );
		$this->assertStringContainsString( 'Deny from all', file_get_contents( $dir . '/.htaccess' ) );
	}

	public function test_php_file_is_closure_and_inert() {
		$result = Compiler::compile( 1, 'php', 'throw new Error("x");' );
		$this->assertIsArray( $result );
		$fn = include Compiler::path( $result['file'] );
		$this->assertInstanceOf( Closure::class, $fn );
		$lines = file( Compiler::path( $result['file'] ) );
		$this->assertSame( "<?php\n", $lines[0] );
		$this->assertStringContainsString( "defined( 'ABSPATH' )", $lines[2] );
		$this->assertStringStartsWith( 'return static function', $lines[3] );
		$this->assertSame( "throw new Error(\"x\");\n", $lines[ Compiler::HEADER_LINES ] );
	}

	public function test_hash_matches_file_and_name() {
		$result = Compiler::compile( 1, 'php', 'echo 1;' );
		$this->assertSame( hash_file( 'sha256', Compiler::path( $result['file'] ) ), $result['hash'] );
		$this->assertSame( '1-' . substr( $result['hash'], 0, 12 ) . '.php', $result['file'] );
	}

	public function test_syntax_error_returns_editor_line() {
		$result = Compiler::compile( 2, 'php', "\$a = 1;\n\$b = ;" );
		$this->assertWPError( $result );
		$this->assertSame( 'hksm_syntax_error', $result->get_error_code() );
		$this->assertSame( 2, $result->get_error_data()['line'] );
		$this->assertSame( 422, $result->get_error_data()['status'] );
		$this->assertSame( array(), glob( Compiler::dir() . '/2-*' ) );
	}

	public function test_syntax_error_line_after_open_tag_and_blank_lines() {
		$result = Compiler::compile( 2, 'php', "\n<?php\n\$a = 1;\n\$b = ;" );
		$this->assertSame( 4, $result->get_error_data()['line'] );
	}

	public function test_unsupported_statements() {
		foreach ( array( 'namespace Foo;', 'use Foo\Bar;', 'declare(strict_types=1);', "<?php\n\nuse Foo\\Bar;" ) as $i => $code ) {
			$result = Compiler::compile( 3, 'php', $code );
			$this->assertWPError( $result, $code );
			$this->assertSame( 'hksm_unsupported_statement', $result->get_error_code(), $code );
			$this->assertSame( 3 === $i ? 3 : 1, $result->get_error_data()['line'], $code );
			$this->assertSame( 422, $result->get_error_data()['status'] );
		}
	}

	public function test_closure_use_and_nested_use_are_allowed() {
		$this->assertIsArray( Compiler::compile( 4, 'php', '$x=1; $f = function() use ($x) { return $x; };' ) );
		$this->assertIsArray( Compiler::compile( 4, 'php', 'if ( ! trait_exists( "HKSM_T" ) ) { trait HKSM_T {} } class HKSM_C_Use { use HKSM_T; }' ) );
		$this->assertIsArray( Compiler::compile( 4, 'php', '$s = "{$x}"; $f = function() use ($s) {};' ) );
	}

	public function test_php_edges_compile_and_run() {
		$code   = "\xEF\xBB\xBF  <?php echo 'a'; ?>B<?php echo 'c'; ?>\n<p>D</p>";
		$result = Compiler::compile( 5, 'php', $code );
		$this->assertIsArray( $result );
		$fn = include Compiler::path( $result['file'] );
		ob_start();
		$fn();
		// PHP swallows the single newline right after a close tag, exactly as when the code runs natively.
		$this->assertSame( 'aBc<p>D</p>', ob_get_clean() );
	}

	public function test_php_ending_in_html_keeps_trailing_newline() {
		$result = Compiler::compile( 5, 'php', "echo 1; ?>\n\n<b>x</b>\n" );
		$fn     = include Compiler::path( $result['file'] );
		ob_start();
		$fn();
		$this->assertSame( "1\n<b>x</b>\n", ob_get_clean() );
	}

	public function test_top_level_declarations_are_guarded_on_the_same_lines() {
		$code     = "function hksm_g_a( \$c ) {\n\treturn \$c;\n}\nadd_filter( 'x', 'hksm_g_a' );";
		$expected = "return static function ( ...\$args ) { static \$hksm_declared = array(); if ( \\Hooksmith\\Runner::in_shortcode() ) { [ \$atts, \$content, \$tag ] = \$args + array( '', null, '' ); }\n"
			. "{ if ( ! isset( \$hksm_declared[0] ) ) { \$hksm_declared[0] = true; function hksm_g_a( \$c ) {\n\treturn \$c;\n} } }\nadd_filter( 'x', 'hksm_g_a' );\n};\n";
		$this->assertStringEndsWith( $expected, Compiler::build( 'php', $code ) );
	}

	/**
	 * Sites recompile their snippets only when Compiler::VERSION changes. If this fails, the compiled output
	 * changed: bump Compiler::VERSION and record the new hash under it (keep the old entries).
	 */
	public function test_compiled_output_is_pinned_to_the_compiler_version() {
		$hashes  = array(
			'1' => '56a3664289190234f00d15f7a12b49c013ebd89db2317c674c9f3ef1855da911',
			'2' => 'afaf0693ab169e14c351da21ec6e87bc2c7f1575de933942a4bc74783f14b9b2',
		);
		$samples = array(
			array( 'php', "<?php\n#[\\AllowDynamicProperties]\nfinal class Hksm_V_A {}\nfunction hksm_v_b( \$a ) { return \$a; }\nif ( \$args ) function hksm_v_c() {} else { echo 1; }\necho hksm_v_b( 2 );\n?>\n<p>html</p>" ),
			array( 'php', 'echo 1;' ),
			array( 'css', 'body { color: red; } </style>' ),
			array( 'js', "console.log( 'x' ); </script>" ),
			array( 'html', '<p>[x]</p>' ),
		);
		$out = '';
		foreach ( $samples as $sample ) {
			$out .= Compiler::build( $sample[0], $sample[1] ) . "\0";
		}
		$this->assertArrayHasKey( Compiler::VERSION, $hashes, 'Record the output hash for the new Compiler::VERSION.' );
		$this->assertSame( $hashes[ Compiler::VERSION ], hash( 'sha256', $out ), 'The compiled output changed: bump Compiler::VERSION so every site recompiles.' );
		$this->assertCount( 1, array_keys( $hashes, hash( 'sha256', $out ), true ), 'A new output needs a new version, not an old one reused.' );
	}

	public function test_guard_after_a_braceless_if_keeps_the_else_with_the_users_if() {
		$code   = "if ( \$args[0] ) function hksm_g_dangle() {} else { echo 'else'; }";
		$result = Compiler::compile( 41, 'php', $code );
		$this->assertIsArray( $result );
		$snippet = include Compiler::path( $result['file'] );
		ob_start();
		$snippet( false );
		$this->assertSame( 'else', ob_get_clean(), 'The else branch runs when the condition is false.' );
		ob_start();
		$snippet( true );
		$snippet( true );
		$this->assertSame( '', ob_get_clean(), 'The else branch never runs when the condition is true.' );
	}

	public function test_alternative_syntax_else_around_a_declaration_compiles() {
		$this->assertTrue( Compiler::check( 'php', "if ( \$args ):\n\tfunction hksm_g_alt_a() {}\nelse:\n\tfunction hksm_g_alt_b() {}\nendif;" ) );
	}

	public function test_hksm_declared_variable_is_reserved() {
		$result = Compiler::check( 'php', "echo 1;\nstatic \$hksm_declared = array();" );
		$this->assertWPError( $result );
		$this->assertSame( 'hksm_reserved_variable', $result->get_error_code() );
		$this->assertSame( 2, $result->get_error_data()['line'] );
	}

	public function test_declaration_guard_starts_before_modifiers_and_attributes() {
		$built = Compiler::build( 'php', "/** Doc. */\nfinal class Hksm_G_B {}\nabstract class Hksm_G_C {}\ninterface Hksm_G_I {}\ntrait Hksm_G_T {}\nfunction &hksm_g_ref() { static \$v; return \$v; }" );
		$this->assertStringContainsString( '$hksm_declared[0] = true; final class Hksm_G_B {} }', $built );
		$this->assertStringContainsString( '$hksm_declared[1] = true; abstract class Hksm_G_C {} }', $built );
		$this->assertStringContainsString( '$hksm_declared[2] = true; interface Hksm_G_I {} }', $built );
		$this->assertStringContainsString( '$hksm_declared[3] = true; trait Hksm_G_T {} }', $built );
		$this->assertStringContainsString( '$hksm_declared[4] = true; function &hksm_g_ref()', $built );
		if ( PHP_VERSION_ID >= 80100 ) {
			$built = Compiler::build( 'php', "#[\\Attribute]\nreadonly class Hksm_G_D {}\nenum Hksm_G_E: string { case A = 'a'; }" );
			$this->assertStringContainsString( '$hksm_declared[0] = true; #[\\Attribute]', $built );
			$this->assertStringContainsString( '$hksm_declared[1] = true; enum Hksm_G_E', $built );
			$this->assertIsArray( Compiler::compile( 7, 'php', "#[\\Attribute]\nreadonly class Hksm_G_D {}\nenum Hksm_G_E: string { case A = 'a'; }" ) );
		}
	}

	public function test_code_without_named_declarations_is_unchanged() {
		$code = "\$f = function ( \$a ) { return \$a; };\n\$g = static function () {};\n\$h = fn() => 1;\n\$o = new class() {};\n\$n = stdClass::class;\nif ( ! function_exists( 'hksm_g_n' ) ) { function hksm_g_n() {} }\n?><p>class Foo {}</p>";
		$built = Compiler::build( 'php', $code );
		$this->assertStringNotContainsString( 'hksm_declared', $built );
		$this->assertStringContainsString( "return static function ( ...\$args ) { if ( \\Hooksmith\\Runner::in_shortcode() ) { [ \$atts, \$content, \$tag ] = \$args + array( '', null, '' ); }\n" . $code . '<?php', $built );
	}

	public function test_non_php_roundtrip_is_exact() {
		$s = "a'b\\c ?> </style> </script> 🚀\n\$x {\$y} \0 end";
		foreach ( array( 'css', 'js', 'html' ) as $type ) {
			$result = Compiler::compile( 6, $type, $s );
			$this->assertIsArray( $result );
			$this->assertSame( $s, include Compiler::path( $result['file'] ), $type );
		}
	}

	public function test_unwritable_dir_returns_write_failed() {
		$this->skip_if_root();
		Compiler::ensure_dir();
		chmod( Compiler::dir(), 0555 );
		try {
			$result = Compiler::compile( 7, 'css', 'a{}' );
			$this->assertWPError( $result );
			$this->assertSame( 'hksm_write_failed', $result->get_error_code() );
			$this->assertSame( 500, $result->get_error_data()['status'] );
		} finally {
			chmod( Compiler::dir(), 0755 );
		}
	}

	public function test_concurrent_compiles_of_one_snippet_do_not_share_a_temp_file() {
		Compiler::ensure_dir();
		$hash = hash( 'sha256', Compiler::build( 'php', 'echo 1;' ) );
		$busy = Compiler::path( Compiler::filename( 9, $hash ) ) . '.tmp';
		mkdir( $busy ); // Stands in for another request's temp file at the shared name.
		try {
			$result = Compiler::compile( 9, 'php', 'echo 1;' );
			$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
			$this->assertSame( $hash, hash_file( 'sha256', Compiler::path( $result['file'] ) ) );
			$this->assertSame( array( $busy ), glob( Compiler::dir() . '/*.tmp' ), 'No temp file of its own is left behind.' );
		} finally {
			rmdir( $busy );
		}
	}

	public function test_compile_sweeps_old_temp_files_but_not_fresh_ones() {
		Compiler::ensure_dir();
		$old   = Compiler::path( '3-0123456789ab.php.0a0b0c0d0e0f.tmp' );
		$check = Compiler::path( 'check-abcdefghijkl.php.tmp' );
		$fresh = Compiler::path( '3-0123456789ab.php.a0b0c0d0e0f0.tmp' );
		foreach ( array( $old, $check, $fresh ) as $file ) {
			file_put_contents( $file, '<?php' );
		}
		touch( $old, time() - Compiler::TEMP_TTL - 60 );
		touch( $check, time() - Compiler::TEMP_TTL - 60 );

		$this->assertIsArray( Compiler::compile( 3, 'php', 'echo 1;' ) );

		$this->assertFileDoesNotExist( $old );
		$this->assertFileDoesNotExist( $check );
		$this->assertFileExists( $fresh, 'A temp file another request may be checking right now is kept.' );
	}

	public function test_remove_deletes_file() {
		$result = Compiler::compile( 8, 'php', 'echo 1;' );
		$this->assertFileExists( Compiler::path( $result['file'] ) );
		Compiler::remove( 8, $result['hash'] );
		$this->assertFileDoesNotExist( Compiler::path( $result['file'] ) );
	}

	public function test_editor_line() {
		$this->assertSame( 1, Compiler::editor_line( 2 ) );
		$this->assertSame( 3, Compiler::editor_line( 7 ) );
	}

	public function test_fatal_error_only_while_compiling() {
		$this->assertNull( Compiler::fatal_error( array( 'message' => 'm', 'line' => 9, 'file' => 'x', 'type' => E_COMPILE_ERROR ) ) );
	}

	public function test_fatal_error_while_compiling_has_editor_line_and_removes_tmp() {
		Compiler::ensure_dir();
		$tmp = Compiler::dir() . '/9-abc.php.tmp';
		file_put_contents( $tmp, 'x' );
		$prop = new ReflectionProperty( Compiler::class, 'compiling' );
		$prop->setValue( null, array( 'tmp' => $tmp ) );
		try {
			$error = Compiler::fatal_error( array( 'message' => "'break' not in the 'loop' or 'switch' context", 'line' => 6, 'file' => $tmp, 'type' => E_COMPILE_ERROR ) );
			$this->assertWPError( $error );
			$this->assertSame( 'hksm_syntax_error', $error->get_error_code() );
			$this->assertSame( 422, $error->get_error_data()['status'] );
			$this->assertSame( 2, $error->get_error_data()['line'] );
			$this->assertFileDoesNotExist( $tmp );
		} finally {
			$prop->setValue( null, null );
		}
	}

	public function test_check_validates_without_writing_a_snippet_file() {
		$this->assertTrue( Compiler::check( 'php', 'echo 1;' ) );
		$this->assertSame( 'hksm_syntax_error', Compiler::check( 'php', 'echo ;' )->get_error_code() );
		$this->assertSame( array( Compiler::dir() . '/index.php' ), glob( Compiler::dir() . '/*' ) );
	}

	public function test_unclosed_brace_points_at_the_open_brace() {
		$result = Compiler::compile( 4, 'php', "echo 1;\necho 2;\nif ( true ) {\n\techo 3;\necho 4;" );
		$this->assertWPError( $result );
		$this->assertSame( 'hksm_syntax_error', $result->get_error_code() );
		$this->assertSame( 3, $result->get_error_data()['line'] );
		$this->assertStringContainsString( 'line 3', $result->get_error_message() );
	}

	public function test_unmatched_closing_brace_is_rejected() {
		$result = Compiler::compile( 4, 'php', "echo 1;\n}\necho 2;" );
		$this->assertWPError( $result );
		$this->assertSame( 2, $result->get_error_data()['line'] );
	}

	public function test_braces_inside_strings_and_html_are_not_counted() {
		$code = "\$a = 'x';\necho \"{\$a} }\";\necho '{';\n?>\n<p>{ not php }</p>\n<?php echo <<<EOT\n{\$a} {\nEOT;\n";
		$this->assertIsArray( Compiler::compile( 4, 'php', $code ) );
	}

	public function test_line_inside_php_message_is_mapped_to_the_editor() {
		$result = Compiler::compile( 4, 'php', "echo 1;\nstrlen(\n" );
		$this->assertWPError( $result );
		$this->assertSame( 2, $result->get_error_data()['line'] );
		$this->assertStringContainsString( 'on line 2', $result->get_error_message() );
	}

	public function test_name_declared_twice_in_one_snippet_is_rejected() {
		$result = Compiler::compile( 5, 'php', "function hksm_t_twice() {}\n\nfunction HKSM_T_TWICE() {}" );
		$this->assertWPError( $result );
		$this->assertSame( 'hksm_redeclare', $result->get_error_code() );
		$this->assertSame( 3, $result->get_error_data()['line'] );
		$this->assertSame( 422, $result->get_error_data()['status'] );
	}

	public function test_same_name_for_function_and_class_or_in_branches_is_allowed() {
		$this->assertIsArray( Compiler::compile( 5, 'php', "function hksm_t_both() {}\nclass Hksm_T_Both {}" ) );
		$this->assertIsArray( Compiler::compile( 5, 'php', 'if ( 1 ) { function hksm_t_branch() {} } else { function hksm_t_branch() {} }' ) );
	}

	public function test_check_names_rejects_names_that_already_exist() {
		$result = Compiler::check_names( 'php', "<?php\n\nfunction get_bloginfo() {}" );
		$this->assertWPError( $result );
		$this->assertSame( 'hksm_redeclare', $result->get_error_code() );
		$this->assertSame( 3, $result->get_error_data()['line'] );
		$this->assertStringContainsString( 'get_bloginfo', $result->get_error_message() );

		$this->assertWPError( Compiler::check_names( 'php', 'final class WP_Query {}' ) );
		$this->assertWPError( Compiler::check_names( 'php', 'interface ArrayAccess {}' ) );
	}

	public function test_check_names_accepts_braceless_alternative_and_early_return_guards() {
		$guards = array(
			'braceless if' => "if ( ! function_exists( 'get_bloginfo' ) ) function get_bloginfo() {}",
			'else'         => "if ( function_exists( 'get_bloginfo' ) ) echo 1;\nelse function get_bloginfo() {}",
			'attribute'    => "if ( ! class_exists( 'WP_Query' ) ) #[\\AllowDynamicProperties] class WP_Query {}",
			'alt syntax'   => "if ( ! function_exists( 'get_bloginfo' ) ):\n\t\$a = 1;\n\tfunction get_bloginfo() {}\nendif;",
			'early return' => "if ( function_exists( 'get_bloginfo' ) ) return;\nfunction get_bloginfo() {}",
			'return block' => "if ( function_exists( 'get_bloginfo' ) ) {\n\treturn;\n}\nfunction get_bloginfo() {}",
			// A method without a body must not make the next "{" look like a function body.
			'after iface'  => "interface Hksm_T_RI { function m(); }\nif ( function_exists( 'get_bloginfo' ) ) { return; }\nfunction get_bloginfo() {}",
		);
		foreach ( $guards as $label => $code ) {
			$this->assertTrue( Compiler::check_names( 'php', $code ), $label );
			$this->assertTrue( Compiler::check( 'php', $code ), $label );
		}
		$branches = "if ( \$args ) function hksm_t_br() {} else function hksm_t_br() {}";
		$this->assertIsArray( Compiler::compile( 5, 'php', $branches ), 'One name in two brace-less branches is not a duplicate.' );
	}

	public function test_check_names_still_rejects_unguarded_names_next_to_guards() {
		$this->assertWPError( Compiler::check_names( 'php', "if ( \$a ):\n\techo 1;\nendif;\nfunction get_bloginfo() {}" ), 'A closed alternative block guards nothing after it.' );
		$this->assertWPError( Compiler::check_names( 'php', "\$f = function () { return 1; };\nfunction get_bloginfo() {}" ), 'A return inside a closure is not the snippet returning.' );
		$this->assertWPError( Compiler::check_names( 'php', "class Hksm_T_R { function m() { return 1; } }\nfunction get_bloginfo() {}" ), 'A return inside a method is not the snippet returning.' );
	}

	public function test_early_return_guards_only_the_names_its_condition_checks() {
		$guarded = array(
			'or chain'       => "if ( function_exists( 'hksm_t_other' ) || function_exists( 'get_bloginfo' ) ) return;\nfunction get_bloginfo() {}",
			'qualified'      => "if ( \\function_exists( \"get_bloginfo\" ) ) {\n\tdo_action( 'x' );\n\treturn;\n}\nfunction get_bloginfo() {}",
			'class autoload' => "if ( class_exists( '\\WP_Query', false ) ) return;\nclass WP_Query {}",
		);
		foreach ( $guarded as $label => $code ) {
			$this->assertTrue( Compiler::check_names( 'php', $code ), $label );
		}

		$unguarded = array(
			'unrelated'     => "if ( is_admin() ) return;\nfunction get_bloginfo() {}",
			'unrelated blk' => "if ( is_admin() ) {\n\treturn;\n}\nfunction get_bloginfo() {}",
			'other name'    => "if ( function_exists( 'hksm_t_other' ) ) return;\nfunction get_bloginfo() {}",
			'negated'       => "if ( ! function_exists( 'get_bloginfo' ) ) return;\nfunction get_bloginfo() {}",
			'and'           => "if ( function_exists( 'get_bloginfo' ) && is_admin() ) return;\nfunction get_bloginfo() {}",
			'other kind'    => "if ( class_exists( 'get_bloginfo' ) ) return;\nfunction get_bloginfo() {}",
			'nested if'     => "if ( function_exists( 'get_bloginfo' ) ) {\n\tif ( is_admin() ) return;\n}\nfunction get_bloginfo() {}",
			'not if body'   => "if ( function_exists( 'get_bloginfo' ) ) echo 1;\nreturn;\nfunction get_bloginfo() {}",
			'unrelated alt' => "if ( is_admin() ): return; endif;\nfunction get_bloginfo() {}",
		);
		foreach ( $unguarded as $label => $code ) {
			$this->assertWPError( Compiler::check_names( 'php', $code ), $label );
		}

		$twice = Compiler::compile( 5, 'php', "if ( is_admin() ) return;\nfunction hksm_t_twice_r() {}\nfunction hksm_t_twice_r() {}" );
		$this->assertWPError( $twice, 'An unrelated return does not hide a duplicate.' );
		$this->assertSame( 'hksm_redeclare', $twice->get_error_code() );
	}

	public function test_check_names_allows_guarded_new_and_non_php_code() {
		$this->assertTrue( Compiler::check_names( 'php', "if ( ! function_exists( 'get_bloginfo' ) ) { function get_bloginfo() {} }" ) );
		$this->assertTrue( Compiler::check_names( 'php', "function hksm_t_unique() {}\nclass Hksm_T_Unique {}\n\$f = function () {};" ) );
		$this->assertTrue( Compiler::check_names( 'css', 'function get_bloginfo() {}' ) );
	}

	private static function other( string $code, string $title = 'Other' ): array {
		return array(
			array(
				'id'    => 99,
				'title' => $title,
				'code'  => $code,
			),
		);
	}

	public function test_check_names_rejects_a_name_another_snippet_declares() {
		$result = Compiler::check_names( 'php', "\$a = 1;\nfunction HKSM_T_Shared() {}", self::other( 'function hksm_t_shared() {}', 'Helpers' ) );
		$this->assertWPError( $result );
		$this->assertSame( 'hksm_redeclare', $result->get_error_code() );
		$this->assertSame( 2, $result->get_error_data()['line'] );
		$this->assertStringContainsString( '"Helpers"', $result->get_error_message() );

		$this->assertWPError( Compiler::check_names( 'php', 'interface Hksm_T_Shared_I {}', self::other( 'trait hksm_t_shared_i {}' ) ) );
		$untitled = Compiler::check_names( 'php', 'function hksm_t_shared() {}', self::other( 'function hksm_t_shared() {}', '' ) );
		$this->assertStringContainsString( '"#99"', $untitled->get_error_message() );
	}

	public function test_check_names_guarded_on_one_side_only_still_clashes() {
		$guarded = "if ( ! function_exists( 'hksm_t_g' ) ) {\n\tfunction hksm_t_g() {}\n}";
		$result  = Compiler::check_names( 'php', $guarded, self::other( 'function hksm_t_g() {}' ) );
		$this->assertWPError( $result );
		$this->assertSame( 2, $result->get_error_data()['line'] );
		$this->assertWPError( Compiler::check_names( 'php', 'function hksm_t_g() {}', self::other( $guarded ) ) );
	}

	public function test_check_names_allows_guarded_on_both_sides() {
		$guarded = "if ( ! function_exists( 'hksm_t_g' ) ) { function hksm_t_g() {} }\nif ( ! class_exists( 'Hksm_T_G' ) ) { class Hksm_T_G {} }";
		$this->assertTrue( Compiler::check_names( 'php', $guarded, self::other( $guarded ) ) );
	}

	public function test_check_names_ignores_methods_and_unrelated_kinds() {
		$others = self::other( "class Hksm_T_Box {\n\tpublic function hksm_t_m() {}\n}\n\$o = new class() { function hksm_t_anon() {} };\ninterface Hksm_T_If { function hksm_t_abs(); }" );
		$this->assertTrue( Compiler::check_names( 'php', "function hksm_t_m() {}\nfunction hksm_t_anon() {}\nfunction hksm_t_abs() {}\nfunction hksm_t_box() {}", $others ) );
	}

	public function test_check_names_counts_functions_declared_inside_functions_and_methods() {
		$others = self::other( "class Hksm_T_Outer { function m() { function hksm_t_inner() {} } }\nfunction hksm_t_wrap() { function hksm_t_inner2() {} }" );
		$this->assertWPError( Compiler::check_names( 'php', 'function hksm_t_inner() {}', $others ) );
		$this->assertWPError( Compiler::check_names( 'php', 'function hksm_t_inner2() {}', $others ) );
	}

	public function test_check_names_skips_other_snippets_that_do_not_compile() {
		$this->assertTrue( Compiler::check_names( 'php', 'function hksm_t_s() {}', self::other( "function hksm_t_s() {}\nnamespace X;" ) ) );
	}
}
