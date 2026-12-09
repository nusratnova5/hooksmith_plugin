<?php
/**
 * WordPress test-suite config for Hooksmith. Uses its own database, never the site's.
 *
 * @package Hooksmith
 */

// phpcs:disable WordPress.WP.AlternativeFunctions,WordPress.Security.EscapeOutput

$hksm_wp_config = file_get_contents( dirname( __DIR__, 4 ) . '/wp-config.php' );
foreach ( array( 'DB_HOST', 'DB_USER', 'DB_PASSWORD' ) as $hksm_name ) {
	if ( ! preg_match( "/define\(\s*['\"]" . $hksm_name . "['\"]\s*,\s*['\"](.*?)['\"]\s*\)/", $hksm_wp_config, $hksm_m ) ) {
		exit( "missing $hksm_name in wp-config.php\n" );
	}
	define( $hksm_name, $hksm_m[1] );
}
unset( $hksm_wp_config, $hksm_name, $hksm_m );

define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );
define( 'DB_NAME', 'hooksmith_tests' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
define( 'WP_DEBUG', true );
define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'Hooksmith Tests' );
define( 'WP_PHP_BINARY', 'php' );
define( 'WPLANG', '' );

define( 'AUTH_KEY', 'hksm-tests' );
define( 'SECURE_AUTH_KEY', 'hksm-tests' );
define( 'LOGGED_IN_KEY', 'hksm-tests' );
define( 'NONCE_KEY', 'hksm-tests' );
define( 'AUTH_SALT', 'hksm-tests' );
define( 'SECURE_AUTH_SALT', 'hksm-tests' );
define( 'LOGGED_IN_SALT', 'hksm-tests' );
define( 'NONCE_SALT', 'hksm-tests' );

$table_prefix = 'wptests_'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
