<?php
/**
 * Phase 2c: one pasted <style> / <script> wrapper is removed on save (§7.6).
 *
 * @package Hooksmith
 */

use Hooksmith\Rest;
use Hooksmith\Runner;
use Hooksmith\Store;

class Test_Wrappers extends HKSM_TestCase {

	const EXTERNAL   = 'This is a link to an external script. Use an HTML snippet for it.';
	const ATTRIBUTES = 'This <script> tag has attributes that would be lost. Remove the tags, or use an HTML snippet to keep them.';

	public function set_up() {
		parent::set_up();
		$this->login_admin();
	}

	private function create( string $type, string $code ): WP_REST_Response {
		return $this->rest(
			'POST',
			'/snippets',
			array(
				'title'      => 'W',
				'type'       => $type,
				'code'       => $code,
				'enabled'    => false,
				'placements' => array(
					array(
						'hook'      => 'wp_head',
						'priority'  => 10,
						'shortcode' => '',
					),
				),
			)
		);
	}

	public function test_W01_style_removed_with_notice() {
		$data = $this->create( 'css', '<style>a{color:red}</style>' )->get_data();
		$this->assertSame( 'a{color:red}', $data['code'] );
		$this->assertSame( array( 'wrapper_removed' ), $data['notices'] );
		$this->assertSame( 'a{color:red}', Store::get( $data['id'] )['code'] );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'stripped' )]
	public function test_W02_W05_stripped( string $type, string $code, string $expected ) {
		$this->assertSame(
			array(
				'code'     => $expected,
				'stripped' => true,
			),
			Rest::strip_wrapper( $type, $code )
		);
	}

	public static function stripped(): array {
		return array(
			'W-02 uppercase, type, spacing' => array( 'css', "  <STYLE type=\"text/css\">\n a{}\n</STYLE>\n", 'a{}' ),
			'W-03 id'                       => array( 'css', '<style id="x">a{}</style>', 'a{}' ),
			'W-04 script'                   => array( 'js', '<script>alert(1)</script>', 'alert(1)' ),
			'W-05 text/javascript'          => array( 'js', '<script type="text/javascript">x()</script>', 'x()' ),
			'W-05 application/javascript'   => array( 'js', "<script type='application/javascript'>x()</script>", 'x()' ),
		);
	}

	public function test_W06_external_script_refused() {
		$response = $this->create( 'js', '<script src="https://example.test/a.js"></script>' );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'hksm_wrapper_attributes', $response->get_data()['code'] );
		$this->assertSame( self::EXTERNAL, $response->get_data()['message'] );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'with_attributes' )]
	public function test_W07_attributes_refused( string $type, string $code, string $message ) {
		$response = $this->create( $type, $code );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'hksm_wrapper_attributes', $response->get_data()['code'] );
		$this->assertSame( $message, $response->get_data()['message'] );
	}

	public static function with_attributes(): array {
		$style = 'This <style> tag has attributes that would be lost. Remove the tags, or use an HTML snippet to keep them.';
		return array(
			'module'  => array( 'js', '<script type="module">import x from "y";</script>', self::ATTRIBUTES ),
			'async'   => array( 'js', '<script async>x()</script>', self::ATTRIBUTES ),
			'defer'   => array( 'js', '<script defer>x()</script>', self::ATTRIBUTES ),
			'nonce'   => array( 'js', '<script nonce="abc">x()</script>', self::ATTRIBUTES ),
			'data'    => array( 'js', '<script data-x="1">x()</script>', self::ATTRIBUTES ),
			'json-ld' => array( 'js', '<script type="application/ld+json">{"a":1}</script>', self::ATTRIBUTES ),
			'media'   => array( 'css', '<style media="print">a{}</style>', $style ),
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'left_alone' )]
	public function test_W08_W11_left_alone( string $type, string $code ) {
		$this->assertSame(
			array(
				'code'     => $code,
				'stripped' => false,
			),
			Rest::strip_wrapper( $type, $code )
		);
		$data = $this->create( $type, $code )->get_data();
		$this->assertSame( $code, $data['code'] );
		$this->assertSame( array(), $data['notices'] );
	}

	public static function left_alone(): array {
		return array(
			'W-08 two blocks'   => array( 'css', '<style>a{}</style><style>b{}</style>' ),
			'W-09 no tags'      => array( 'css', 'a{}' ),
			'W-10 comment'      => array( 'css', '/* <style> */ a{}' ),
			'W-11 html'         => array( 'html', '<style>a{}</style>' ),
			'W-11 php'          => array( 'php', "?><style>a{}</style>" ),
			'tag in the middle' => array( 'js', "x();\n<script>y()</script>" ),
		);
	}

	public function test_W12_front_end_prints_one_style_element() {
		$id = $this->create( 'css', '<style>a{color:red}</style>' )->get_data()['id'];
		Store::update( $id, array( 'enabled' => true ) );
		Store::rebuild_manifest();
		Runner::run( Store::manifest() );
		ob_start();
		do_action( 'wp_head' );
		$out = (string) ob_get_clean();
		// Core prints its own styles on wp_head too: look at Hooksmith's element only.
		$this->assertSame( 1, preg_match_all( '#<style id="hooksmith-css-[^"]*">(.*?)</style>#s', $out, $match ) );
		$this->assertSame( 'a{color:red}', trim( $match[1][0] ) );
	}

	public function test_W13_title_only_save_keeps_code() {
		$id = $this->make_snippet(
			array(
				'type' => 'css',
				'code' => '<style>a{}</style>',
			)
		);
		$data = $this->rest( 'PUT', "/snippets/$id", array( 'title' => 'New' ) )->get_data();
		$this->assertSame( '<style>a{}</style>', Store::get( $id )['code'] );
		$this->assertSame( array(), $data['notices'] );
	}

	public function test_W14_import_and_duplicate_stored_stripped() {
		$source = $this->make_snippet(
			array(
				'type' => 'js',
				'code' => '<script>x()</script>',
			)
		);
		$copy = $this->rest( 'POST', "/snippets/$source/duplicate" )->get_data();
		$this->assertSame( 'x()', Store::get( $copy['id'] )['code'] );

		$data = $this->rest(
			'POST',
			'/snippets/import',
			array(
				'format'   => 'hooksmith-snippets',
				'version'  => 1,
				'snippets' => array(
					array(
						'title'       => 'I',
						'description' => '',
						'type'        => 'css',
						'code'        => '<style>a{}</style>',
						'placements'  => array(
							array(
								'hook'      => 'wp_head',
								'priority'  => 10,
								'shortcode' => '',
							),
						),
						'folder'      => '',
						'tags'        => array(),
					),
				),
			)
		)->get_data();
		$this->assertSame( 'a{}', Store::get( $data['created'][0]['id'] )['code'] );
	}

	public function test_W15_bom_crlf_spacing() {
		$r = Rest::strip_wrapper( 'css', "\xEF\xBB\xBF<STYLE>\r\na{}\r\n</style >\r\n" );
		$this->assertSame(
			array(
				'code'     => 'a{}',
				'stripped' => true,
			),
			$r
		);
	}
}
