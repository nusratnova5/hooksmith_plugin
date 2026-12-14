<?php
/**
 * One condition rule type at a time: what it answers on this request.
 *
 * @package Hooksmith
 */

namespace Hooksmith;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Rules answer yes, no or unknown (null). Unknown means it can't be checked here or yet, and it stays unknown
 * under "is not", so a rule that can't be checked never matches.
 */
final class Rules {

	/**
	 * The "is" answer of a manifest rule. Reads memory only.
	 *
	 * @param array<string,mixed> $rule { r, op, v }.
	 */
	public static function evaluate( array $rule ): ?bool {
		$value = $rule['v'] ?? null;
		switch ( $rule['r'] ?? '' ) {
			case 'where':
				if ( defined( 'WP_CLI' ) && WP_CLI ) {
					return null;
				}
				// admin-ajax.php counts as both: front-end forms and dashboard features share it.
				return 'admin' === $value ? is_admin() : ( ! is_admin() || wp_doing_ajax() );
			case 'login':
				// Never make WordPress identify the visitor early: other plugins' logins must get their say first.
				return did_action( 'set_current_user' ) ? is_user_logged_in() === ( 'in' === $value ) : null;
			case 'url':
				$path = Conditions::request_path();
				if ( null === $path ) {
					return null;
				}
				foreach ( (array) $value as $pattern ) {
					if ( Conditions::rule_matches( $pattern, $path ) ) {
						return true;
					}
				}
				return false;
			case 'page':
				$post = self::viewed();
				if ( false === $post ) {
					return null;
				}
				return null !== $post && in_array( $post->ID, (array) $value, true );
		}
		return null;
	}

	/**
	 * The post being viewed: false when that can't be known (the admin, or before `wp`), null when the request
	 * views no post (an archive, search or 404).
	 *
	 * @return \WP_Post|null|false
	 */
	private static function viewed() {
		if ( is_admin() || ! did_action( 'wp' ) ) {
			return false;
		}
		$viewed = get_queried_object();
		return $viewed instanceof \WP_Post ? $viewed : null;
	}
}
