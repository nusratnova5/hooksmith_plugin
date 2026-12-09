<?php
/**
 * Creates the Hooksmith test database. Reads credentials from the site's wp-config.php; never prints them.
 *
 * @package Hooksmith
 */

$config = file_get_contents( dirname( __DIR__, 5 ) . '/wp-config.php' );
$creds  = array();
foreach ( array( 'DB_HOST', 'DB_USER', 'DB_PASSWORD' ) as $name ) {
	if ( ! preg_match( "/define\(\s*['\"]" . $name . "['\"]\s*,\s*['\"](.*?)['\"]\s*\)/", $config, $m ) ) {
		fwrite( STDERR, "missing $name in wp-config.php\n" );
		exit( 1 );
	}
	$creds[ $name ] = $m[1];
}

mysqli_report( MYSQLI_REPORT_OFF );
$db = @new mysqli( $creds['DB_HOST'], $creds['DB_USER'], $creds['DB_PASSWORD'] );
if ( $db->connect_errno ) {
	fwrite( STDERR, "connect failed\n" );
	exit( 1 );
}
if ( ! $db->query( 'CREATE DATABASE IF NOT EXISTS hooksmith_tests' ) ) {
	fwrite( STDERR, "create failed\n" );
	exit( 1 );
}
echo "ok\n";
