<?php
/**
 * Plugin Name:       Hooksmith
 * Description:       Write PHP, CSS, JS and HTML snippets and run them safely at chosen hooks.
 * Version:           0.1.0
 * Requires at least: 6.6
 * Requires PHP:      8.3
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
require_once HKSM_DIR . 'includes/class-folders.php';
require_once HKSM_DIR . 'includes/class-compiler.php';
require_once HKSM_DIR . 'includes/class-assets.php';
require_once HKSM_DIR . 'includes/class-runner.php';
require_once HKSM_DIR . 'includes/class-snippets.php';
require_once HKSM_DIR . 'includes/class-actions.php';
require_once HKSM_DIR . 'includes/class-form.php';
require_once HKSM_DIR . 'includes/class-screens.php';
require_once HKSM_DIR . 'includes/class-bulk.php';
require_once HKSM_DIR . 'includes/class-transfer.php';
require_once HKSM_DIR . 'includes/class-review.php';
require_once HKSM_DIR . 'includes/class-revisions.php';
require_once HKSM_DIR . 'includes/class-conditions.php';
require_once HKSM_DIR . 'includes/class-rules.php';
require_once HKSM_DIR . 'includes/class-condition-code.php';
require_once HKSM_DIR . 'includes/class-conditions-box.php';
require_once HKSM_DIR . 'includes/class-admin.php';

/**
 * Set up the current site: table, Safe Mode key, compiled files, manifest.
 */
function setup_site(): void {
	Store::install();
	if ( ! Revisions::install() ) {
		delete_option( 'hksm_db_version' ); // So an admin load tries again, after the wait.
		set_transient( 'hksm_upgrade_wait', Store::DB_VERSION, HOUR_IN_SECONDS );
	}
	Store::rebuild_disabled_ids();
	Compiler::ensure_dir();
	if ( ! get_option( 'hksm_safe_mode_key' ) ) {
		update_option( 'hksm_safe_mode_key', wp_generate_password( 32, false ), false );
	}
	if ( get_option( 'hksm_compiler_version' ) !== Compiler::VERSION ) {
		if ( '1' === get_option( 'hksm_compiler_version' ) ) {
			Review::build(); // Notes on what format 2 changes for existing snippets (§7.12).
		}
		recompile_all();
	}
	Store::rebuild_manifest();
}

/**
 * Rebuild every snippet's file in the current compiled format. A snippet the current compiler rejects keeps
 * its old file, which still runs; saving it shows the error.
 *
 * Runs on admin_init, so a compile error PHP cannot catch would otherwise end every admin page, Safe Mode
 * included. Each snippet's id is recorded before its compile: one still recorded when the next attempt starts
 * ended the request, and is skipped (it keeps its old file) so the next attempt finishes.
 */
function recompile_all(): void {
	$crashed = array_map( 'intval', (array) get_option( 'hksm_recompiling', array() ) );
	$old     = array();
	foreach ( Store::all() as $row ) {
		if ( '' === $row['file_hash'] || in_array( $row['id'], $crashed, true ) ) {
			continue;
		}
		update_option( 'hksm_recompiling', array_merge( $crashed, array( $row['id'] ) ), false );
		$snippet  = Store::get( $row['id'] );
		$compiled = $snippet && $snippet['file_hash'] === $row['file_hash'] ? Compiler::compile( $row['id'], (string) $snippet['type'], (string) $snippet['code'] ) : null;
		if ( ! is_array( $compiled ) || $compiled['hash'] === $row['file_hash'] ) {
			continue;
		}
		// Only if no save replaced the file meanwhile: that save's newer code must keep running. When the swap
		// fails the new file stays: a concurrent recompile may have made the same file live.
		if ( Store::swap_hash( $row['id'], (string) $row['file_hash'], $compiled['hash'] ) ) {
			$old[ $row['id'] ] = (string) $row['file_hash'];
		}
	}
	Store::rebuild_manifest();
	// Only once the manifest points at the new files, so a concurrent request never meets a missing file.
	foreach ( $old as $id => $hash ) {
		Compiler::remove( $id, $hash );
	}
	delete_option( 'hksm_recompiling' );
	update_option( 'hksm_compiler_version', Compiler::VERSION, true ); // Read on every admin_init, like hksm_db_version.
}

/**
 * Inside WordPress's fatal error handler: disable the snippet that caused the fatal, or report a failed save.
 * A running snippet wins: a save check can also run while a snippet is being restored.
 * Only users who manage snippets see the Safe Mode link.
 *
 * @param string              $message HTML error message.
 * @param array<string,mixed> $error   Error from error_get_last().
 */
function on_fatal_message( $message, $error ): string {
	$error = (array) $error;
	$id    = Runner::handle_fatal( $error );
	if ( null !== $id ) {
		Compiler::fatal_error( $error ); // Remove a temp file left by an interrupted restore.
		return $message . fatal_notice( $id ) . safe_mode_help();
	}

	$compile = Compiler::fatal_error( $error );
	if ( null === $compile ) {
		return (string) $message;
	}
	$recompiling = recompiling_id();
	if ( null !== $recompiling ) {
		return $message . '<p>' . esc_html(
			sprintf(
				/* translators: %d: snippet id. */
				__( 'Hooksmith could not update snippet #%d to its new format, so it keeps running its previous version. Reload the page.', 'hooksmith' ),
				$recompiling
			)
		) . '</p>';
	}
	if ( wp_is_json_request() ) {
		// A request that wants JSON gets the message and editor line, instead of core's generic JSON.
		send_error_json( $compile );
		exit;
	}
	return '<p>' . esc_html( $compile->get_error_message() ) . '</p>';
}

/**
 * Snippet whose upgrade recompile is running in this request (recompile_all() on admin_init), or null.
 */
