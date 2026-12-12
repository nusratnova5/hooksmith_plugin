<?php
/**
 * Phase 2c: upgrade from format 1 and review notes (§7.12, §7.13.1).
 *
 * @package Hooksmith
 */

use Hooksmith\Compiler;
use Hooksmith\Review;
use Hooksmith\Runner;
use Hooksmith\Store;

class Test_Review extends HKSM_TestCase {

	public function set_up() {
		parent::set_up();
		$GLOBALS['hksm_u_ran'] = array();
	}

	public function tear_down() {
		unset( $GLOBALS['hksm_u_ran'] );
		parent::tear_down();
	}

	private function editor_save( int $id ): WP_REST_Response {
		$row = Store::get( $id );
		return $this->rest(
			'PUT',
			"/snippets/$id",
			array(
				'type'       => $row['type'],
				'code'       => $row['code'],
				'placements' => $row['placements'],
				'enabled'    => $row['enabled'],
			)
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'returns_cases' )]
	public function test_U07_returns_value_scan( string $code, bool $expected ) {
		$this->assertSame( $expected, Compiler::returns_value( $code ) );
	}

	public static function returns_cases(): array {
		return array(
			'false'            => array( 'return false;', true ),
			'variable'         => array( 'return $x;', true ),
			'zero'             => array( 'return 0;', true ),
			'inside if'        => array( "if (1) { return 'a'; }", true ),
			'after html'       => array( "?><p>x</p><?php return 'a';", true ),
			'bare'             => array( 'return;', false ),
			'null'             => array( 'return null;', false ),
			'NULL spaced'      => array( 'RETURN NULL ;', false ),
			'in function'      => array( 'function hksm_u7() { return 1; }', false ),
			'in closure'       => array( '$f = function () use ( $x ) { return 1; };', false ),
			'in method'        => array( 'class Hksm_U7 { function b() { return 1; } }', false ),
			'in anon class'    => array( '$o = new class() { function b() { return 1; } };', false ),
			'arrow fn'         => array( '$f = fn() => 1;', false ),
			'none'             => array( 'echo 1;', false ),
			'comment'          => array( '// return 1;', false ),
			'string with {$x}' => array( '$s = "{$x}"; function hksm_u7b() { return 1; }', false ),
		);
	}

	public function test_U01_recompiles_every_file() {
		$ids = $this->make_2a_fixture();
		\Hooksmith\maybe_upgrade();
		$this->assertSame( '2', get_option( 'hksm_compiler_version' ) );
		foreach ( $ids as $key => $id ) {
			$row  = Store::get( $id );
			$file = Compiler::path( Compiler::filename( $id, (string) $row['file_hash'] ) );
			$this->assertFileExists( $file, $key );
			$this->assertSame( $row['file_hash'], hash_file( 'sha256', $file ), $key );
			if ( 'php' === $row['type'] ) {
				$this->assertStringContainsString( 'in_shortcode()', (string) file_get_contents( $file ), $key );
			}
		}
	}

	public function test_U02_nothing_switched_off_or_changed() {
		$ids    = $this->make_2a_fixture();
		$before = array_map( array( Store::class, 'get' ), $ids );
		\Hooksmith\maybe_upgrade();
		foreach ( $ids as $key => $id ) {
			$row = Store::get( $id );
			$this->assertSame( $before[ $key ]['enabled'], $row['enabled'], $key );
			$this->assertSame( $before[ $key ]['code'], $row['code'], $key );
			$this->assertSame( $before[ $key ]['placements'], $row['placements'], $key );
		}
	}

	public function test_U03_review_reasons() {
		$ids = $this->make_2a_fixture();
		\Hooksmith\maybe_upgrade();
		$expected = array(
			'css_init'     => array( 'output_hook' ),
			'wrapped'      => array( 'wrapper' ),
			'js_twice'     => array( 'duplicate' ),
			'return_false' => array( 'returns_value' ),
			'sc_return'    => array( 'returns_value' ),
			'php_init'     => array(),
			'root'         => array( 'root_earlier' ),
			'gallery'      => array(),
			'css_init_off' => array( 'output_hook' ),
		);
		foreach ( $expected as $key => $reasons ) {
			$this->assertSame( $reasons, Review::get( $ids[ $key ] ), $key );
		}
		$this->assertArrayNotHasKey( $ids['php_init'], get_option( 'hksm_review' ) );
		$this->assertFalse( wp_load_alloptions()['hksm_review'] ?? false, 'hksm_review is not autoloaded' );
	}

