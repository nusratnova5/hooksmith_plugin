<?php
/**
 * Step 2: URL rules and request paths.
 *
 * @package Hooksmith
 */

use Hooksmith\Conditions;

class Test_Conditions_Urls extends HKSM_TestCase {

	private $uri;

	public function set_up() {
		parent::set_up();
		$this->uri = $_SERVER['REQUEST_URI'] ?? null;
		Conditions::reset();
	}

	public function tear_down() {
		if ( null === $this->uri ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $this->uri;
		}
		$GLOBALS['current_screen'] = null;
		Conditions::reset();
		parent::tear_down();
	}

	private static function rule( string $rule ): string {
		$out = Conditions::normalize_rule( $rule );
		if ( is_wp_error( $out ) ) {
			throw new \RuntimeException( $out->get_error_message() );
		}
		return $out;
	}

	private static function hits( string $rule, string $uri ): bool {
		$path = Conditions::normalize_path( $uri, '' );
		return null !== $path && Conditions::rule_matches( self::rule( $rule ), $path );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'rule_table' )]
	public function test_C30_rule_table( string $rule, string $path, bool $match ) {
		$this->assertSame( $match, self::hits( $rule, $path ), "$rule vs $path" );
	}

	public static function rule_table(): array {
		$rows = array();
		$add  = static function ( string $rule, array $yes, array $no ) use ( &$rows ) {
			foreach ( $yes as $p ) {
				$rows[ "$rule ~ $p" ] = array( $rule, $p, true );
			}
			foreach ( $no as $p ) {
				$rows[ "$rule !~ $p" ] = array( $rule, $p, false );
			}
		};
		$add( '/shop', array( '/shop', '/shop/' ), array( '/shop/cart', '/shopping' ) );
		$add( '/shop/*', array( '/shop', '/shop/cart', '/shop/a/b' ), array( '/shopping' ) );
		$add( '/shop*', array( '/shop', '/shopping', '/shop/cart' ), array( '/about/shop' ) );
		$add( '*/feed', array( '/feed', '/news/feed' ), array( '/feed/atom' ) );
		return $rows;
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'request_table' )]
	public function test_C31_request_table( string $uri, bool $match ) {
		$this->assertSame( $match, self::hits( '/shop/*', $uri ), $uri );
	}

	public static function request_table(): array {
		return array(
			'trailing slash'     => array( '/shop/cart/', true ),
			'case and slashes'   => array( '/Shop//Cart', true ),
			'encoded slash'      => array( '/shop%2Fcart', false ),
			'encoded dot dot'    => array( '/shop/%2e%2e/admin', false ),
			'malformed'          => array( '/shop/%ZZ', false ),
			'utf-8'              => array( '/shop/caf%C3%A9', true ),
			'decoded once'       => array( '/shop/%2541', true ),
			'double slash start' => array( '//evil.com/shop', false ),
		);
	}

	public function test_C31b_encoded_slash_stays_text() {
		$this->assertTrue( self::hits( '/shop*', '/shop%2Fcart' ) );
		$this->assertSame( '/shop/%41', Conditions::normalize_path( '/shop/%2541', '' ) );
		$this->assertSame( '/evil.com/shop', Conditions::normalize_path( '//evil.com/shop', '' ) );
	}

	public function test_C32_query_and_trailing_slash() {
		$this->assertTrue( self::hits( '/shop', '/shop/?a=1' ) );
		$this->assertTrue( self::hits( '/', '/' ) );
		$this->assertTrue( self::hits( '/', '/?p=1' ) );
		$this->assertFalse( self::hits( '/', '/x' ) );
	}

	public function test_C33_bad_paths_match_nothing() {
		foreach ( array( '/a%00b', '/a\\b', '/a/./b', '/a/../b', '/%C3%28', '/a%', '/a%4', 'a/b', '/a%01' ) as $uri ) {
			$this->assertNull( Conditions::normalize_path( $uri, '' ), $uri );
		}
	}

	public function test_C34_base_path_by_segment() {
		$this->assertSame( '/shop', Conditions::normalize_path( '/store2/shop/', '/store2' ) );
		$this->assertSame( '/', Conditions::normalize_path( '/store2', '/store2' ) );
		$this->assertSame( '/', Conditions::normalize_path( '/store2/', '/store2' ) );
		$this->assertNull( Conditions::normalize_path( '/store2shop', '/store2' ) );
		$this->assertNull( Conditions::normalize_path( '/other', '/store2' ) );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'refused_rules' )]
	public function test_C35_rule_refusals( string $rule, string $reason ) {
		$out = Conditions::normalize_rule( $rule );
		$this->assertWPError( $out );
		$this->assertSame( 'hksm_bad_condition', $out->get_error_code() );
		$this->assertSame( 400, $out->get_error_data()['status'] );
		$this->assertSame( "URL rule \"$rule\" can't be used: $reason", $out->get_error_message() );
	}

	public static function refused_rules(): array {
		$start  = 'it must start with / or *.';
		$chars  = "it can't contain ?, #, a backslash, %2F or %5C.";
		$enc    = 'it has malformed % encoding.';
		$ctrl   = "it can't contain control characters.";
		$dots   = "it can't contain . or .. parts.";
		$long   = "it's longer than 200 characters.";
		$other  = "it's an address on another site.";
		return array(
			'no slash'       => array( 'shop', $start ),
			'double slash'   => array( '//host/shop', $start ),
			'question'       => array( '/a?b', $chars ),
			'hash'           => array( '/a#b', $chars ),
			'backslash'      => array( '/a\\b', $chars ),
			'encoded slash'  => array( '/a%2Fb', $chars ),
			'encoded bslash' => array( '/a%5cb', $chars ),
			'malformed'      => array( '/a%ZZ', $enc ),
			'bad utf-8'      => array( '/%C3%28', $enc ),
			'nul'            => array( '/a%00', $ctrl ),
			'dot dot'        => array( '/a/../b', $dots ),
			'dot'            => array( '/a/./b', $dots ),
			'too long'       => array( '/' . str_repeat( 'a', 200 ), $long ),
			'other site'     => array( 'https://other.example/x', $other ),
		);
	}

	public function test_C35b_limit_is_after_normalization() {
		$this->assertSame( '/' . str_repeat( 'a', 199 ), self::rule( '/' . str_repeat( 'A', 199 ) . '/' ) );
	}

	public function test_C36_full_address_cut_down() {
		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$this->assertSame( '/shop', self::rule( 'https://' . strtoupper( $host ) . '/shop/' ) );
		$this->assertSame( '/', self::rule( 'http://' . $host ) );
		$this->assertWPError( Conditions::normalize_rule( 'https://' . $host . '/shop?x=1' ) );
	}

	public function test_C36b_admin_base_uses_site_url() {
		update_option( 'siteurl', 'http://example.org/wp' );
		require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
		require_once ABSPATH . 'wp-admin/includes/screen.php';
		set_current_screen( 'edit' );
		$_SERVER['REQUEST_URI'] = '/wp/wp-admin/edit.php?post_type=page';
		$this->assertSame( '/wp-admin/edit.php', Conditions::request_path() );
		$this->assertTrue( Conditions::rule_matches( self::rule( '/wp-admin/edit.php*' ), (string) Conditions::request_path() ) );
	}

	public function test_C36c_front_base_uses_home_url() {
		update_option( 'home', 'http://example.org/blog' );
		$_SERVER['REQUEST_URI'] = '/blog/shop/';
		$this->assertSame( '/shop', Conditions::request_path() );
		$this->assertSame( '/shop', self::rule( 'http://example.org/blog/shop' ) );
		$this->assertWPError( Conditions::normalize_rule( 'http://example.org/elsewhere' ) );
	}

	public function test_C37_rule_normalized_form() {
		$this->assertSame( '/shop/cart', self::rule( '/Shop//Cart/' ) );
		$this->assertSame( '/café', self::rule( '/caf%C3%A9' ) );
		$this->assertSame( '*/feed', self::rule( '*/feed/' ) );
		$this->assertSame( '/', self::rule( '/' ) );
	}

	public function test_C38_no_uri_matches_nothing() {
		unset( $_SERVER['REQUEST_URI'] );
		$this->assertNull( Conditions::request_path() );
	}

	public function test_C38b_request_path_is_cached_per_uri() {
		$_SERVER['REQUEST_URI'] = '/a/';
		$this->assertSame( '/a', Conditions::request_path() );
		$_SERVER['REQUEST_URI'] = '/b/';
		$this->assertSame( '/b', Conditions::request_path() );
	}

	public function test_C39_subsite_base() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$site = self::factory()->blog->create( array( 'path' => '/store2/' ) );
		$_SERVER['REQUEST_URI'] = '/store2/shop/cart';
		$this->assertSame( '/store2/shop/cart', Conditions::request_path() ); // The main site's base is empty.
		switch_to_blog( $site );
		$this->assertSame( '/shop/cart', Conditions::request_path() );
		restore_current_blog();
		$this->assertSame( '/store2/shop/cart', Conditions::request_path() );
	}
}
