<?php
/**
 * Runtime: Safe Mode, manifest, integrity check, placements and error isolation.
 *
 * @package Hooksmith
 */

namespace Hooksmith;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs enabled snippets on every request.
 */
final class Runner {

	/**
	 * PHP error types that end the request.
	 */
	const FATALS = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

	/**
	 * Snippet being called right now.
	 *
	 * @var array{id:int,path:string}|null
	 */
	private static $current = null;

	/**
	 * Compiled file path per snippet id, for line mapping.
	 *
	 * @var array<int,string>
	 */
	private static $paths = array();

	/**
	 * Errors already recorded this request, keyed "id|message".
	 *
	 * @var array<string,bool>
	 */
	private static $reported = array();

	/**
	 * Snippets disabled during this request.
	 *
	 * @var array<int,bool>
	 */
	private static $disabled = array();

	/**
	 * Whether a fatal error was already handled this request.
	 *
	 * @var bool
	 */
	private static $fatal_handled = false;

	/**
	 * Entry point, called when the plugin file loads.
	 */
	public static function boot(): void {
		register_shutdown_function( array( self::class, 'on_shutdown' ) );
		if ( self::is_safe_mode() || self::is_own_request() ) {
			return;
		}
		self::run( Store::manifest() );
	}

	/**
	 * Whether snippets are switched off for this request.
	 */
	public static function is_safe_mode(): bool {
		if ( defined( 'HKSM_SAFE_MODE' ) && HKSM_SAFE_MODE ) {
			return true;
		}

		// The key is not autoloaded: read it only when the request carries the query arg or cookie, so normal requests run no query.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The secret key is the credential; no user is logged in yet.
		if ( ! isset( $_GET['hksm_safe_mode'] ) && ! isset( $_COOKIE['hksm_safe_mode'] ) ) {
			return false;
		}
		$key = (string) get_option( 'hksm_safe_mode_key', '' );
		if ( '' === $key ) {
			return false;
		}

		if ( isset( $_GET['hksm_safe_mode'] ) ) {
			$given = sanitize_text_field( wp_unslash( $_GET['hksm_safe_mode'] ) );
			if ( 'off' === $given ) {
				self::set_cookie( '', time() - YEAR_IN_SECONDS );
				return false;
			}
			if ( hash_equals( $key, $given ) ) {
				self::set_cookie( self::safe_mode_cookie_value(), time() + HOUR_IN_SECONDS );
				return true;
			}
		}
		// phpcs:enable

		if ( isset( $_COOKIE['hksm_safe_mode'] ) ) {
			return hash_equals( self::safe_mode_cookie_value(), sanitize_text_field( wp_unslash( $_COOKIE['hksm_safe_mode'] ) ) );
		}

		return false;
	}

	/**
	 * Cookie value proving the Safe Mode key was given (never the key itself).
	 */
	public static function safe_mode_cookie_value(): string {
		return hash_hmac( 'sha256', (string) get_option( 'hksm_safe_mode_key', '' ), defined( 'AUTH_SALT' ) ? AUTH_SALT : '' );
	}

	/**
	 * Secret link that turns Safe Mode on.
	 */
	public static function safe_mode_url(): string {
		return add_query_arg( 'hksm_safe_mode', rawurlencode( (string) get_option( 'hksm_safe_mode_key', '' ) ), admin_url() );
	}

	/**
	 * Whether this request is for the plugin's own REST routes or admin page,
	 * where snippets never run so a broken snippet cannot break the editor.
	 */
	public static function is_own_request(): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only routing check.
		if ( isset( $_GET['rest_route'] ) ) {
			// Mirrors WP::parse_request(): the query var wins over the pretty-permalink path.
			return 0 === strpos( sanitize_text_field( wp_unslash( $_GET['rest_route'] ) ), '/hooksmith/' );
		}

		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path = (string) wp_parse_url( $uri, PHP_URL_PATH );
		if ( false !== strpos( $path, '/' . rest_get_url_prefix() . '/hooksmith/' ) ) {
			return true;
		}

