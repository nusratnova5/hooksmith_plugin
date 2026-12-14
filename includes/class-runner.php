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
	 * Non-fatal PHP errors recorded against the snippet that raised them.
	 */
	const WARNINGS = E_WARNING | E_NOTICE | E_DEPRECATED | E_USER_WARNING | E_USER_NOTICE | E_USER_DEPRECATED;

	/**
	 * Snippet being called right now.
	 *
	 * @var array{id:int,path:string,shortcode:bool,condition?:bool}|null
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
	 * Snippets whose first warning this request was already considered.
	 *
	 * @var array<int,bool>
	 */
	private static $warned = array();

	/**
	 * Stored error hash per snippet, from the manifest: a repeated error needs no database read.
	 *
	 * @var array<int,string>
	 */
	private static $errs = array();

	/**
	 * Whether a fatal error was already handled this request.
	 *
	 * @var bool
	 */
	private static $fatal_handled = false;

	/**
	 * Slugs of the plugin's admin pages.
	 */
	const OWN_PAGES = array( 'hooksmith', 'hooksmith-new', 'hooksmith-folders', 'hooksmith-import' );

	/**
	 * Entry point, called when the plugin file loads.
	 */
	public static function boot(): void {
		register_shutdown_function( array( self::class, 'on_shutdown' ) );
		if ( self::is_safe_mode() ) {
			self::drop_key_from_address();
			return;
		}
		if ( self::is_own_request() ) {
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
	 * The address to send a browser to after it opened the secret link: the same one without the key, always on
	 * this site. Null when the request isn't a GET that carries the key.
	 *
	 * @param array<string,mixed> $server REQUEST_METHOD and REQUEST_URI.
	 * @param array<string,mixed> $get    Query args.
	 * @param string              $key    The Safe Mode key.
	 */
	public static function safe_mode_redirect( array $server, array $get, string $key ): ?string {
		$given = $get['hksm_safe_mode'] ?? null;
		if ( 'GET' !== ( $server['REQUEST_METHOD'] ?? '' ) || '' === $key || ! is_string( $given ) || ! hash_equals( $key, $given ) ) {
			return null;
		}
		$to = remove_query_arg( 'hksm_safe_mode', (string) ( $server['REQUEST_URI'] ?? '' ) );
		// One leading slash: browsers read "//host" and "/\host" as another site, and skip tabs and line breaks.
		return '/' . ltrim( (string) preg_replace( '/[\x00-\x20\x7f]/', '', $to ), '/\\' );
	}

	/**
	 * Redirect so the key doesn't stay in the browser's history or in a login page's redirect_to. The cookie,
	 * already set, keeps Safe Mode on.
	 */
	private static function drop_key_from_address(): void {
		if ( headers_sent() || ( defined( 'WP_CLI' ) && WP_CLI ) || ! isset( $_GET['hksm_safe_mode'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The key is the credential.
			return;
		}
		// Plugins load before WordPress adds slashes, so these are as the browser sent them.
		$to = self::safe_mode_redirect( $_SERVER, $_GET, (string) get_option( 'hksm_safe_mode_key', '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( null === $to ) {
			return;
		}
		header( 'Cache-Control: no-store' );
		header( 'Referrer-Policy: no-referrer' );
		header( 'Location: ' . $to, true, 302 );
		exit;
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
	 * Whether this request is for one of the plugin's own admin pages, where snippets never run so a broken
	 * snippet cannot break the editor. Every screen and every form submit uses one of these URLs.
	 */
	public static function is_own_request(): bool {
		// $pagenow is not set yet when plugins load, so look at the script itself.
		$script = isset( $_SERVER['SCRIPT_NAME'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SCRIPT_NAME'] ) ) : '';
		// phpcs:disable WordPress.Security.NonceVerification -- Read-only routing check.
		return is_admin()
			&& 'admin.php' === basename( $script )
			&& isset( $_GET['page'] )
			&& in_array( $_GET['page'], self::OWN_PAGES, true );
		// phpcs:enable
	}

	/**
	 * Verified conditions, by "id-hash": the closure and the file it came from.
	 *
	 * @var array<string,array{0:\Closure,1:string}>
	 */
	private static $conditions = array();

	/**
	 * Site each loaded snippet came from: its condition files and its row are there, whatever site is current
	 * when a hook fires.
	 *
	 * @var array<int,int>
	 */
	private static $sites = array();

	/**
	 * Snippets whose PHP condition is running, so one that leads back to itself answers no.
	 *
	 * @var array<int,bool>
	 */
	private static $asking = array();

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

			self::$errs[ $id ]  = (string) ( $entry['err'] ?? '' );
			self::$sites[ $id ] = get_current_blog_id();

			$payload = self::load( $id, Compiler::path( Compiler::filename( $id, (string) $entry['hash'] ) ), (string) $entry['hash'] );
			if ( null === $payload ) {
				continue;
			}

			$cond = isset( $entry['cond'] ) && is_array( $entry['cond'] ) ? $entry['cond'] : null;
			foreach ( (array) $entry['placements'] as $placement ) {
				$hook     = (string) $placement['hook'];
				$priority = (int) $placement['priority'];

				if ( 'php' === $type && $payload instanceof \Closure ) {
					self::attach_php( $id, $payload, $hook, $priority, (string) ( $placement['shortcode'] ?? '' ), $cond );
				} elseif ( 'html' === $type && is_string( $payload ) ) {
					self::attach_html( $id, $payload, $hook, $priority, (string) ( $placement['shortcode'] ?? '' ), $cond );
				} elseif ( ( 'css' === $type || 'js' === $type ) && is_string( $payload ) && '@' !== substr( $hook, 0, 1 ) ) {
					$groups[ $type ][ $hook ][ $priority ][] = array( $id, $payload, $cond, ! empty( $entry['file'] ) );
				}
			}
		}

		foreach ( $groups as $type => $hooks ) {
			foreach ( $hooks as $hook => $priorities ) {
				foreach ( $priorities as $priority => $items ) {
					add_action(
						$hook,
						static function ( $value = null ) use ( $type, $hook, $priority, $items ) {
							self::print_group( $type, $hook, $priority, $items );
							return $value; // Leave the value untouched when the hook is a filter.
						},
						$priority,
						1
					);
				}
			}
		}
	}

	/**
	 * Verify (restoring if needed) and include one compiled file, with the snippet marked as running
	 * so a fatal error in it is attributed to it.
	 *
	 * @param int    $id   Snippet id.
	 * @param string $path Expected compiled file.
	 * @param string $hash Expected sha256.
	 * @return mixed|null What the file returns, or null when it could not be loaded.
	 */
	private static function load( int $id, string $path, string $hash ) {
		$previous      = self::$current;
		self::$current = array(
			'id'        => $id,
			'path'      => $path,
			'shortcode' => false,
		);
		try {
			if ( ! is_file( $path ) || hash_file( 'sha256', $path ) !== $hash ) {
				$path = self::restore( $id, $hash );
				if ( null === $path ) {
					return null;
				}
				self::$current['path'] = $path;
			}
			self::$paths[ $id ] = $path;
			return include $path;
		} catch ( \Throwable $e ) {
			self::fail( $id, $e );
			return null;
		} finally {
			self::$current = $previous;
		}
	}

	/**
	 * Call a PHP snippet, isolating whatever it throws.
	 *
	 * @param int              $id        Snippet id.
	 * @param \Closure         $snippet   Compiled snippet.
	 * @param array<int,mixed> $args      Hook or shortcode arguments.
	 * @param bool             $shortcode Whether a shortcode is calling it.
	 * @param string|null      $file      Compiled file of a PHP condition; null runs the snippet's own.
	 * @return mixed What the snippet returned; null when it threw or is switched off.
	 */
	public static function call( int $id, \Closure $snippet, array $args, bool $shortcode = false, ?string $file = null ) {
		if ( isset( self::$disabled[ $id ] ) ) {
			return null;
		}
		$previous      = self::$current;
		self::$current = array(
			'id'        => $id,
			'path'      => $file ?? self::$paths[ $id ] ?? '',
			'shortcode' => $shortcode,
			'condition' => null !== $file,
		);

		// Warnings raised while the snippet runs are recorded against it. Every error, of any type, then goes to the
		// handler that was there before, and its answer is returned as it is, so the site's own handler sees what
		// it saw without Hooksmith. Once the call ends the handler only passes errors on, in case the snippet left
		// a handler of its own above it.
		$path    = self::$current['path'];
		$active  = true;
		$before  = null;
		$asked   = null !== $file;
		$handler = static function ( int $errno, string $errstr, string $errfile = '', int $errline = 0 ) use ( $id, $path, $asked, &$active, &$before ) {
			try {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- Read only: respects @ and the site's setting.
				if ( $active && ( self::WARNINGS & $errno ) && ( error_reporting() & $errno ) && ! isset( self::$warned[ $id ] ) ) { // @phpstan-ignore booleanAnd.leftAlwaysTrue ($active is cleared by reference when the call ends.)
					$line = self::warning_line( $path, $errno, $errfile, $errline );
					if ( null !== $line ) {
						list( $message, $line ) = self::located( $asked, self::label( $errno ) . ': ' . $errstr, $line );
						self::warn( $id, $message, $line );
					}
				}
			} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Recording must never break the page.
			}
			return is_callable( $before ) ? call_user_func( $before, $errno, $errstr, $errfile, $errline ) : false; // @phpstan-ignore function.impossibleType ($before is set by reference after the closure exists.)
		};
		$before  = set_error_handler( $handler ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Records, never swallows.

		try {
			return $snippet( ...$args );
		} catch ( \Throwable $e ) {
			self::fail( $id, $e );
			return null;
		} finally {
			$active = false;
			if ( self::top_error_handler() === $handler ) {
				restore_error_handler();
			}
			self::$current = $previous;
		}
	}

	/**
	 * Record a warning against a snippet: only the first per request, and only when it differs from the stored one.
	 * The snippet stays on.
	 *
	 * @param int    $id      Snippet id.
	 * @param string $message Message with its label ("Warning: ...").
	 * @param int    $line    Editor line, or 0.
	 */
	public static function warn( int $id, string $message, int $line ): void {
		if ( isset( self::$warned[ $id ] ) ) {
			return;
		}
		self::$warned[ $id ] = true;
		// A warning never replaces a stored error that isn't one: the two would take turns on every request.
		$stored = self::$errs[ $id ] ?? '';
		if ( ( '' !== $stored && 'w' !== $stored[0] ) || self::seen( $id, $message, $line ) ) {
			return;
		}
		self::on_site( $id, static fn() => Store::record_error( $id, $message, $line, false ) );
		self::$errs[ $id ] = Store::error_hash( $message, $line );
	}

	/**
	 * Editor line of a warning raised by the snippet, or null when other code raised it. WordPress raises its
	 * deprecation and "doing it wrong" notices from its own files, so for E_USER_* errors the nearest frames are
	 * searched for the snippet's file.
	 *
	 * @param string $path    Compiled snippet path.
	 * @param int    $errno   Error type.
	 * @param string $errfile File the error was raised in.
	 * @param int    $errline Line it was raised on.
	 */
	private static function warning_line( string $path, int $errno, string $errfile, int $errline ): ?int {
		if ( self::same_file( $path, $errfile ) ) {
			return Compiler::editor_line( $errline );
		}
		if ( $errno & ( E_USER_WARNING | E_USER_NOTICE | E_USER_DEPRECATED ) ) {
			foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 8 ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Bounded, only when a warning happens.
				if ( self::same_file( $path, (string) ( $frame['file'] ?? '' ) ) ) {
					return Compiler::editor_line( (int) ( $frame['line'] ?? 0 ) );
				}
			}
		}
		return null;
	}

	/**
	 * PHP's own label for a non-fatal error type.
	 *
	 * @param int $errno Error type.
	 */
	private static function label( int $errno ): string {
		if ( $errno & ( E_NOTICE | E_USER_NOTICE ) ) {
			return 'Notice';
		}
		if ( $errno & ( E_DEPRECATED | E_USER_DEPRECATED ) ) {
			return 'Deprecated';
		}
		return 'Warning';
	}

	/**
	 * The error handler currently on top of PHP's stack.
	 *
	 * @return callable|null
	 */
	private static function top_error_handler() {
		$top = set_error_handler( 'is_null' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Read and put back at once.
		restore_error_handler();
		return $top;
	}

	/**
	 * Disable the snippet behind a fatal error: the one running, or else the one whose file the error is in
	 * (a closure the snippet registered can fail after it returned), or else the one nearest the error in the
	 * stack trace PHP puts in the message of an uncaught throwable (that closure called code that failed
	 * elsewhere, such as a core function given a bad argument). Idempotent per request.
	 *
	 * @param array<string,mixed> $error Error from error_get_last() or WordPress's fatal handler.
	 * @return int|null The disabled snippet's id, or null when the error is not a snippet's.
	 */
	public static function handle_fatal( array $error ): ?int {
		if ( self::$fatal_handled || ! ( (int) ( $error['type'] ?? 0 ) & self::FATALS ) ) {
			return null;
		}
		$file  = (string) ( $error['file'] ?? '' );
		$fline = (int) ( $error['line'] ?? 0 );
		if ( null !== self::$current ) {
			$id   = self::$current['id'];
			$path = self::$current['path'];
		} else {
			$id   = self::snippet_of_file( $file );
			$path = $file;
			// Trace lines look like "#0 /path/to/file.php(12): function()", nearest the error first. Only an uncaught
			// throwable's message carries a trace; any other fatal's message is free text and is not read for frames.
			// The exception's own message comes first and can hold a visitor's text, shaped like a frame or a whole
			// trace: PHP's trace is the one after the last heading.
			$message = (string) ( $error['message'] ?? '' );
			$trace   = 0 === strpos( $message, 'Uncaught ' ) ? strrpos( $message, "\nStack trace:\n" ) : false;
			if ( null === $id && false !== $trace && preg_match_all( '/^#\d+ ([^\n(]+?\.php)\((\d+)\): /m', substr( $message, $trace ), $frames, PREG_SET_ORDER ) ) {
				foreach ( $frames as $frame ) {
					$id = self::snippet_of_file( $frame[1] );
					if ( null !== $id ) {
						$path  = $frame[1];
						$file  = $frame[1];
						$fline = (int) $frame[2];
						break;
					}
				}
			}
		}
		if ( null === $id ) {
			return null;
		}
		self::$fatal_handled = true;

		list( $message, $line ) = self::located(
			! empty( self::$current['condition'] ),
			(string) ( $error['message'] ?? '' ),
			self::same_file( $path, $file ) ? Compiler::editor_line( $fline ) : 0
		);
		self::record( $id, $message, $line, true );
		return $id;
	}

	/**
	 * Fallback when WordPress's fatal error handler did not run its filters (disabled, or skipped because output started).
	 */
	public static function on_shutdown(): void {
		$error = error_get_last();
		if ( ! $error || ! ( $error['type'] & self::FATALS ) || did_filter( 'wp_php_error_message' ) ) {
			return;
		}

		$id = self::handle_fatal( $error );
		if ( null !== $id ) {
			// WordPress shows no error page once a page has started printing, so the cut-off page says why it stopped.
			if ( self::prints_html() ) {
				echo fatal_notice( $id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in fatal_notice().
			}
			return;
		}
		$compile = Compiler::fatal_error( $error );
		if ( null !== $compile ) {
			self::print_compile_error( $compile );
		}
	}

	/**
	 * Report a compile error that ended the request: a message on a page, JSON anywhere else.
	 *
	 * @param \WP_Error $compile Compile error.
	 */
	public static function print_compile_error( \WP_Error $compile ): void {
		if ( ! self::prints_html() ) {
			send_error_json( $compile );
			return;
		}
		echo '<p>' . esc_html( $compile->get_error_message() . ' ' . __( 'Go back: your code is kept in this browser.', 'hooksmith' ) ) . '</p>';
	}

	/**
	 * Whether this response is an HTML page, where a notice can be added: not JSON, Ajax, cron, REST, XML-RPC,
	 * WP-CLI, or a response sent with another content type (feeds, sitemaps, files).
	 *
	 * @param string[]|null $headers Response headers; null reads headers_list(), which also lists headers already
	 *                               sent (but is always empty under the PHP command line, hence the parameter).
	 */
	public static function prints_html( ?array $headers = null ): bool {
		$other = wp_is_json_request() || wp_doing_ajax() || wp_doing_cron()
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST )
			|| ( defined( 'WP_CLI' ) && WP_CLI );
		if ( $other ) {
			return false;
		}
		foreach ( $headers ?? headers_list() as $header ) {
			if ( 0 === stripos( $header, 'content-type:' ) ) {
				return false !== stripos( $header, 'text/html' );
			}
		}
		return true; // PHP's default content type.
	}

	/**
	 * Whether the snippet running right now was called by a shortcode (read by the compiled opening line).
	 */
	public static function in_shortcode(): bool {
		return ! empty( self::$current['shortcode'] );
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
		Conditions::reset();
		self::$current       = null;
		self::$paths         = array();
		self::$conditions    = array();
		self::$sites         = array();
		self::$asking        = array();
		self::$reported      = array();
		self::$disabled      = array();
		self::$errs          = array();
		self::$warned        = array();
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
	 * @param array<string,mixed>|null $cond Compact conditions, or null for none.
	 */
	private static function attach_php( int $id, \Closure $snippet, string $hook, int $priority, string $shortcode, ?array $cond ): void {
		if ( '@root' === $hook ) {
			if ( self::allowed( $id, $cond ) ) {
				self::call( $id, $snippet, array() );
			}
		} elseif ( '@shortcode' === $hook ) {
			add_shortcode(
				$shortcode,
				static function ( ...$args ) use ( $id, $snippet, $shortcode, $cond ) {
					// Always registered, so visitors never see a raw [tag]; unmet conditions output nothing.
					if ( ! self::allowed( $id, $cond ) ) {
						return '';
					}
					// Marked as running before the buffer opens, as a condition is: see can_buffer().
					$previous      = self::$current;
					self::$current = array(
						'id'        => $id,
						'path'      => '',
						'shortcode' => true,
					);
					try {
						$buffer = self::can_buffer();
						$level  = ob_get_level();
						if ( $buffer ) {
							ob_start();
						}
						$result = self::call( $id, $snippet, $args, true );
						$output = '';
						if ( $buffer ) {
							// A buffer the snippet left open is part of its output; one it closed leaves nothing to take.
							while ( ob_get_level() > $level + 1 && ob_end_flush() ) {
								continue;
							}
							$output = ob_get_level() > $level ? (string) ob_get_clean() : '';
						}
					} finally {
						self::$current = $previous;
					}
					return $output . self::shortcode_text( $id, $shortcode, $result );
				}
			);
		} else {
			add_action(
				$hook,
				static function ( ...$args ) use ( $id, $snippet, $cond ) {
					if ( ! self::allowed( $id, $cond ) ) {
						return $args[0] ?? null;
					}
					$result = self::call( $id, $snippet, $args );
					// A filter takes the snippet's value; null (no return, or a failure) leaves the value as it was.
					return null === $result ? ( $args[0] ?? null ) : $result;
				},
				$priority,
				99
			);
		}
	}

	/**
	 * Text a shortcode snippet's return value adds after its echoed output. Arrays and other objects add nothing
	 * and are recorded as a warning; null and booleans add nothing.
	 *
	 * @param int    $id     Snippet id.
	 * @param string $tag    Shortcode name.
	 * @param mixed  $result Return value.
	 */
	private static function shortcode_text( int $id, string $tag, $result ): string {
		if ( is_string( $result ) || is_int( $result ) || is_float( $result ) || $result instanceof \Stringable ) {
			return (string) $result;
		}
		if ( is_array( $result ) ) {
			/* translators: %s: shortcode name. */
			self::warn( $id, sprintf( __( 'Shortcode [%s] returned an array; only text is shown.', 'hooksmith' ), $tag ), 0 );
		} elseif ( is_object( $result ) ) {
			/* translators: %s: shortcode name. */
			self::warn( $id, sprintf( __( 'Shortcode [%s] returned an object; only text is shown.', 'hooksmith' ), $tag ), 0 );
		}
		return '';
	}

	/**
	 * Attach an HTML snippet to one placement.
	 *
	 * @param int    $id        Snippet id.
	 * @param string $html      Snippet HTML.
	 * @param string $hook      Hook or @shortcode.
	 * @param int    $priority  Priority.
	 * @param string $shortcode Shortcode name.
	 * @param array<string,mixed>|null $cond Compact conditions, or null for none.
	 */
	private static function attach_html( int $id, string $html, string $hook, int $priority, string $shortcode, ?array $cond ): void {
		if ( '@shortcode' === $hook ) {
			add_shortcode(
				$shortcode,
				static function () use ( $id, $html, $cond ) {
					return self::allowed( $id, $cond ) ? do_shortcode( $html ) : '';
				}
			);
		} elseif ( '@root' !== $hook ) {
			add_action(
				$hook,
				static function ( $value = null ) use ( $id, $html, $cond ) {
					if ( ! self::allowed( $id, $cond ) ) {
						return $value;
					}
					echo do_shortcode( $html ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The snippet's HTML, written by an administrator, is the intended output.
					return $value; // Leave the value untouched when the hook is a filter.
				},
				$priority,
				1
			);
		}
	}

	/**
	 * Print one CSS or JS group. Neighbouring inline snippets share a tag; a file snippet gets its own link, so
	 * the run order is kept.
	 *
	 * @param string             $type     css|js.
	 * @param string             $hook     Hook name.
	 * @param int                $priority Priority.
	 * @param array<int,array{0:int,1:string,2:?array<string,mixed>,3:bool}> $items Snippet id, code, conditions and whether it loads as a file, in run order.
	 */
	private static function print_group( string $type, string $hook, int $priority, array $items ): void {
		$codes = array();
		$tags  = 0;
		foreach ( $items as list( $id, $code, $cond, $file ) ) {
			if ( ! self::allowed( $id, $cond ) ) {
				continue;
			}
			$url = $file ? Assets::url( $id, $type, $code ) : null;
			if ( null === $url ) {
				$codes[] = $code; // Inline, also when the file can't be written.
				continue;
			}
			self::print_inline( $type, "{$type}-{$hook}-{$priority}", $codes, $tags );
			$codes = array();
			$attr  = sanitize_html_class( "hooksmith-{$type}-{$id}-{$hook}-{$priority}" );
			if ( 'css' === $type ) {
				echo '<link rel="stylesheet" id="' . esc_attr( $attr ) . '" href="' . esc_url( $url ) . '" />' . "\n"; // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- Printed at the snippet's own hook, in run order.
			} else {
				wp_print_script_tag(
					array(
						'src' => $url,
						'id'  => $attr,
					)
				);
			}
		}
		self::print_inline( $type, "{$type}-{$hook}-{$priority}", $codes, $tags );
	}

	/**
	 * Print a run of inline CSS or JS as one tag. Nothing for an empty run: no empty tag.
	 *
	 * @param string   $type  css|js.
	 * @param string   $name  Group name for the tag id.
	 * @param string[] $codes Code of each snippet.
	 * @param int      $tags  Inline tags printed for this group so far; later ones get a numbered id.
	 */
	private static function print_inline( string $type, string $name, array $codes, int &$tags ): void {
		if ( ! $codes ) {
			return;
		}
		++$tags;
		$id   = sanitize_html_class( "hooksmith-{$name}" . ( $tags > 1 ? "-{$tags}" : '' ) );
		$code = implode( "\n", $codes );

		if ( 'css' === $type ) {
			// The snippet's CSS, written by an administrator; only closing tags are neutralized.
			echo '<style id="' . esc_attr( $id ) . '">' . "\n" . preg_replace( '#</(style)#i', '<\\/$1', $code ) . "\n</style>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			return;
		}

		wp_print_inline_script_tag( (string) preg_replace( '#</(script)#i', '<\\/$1', $code ), array( 'id' => $id ) );
	}

	/**
	 * Whether a snippet's conditions let it run now. A check that fails for any reason doesn't match, and the
	 * snippet gets one warning: conditions never make the site fail.
	 *
	 * @param int                      $id   Snippet id.
	 * @param array<string,mixed>|null $cond Compact conditions, or null for none.
	 */
	private static function allowed( int $id, ?array $cond ): bool {
		if ( null === $cond ) {
			return true;
		}
		try {
			$matched = Conditions::matches( $cond, static fn( string $hash ): bool => self::condition( $id, $hash ) );
			// A condition that just switched the snippet off stops it, whatever another group answers.
			return $matched && ! isset( self::$disabled[ $id ] );
		} catch ( \Throwable $e ) {
			self::warn( $id, __( "Its conditions couldn't be checked; it didn't run.", 'hooksmith' ), 0 );
			return false;
		}
	}

	/**
	 * Run a PHP condition. Its file is checked by hash first, what it prints is thrown away, and errors are
	 * recorded against the snippet.
	 *
	 * @param int    $id   Snippet id.
	 * @param string $hash sha256 of the condition file.
	 */
	public static function condition( int $id, string $hash ): bool {
		if ( '' === $hash || isset( self::$asking[ $id ] ) || isset( self::$disabled[ $id ] ) ) {
			return false;
		}
		self::$asking[ $id ] = true;
		$buffer              = self::can_buffer();
		// Marked as running before the buffer opens: see can_buffer().
		$previous      = self::$current;
		self::$current = array(
			'id'        => $id,
			'path'      => '',
			'shortcode' => false,
			'condition' => true,
		);
		if ( $buffer ) {
			ob_start();
		}
		$level = ob_get_level();
		try {
			$loaded = self::$conditions[ "$id-$hash" ] ?? self::load_from_site( $id, $hash );
			if ( null === $loaded ) {
				return false;
			}
			self::$conditions[ "$id-$hash" ] = $loaded;

			$answer = self::call( $id, $loaded[0], array(), false, $loaded[1] );
			// A "yield" makes the function return a generator, which would always read as yes.
			return ! $answer instanceof \Generator && (bool) $answer;
		} finally {
			while ( $buffer && ob_get_level() >= $level && ob_end_clean() ) {
				continue; // Buffers the condition opened and left, then ours.
			}
			self::$current = $previous;
			unset( self::$asking[ $id ] );
		}
	}

	/**
	 * Whether a buffer may be opened to catch what a snippet or condition prints. Inside an output buffer's
	 * handler that is a fatal error nothing can catch, and what is printed there is dropped anyway. WordPress
	 * filters the page in one, and flushes the rest at shutdown: a buffer still open then may be running its
	 * handler right now. A handler this can't detect still ends in that fatal, so the snippet is marked as
	 * running first: it is switched off instead of failing every request.
	 */
	private static function can_buffer(): bool {
		return ! doing_filter( 'wp_template_enhancement_output_buffer' ) && ! ( did_action( 'shutdown' ) && ob_get_level() );
	}

	/**
	 * Load a condition from the site its snippet was loaded from. Its code then runs on the current site, as
	 * the snippet's own does.
	 *
	 * @param int    $id   Snippet id.
	 * @param string $hash Expected sha256.
	 * @return array{0:\Closure,1:string}|null
	 */
	private static function load_from_site( int $id, string $hash ): ?array {
		return self::on_site(
			$id,
			static function () use ( $id, $hash ): ?array {
				$code = self::load_condition( $id, $hash );
				return $code ? array( $code, Compiler::path( Condition_Code::filename( $id, $hash ) ) ) : null;
			}
		);
	}

	/**
	 * Verify (restoring if needed) and include a condition file.
	 *
	 * @param int    $id   Snippet id.
	 * @param string $hash Expected sha256.
	 */
	private static function load_condition( int $id, string $hash ): ?\Closure {
		$path          = Compiler::path( Condition_Code::filename( $id, $hash ) );
		$previous      = self::$current;
		self::$current = array(
			'id'        => $id,
			'path'      => $path,
			'shortcode' => false,
			'condition' => true,
		);
		try {
			if ( ( ! is_file( $path ) || hash_file( 'sha256', $path ) !== $hash ) && ! self::restore_condition( $id, $hash ) ) {
				return null;
			}
			$code = include $path;
			return $code instanceof \Closure ? $code : null;
		} catch ( \Throwable $e ) {
			self::fail( $id, $e );
			return null;
		} finally {
			self::$current = $previous;
		}
	}

	/**
	 * Write a missing or modified condition file again from the database.
	 *
	 * @param int    $id   Snippet id.
	 * @param string $hash Hash the manifest expected.
	 */
	private static function restore_condition( int $id, string $hash ): bool {
		$row = Store::get( $id );
		if ( $row && $row['enabled'] ) {
			foreach ( Condition_Code::codes( $row['conditions'] ) as $code ) {
				if ( Condition_Code::hash( $code ) !== $hash ) {
					continue;
				}
				$written = Condition_Code::write( $id, $code );
				if ( is_wp_error( $written ) ) {
					$disable = ! in_array( $written->get_error_code(), array( 'hksm_write_failed', 'hksm_missing_extension' ), true );
					Store::record_error( $id, self::located( true, $written->get_error_message(), 0 )[0], 0, $disable );
					return false;
				}
				self::mark_restored( $id );
				return true;
			}
		}
		Store::rebuild_manifest(); // The manifest is behind the table.
		return false;
	}

	/**
	 * The message and line to store for an error. The stored line is one of the snippet's code, so a PHP
	 * condition's line goes into its message and 0 is stored.
	 *
	 * @param bool   $condition Whether a PHP condition raised it.
	 * @param string $message   PHP's message.
	 * @param int    $line      Line in the code that raised it, or 0.
	 * @return array{0:string,1:int}
	 */
	private static function located( bool $condition, string $message, int $line ): array {
		if ( ! $condition ) {
			return array( $message, $line );
		}
		$where = $line
			/* translators: %d: line number in the condition. */
			? sprintf( __( 'In a PHP condition (line %d):', 'hooksmith' ), $line )
			: __( 'In a PHP condition:', 'hooksmith' );
		return array( $where . ' ' . $message, 0 );
	}

	/**
	 * Remember that a file was written again, for the admin notice.
	 *
	 * @param int $id Snippet id.
	 */
	private static function mark_restored( int $id ): void {
		$restored = (array) get_option( 'hksm_restored', array() );
		if ( ! in_array( $id, $restored, true ) ) {
			$restored[] = $id;
			update_option( 'hksm_restored', $restored, false );
		}
	}

	/**
	 * Recompile a missing or modified file from the database.
	 *
	 * The manifest can also be behind the table: two requests that rebuild it at once can leave the older list.
	 * Then the row's own file is current, or the row no longer runs, and the manifest is rebuilt instead, so the
	 * stale entry is not met again on every request.
	 *
	 * @param int    $id       Snippet id.
	 * @param string $expected Hash the manifest expected.
	 * @return string|null New path, or null when it could not be restored.
	 */
	private static function restore( int $id, string $expected ): ?string {
		$row = Store::get( $id );
		if ( ! $row || ! $row['enabled'] ) {
			Store::rebuild_manifest();
			return null;
		}

		$hash = (string) $row['file_hash'];
		$own  = Compiler::path( Compiler::filename( $id, $hash ) );
		if ( '' !== $hash && $hash !== $expected && is_file( $own ) && hash_file( 'sha256', $own ) === $hash ) {
			Store::rebuild_manifest();
			return $own;
		}

		$result = Compiler::compile( $id, (string) $row['type'], (string) $row['code'] );
		if ( is_wp_error( $result ) ) {
			// Code the compiler rejects (after a PHP upgrade, say) stays rejected: switch the snippet off so it is
			// not compiled again on every request. A write failure or a missing extension clears once the server is
			// fixed, so the snippet stays on.
			$disable = ! in_array( $result->get_error_code(), array( 'hksm_write_failed', 'hksm_missing_extension' ), true );
			$data    = $result->get_error_data();
			if ( ! Store::record_error( $id, $result->get_error_message(), (int) ( is_array( $data ) ? ( $data['line'] ?? 0 ) : 0 ), $disable ) && $disable ) {
				Store::rebuild_manifest();
			}
			return null;
		}

		if ( $result['hash'] !== $hash ) {
			Store::swap_hash( $id, $hash, $result['hash'] ); // A save that replaced the file meanwhile wins.
		}
		if ( $result['hash'] !== $expected ) {
			Store::rebuild_manifest();
		}

		self::mark_restored( $id );

		return Compiler::path( $result['file'] );
	}

	/**
	 * Record a throwable. \Error disables the snippet; \Exception is recorded only.
	 *
	 * @param int        $id Snippet id.
	 * @param \Throwable $e  What was thrown.
	 */
	private static function fail( int $id, \Throwable $e ): void {
		$path = ( self::$current['id'] ?? null ) === $id ? self::$current['path'] : ( self::$paths[ $id ] ?? '' );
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

		list( $message, $line ) = self::located( ! empty( self::$current['condition'] ), $e->getMessage(), $line );

		$key = $id . '|' . $message;
		if ( isset( self::$reported[ $key ] ) ) {
			return;
		}
		self::$reported[ $key ] = true;

		$disable = $e instanceof \Error;
		if ( ! $disable && self::seen( $id, $message, $line ) ) {
			return; // Already stored: no database read on every request.
		}
		if ( $disable ) {
			self::$disabled[ $id ] = true;
		}
		self::record( $id, $message, $line, $disable );
		self::$errs[ $id ] = Store::error_hash( $message, $line );
	}

	/**
	 * Store an error on the snippet's own site.
	 *
	 * @param int    $id      Snippet id.
	 * @param string $message Error message.
	 * @param int    $line    Editor line, or 0.
	 * @param bool   $disable Switch the snippet off.
	 */
	private static function record( int $id, string $message, int $line, bool $disable ): void {
		self::on_site(
			$id,
			static function () use ( $id, $message, $line, $disable ): void {
				if ( ! Store::record_error( $id, $message, $line, $disable ) && $disable ) {
					Store::rebuild_manifest(); // Nothing new to write; the manifest may still list the snippet.
				}
			}
		);
	}

	/**
	 * Run code with the site a snippet was loaded from as the current one: its row and condition files are there,
	 * also when a hook fires inside switch_to_blog().
	 *
	 * @param int      $id Snippet id.
	 * @param callable $callback What to run.
	 * @return mixed What $callback returns.
	 */
	private static function on_site( int $id, callable $callback ) {
		$site     = self::$sites[ $id ] ?? get_current_blog_id();
		$switched = is_multisite() && get_current_blog_id() !== $site;
		if ( $switched ) {
			switch_to_blog( $site );
		}
		try {
			return $callback();
		} finally {
			if ( $switched ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * Whether this error is the one already stored for the snippet (per the manifest's hash).
	 *
	 * @param int    $id      Snippet id.
	 * @param string $message Error message.
	 * @param int    $line    Editor line.
	 */
	private static function seen( int $id, string $message, int $line ): bool {
		return '' !== ( self::$errs[ $id ] ?? '' ) && Store::error_hash( $message, $line ) === self::$errs[ $id ];
	}

	/**
	 * Snippet id of a compiled file in the storage directory, or null.
	 *
	 * @param string $file Path from an error.
	 */
	private static function snippet_of_file( string $file ): ?int {
		if ( '' === $file || ! preg_match( '/^c?(\d+)-[0-9a-f]{12}\.php$/', basename( $file ), $m ) ) {
			return null;
		}
		// The current site's directory, and those loaded from: a switched site has another.
		$dirs = array_unique( array_merge( array( Compiler::dir() ), array_map( 'dirname', self::$paths ) ) );
		$dir  = realpath( dirname( $file ) );
		return false !== $dir && in_array( $dir, array_map( 'realpath', $dirs ), true ) ? (int) $m[1] : null;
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
				'path'     => '/', // Site-wide: COOKIEPATH misses wp-admin when WordPress lives in a subdirectory.
				'httponly' => true,
				// Lax, not Strict: a link opened from email or chat lands on wp-admin, which redirects a logged-out
				// admin to wp-login.php, and browsers drop a Strict cookie on that cross-site redirect, so snippets
				// would run on the login page. The cookie only switches snippets off, so sending it on top-level
				// navigations from other sites gives an attacker nothing.
				'samesite' => 'Lax',
				'secure'   => is_ssl(),
			)
		);
	}
}
