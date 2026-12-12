<?php
/**
 * Step 2: conditions checked when snippets run.
 *
 * @package Hooksmith
 */

use Hooksmith\Conditions;
use Hooksmith\Runner;
use Hooksmith\Store;

class Test_Conditions_Runtime extends HKSM_TestCase {

	private $uri;

	public function set_up() {
		parent::set_up();
		$this->uri = $_SERVER['REQUEST_URI'] ?? null;
		Runner::reset();
	}

	public function tear_down() {
		if ( null === $this->uri ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $this->uri;
		}
		$GLOBALS['current_screen'] = null;
		remove_all_filters( 'wp_doing_ajax' );
		Runner::reset();
		parent::tear_down();
	}

	private static function on( string $hook, string $shortcode = '' ): array {
		return array(
			array(
				'hook'      => $hook,
				'priority'  => 10,
				'shortcode' => $shortcode,
			),
		);
	}

	private static function cond( array $c ): array {
		return array_merge( Conditions::DEFAULTS, $c );
	}

	private function at_uri( string $uri ): void {
		$_SERVER['REQUEST_URI'] = $uri;
		Conditions::reset();
	}

	private function admin_screen(): void {
		require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
		require_once ABSPATH . 'wp-admin/includes/screen.php';
		set_current_screen( 'edit' );
	}

	private function capture( callable $fn ): string {
		ob_start();
		$fn();
		return (string) ob_get_clean();
	}

	private function entry( int $id ): array {
		foreach ( Store::manifest() as $entry ) {
			if ( $entry['id'] === $id ) {
				return $entry;
			}
		}
		$this->fail( "No manifest entry for $id" );
	}

	public function test_C04_manifest_cond_only_when_set() {
		$p     = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$plain = $this->make_snippet( array( 'type' => 'css', 'code' => 'a{}' ) );
		$set   = $this->make_snippet(
			array(
				'type'       => 'css',
				'code'       => 'b{}',
				'conditions' => self::cond(
					array(
						'where' => 'front',
						'who'   => 'in',
						'pages' => array( array( 'id' => $p ), array( 'missing' => array( 'type' => 'page', 'path' => 'x' ) ) ),
						'urls'  => array( '/a' ),
					)
				),
			)
		);
		$this->assertArrayNotHasKey( 'cond', $this->entry( $plain ) );
		$this->assertSame(
			array(
				'w' => 'front',
				'u' => 'in',
				'p' => array( $p ),
				'r' => array( '/a' ),
			),
			$this->entry( $set )['cond']
		);
	}

	public function test_C04b_unchanged_entry_without_conditions() {
		$id = $this->make_snippet( array( 'type' => 'css', 'code' => 'a{}' ) );
		$this->assertSame( array( 'id', 'type', 'placements', 'hash', 'err' ), array_keys( $this->entry( $id ) ) );
		$this->assertNull( Conditions::for_manifest( Conditions::DEFAULTS ) );
	}

	public function test_C05_front_end_and_rest() {
		// The REST API is not admin, so it counts as front end like any site page.
		$this->assertTrue( Conditions::matches( array( 'w' => 'front' ) ) );
		$this->assertFalse( Conditions::matches( array( 'w' => 'admin' ) ) );
		$this->assertTrue( Conditions::matches( null ) );
	}

	public function test_C06_admin() {
		$this->admin_screen();
		$this->assertTrue( Conditions::matches( array( 'w' => 'admin' ) ) );
		$this->assertFalse( Conditions::matches( array( 'w' => 'front' ) ) );
	}

	public function test_C07_ajax_matches_both() {
		$this->admin_screen();
		add_filter( 'wp_doing_ajax', '__return_true' );
		$this->assertTrue( Conditions::matches( array( 'w' => 'admin' ) ) );
		$this->assertTrue( Conditions::matches( array( 'w' => 'front' ) ) );
	}

	public function test_C11_who() {
		wp_set_current_user( self::factory()->user->create() );
		$this->assertTrue( Conditions::matches( array( 'u' => 'in' ) ) );
		$this->assertFalse( Conditions::matches( array( 'u' => 'out' ) ) );
		wp_set_current_user( 0 );
		$this->assertFalse( Conditions::matches( array( 'u' => 'in' ) ) );
		$this->assertTrue( Conditions::matches( array( 'u' => 'out' ) ) );
	}

	public function test_C12_who_waits_for_wordpress() {
		global $wp_actions;
		$saved                          = $wp_actions['set_current_user'] ?? 0;
		$wp_actions['set_current_user'] = 0;
		try {
			$this->assertFalse( Conditions::matches( array( 'u' => 'in' ) ) );
			$this->assertFalse( Conditions::matches( array( 'u' => 'out' ) ) );
			$this->assertSame( 0, did_action( 'set_current_user' ) );
		} finally {
			$wp_actions['set_current_user'] = $saved;
		}
	}

