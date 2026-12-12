<?php
/**
 * Snippet conditions: where, who, specific pages and specific URLs.
 *
 * @package Hooksmith
 */

namespace Hooksmith;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Condition rules. Everything fails closed: an address, page or check that can't be read matches nothing.
 */
final class Conditions {

	/**
	 * Most pages, URL rules, and characters in one rule.
	 */
	const MAX_PAGES       = 100;
	const MAX_RULES       = 50;
	const MAX_RULE_LENGTH = 200;

	/**
	 * Placements that run before WordPress knows the page being viewed. Mirrored in src/utils.js; the fixture
	 * tests/fixtures/condition-hooks.json keeps both in step.
	 */
	const EARLY_HOOKS = array(
		'@root',
		'muplugins_loaded',
		'plugins_loaded',
		'setup_theme',
		'after_setup_theme',
		'set_current_user',
		'init',
		'widgets_init',
		'wp_loaded',
		'parse_request',
		'send_headers',
		'pre_get_posts',
		'admin_init',
		'admin_menu',
		'current_screen',
		'login_init',
		'rest_api_init',
	);

	/**
	 * Hook name prefixes that also run before the page is known.
	 */
	const EARLY_PREFIXES = array( 'wp_ajax_', 'admin_post_', 'rest_' );

	/**
	 * Placements that always run before WordPress identifies the visitor.
	 */
	const WHO_EARLY_HOOKS = array( '@root', 'muplugins_loaded', 'plugins_loaded', 'setup_theme', 'after_setup_theme' );

	/**
	 * Normalized request paths, by site, base and address.
	 *
	 * @var array<string,?string>
	 */
	private static $paths = array();

	/**
	 * Forget cached request paths.
	 */
	public static function reset(): void {
		self::$paths = array();
	}

	/**
	 * The current request's path, normalized against this site's base path, or null when it matches no rule.
	 * Admin requests and the login page are measured from site_url(), everything else from home_url().
	 */
	public static function request_path(): ?string {
		if ( ! isset( $_SERVER['REQUEST_URI'] ) || ! is_string( $_SERVER['REQUEST_URI'] ) ) {
			return null;
		}
		// Raw on purpose: normalize_path() is the validation. WordPress adds slashes once plugins have loaded.
		$uri = $_SERVER['REQUEST_URI']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Unslashed just below, once WordPress has slashed it.
		if ( did_action( 'plugins_loaded' ) && ! doing_action( 'plugins_loaded' ) ) {
			$uri = wp_unslash( $uri );
		}
		$admin = is_admin() || 'wp-login.php' === ( $GLOBALS['pagenow'] ?? '' );
		$base  = self::base_path( $admin ? site_url() : home_url() );
		$key   = get_current_blog_id() . '|' . $base . '|' . $uri;
		if ( ! array_key_exists( $key, self::$paths ) ) {
			self::$paths[ $key ] = self::normalize_path( $uri, $base );
		}
		return self::$paths[ $key ];
	}

	/**
	 * Normalize a request address (roadmap step 2, steps 1-9). Null means it matches no rule.
	 *
	 * @param string $raw  Request URI as sent.
	 * @param string $base Site base path, '' for a root site.
	 */
	public static function normalize_path( string $raw, string $base ): ?string {
		$query = strpos( $raw, '?' );
		$path  = false === $query ? $raw : substr( $raw, 0, $query );
		if ( '' === $path || '/' !== $path[0] || self::malformed( $path ) ) {
			return null;
		}
		$path = self::decode( $path );
		if ( null === $path || self::unsafe( $path ) || false !== strpos( $path, '\\' ) ) {
			return null;
		}
		$path = self::tidy( $path );

		$base = self::tidy_base( $base );
		if ( '' === $base ) {
			return $path;
		}
		if ( $path === $base ) {
			return '/';
		}
		if ( 0 === strpos( $path, $base . '/' ) ) {
			return substr( $path, strlen( $base ) );
		}
		return null;
	}

	/**
	 * Check and normalize one URL rule as typed. A full address on this site is cut down to its path.
	 *
	 * @param string $input Rule as typed.
	 * @return string|\WP_Error
	 */
	public static function normalize_rule( string $input ) {
		$rule = trim( $input );
		if ( preg_match( '#^https?://#i', $rule ) ) {
			$rule = self::address_to_rule( $rule );
			if ( null === $rule ) {
				return self::bad_rule( $input, __( "it's an address on another site.", 'hooksmith' ) );
			}
		}
		if ( '' === $rule || ! in_array( $rule[0], array( '/', '*' ), true ) || 0 === strpos( $rule, '//' ) ) {
			return self::bad_rule( $input, __( 'it must start with / or *.', 'hooksmith' ) );
		}
		if ( strpbrk( $rule, '?#\\' ) || preg_match( '/%(2f|5c)/i', $rule ) ) {
			/* translators: %2F and %5C are literal text (an encoded slash and backslash), not placeholders. */
			return self::bad_rule( $input, __( "it can't contain ?, #, a backslash, %2F or %5C.", 'hooksmith' ) );
		}
		if ( self::malformed( $rule ) ) {
			return self::bad_rule( $input, __( 'it has malformed % encoding.', 'hooksmith' ) );
		}
		$decoded = self::decode( $rule );
		if ( null === $decoded ) {
			return self::bad_rule( $input, __( 'it has malformed % encoding.', 'hooksmith' ) );
		}
		if ( preg_match( '/[\x00-\x1F\x7F]/', $decoded ) ) {
			return self::bad_rule( $input, __( "it can't contain control characters.", 'hooksmith' ) );
		}
		if ( self::dot_segment( $decoded ) ) {
			return self::bad_rule( $input, __( "it can't contain . or .. parts.", 'hooksmith' ) );
		}
		$rule = self::tidy( $decoded );
		if ( mb_strlen( $rule ) > self::MAX_RULE_LENGTH ) {
			return self::bad_rule( $input, __( "it's longer than 200 characters.", 'hooksmith' ) );
		}
		return $rule;
	}