function recompiling_id(): ?int {
	if ( ! doing_action( 'admin_init' ) ) {
		return null;
	}
	$ids = (array) get_option( 'hksm_recompiling', array() );
	return $ids ? (int) end( $ids ) : null;
}

/**
 * Paragraph telling the reader which snippet was switched off after a fatal error. Never reveals the Safe Mode key.
 *
 * @param int $id Snippet id.
 */
function fatal_notice( int $id ): string {
	return '<p class="hksm-fatal-notice">' . esc_html(
		sprintf(
			/* translators: %d: snippet id. */
			__( 'Hooksmith switched off snippet #%d because it caused this error. Reload the page.', 'hooksmith' ),
			$id
		)
	) . '</p>';
}

/**
 * Safe Mode link for the fatal error page, shown only to users who manage snippets (the link holds the key).
 * Empty when no user is known yet: a fatal in a Root snippet comes before pluggable.php loads.
 */
function safe_mode_help(): string {
	if ( ! function_exists( 'wp_get_current_user' ) || ! current_user_can( capability() ) ) {
		return '';
	}
	return '<p class="hksm-fatal-notice">' . sprintf(
		/* translators: %s: link to turn on Safe Mode. */
		esc_html__( 'If other snippets are broken too, %s: no snippets run there while you fix them.', 'hooksmith' ),
		'<a href="' . esc_url( Runner::safe_mode_url() ) . '">' . esc_html__( 'open the site in Safe Mode', 'hooksmith' ) . '</a>'
	) . '</p>';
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
	if ( Compiler::is_compiling() && null === Runner::current() && null === recompiling_id() ) {
		$args['response'] = 422;
	}
	return $args;
}

/**
 * PHP extensions Hooksmith needs that this server lacks.
 *
 * @param string[] $required Extension names.
 * @return string[]
 */
function missing_extensions( array $required = array( 'tokenizer', 'mbstring' ) ): array {
	return array_values(
		array_filter(
			$required,
			static function ( string $name ): bool {
				return ! extension_loaded( $name );
			}
		)
	);
}

/**
 * What to tell the user when required PHP extensions are missing (not escaped).
 *
 * @param string[] $missing Missing extension names.
 */
function extension_message( array $missing ): string {
	return sprintf(
		/* translators: %s: comma-separated PHP extension names. */
		__( 'Hooksmith needs the PHP extensions tokenizer and mbstring. Missing: %s. Ask your host to enable it.', 'hooksmith' ),
		implode( ', ', $missing )
	);
}

/**
 * Stop activation when a required PHP extension is missing.
 *
 * @param string[] $required Extension names.
 */
function check_extensions( array $required = array( 'tokenizer', 'mbstring' ) ): void {
	$missing = missing_extensions( $required );
	if ( ! $missing ) {
		return;
	}
	wp_die(
		esc_html( extension_message( $missing ) ),
		'',
		array( 'back_link' => true )
	);
}

/**
 * Activation: set up this site, or every site when network-activated.
 *
 * @param bool $network_wide Whether the plugin is being network-activated.
 */
function activate( $network_wide = false ): void {
	check_extensions();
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
 * Run setup again when the stored schema or compiled file format is behind.
 */
function maybe_upgrade(): void {
	$schema = get_option( 'hksm_db_version' ) !== Store::DB_VERSION && get_transient( 'hksm_upgrade_wait' ) !== Store::DB_VERSION;
	if ( $schema || get_option( 'hksm_compiler_version' ) !== Compiler::VERSION ) {
		setup_site();
	}
	repair_load_order();
}

/**
 * Put Hooksmith first in a site's active_plugins list, so Root snippets run before other plugins load. Lists
 * without Hooksmith, and values that aren't arrays, are returned unchanged.
 *
 * @param mixed $plugins New value of active_plugins.
 * @return mixed
 */
function keep_first( $plugins ) {
	$me = plugin_basename( HKSM_FILE );
	if ( ! is_array( $plugins ) || ! in_array( $me, $plugins, true ) ) {
		return $plugins;
	}
	return array_merge( array( $me ), array_values( array_filter( $plugins, static fn( $plugin ): bool => $me !== $plugin ) ) );
}

/**
 * On admin loads: if the stored list has Hooksmith but not first (another tool wrote it directly), write it back
 * once. The option is autoloaded, so this reads nothing. When another plugin's filter keeps itself first, the
 * filtered value equals the stored one and nothing is written. Not when network-active: that list isn't ours.
 */
function repair_load_order(): void {
	$plugins = get_option( 'active_plugins' );
	$me      = plugin_basename( HKSM_FILE );
	if ( ! is_array( $plugins ) || ! in_array( $me, $plugins, true ) || ( $plugins[0] ?? null ) === $me ) {
		return;
	}
	if ( is_multisite() ) {
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( is_plugin_active_for_network( $me ) ) {
			return;
		}
	}
	update_option( 'active_plugins', keep_first( $plugins ) );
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
add_filter( 'pre_update_option_active_plugins', __NAMESPACE__ . '\keep_first' ); // Site lists only, never active_sitewide_plugins.
add_action( 'wp_initialize_site', __NAMESPACE__ . '\on_new_site', 20 );
add_filter( 'wpmu_drop_tables', array( Store::class, 'drop_tables' ) );
add_filter( 'wpmu_drop_tables', array( Revisions::class, 'drop_tables' ) );
if ( is_admin() ) {
	Admin::register();
}
add_filter( 'wp_php_error_message', __NAMESPACE__ . '\on_fatal_message', 1, 2 );
add_filter( 'wp_php_error_args', __NAMESPACE__ . '\on_fatal_args', 10, 2 );

Runner::boot();
