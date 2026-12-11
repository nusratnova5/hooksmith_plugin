<?php
/**
 * Seed or remove perf data on the LOCAL dev site, for the Phase 2a browser and HTTP checks.
 *
 * Usage: php tests/bin/perf-seed.php seed S100|S1000
 *        php tests/bin/perf-seed.php clean
 *
 * Only touches snippets and folders whose name starts with "[perf] ". All seeded snippets are switched off.
 *
 * @package Hooksmith
 */

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

$hksm_action = $argv[1] ?? '';
$hksm_set    = $argv[2] ?? 'S100';
$hksm_prefix = '[perf] ';

require dirname( __DIR__, 5 ) . '/wp-load.php';
require dirname( __DIR__ ) . '/class-hksm-perf-data.php';

if ( 'seed' === $hksm_action ) {
	$hksm_sets = array(
		'S100'  => array( 80, 15, 5, 2048 ),
		'S1000' => array( 990, 0, 10, 5120 ),
	);
	if ( ! isset( $hksm_sets[ $hksm_set ] ) ) {
		fwrite( STDERR, "Unknown set: $hksm_set\n" );
		exit( 2 );
	}
	list( $hksm_small, $hksm_medium, $hksm_large, $hksm_bytes ) = $hksm_sets[ $hksm_set ];
	$hksm_seed = HKSM_Perf_Data::seed( $hksm_small, $hksm_medium, $hksm_large, $hksm_prefix, $hksm_bytes );
	echo 'Seeded ' . count( $hksm_seed['ids'] ) . " snippets ($hksm_set).\n";
	exit( 0 );
}

if ( 'clean' === $hksm_action ) {
	global $wpdb;
	$hksm_deleted = $wpdb->query(
		$wpdb->prepare( 'DELETE FROM %i WHERE title LIKE %s', \Hooksmith\Store::table(), $wpdb->esc_like( $hksm_prefix ) . '%' )
	);
	foreach ( \Hooksmith\Folders::all() as $hksm_folder ) {
		if ( 0 === strpos( $hksm_folder['name'], $hksm_prefix ) ) {
			\Hooksmith\Folders::delete( $hksm_folder['id'] );
		}
	}
	echo "Removed $hksm_deleted perf snippets and their folders.\n";
	exit( 0 );
}

fwrite( STDERR, "Usage: php tests/bin/perf-seed.php seed S100|S1000 | clean\n" );
exit( 2 );
