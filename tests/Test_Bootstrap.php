<?php
/**
 * Plugin bootstrap tests.
 *
 * @package Hooksmith
 */

class Test_Bootstrap extends WP_UnitTestCase {
	public function test_plugin_loaded() {
		$this->assertSame( '0.1.0', HKSM_VERSION );
		$this->assertSame( is_multisite() ? 'manage_network_options' : 'manage_options', \Hooksmith\capability() );
	}

	public function test_textdomain_loaded_from_bundled_languages() {
		$this->assertSame( 10, has_action( 'init', 'Hooksmith\load_textdomain' ) );
		$headers = get_file_data( HKSM_FILE, array( 'domain_path' => 'Domain Path' ) );
		$this->assertSame( '/languages', $headers['domain_path'] );
		$this->assertDirectoryExists( HKSM_DIR . 'languages' );
	}
}
