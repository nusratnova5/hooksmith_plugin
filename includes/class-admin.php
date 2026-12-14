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
 * The admin menu, assets, notices, and which screen to show.
 */
final class Admin {

	const SLUG = 'hooksmith';

	/**
	 * A save the request refused: array{error:\WP_Error,input:array}.
	 *
	 * @var array<string,mixed>|null
	 */
	private static $state = null;

	/**
	 * Hook up the admin screens.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'admin_notices', array( self::class, 'notices' ) );
	}

	/**
	 * The menu: every page slug is one of Runner::OWN_PAGES, so no snippet runs on any of them.
	 */
	public static function menu(): void {
		$title = __( 'Hooksmith', 'hooksmith' );
		$hooks = array( add_menu_page( $title, $title, capability(), self::SLUG, array( self::class, 'render' ), 'dashicons-editor-code' ) );
		foreach (
			array(
				self::SLUG          => __( 'All Snippets', 'hooksmith' ),
				'hooksmith-new'     => __( 'Add New', 'hooksmith' ),
				'hooksmith-folders' => __( 'Folders', 'hooksmith' ),
				'hooksmith-import'  => __( 'Import', 'hooksmith' ),
			) as $slug => $label
		) {
			$hooks[] = add_submenu_page( self::SLUG, $label, $label, capability(), $slug, array( self::class, 'render' ) );
		}
		foreach ( array_unique( array_filter( $hooks ) ) as $hook ) {
			add_action( 'load-' . $hook, array( self::class, 'load' ) );
		}
	}

	/**
	 * The script and style, on the plugin's own pages only.
	 */
	public static function enqueue(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Which screen this is.
		$page = isset( $_GET['page'] ) ? sanitize_key( $_GET['page'] ) : '';
		$id   = isset( $_GET['id'] ) ? (int) $_GET['id'] : 0;
		// phpcs:enable
		if ( ! in_array( $page, Runner::OWN_PAGES, true ) ) {
			return;
		}

		$modes  = array(
			'php'  => 'text/x-php', // Code without an opening tag.
			'css'  => 'text/css',
			'js'   => 'text/javascript',
			'html' => 'text/html',
		);
		$row    = self::SLUG === $page && $id ? Store::get( $id ) : null;
		$mode   = $modes[ $row['type'] ?? 'php' ] ?? $modes['php'];
		$editor = false;
		if ( 'hooksmith-new' === $page || $row ) {
			// False when the user turned syntax highlighting off: the plain textarea stays.
			$editor = wp_enqueue_code_editor(
				array(
					'type'       => $mode,
					'codemirror' => array(
						'mode'    => $mode,
						'lint'    => false,
						'gutters' => array(),
					),
				)
			);
		}

		$version = (string) filemtime( HKSM_DIR . 'assets/js/admin.js' );
		$deps    = array( 'jquery', 'jquery-ui-autocomplete', 'wp-api-fetch' );
		if ( $editor ) {
			$deps[] = 'code-editor';
		}
		wp_enqueue_script( 'hooksmith-admin', plugins_url( 'assets/js/admin.js', HKSM_FILE ), $deps, $version, true );
		wp_enqueue_style( 'hooksmith-admin', plugins_url( 'assets/css/admin.css', HKSM_FILE ), array(), (string) filemtime( HKSM_DIR . 'assets/css/admin.css' ) );
		wp_add_inline_script(
			'hooksmith-admin',
			'window.hksmAdmin = ' . wp_json_encode(
				array(
					'editor'  => $editor,
					'modes'   => $modes,
					'presets' => Form::presets(),
					'help'    => Form::help(),
					'varies'  => array_keys( array_filter( Rules::types(), static fn( array $type ): bool => ! empty( $type['varies'] ) ) ),
					'i18n'    => array(
						'confirm'           => __( 'Are you sure? This cannot be undone.', 'hooksmith' ),
						'confirmBulkDelete' => __( 'Delete the ticked snippets? This cannot be undone.', 'hooksmith' ),
						'copied'            => __( 'Copied', 'hooksmith' ),
						'restoreText'       => __( "A save didn't finish. Restore what you typed?", 'hooksmith' ),
						'restore'           => __( 'Restore', 'hooksmith' ),
						'dismiss'           => __( 'Dismiss', 'hooksmith' ),
						'removeItem'        => __( 'Remove', 'hooksmith' ),
					),
				),
				JSON_HEX_TAG
			) . ';',
			'before'
		);
	}

	/**
	 * Run the request's action before any output, so it can redirect or send a file.
	 */
	public static function load(): void {
		// phpcs:disable WordPress.Security -- Actions::handle() checks the capability and nonce of every action.
		$page   = isset( $_GET['page'] ) ? sanitize_key( $_GET['page'] ) : '';
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( $_SERVER['REQUEST_METHOD'] ) ) : 'GET';
		$result = Actions::handle( $page, wp_unslash( $_GET ), wp_unslash( $_POST ), $_FILES, $method );
		// phpcs:enable

