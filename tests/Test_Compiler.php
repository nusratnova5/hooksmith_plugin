<?php
/**
 * Compiler tests.
 *
 * @package Hooksmith
 */

use Hooksmith\Compiler;

class Test_Compiler extends HKSM_TestCase {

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
}