	public function test_U04_list_review_includes_live_clash() {
		$ids = $this->make_2a_fixture();
		\Hooksmith\maybe_upgrade();
		$this->login_admin();
		$review = wp_list_pluck( $this->rest( 'GET', '/snippets' )->get_data(), 'review', 'id' );
		$this->assertSame( array( 'shortcode_clash' ), $review[ $ids['gallery'] ] );
		$this->assertSame( array( 'output_hook' ), $review[ $ids['css_init'] ] );
		$this->assertSame( array( 'returns_value' ), $review[ $ids['sc_return'] ] );
	}

	public function test_U05_front_end_after_upgrade() {
		$ids = $this->make_2a_fixture();
		\Hooksmith\maybe_upgrade();
		Runner::run( Store::manifest() );
		$this->assertContains( 'root', $GLOBALS['hksm_u_ran'] );
		$this->assertSame( '', (string) apply_filters( 'the_content', 'Hello' ) );
		$this->assertContains( 'return_false', $GLOBALS['hksm_u_ran'] );
		$this->assertSame( 'sc-out', do_shortcode( '[hksm_u_sc]' ) );
		foreach ( $ids as $key => $id ) {
			$row = Store::get( $id );
			$this->assertSame( '', $row['error_message'], $key );
			$this->assertSame( 'css_init_off' !== $key, $row['enabled'], $key );
		}
	}

	public function test_U06_editor_saves_after_upgrade() {
		$ids = $this->make_2a_fixture();
		\Hooksmith\maybe_upgrade();
		$this->login_admin();

		$this->assertSame( 'hksm_output_hook', $this->editor_save( $ids['css_init'] )->get_data()['code'] );
		$this->assertSame( array( 'output_hook' ), Review::get( $ids['css_init'] ) );
		$this->assertSame( 'hksm_shortcode_exists', $this->editor_save( $ids['gallery'] )->get_data()['code'] );

		$this->assertSame( 200, $this->editor_save( $ids['css_init_off'] )->get_status() );
		$this->assertSame( array( 'output_hook' ), Review::get( $ids['css_init_off'] ) );

		$this->assertSame( array( 'wrapper_removed' ), $this->editor_save( $ids['wrapped'] )->get_data()['notices'] );
		$this->assertSame( 'a{}', Store::get( $ids['wrapped'] )['code'] );
		$this->assertSame( array( 'placements_merged' ), $this->editor_save( $ids['js_twice'] )->get_data()['notices'] );
		$this->assertCount( 1, Store::get( $ids['js_twice'] )['placements'] );

		foreach ( array( 'return_false', 'sc_return', 'php_init', 'root' ) as $key ) {
			$response = $this->editor_save( $ids[ $key ] );
			$this->assertSame( 200, $response->get_status(), $key );
			$this->assertSame( array(), $response->get_data()['review'], $key );
		}
		foreach ( array( 'wrapped', 'js_twice', 'return_false', 'sc_return', 'php_init', 'root' ) as $key ) {
			$this->assertSame( array(), Review::get( $ids[ $key ] ), $key );
		}
	}

	public function test_U08_second_upgrade_no_rebuild() {
		$ids = $this->make_2a_fixture();
		\Hooksmith\maybe_upgrade();
		$review = get_option( 'hksm_review' );
		Store::update( $ids['php_init'], array( 'placements' => array( array( 'hook' => '@root', 'priority' => 10, 'shortcode' => '' ) ) ) );
		\Hooksmith\setup_site();
		$this->assertSame( $review, get_option( 'hksm_review' ) );
	}

	public function test_U09_rejected_code_keeps_old_file() {
		$ids = $this->make_2a_fixture();
		$old = Store::get( $ids['php_init'] )['file_hash'];
		Store::update( $ids['php_init'], array( 'code' => 'echo (;' ) );
		\Hooksmith\maybe_upgrade();
		$this->assertSame( $old, Store::get( $ids['php_init'] )['file_hash'] );
		Runner::run( Store::manifest() );
		do_action( 'init' );
		$this->assertContains( 'php_init', $GLOBALS['hksm_u_ran'] );
	}