		return is_admin()
			&& isset( $GLOBALS['pagenow'], $_GET['page'] )
			&& 'admin.php' === $GLOBALS['pagenow']
			&& 'hooksmith' === $_GET['page'];
		// phpcs:enable
	}

	/**
	 * Verify, load and attach every snippet in the manifest.
	 *
	 * @param array<int,array<string,mixed>> $manifest Manifest entries.
	 */
	public static function run( array $manifest ): void {
		$groups = array();

		foreach ( $manifest as $entry ) {
			$id   = (int) $entry['id'];
			$type = (string) $entry['type'];
			$path = Compiler::path( Compiler::filename( $id, (string) $entry['hash'] ) );

			if ( ! is_file( $path ) || hash_file( 'sha256', $path ) !== $entry['hash'] ) {
				$path = self::restore( $id );
				if ( null === $path ) {
					continue;
				}
			}
			self::$paths[ $id ] = $path;

			try {
				$payload = include $path;
			} catch ( \Throwable $e ) {
				self::fail( $id, $e );
				continue;
			}

			foreach ( (array) $entry['placements'] as $placement ) {
				$hook     = (string) $placement['hook'];
				$priority = (int) $placement['priority'];

				if ( 'php' === $type && $payload instanceof \Closure ) {
					self::attach_php( $id, $payload, $hook, $priority, (string) ( $placement['shortcode'] ?? '' ) );
				} elseif ( 'html' === $type && is_string( $payload ) ) {
					self::attach_html( $payload, $hook, $priority, (string) ( $placement['shortcode'] ?? '' ) );
				} elseif ( ( 'css' === $type || 'js' === $type ) && is_string( $payload ) && '@' !== substr( $hook, 0, 1 ) ) {
					$groups[ $type ][ $hook ][ $priority ][] = $payload;
				}
			}
		}

		foreach ( $groups as $type => $hooks ) {
			foreach ( $hooks as $hook => $priorities ) {
				foreach ( $priorities as $priority => $codes ) {
					add_action(
						$hook,
						static function () use ( $type, $hook, $priority, $codes ) {
							self::print_group( $type, $hook, $priority, $codes );
						},
						$priority,
						0
					);
				}
			}
		}
	}

	/**
	 * Call a PHP snippet, isolating whatever it throws.
	 *
	 * @param int                $id   Snippet id.
	 * @param \Closure           $snippet Compiled snippet.
	 * @param array<int,mixed>   $args Hook or shortcode arguments.
	 */
	public static function call( int $id, \Closure $snippet, array $args ): void {
		if ( isset( self::$disabled[ $id ] ) ) {
			return;
		}
		$previous      = self::$current;
		self::$current = array(
			'id'   => $id,
			'path' => self::$paths[ $id ] ?? '',
		);
		try {
			$snippet( ...$args );
		} catch ( \Throwable $e ) {
			self::fail( $id, $e );
		} finally {
			self::$current = $previous;
		}
	}

	/**
	 * Disable the running snippet after a fatal error. Idempotent per request.
	 *
	 * @param array<string,mixed> $error Error from error_get_last() or WordPress's fatal handler.
	 */
	public static function handle_fatal( array $error ): bool {
		if ( self::$fatal_handled || null === self::$current || ! ( (int) ( $error['type'] ?? 0 ) & self::FATALS ) ) {
			return false;
		}
		self::$fatal_handled = true;

		$id   = self::$current['id'];
		$line = self::same_file( self::$current['path'], (string) ( $error['file'] ?? '' ) ) ? Compiler::editor_line( (int) ( $error['line'] ?? 0 ) ) : 0;
		Store::record_error( $id, (string) ( $error['message'] ?? '' ), $line, true );
		Store::rebuild_manifest();
		return true;
	}

	/**
	 * Fallback when WordPress's fatal error handler is disabled.
	 */
	public static function on_shutdown(): void {
		$error = error_get_last();
		if ( ! $error || ! ( $error['type'] & self::FATALS ) ) {
			return;
		}

		$message = Compiler::fatal_message( $error );
		if ( null !== $message ) {
			if ( ! headers_sent() ) {
				status_header( 422 );
				header( 'Content-Type: application/json; charset=utf-8' );
			}
			echo wp_json_encode(
				array(
					'code'    => 'hksm_syntax_error',
					'message' => $message,
					'data'    => array( 'status' => 422 ),
				)
			);
			return;
		}

		self::handle_fatal( $error );
	}

	/**
	 * Id of the snippet running right now.
	 */
	public static function current(): ?int {
		return null === self::$current ? null : self::$current['id'];
	}

	/**
	 * Forget per-request state (tests).
	 */
	public static function reset(): void {
		self::$current       = null;
		self::$paths         = array();
		self::$reported      = array();
		self::$disabled      = array();
		self::$fatal_handled = false;
	}

	/**
	 * Attach a PHP snippet to one placement.
	 *
	 * @param int      $id        Snippet id.
	 * @param \Closure $snippet        Compiled snippet.
	 * @param string   $hook      Hook or @root / @shortcode.
	 * @param int      $priority  Priority.
	 * @param string   $shortcode Shortcode name.
	 */
	private static function attach_php( int $id, \Closure $snippet, string $hook, int $priority, string $shortcode ): void {
		if ( '@root' === $hook ) {
			self::call( $id, $snippet, array() );
		} elseif ( '@shortcode' === $hook ) {
			add_shortcode(
				$shortcode,
				static function ( ...$args ) use ( $id, $snippet ) {
					ob_start();
					self::call( $id, $snippet, $args );
					return (string) ob_get_clean();
				}
			);
		} else {
			add_action(
				$hook,
				static function ( ...$args ) use ( $id, $snippet ) {
					self::call( $id, $snippet, $args );
				},
				$priority,
				99
			);
		}
	}

	/**
	 * Attach an HTML snippet to one placement.
	 *
	 * @param string $html      Snippet HTML.
	 * @param string $hook      Hook or @shortcode.
	 * @param int    $priority  Priority.
	 * @param string $shortcode Shortcode name.
	 */
	private static function attach_html( string $html, string $hook, int $priority, string $shortcode ): void {
		if ( '@shortcode' === $hook ) {
			add_shortcode(
				$shortcode,
				static function () use ( $html ) {
					return do_shortcode( $html );
				}
			);
		} elseif ( '@root' !== $hook ) {
			add_action(
				$hook,
				static function () use ( $html ) {
					echo do_shortcode( $html ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The snippet's HTML, written by an administrator, is the intended output.
				},
				$priority,
				0
			);
		}
	}

	/**
	 * Print one CSS or JS group.
	 *
	 * @param string             $type     css|js.
	 * @param string             $hook     Hook name.
	 * @param int                $priority Priority.
	 * @param array<int,string>  $codes    Snippet code in run order.
	 */
	private static function print_group( string $type, string $hook, int $priority, array $codes ): void {
		$id   = sanitize_html_class( "hooksmith-{$type}-{$hook}-{$priority}" );
		$code = implode( "\n", $codes );

		if ( 'css' === $type ) {
			// The snippet's CSS, written by an administrator; only closing tags are neutralized.
			echo '<style id="' . esc_attr( $id ) . '">' . "\n" . preg_replace( '#</(style)#i', '<\\/$1', $code ) . "\n</style>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			return;
		}

		wp_print_inline_script_tag( (string) preg_replace( '#</(script)#i', '<\\/$1', $code ), array( 'id' => $id ) );
	}

	/**
	 * Recompile a missing or modified file from the database.
	 *
	 * @param int $id Snippet id.
	 * @return string|null New path, or null when it could not be restored.
	 */
	private static function restore( int $id ): ?string {
		$row = Store::get( $id );
		if ( ! $row ) {
			return null;
		}

		$result = Compiler::compile( $id, (string) $row['type'], (string) $row['code'] );
		if ( is_wp_error( $result ) ) {
			$data = $result->get_error_data();
			Store::record_error( $id, $result->get_error_message(), (int) ( is_array( $data ) ? ( $data['line'] ?? 0 ) : 0 ), false );
			return null;
		}

		if ( $result['hash'] !== $row['file_hash'] ) {
			Store::update( $id, array( 'file_hash' => $result['hash'] ) );
			Store::rebuild_manifest();
		}

		$restored = (array) get_option( 'hksm_restored', array() );
		if ( ! in_array( $id, $restored, true ) ) {
			$restored[] = $id;
			update_option( 'hksm_restored', $restored, false );
		}

		return Compiler::path( $result['file'] );
	}

	/**
	 * Record a throwable. \Error disables the snippet; \Exception is recorded only.
	 *
	 * @param int        $id Snippet id.
	 * @param \Throwable $e  What was thrown.
	 */
	private static function fail( int $id, \Throwable $e ): void {
		$message = $e->getMessage();
		$key     = $id . '|' . $message;
		if ( isset( self::$reported[ $key ] ) ) {
			return;
		}
		self::$reported[ $key ] = true;

		$path = self::$paths[ $id ] ?? '';
		$line = 0;
		if ( self::same_file( $path, $e->getFile() ) ) {
			$line = Compiler::editor_line( $e->getLine() );
		} else {
			foreach ( $e->getTrace() as $frame ) {
				if ( self::same_file( $path, (string) ( $frame['file'] ?? '' ) ) ) {
					$line = Compiler::editor_line( (int) ( $frame['line'] ?? 0 ) );
					break;
				}
			}
		}

		$disable = $e instanceof \Error;
		if ( $disable ) {
			self::$disabled[ $id ] = true;
		}
		Store::record_error( $id, $message, $line, $disable );
		if ( $disable ) {
			Store::rebuild_manifest();
		}
	}

	/**
	 * Whether two paths name the same file. PHP reports resolved paths, so symlinked uploads dirs need realpath().
	 *
	 * @param string $snippet_path Compiled snippet path.
	 * @param string $other        Path from an error or trace frame.
	 */
	private static function same_file( string $snippet_path, string $other ): bool {
		return '' !== $snippet_path && '' !== $other && ( $snippet_path === $other || realpath( $snippet_path ) === realpath( $other ) );
	}

	/**
	 * Set or clear the Safe Mode cookie.
	 *
	 * @param string $value   Cookie value.
	 * @param int    $expires Expiry timestamp.
	 */
	private static function set_cookie( string $value, int $expires ): void {
		if ( headers_sent() ) {
			return;
		}
		setcookie(
			'hksm_safe_mode',
			$value,
			array(
				'expires'  => $expires,
				'path'     => COOKIEPATH,
				'httponly' => true,
				'samesite' => 'Strict',
				'secure'   => is_ssl(),
			)
		);
	}
}