	/**
	 * Whether a normalized path matches a normalized rule. `*` matches anything, including `/`, or nothing; the
	 * rest is compared as plain text, piece by piece.
	 *
	 * @param string $rule Normalized rule.
	 * @param string $path Normalized path.
	 */
	public static function rule_matches( string $rule, string $path ): bool {
		$pieces = explode( '*', $rule );
		if ( 1 === count( $pieces ) ) {
			return $path === $rule;
		}
		// '/shop/*' also matches '/shop' itself.
		if ( '/*' === substr( $rule, -2 ) && substr( $rule, 0, -2 ) === $path ) {
			return true;
		}
		$first = array_shift( $pieces );
		$last  = (string) array_pop( $pieces );
		$limit = strlen( $path ) - strlen( $last );
		if ( 0 !== strpos( $path, $first ) || $limit < strlen( $first ) || substr( $path, $limit ) !== $last ) {
			return false;
		}
		$at = strlen( $first );
		foreach ( $pieces as $piece ) {
			$found = '' === $piece ? $at : strpos( $path, $piece, $at );
			if ( false === $found || $found + strlen( $piece ) > $limit ) {
				return false;
			}
			$at = $found + strlen( $piece );
		}
		return true;
	}

	/**
	 * A full address on this site as a rule path, with the base path removed; null for another host or a path
	 * outside the base.
	 *
	 * @param string $address Address starting with http:// or https://.
	 */
	private static function address_to_rule( string $address ): ?string {
		$rest  = (string) preg_replace( '#^https?://#i', '', $address );
		$slash = strpos( $rest, '/' );
		$host  = false === $slash ? $rest : substr( $rest, 0, $slash );
		$path  = false === $slash ? '/' : substr( $rest, $slash );
		if ( strtolower( $host ) !== strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ) {
			return null;
		}
		$admin = 1 === preg_match( '#/(wp-admin(/|$)|wp-login\.php)#i', $path );
		$base  = self::tidy_base( self::base_path( $admin ? site_url() : home_url() ) );
		if ( '' === $base ) {
			return $path;
		}
		$lower = strtolower( $path );
		if ( rtrim( $lower, '/' ) === $base ) {
			return '/';
		}
		if ( 0 === strpos( $lower, $base . '/' ) ) {
			return substr( $path, strlen( $base ) );
		}
		return null;
	}

	/**
	 * The path part of a site address, '' for a root site.
	 *
	 * @param string $url Site address.
	 */
	private static function base_path( string $url ): string {
		return (string) wp_parse_url( $url, PHP_URL_PATH );
	}

	/**
	 * Base path in the form paths are compared in: lowercase, no trailing slash, '' for root.
	 *
	 * @param string $base Base path.
	 */
	private static function tidy_base( string $base ): string {
		$base = rtrim( mb_strtolower( $base ), '/' );
		return '' === $base || '/' !== $base[0] ? '' : $base;
	}

	/**
	 * Whether a `%` isn't followed by two hex digits.
	 *
	 * @param string $text Text.
	 */
	private static function malformed( string $text ): bool {
		return 1 === preg_match( '/%(?![0-9A-Fa-f]{2})/', $text );
	}

	/**
	 * Decode once, keeping %2F and %5C as literal text; null when the result isn't valid UTF-8.
	 *
	 * @param string $text Encoded text.
	 */
	private static function decode( string $text ): ?string {
		$parts = preg_split( '/(%2[fF]|%5[cC])/', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$out   = '';
		foreach ( (array) $parts as $i => $part ) {
			$out .= 0 === $i % 2 ? rawurldecode( (string) $part ) : (string) $part;
		}
		return mb_check_encoding( $out, 'UTF-8' ) ? $out : null;
	}

	/**
	 * Control characters, or a `.` or `..` segment.
	 *
	 * @param string $path Decoded path.
	 */
	private static function unsafe( string $path ): bool {
		return 1 === preg_match( '/[\x00-\x1F\x7F]/', $path ) || self::dot_segment( $path );
	}

	/**
	 * Whether a path has a `.` or `..` segment.
	 *
	 * @param string $path Decoded path.
	 */
	private static function dot_segment( string $path ): bool {
		foreach ( explode( '/', $path ) as $segment ) {
			if ( '.' === $segment || '..' === $segment ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Collapse repeated slashes, drop the trailing slash (except on '/'), lowercase.
	 *
	 * @param string $path Decoded path or rule.
	 */
	private static function tidy( string $path ): string {
		$path = (string) preg_replace( '#/{2,}#', '/', $path );
		if ( strlen( $path ) > 1 ) {
			$path = rtrim( $path, '/' );
			$path = '' === $path ? '/' : $path;
		}
		return mb_strtolower( $path );
	}

	/**
	 * Refused-rule error.
	 *
	 * @param string $rule   Rule as typed.
	 * @param string $reason Why.
	 */
	private static function bad_rule( string $rule, string $reason ): \WP_Error {
		return new \WP_Error(
			'hksm_bad_condition',
			/* translators: 1: URL rule as typed, 2: reason it was refused. */
			sprintf( __( 'URL rule "%1$s" can\'t be used: %2$s', 'hooksmith' ), $rule, $reason ),
			array( 'status' => 400 )
		);
	}
}