	public function test_U10_multisite_per_site_upgrade() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$this->make_2a_fixture();
		$blog = self::factory()->blog->create();
		switch_to_blog( $blog );
		\Hooksmith\setup_site();
		$this->make_2a_fixture();
		restore_current_blog();

		\Hooksmith\maybe_upgrade();
		$this->assertSame( '2', get_option( 'hksm_compiler_version' ) );
		$this->assertNotEmpty( get_option( 'hksm_review' ) );

		switch_to_blog( $blog );
		$this->assertSame( '1', get_option( 'hksm_compiler_version' ) );
		$this->assertFalse( get_option( 'hksm_review' ) );
		\Hooksmith\maybe_upgrade();
		$this->assertSame( '2', get_option( 'hksm_compiler_version' ) );
		$this->assertNotEmpty( get_option( 'hksm_review' ) );
		restore_current_blog();
	}

	public function test_U11_delete_forgets() {
		$ids = $this->make_2a_fixture();
		\Hooksmith\maybe_upgrade();
		$this->login_admin();
		$this->rest( 'DELETE', '/snippets/' . $ids['root'] );
		$this->assertArrayNotHasKey( $ids['root'], get_option( 'hksm_review' ) );
	}

	public function test_U11b_option_deleted_when_empty() {
		$id = $this->make_snippet( array( 'code' => 'return 1;', 'placements' => array( array( 'hook' => 'hksm_x', 'priority' => 10, 'shortcode' => '' ) ) ) );
		update_option( 'hksm_compiler_version', '1', true );
		\Hooksmith\maybe_upgrade();
		$this->assertSame( array( 'returns_value' ), Review::get( $id ) );
		Review::forget( $id );
		$this->assertFalse( get_option( 'hksm_review' ) );
	}

	public function test_U12_bulk_delete_cleans_options() {
		$a = $this->make_snippet( array( 'code' => 'echo 1;' ) );
		$b = $this->make_snippet( array( 'code' => 'echo 2;' ) );
		$c = $this->make_snippet( array( 'code' => 'echo 3;' ) );
		update_option( 'hksm_review', array( $a => array( 'root_earlier' ), $c => array( 'returns_value' ) ), false );
		Store::set_disabled_ids( array( $b, $c ) );
		$this->login_admin();
		$this->rest( 'POST', '/snippets/bulk', array( 'ids' => array( $a, $b ), 'action' => 'delete' ) );
		$this->assertSame( array( $c => array( 'returns_value' ) ), get_option( 'hksm_review' ) );
		$this->assertSame( array( $c ), Store::disabled_ids() );
	}

	public function test_C07_live_clash_note() {
		$gallery = $this->make_snippet( array( 'type' => 'html', 'code' => '<b>g</b>', 'placements' => array( array( 'hook' => '@shortcode', 'priority' => 10, 'shortcode' => 'gallery' ) ) ) );
		$free    = $this->make_snippet( array( 'type' => 'html', 'code' => '<b>f</b>', 'placements' => array( array( 'hook' => '@shortcode', 'priority' => 10, 'shortcode' => 'hksm_c7_free' ) ) ) );
		$off     = $this->make_snippet( array( 'type' => 'html', 'code' => '<b>o</b>', 'enabled' => false, 'placements' => array( array( 'hook' => '@shortcode', 'priority' => 10, 'shortcode' => 'gallery' ) ) ) );
		$this->login_admin();
		$review = wp_list_pluck( $this->rest( 'GET', '/snippets' )->get_data(), 'review', 'id' );
		$this->assertSame( array( 'shortcode_clash' ), $review[ $gallery ] );
		$this->assertSame( array(), $review[ $free ] );
		$this->assertSame( array(), $review[ $off ] );
	}

	public function test_R01_review_on_list_and_get() {
		$id = $this->make_snippet( array( 'code' => 'echo 1;' ) );
		$this->login_admin();
		foreach ( $this->rest( 'GET', '/snippets' )->get_data() as $item ) {
			$this->assertIsArray( $item['review'] );
		}
		$this->assertSame( array(), $this->rest( 'GET', "/snippets/$id" )->get_data()['review'] );
	}
}