		if ( is_string( $result ) ) {
			wp_safe_redirect( $result );
			exit;
		}
		if ( isset( $result['download'] ) ) {
			nocache_headers();
			header( 'Content-Type: application/json; charset=utf-8' );
			header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $result['download'] ) . '"' );
			echo $result['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A JSON file download.
			exit;
		}
		self::$state = $result;
	}

	/**
	 * The page.
	 */
	public static function render(): void {
		if ( ! current_user_can( capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to manage snippets.', 'hooksmith' ), '', array( 'response' => 403 ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Which screen to show.
		$page = isset( $_GET['page'] ) ? sanitize_key( $_GET['page'] ) : '';
		$id   = isset( $_GET['id'] ) ? (int) $_GET['id'] : 0;
		// phpcs:enable
		$row = self::SLUG === $page && $id ? Store::get( $id ) : null;

		if ( $row ) {
			$heading = __( 'Edit Snippet', 'hooksmith' );
		} elseif ( 'hooksmith-new' === $page ) {
			$heading = __( 'Add New Snippet', 'hooksmith' );
		} elseif ( 'hooksmith-folders' === $page ) {
			$heading = __( 'Folders', 'hooksmith' );
		} elseif ( 'hooksmith-import' === $page ) {
			$heading = __( 'Import', 'hooksmith' );
		} else {
			$heading = __( 'Snippets', 'hooksmith' );
		}

		echo '<div class="wrap">';
		echo '<h1 class="wp-heading-inline">' . esc_html( $heading ) . '</h1> ';
		echo '<a class="page-title-action" href="' . esc_url( Actions::url( 'hooksmith-new' ) ) . '">' . esc_html__( 'Add New', 'hooksmith' ) . '</a>';
		echo '<hr class="wp-header-end">';
		foreach ( Actions::take_flashes() as $flash ) {
			wp_admin_notice( esc_html( $flash['message'] ), array( 'type' => $flash['type'] ) );
		}

		// A refused save always shows the form again, even if the snippet is gone: the code must not be lost.
		if ( 'hooksmith-import' === $page ) {
			Screens::import();
		} elseif ( $row || self::$state || 'hooksmith-new' === $page ) {
			self::render_snippet( $row );
		} else {
			if ( self::SLUG === $page && $id ) {
				wp_admin_notice( esc_html__( 'That snippet no longer exists.', 'hooksmith' ), array( 'type' => 'error' ) );
			}
			if ( self::SLUG === $page ) {
				self::render_list();
			} elseif ( 'hooksmith-folders' === $page ) {
				Screens::folders();
			}
		}
		echo '</div>';
		self::$state = null;
	}

	/**
	 * The form, or one earlier version, or the form filled with it.
	 *
	 * @param array<string,mixed>|null $row Stored snippet, or null for a new one.
	 */
	private static function render_snippet( ?array $row ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Reading a version changes nothing.
		$view    = isset( $_GET['revision'] ) ? (int) $_GET['revision'] : 0;
		$restore = isset( $_GET['restore'] ) ? (int) $_GET['restore'] : 0;
		// phpcs:enable
		$version = null;
		if ( $row && ! self::$state && ( $view || $restore ) ) {
			$version = Snippets::revision( (int) $row['id'], $view ? $view : $restore );
			if ( is_wp_error( $version ) ) {
				wp_admin_notice( esc_html__( 'That version no longer exists.', 'hooksmith' ), array( 'type' => 'error' ) );
				$version = null;
			}
		}
		if ( $version && $view ) {
			Form::version( $row, $version );
			return;
		}
		Form::render( $row, self::$state, $version );
	}

	/**
	 * Safe Mode link and the snippets table.
	 */
	private static function render_list(): void {
		require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
		require_once HKSM_DIR . 'includes/class-list-table.php';

		echo '<form method="post" action="' . esc_url( Actions::url() ) . '" class="hksm-safe-mode">';
		wp_nonce_field( 'hksm_regenerate_key' );
		echo '<label for="hksm-safe-url">' . esc_html__( 'Safe Mode link:', 'hooksmith' ) . '</label> ';
		echo '<input type="text" id="hksm-safe-url" class="regular-text code" readonly value="' . esc_url( Runner::safe_mode_url() ) . '"> ';
		echo '<button type="button" class="button hksm-copy" data-target="hksm-safe-url">' . esc_html__( 'Copy', 'hooksmith' ) . '</button> ';
		echo '<button type="submit" class="button hksm-confirm" name="hksm_regenerate" value="1" data-confirm="' . esc_attr__( 'Create a new link? The old one stops working.', 'hooksmith' ) . '">' . esc_html__( 'Regenerate', 'hooksmith' ) . '</button>';
		echo '</form>';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filters.
		$get   = wp_unslash( $_GET );
		$table = new List_Table( $get );
		$table->prepare_items();
		$table->views();
		echo '<form method="get" id="hksm-list-form" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		// The view is a link, not a form field: without this, searching or a bulk action would leave it.
		if ( ! empty( $get['status'] ) ) {
			echo '<input type="hidden" name="status" value="' . esc_attr( sanitize_key( $get['status'] ) ) . '">';
		}
		$table->search_box( __( 'Search snippets', 'hooksmith' ), 'hksm-search' );
		$table->display();
		echo '</form>';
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
