<?php
/**
 * Admin screen, assets and notices.
 *
 * @package Hooksmith
 */

namespace Hooksmith;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin shell for the React app.
 */
final class Admin {

	const SLUG = 'hooksmith';

	/**
	 * Hook into wp-admin.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'admin_notices', array( self::class, 'notices' ) );
	}

	/**
	 * Top-level menu page.
	 */
	public static function menu(): void {
		add_menu_page(
			__( 'Hooksmith', 'hooksmith' ),
			__( 'Hooksmith', 'hooksmith' ),
			capability(),
			self::SLUG,
			array( self::class, 'render' ),
			'dashicons-editor-code'
		);
	}

	/**
	 * Mount point for the React app.
	 */
	public static function render(): void {
		echo '<div class="wrap"><div id="hooksmith-root"></div></div>';
	}

	/**
	 * Load the app on its own page only.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public static function enqueue( $hook_suffix ): void {
		if ( 'toplevel_page_' . self::SLUG !== $hook_suffix ) {
			return;
		}
		$asset_file = HKSM_DIR . 'build/index.asset.php';
		if ( ! file_exists( $asset_file ) ) {
			return;
		}
		$asset = require $asset_file;

		wp_enqueue_script( 'hooksmith-admin', plugins_url( 'build/index.js', HKSM_FILE ), $asset['dependencies'], $asset['version'], true );
		wp_set_script_translations( 'hooksmith-admin', 'hooksmith', HKSM_DIR . 'languages' );
		wp_add_inline_script(
			'hooksmith-admin',
			'window.hooksmithData = ' . wp_json_encode(
				array(
					'safeModeUrl'      => Runner::safe_mode_url(),
					'importRequestMax' => Transfer::import_request_max(),
					'blogId'           => get_current_blog_id(),
				)
			) . ';',
			'before'
		);

		wp_enqueue_style( 'wp-components' );
		if ( file_exists( HKSM_DIR . 'build/style-index.css' ) ) {
			wp_enqueue_style( 'hooksmith-admin', plugins_url( 'build/style-index.css', HKSM_FILE ), array( 'wp-components' ), $asset['version'] );
			wp_style_add_data( 'hooksmith-admin', 'rtl', 'replace' );
		}
	}

	/**
	 * Escaped notice text for missing PHP extensions, or '' when none is missing.
	 *
	 * @param string[] $missing Missing extension names.
	 */
	public static function extension_notice( array $missing ): string {
		if ( ! $missing ) {
			return '';
		}
		return esc_html(
			sprintf(
				/* translators: %s: comma-separated PHP extension names. */
				__( 'Hooksmith needs the PHP extensions tokenizer and mbstring. Missing: %s. Ask your host to enable it.', 'hooksmith' ),
				implode( ', ', $missing )
			)
		);
	}

	/**
	 * Notices for auto-disabled snippets, restored files and Safe Mode.
	 */
	public static function notices(): void {
		if ( ! current_user_can( capability() ) ) {
			return;
		}

		$extensions = self::extension_notice( missing_extensions() );
		if ( '' !== $extensions ) {
			wp_admin_notice( $extensions, array( 'type' => 'error' ) );
		}

		$page = admin_url( 'admin.php?page=' . self::SLUG );

		// Only the snippets on the switched-off list are read, so an admin page with nothing to report runs no query.
		$disabled = Store::disabled_ids();
		$items    = array();
		$still    = array();
		foreach ( $disabled ? Store::get_many( $disabled ) : array() as $row ) {
			if ( ! $row['enabled'] && '' !== $row['error_message'] ) {
				$still[] = (int) $row['id'];
				$items[] = sprintf( '<li><strong>%s</strong> (#%d): %s</li>', esc_html( $row['title'] ), (int) $row['id'], esc_html( $row['error_message'] ) );
			}
		}
		if ( count( $still ) !== count( $disabled ) ) {
			Store::set_disabled_ids( $still ); // Repair ids that were cleared or deleted elsewhere.
		}
		if ( $items ) {
			wp_admin_notice(
				'<p>' . esc_html__( 'Hooksmith switched off these snippets because they caused an error:', 'hooksmith' ) . '</p><ul>' . implode( '', $items ) . '</ul>'
				. '<p><a href="' . esc_url( $page ) . '">' . esc_html__( 'Open Hooksmith', 'hooksmith' ) . '</a></p>',
				array(
					'type'           => 'error',
					'paragraph_wrap' => false,
				)
			);
		}

		$restored = array_map( 'intval', (array) get_option( 'hksm_restored', array() ) );
		if ( $restored ) {
			$names = array();
			foreach ( Store::get_many( $restored ) as $row ) {
				$names[] = sprintf( '<li><strong>%s</strong> (#%d)</li>', esc_html( $row['title'] ), (int) $row['id'] );
			}
			delete_option( 'hksm_restored' );
			if ( $names ) {
				wp_admin_notice(
					'<p>' . esc_html__( 'Hooksmith found snippet files that were changed or deleted outside the plugin. They were not run, and were restored from the database:', 'hooksmith' ) . '</p><ul>' . implode( '', $names ) . '</ul>',
					array(
						'type'           => 'warning',
						'paragraph_wrap' => false,
					)
				);
			}
		}

		if ( Runner::is_safe_mode() ) {
			$message = esc_html__( 'Hooksmith Safe Mode is on: no snippets are running.', 'hooksmith' );
			if ( ! ( defined( 'HKSM_SAFE_MODE' ) && HKSM_SAFE_MODE ) ) {
				$message .= ' <a href="' . esc_url( add_query_arg( 'hksm_safe_mode', 'off', $page ) ) . '">' . esc_html__( 'Turn Safe Mode off', 'hooksmith' ) . '</a>';
			}
			wp_admin_notice( $message, array( 'type' => 'warning' ) );
		}
	}
}
