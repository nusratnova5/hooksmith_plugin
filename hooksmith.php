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
 * Inside WordPress's fatal error handler: report a failed save, or disable the snippet that caused the fatal.
 * Never reveals the Safe Mode key.
 *
 * @param string              $message HTML error message.
 * @param array<string,mixed> $error   Error from error_get_last().
 */
function on_fatal_message( $message, $error ): string {
	$error   = (array) $error;
	$compile = Compiler::fatal_message( $error );
	if ( null !== $compile ) {
		return wp_is_json_request() ? $compile : '<p>' . esc_html( $compile ) . '</p>';
	}

	$id = Runner::current();
	if ( null !== $id && Runner::handle_fatal( $error ) ) {
		$message .= '<p>' . esc_html(
			sprintf(
				/* translators: %d: snippet id. */
				__( 'Hooksmith switched off snippet #%d because it caused this error. Reload the page.', 'hooksmith' ),
				$id
			)
		) . '</p>';
	}
	return (string) $message;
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
	if ( Compiler::is_compiling() ) {
		$args['response'] = 422;
	}
	return $args;
}

add_action( 'rest_api_init', array( Rest::class, 'register' ) );
add_filter( 'wp_php_error_message', __NAMESPACE__ . '\on_fatal_message', 1, 2 );
add_filter( 'wp_php_error_args', __NAMESPACE__ . '\on_fatal_args', 10, 2 );

Runner::boot();
