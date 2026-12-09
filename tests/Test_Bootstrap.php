<?php
/**
 * Plugin bootstrap tests.
 *
 * @package Hooksmith
 */

class Test_Bootstrap extends WP_UnitTestCase {
	public function test_plugin_loaded() {
		$this->assertSame( '0.1.0', HKSM_VERSION );
		$this->assertSame( 'manage_options', \Hooksmith\capability() );
	}
}
