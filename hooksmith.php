<?php
/**
 * Plugin Name:       Hooksmith
 * Description:       Write PHP, CSS, JS and HTML snippets and run them safely at chosen hooks.
 * Version:           0.1.0
 * Requires at least: 6.6
 * Requires PHP:      7.4
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       hooksmith
 * Domain Path:       /languages
 *
 * @package Hooksmith
 */

namespace Hooksmith;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'HKSM_VERSION', '0.1.0' );
define( 'HKSM_FILE', __FILE__ );
define( 'HKSM_DIR', plugin_dir_path( __FILE__ ) );

/**
 * Capability required to manage snippets. Running PHP equals full server control,
 * so multisite restricts it to super admins.
 */
function capability(): string {
	return is_multisite() ? 'manage_network_options' : 'manage_options';
}

require_once HKSM_DIR . 'includes/class-store.php';
require_once HKSM_DIR . 'includes/class-compiler.php';
require_once HKSM_DIR . 'includes/class-runner.php';
require_once HKSM_DIR . 'includes/class-rest.php';
require_once HKSM_DIR . 'includes/class-admin.php';

/**
 * Set up the current site: table, Safe Mode key, manifest.
 */
function setup_site(): void {
	Store::install();
	Compiler::ensure_dir();
	if ( ! get_option( 'hksm_safe_mode_key' ) ) {
		update_option( 'hksm_safe_mode_key', wp_generate_password( 32, false ), false );
	}
	Store::rebuild_manifest();
}

/**
 * Inside WordPress's fatal error handler: disable the snippet that caused the fatal, or report a failed save.
 * A running snippet wins: a save check can also run while a snippet is being restored.
 * Never reveals the Safe Mode key.
 *
 * @param string              $message HTML error message.
 * @param array<string,mixed> $error   Error from error_get_last().
 */
function on_fatal_message( $message, $error ): string {
	$error = (array) $error;
	$id    = Runner::handle_fatal( $error );
	if ( null !== $id ) {
		Compiler::fatal_error( $error ); // Remove a temp file left by an interrupted restore.
		return $message . '<p>' . esc_html(
			sprintf(
				/* translators: %d: snippet id. */
				__( 'Hooksmith switched off snippet #%d because it caused this error. Reload the page.', 'hooksmith' ),
				$id
			)
		) . '</p>';
	}

	$compile = Compiler::fatal_error( $error );
	if ( null === $compile ) {
		return (string) $message;
	}
	if ( wp_is_json_request() ) {
		// Answer like any other REST error (with the editor line), instead of core's generic JSON.
		send_error_json( $compile );
		exit;
	}
	return '<p>' . esc_html( $compile->get_error_message() ) . '</p>';
}

/**
 * Print a WP_Error as a REST-style JSON error.
 *
 * @param \WP_Error $error Error with a status in its data.
 */
function send_error_json( \WP_Error $error ): void {
	$data = (array) $error->get_error_data();
	if ( ! headers_sent() ) {
		status_header( (int) ( $data['status'] ?? 500 ) );
		header( 'Content-Type: application/json; charset=utf-8' );
	}
	echo wp_json_encode(
		array(
			'code'    => $error->get_error_code(),
			'message' => $error->get_error_message(),
			'data'    => $data,
		)
	);
}

/**
 * A fatal error while syntax-checking a save is the user's input, not a server failure: answer 422.
 *
 * @param array<string,mixed> $args  wp_die() arguments.
 * @param array<string,mixed> $error Error from error_get_last().
 * @return array<string,mixed>
 */
function on_fatal_args( $args, $error ): array {
	unset( $error );
	$args = (array) $args;
	if ( Compiler::is_compiling() && null === Runner::current() ) {
		$args['response'] = 422;
	}
	return $args;
}

/**
 * Activation: set up this site, or every site when network-activated.
 *
 * @param bool $network_wide Whether the plugin is being network-activated.
 */
function activate( $network_wide = false ): void {
	if ( is_multisite() && $network_wide ) {
		foreach ( get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) as $site_id ) {
			switch_to_blog( (int) $site_id );
			setup_site();
			restore_current_blog();
		}
		return;
	}
	setup_site();
}

/**
 * Run setup again when the stored schema version is behind.
 */
function maybe_upgrade(): void {
	if ( get_option( 'hksm_db_version' ) !== Store::DB_VERSION ) {
		setup_site();
	}
}

/**
 * Set up sites created while the plugin is network-active.
 *
 * @param \WP_Site $site New site.
 */
function on_new_site( $site ): void {
	if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	if ( ! is_plugin_active_for_network( plugin_basename( HKSM_FILE ) ) ) {
		return;
	}
	switch_to_blog( (int) $site->blog_id );
	setup_site();
	restore_current_blog();
}

/**
 * Load bundled translations (the plugin is not hosted on WordPress.org).
 */
function load_textdomain(): void {
	load_plugin_textdomain( 'hooksmith', false, dirname( plugin_basename( HKSM_FILE ) ) . '/languages' );
}

register_activation_hook( HKSM_FILE, __NAMESPACE__ . '\activate' );
add_action( 'init', __NAMESPACE__ . '\load_textdomain' );
add_action( 'admin_init', __NAMESPACE__ . '\maybe_upgrade' );
add_action( 'wp_initialize_site', __NAMESPACE__ . '\on_new_site', 20 );
add_action( 'rest_api_init', array( Rest::class, 'register' ) );
add_filter( 'wpmu_drop_tables', array( Store::class, 'drop_tables' ) );
if ( is_admin() ) {
	Admin::register();
}
add_filter( 'wp_php_error_message', __NAMESPACE__ . '\on_fatal_message', 1, 2 );
add_filter( 'wp_php_error_args', __NAMESPACE__ . '\on_fatal_args', 10, 2 );

Runner::boot();