	public function test_C13_runtime_pages() {
		$page  = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$other = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$front = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$blog  = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$cat   = self::factory()->category->create();
		self::factory()->post->create( array( 'post_category' => array( $cat ) ) );
		$c = array( 'p' => array( $page, $front, $blog ) );

		$this->go_to( get_permalink( $page ) );
		$this->assertTrue( Conditions::matches( $c ) );
		$this->go_to( get_permalink( $other ) );
		$this->assertFalse( Conditions::matches( $c ) );
		$this->go_to( get_category_link( $cat ) );
		$this->assertFalse( Conditions::matches( $c ) );

		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $front );
		update_option( 'page_for_posts', $blog );
		$this->go_to( home_url( '/' ) );
		$this->assertTrue( Conditions::matches( $c ) );
		$this->go_to( get_permalink( $blog ) );
		$this->assertTrue( is_home() );
		$this->assertTrue( Conditions::matches( $c ) );
	}

	public function test_C13b_no_page_before_wp_or_in_admin() {
		global $wp_actions;
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->go_to( get_permalink( $page ) );
		$saved            = $wp_actions['wp'];
		$wp_actions['wp'] = 0;
		try {
			$this->assertFalse( Conditions::matches( array( 'p' => array( $page ) ) ) );
		} finally {
			$wp_actions['wp'] = $saved;
		}
		$this->admin_screen();
		$this->assertFalse( Conditions::matches( array( 'p' => array( $page ) ) ) );
	}

	public function test_C17_deleted_page_never_matches() {
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$link = get_permalink( $page );
		wp_delete_post( $page, true );
		$this->go_to( $link );
		$this->assertFalse( Conditions::matches( array( 'p' => array( $page ) ) ) );
	}

	public function test_C18_all_missing_never_matches() {
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$c    = Conditions::for_manifest( self::cond( array( 'pages' => array( array( 'missing' => array( 'type' => 'page', 'path' => 'x' ) ) ) ) ) );
		$this->assertSame( array( 'p' => array() ), $c );
		$this->go_to( get_permalink( $page ) );
		$this->assertFalse( Conditions::matches( $c ) );
	}

	public function test_C23_all_must_match_any_item_enough() {
		$this->at_uri( '/b/' );
		$this->assertTrue( Conditions::matches( array( 'w' => 'front', 'r' => array( '/a', '/b' ) ) ) );
		$this->assertFalse( Conditions::matches( array( 'w' => 'admin', 'r' => array( '/a', '/b' ) ) ) );
		$this->assertFalse( Conditions::matches( array( 'r' => array( '/a' ) ) ) );
		unset( $_SERVER['REQUEST_URI'] );
		Conditions::reset();
		$this->assertFalse( Conditions::matches( array( 'r' => array( '*' ) ) ) );
	}

	public function test_C42_php_filter_value_unchanged() {
		$this->make_snippet( array( 'code' => 'return "changed";', 'placements' => self::on( 'hksm_cf' ), 'conditions' => self::cond( array( 'where' => 'admin' ) ) ) );
		$this->make_snippet( array( 'code' => 'return $args[0] . "+met";', 'placements' => self::on( 'hksm_cf2' ), 'conditions' => self::cond( array( 'where' => 'front' ) ) ) );
		Runner::run( Store::manifest() );
		$this->assertSame( 'orig', apply_filters( 'hksm_cf', 'orig' ) );
		$this->assertSame( 'orig+met', apply_filters( 'hksm_cf2', 'orig' ) );
	}

	public function test_C43_root_with_url_rule() {
		$this->make_snippet( array( 'code' => '$GLOBALS["hksm_c43"] = ( $GLOBALS["hksm_c43"] ?? 0 ) + 1;', 'placements' => self::on( '@root' ), 'conditions' => self::cond( array( 'urls' => array( '/yes' ) ) ) ) );
		$this->at_uri( '/no' );
		Runner::run( Store::manifest() );
		$this->assertArrayNotHasKey( 'hksm_c43', $GLOBALS );
		Runner::reset();
		$this->at_uri( '/yes/' );
		Runner::run( Store::manifest() );
		$this->assertSame( 1, $GLOBALS['hksm_c43'] );
		unset( $GLOBALS['hksm_c43'] );
	}

	public function test_C44_shortcode_empty_when_unmet() {
		$admin = self::cond( array( 'where' => 'admin' ) );
		$this->make_snippet( array( 'code' => 'return "PHP";', 'placements' => self::on( '@shortcode', 'hksm_c44p' ), 'conditions' => $admin ) );
		$this->make_snippet( array( 'type' => 'html', 'code' => '<b>HTML</b>', 'placements' => self::on( '@shortcode', 'hksm_c44h' ), 'conditions' => $admin ) );
		Runner::run( Store::manifest() );
		$this->assertTrue( shortcode_exists( 'hksm_c44p' ) );
		$this->assertTrue( shortcode_exists( 'hksm_c44h' ) );
		$this->assertSame( '', do_shortcode( '[hksm_c44p]' ) );
		$this->assertSame( '', do_shortcode( '[hksm_c44h]' ) );
		$this->admin_screen();
		$this->assertSame( 'PHP', do_shortcode( '[hksm_c44p]' ) );
		$this->assertSame( '<b>HTML</b>', do_shortcode( '[hksm_c44h]' ) );
		remove_shortcode( 'hksm_c44p' );
		remove_shortcode( 'hksm_c44h' );
	}

	public function test_C45_html_hook() {
		$this->make_snippet( array( 'type' => 'html', 'code' => '<i>x</i>', 'placements' => self::on( 'hksm_c45' ), 'conditions' => self::cond( array( 'who' => 'in' ) ) ) );
		Runner::run( Store::manifest() );
		wp_set_current_user( 0 );
		$this->assertSame( '', $this->capture( fn() => do_action( 'hksm_c45' ) ) );
		$this->assertSame( 'v', apply_filters( 'hksm_c45', 'v' ) );
		wp_set_current_user( self::factory()->user->create() );
		$this->assertSame( '<i>x</i>', $this->capture( fn() => do_action( 'hksm_c45' ) ) );
	}

	public function test_C46_css_group_filters() {
		$admin = self::cond( array( 'where' => 'admin' ) );
		$this->make_snippet( array( 'type' => 'css', 'code' => '.a1{}', 'placements' => self::on( 'hksm_c46' ) ) );
		$this->make_snippet( array( 'type' => 'css', 'code' => '.a2{}', 'placements' => self::on( 'hksm_c46' ), 'conditions' => $admin ) );
		$this->make_snippet( array( 'type' => 'js', 'code' => 'var j2;', 'placements' => self::on( 'hksm_c46' ), 'conditions' => $admin ) );
		$this->make_snippet( array( 'type' => 'css', 'code' => '.a3{}', 'placements' => self::on( 'hksm_c46' ) ) );
		Runner::run( Store::manifest() );
		$out = $this->capture( fn() => do_action( 'hksm_c46' ) );
		$this->assertStringNotContainsString( '.a2', $out );
		$this->assertStringNotContainsString( 'j2', $out );
		$this->assertStringNotContainsString( '<script', $out );
		$this->assertGreaterThan( strpos( $out, '.a1' ), strpos( $out, '.a3' ) );
	}

	public function test_C46b_no_empty_tag() {
		$admin = self::cond( array( 'where' => 'admin' ) );
		$this->make_snippet( array( 'type' => 'css', 'code' => '.b1{}', 'placements' => self::on( 'hksm_c46b' ), 'conditions' => $admin ) );
		$this->make_snippet( array( 'type' => 'css', 'code' => '.b2{}', 'placements' => self::on( 'hksm_c46b' ), 'conditions' => $admin ) );
		Runner::run( Store::manifest() );
		$this->assertSame( '', $this->capture( fn() => do_action( 'hksm_c46b' ) ) );
		$this->admin_screen();
		$this->assertStringContainsString( '.b1{}' . "\n" . '.b2{}', $this->capture( fn() => do_action( 'hksm_c46b' ) ) );
	}

	public function test_C47_isolation() {
		$bad  = $this->make_snippet( array( 'type' => 'html', 'code' => '<i>bad</i>', 'placements' => self::on( 'hksm_c47' ) ) );
		$good = $this->make_snippet( array( 'type' => 'html', 'code' => '<i>good</i>', 'placements' => self::on( 'hksm_c47' ) ) );
		$manifest = Store::manifest();
		foreach ( $manifest as $i => $entry ) {
			if ( $entry['id'] === $bad ) {
				$manifest[ $i ]['cond'] = array( 'r' => array( array() ) );
			}
		}
		$this->at_uri( '/x' );
		$raised = array();
		set_error_handler(
			static function ( int $no, string $str ) use ( &$raised ) {
				$raised[] = $str;
				return true;
			}
		);
		try {
			Runner::run( $manifest );
			$out = $this->capture( fn() => do_action( 'hksm_c47' ) );
		} finally {
			restore_error_handler();
		}
		$this->assertSame( array(), $raised );
		$this->assertSame( '<i>good</i>', $out );
		$this->assertSame( "Its conditions couldn't be checked; it didn't run.", Store::get( $bad )['error_message'] );
		$this->assertSame( '', Store::get( $good )['error_message'] );
		$this->assertTrue( Store::get( $bad )['enabled'] );
	}
}
