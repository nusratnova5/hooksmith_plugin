<?php
/**
 * Removes every trace of Hooksmith: table, options and generated files, on every site.
 *
 * @package Hooksmith
 */

namespace Hooksmith;

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-store.php';
require_once __DIR__ . '/includes/class-compiler.php';
require_once __DIR__ . '/includes/class-assets.php';
require_once __DIR__ . '/includes/class-revisions.php';

$hksm_uninstall_site = static function () {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Store::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall drops the plugin's own table.
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Revisions::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- And its revisions table.

	foreach ( array( 'hksm_db_version', 'hksm_compiler_version', 'hksm_recompiling', 'hksm_manifest', 'hksm_safe_mode_key', 'hksm_restored', 'hksm_folders', 'hksm_disabled_ids', 'hksm_review' ) as $option ) {
		delete_option( $option );
	}
	delete_transient( 'hksm_upgrade_wait' );
	// An uploaded export file waiting to be imported, one per user.
	$held = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'hksm_import_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Uninstall looks up the plugin's own options.
	foreach ( $held as $option ) {
		delete_option( $option );
	}

	foreach ( array( Compiler::dir(), Assets::dir() ) as $dir ) {
		if ( ! is_dir( $dir ) ) {
			continue;
		}
		$items = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
			\RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $items as $item ) {
			if ( $item->isDir() ) {
				rmdir( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Same plain file functions as the compiler.
			} else {
				wp_delete_file( $item->getPathname() );
			}
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}
};

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $hksm_site_id ) {
		switch_to_blog( (int) $hksm_site_id );
		$hksm_uninstall_site();
		restore_current_blog();
	}
} else {
	$hksm_uninstall_site();
}
