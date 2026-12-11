<?php
/**
 * PHPUnit bootstrap for Hooksmith.
 *
 * @package Hooksmith
 */

putenv( 'WP_PHPUNIT__TESTS_CONFIG=' . __DIR__ . '/wp-tests-config.php' );

require dirname( __DIR__ ) . '/vendor/autoload.php';
require getenv( 'WP_PHPUNIT__DIR' ) . '/includes/functions.php';

define( 'HKSM_TESTS_UPLOADS', sys_get_temp_dir() . '/hksm-tests-uploads' );
if ( ! is_dir( HKSM_TESTS_UPLOADS ) ) {
	mkdir( HKSM_TESTS_UPLOADS, 0755, true );
}

tests_add_filter(
	'upload_dir',
	static function ( $dirs ) {
		$dirs['basedir'] = HKSM_TESTS_UPLOADS;
		$dirs['baseurl'] = 'http://example.org/hksm-uploads';
		return $dirs;
	}
);

tests_add_filter(
	'muplugins_loaded',
	static function () {
		require dirname( __DIR__ ) . '/hooksmith.php';
	}
);

require getenv( 'WP_PHPUNIT__DIR' ) . '/includes/bootstrap.php';
require __DIR__ . '/class-hksm-testcase.php';
require __DIR__ . '/class-hksm-perf-data.php';
