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
