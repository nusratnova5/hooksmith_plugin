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
	 * No conditions: runs wherever its placements run.
	 */
	const DEFAULTS = array(
		'where' => 'any',
		'who'   => 'any',
		'pages' => null,
		'urls'  => null,
	);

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
	 * Check and normalize submitted conditions. Keys sent replace the stored ones; keys left out keep them.
	 *
	 * Page ids already stored are kept exactly as sent, with no lookup, so a page deleted since it was chosen never
	 * blocks a save. Only new ids must be an existing, non-trashed item of a viewable post type.
	 *
	 * @param array<string,mixed> $raw    Submitted conditions (partial or full).
	 * @param array<string,mixed> $stored Current conditions (DEFAULTS when creating; the source's when copying).
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function normalize( array $raw, array $stored ) {
		$c = array_merge( self::DEFAULTS, array_intersect_key( $stored, self::DEFAULTS ), array_intersect_key( $raw, self::DEFAULTS ) );

		if ( ! in_array( $c['where'], array( 'any', 'front', 'admin' ), true ) ) {
			return self::bad( __( 'Where must be Everywhere, Front end only or Admin only.', 'hooksmith' ) );
		}
		if ( ! in_array( $c['who'], array( 'any', 'in', 'out' ), true ) ) {
			return self::bad( __( 'Who must be Everyone, Logged in or Logged out.', 'hooksmith' ) );
		}

		if ( null !== $c['pages'] ) {
			$pages = self::normalize_pages( $c['pages'], self::page_ids( $stored ) );
			if ( is_wp_error( $pages ) ) {
				return $pages;
			}
			$c['pages'] = $pages;
		}

		if ( null !== $c['urls'] ) {
			if ( ! is_array( $c['urls'] ) || ! array_is_list( $c['urls'] ) ) {
				return self::bad( __( 'Specific URLs must be a list of rules.', 'hooksmith' ) );
			}
			if ( ! $c['urls'] ) {
				return self::bad( __( 'Add at least one URL rule, or remove the Specific URLs condition.', 'hooksmith' ) );
			}
			if ( count( $c['urls'] ) > self::MAX_RULES ) {
				return self::bad( __( 'At most 50 URL rules.', 'hooksmith' ) );
			}
			$rules = array();
			$kept  = is_array( $stored['urls'] ?? null ) ? $stored['urls'] : array();
			foreach ( $c['urls'] as $input ) {
				if ( ! is_string( $input ) ) {
					return self::bad( __( 'Specific URLs must be a list of rules.', 'hooksmith' ) );
				}
				// Stored rules are already normalized (decoded): normalizing them again would decode twice.
				if ( in_array( $input, $kept, true ) ) {
					$rules[] = $input;
					continue;
				}
				$rule = self::normalize_rule( $input );
				if ( is_wp_error( $rule ) ) {
					return $rule;
				}
				$rules[] = $rule;
			}
			$c['urls'] = array_values( array_unique( $rules ) );
		}

		return array(
			'where' => $c['where'],
			'who'   => $c['who'],
			'pages' => $c['pages'],
			'urls'  => $c['urls'],
		);
	}

	/**
	 * A condition its placements can never satisfy: Who before WordPress identifies the visitor, Specific pages
	 * before WordPress knows the page, or Specific pages with Admin only. The first clash found.
	 *
	 * @param array<string,mixed>                         $conditions Normalized conditions.
	 * @param array<int,array<string,mixed>>              $placements Normalized placements.
	 */
	public static function placement_clash( array $conditions, array $placements ): ?\WP_Error {
		$pages = null !== ( $conditions['pages'] ?? null );
		if ( $pages && 'admin' === ( $conditions['where'] ?? 'any' ) ) {
			return self::clash( __( "Specific pages can't be used with Admin only: no page is viewed in the admin.", 'hooksmith' ) );
		}
		foreach ( $placements as $placement ) {
			$hook = (string) ( $placement['hook'] ?? '' );
			if ( 'any' !== ( $conditions['who'] ?? 'any' ) && in_array( $hook, self::WHO_EARLY_HOOKS, true ) ) {
				return self::clash(
					sprintf(
						/* translators: %s: placement name. */
						__( "Logged in / Logged out can't be used with %s: WordPress hasn't identified the visitor yet. Use Init or a later placement.", 'hooksmith' ),
						self::placement_label( $hook )
					)
				);
			}
			if ( $pages && self::is_early( $hook ) ) {
				return self::clash(
					sprintf(
						/* translators: %s: placement name. */
						__( "Specific pages can't be used with %s: WordPress doesn't know the page yet. Use a later placement such as Frontend head.", 'hooksmith' ),
						self::placement_label( $hook )
					)
				);
			}
		}
		return null;
	}

	/**
	 * A placement's name in messages: the editor's label for the early presets, else the hook name.
	 *
	 * @param string $hook Hook or @root.
	 */
	public static function placement_label( string $hook ): string {
		$labels = array(
			'@root'             => __( 'Root', 'hooksmith' ),
			'plugins_loaded'    => __( 'Plugins loaded', 'hooksmith' ),
			'after_setup_theme' => __( 'After setup theme', 'hooksmith' ),
			'init'              => __( 'Init', 'hooksmith' ),
		);
		return $labels[ $hook ] ?? $hook;
	}

	/**
	 * Whether a snippet has any condition.
	 *
	 * @param array<string,mixed> $conditions Conditions.
	 */
	public static function has_any( array $conditions ): bool {
		return array_merge( self::DEFAULTS, array_intersect_key( $conditions, self::DEFAULTS ) ) !== self::DEFAULTS;
	}

	/**
	 * Pages not found on this site after an import, and all pages: [missing, total].
	 *
	 * @param array<string,mixed> $conditions Conditions.
	 * @return array{0:int,1:int}
	 */
	public static function missing_count( array $conditions ): array {
		$pages = is_array( $conditions['pages'] ?? null ) ? $conditions['pages'] : array();
		$gone  = 0;
		foreach ( $pages as $page ) {
			if ( isset( $page['missing'] ) ) {
				++$gone;
			}
		}
		return array( $gone, count( $pages ) );
	}

	/**
	 * Titles of the chosen pages for the editor, "(deleted page)" for one deleted or trashed since.
	 *
	 * @param array<string,mixed> $conditions Conditions.
	 * @return array<int,string>
	 */
	public static function page_labels( array $conditions ): array {
		$labels = array();
		foreach ( self::page_ids( $conditions ) as $id ) {
			$post          = get_post( $id );
			$labels[ $id ] = $post && 'trash' !== $post->post_status
				? ( '' === $post->post_title ? '#' . $id : $post->post_title )
				: __( '(deleted page)', 'hooksmith' );
		}
		return $labels;
	}

	/**
	 * Stored JSON as conditions; anything unreadable is "no conditions".
	 *
	 * @param string $json Column value.
	 * @return array<string,mixed>
	 */
	public static function from_db( string $json ): array {
		$c = json_decode( $json, true );
		return is_array( $c ) ? array_merge( self::DEFAULTS, array_intersect_key( $c, self::DEFAULTS ) ) : self::DEFAULTS;
	}

	/**
	 * The compact form the manifest keeps: only the conditions that are set, page ids without the missing entries
	 * (so a pages condition whose pages are all missing is `p: []` and never matches). Null without conditions.
	 *
	 * @param array<string,mixed> $conditions Conditions.
	 * @return array<string,mixed>|null
	 */
	public static function for_manifest( array $conditions ): ?array {
		$c   = array_merge( self::DEFAULTS, array_intersect_key( $conditions, self::DEFAULTS ) );
		$out = array();
		if ( 'any' !== $c['where'] ) {
			$out['w'] = $c['where'];
		}
		if ( 'any' !== $c['who'] ) {
			$out['u'] = $c['who'];
		}
		if ( null !== $c['pages'] ) {
			$out['p'] = self::page_ids( $c );
		}
		if ( null !== $c['urls'] ) {
			$out['r'] = array_values( (array) $c['urls'] );
		}
		return $out ? $out : null;
	}

	/**
	 * Whether a snippet's conditions match the current request. Cheapest first; anything that can't be checked
	 * yet doesn't match. Reads memory only.
	 *
	 * @param array<string,mixed>|null $c Compact conditions from the manifest.
	 */
	public static function matches( ?array $c ): bool {
		if ( null === $c ) {
			return true;
		}
		$group = array();
		foreach ( array( 'w' => 'where', 'u' => 'login', 'r' => 'url', 'p' => 'page' ) as $key => $type ) {
			if ( array_key_exists( $key, $c ) ) {
				$group[] = array(
					'r'  => $type,
					'op' => 'is',
					'v'  => $c[ $key ],
				);
			}
		}
		// Keys that are all unknown to this code give an empty group, which matches as it always did.
		return ! $group || self::matches_groups( array( $group ) );
	}

	/**
	 * Whether any group matches. A group matches when every one of its rules answers yes.
	 *
	 * @param array<int,array<int,array<string,mixed>>> $groups Manifest groups.
	 */
	public static function matches_groups( array $groups ): bool {
		foreach ( $groups as $group ) {
			foreach ( $group as $rule ) {
				if ( true !== self::answer( $rule ) ) {
					continue 2;
				}
			}
			if ( $group ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A rule's answer with its operator applied. "is not" with a value that wasn't found on this site is unknown:
	 * excluding something that isn't here must not mean running everywhere.
	 *
	 * @param array<string,mixed> $rule Manifest rule.
	 */
	private static function answer( array $rule ): ?bool {
		$is = Rules::evaluate( $rule );
		if ( null === $is || 'not' !== ( $rule['op'] ?? 'is' ) ) {
			return $is;
		}
		return empty( $rule['m'] ) ? ! $is : null;
	}

	/**
	 * Conditions as an export file carries them: each page as its post type and path, never its id. A deleted
	 * page stays as an empty pair, so a pages condition never disappears in an export. Null without conditions.
	 *
	 * @param array<string,mixed> $conditions Conditions.
	 * @return array<string,mixed>|null
	 */
	public static function export( array $conditions ): ?array {
		if ( ! self::has_any( $conditions ) ) {
			return null;
		}
		$c = array_merge( self::DEFAULTS, array_intersect_key( $conditions, self::DEFAULTS ) );
		if ( is_array( $c['pages'] ) ) {
			$pages = array();
			foreach ( $c['pages'] as $page ) {
				if ( isset( $page['missing'] ) ) {
					$pages[] = array(
						'type' => (string) $page['missing']['type'],
						'path' => (string) $page['missing']['path'],
					);
					continue;
				}
				$post    = get_post( (int) ( $page['id'] ?? 0 ) );
				$pages[] = $post && 'trash' !== $post->post_status
					? array(
						'type' => $post->post_type,
						'path' => (string) get_page_uri( $post ),
					)
					: array(
						'type' => '',
						'path' => '',
					);
			}
			$c['pages'] = $pages;
		}
		return $c;
	}

	/**
	 * Conditions from an export file, with each page looked up on this site by type and path, never by id. Not
	 * found, an empty path or a type this site can't show → a missing entry that never matches. Entries of the
	 * wrong shape are left for normalize() to refuse.
	 *
	 * @param array<string,mixed> $raw Conditions from the file.
	 * @return array<string,mixed>
	 */
	public static function import( array $raw ): array {
		if ( ! isset( $raw['pages'] ) || ! is_array( $raw['pages'] ) ) {
			return $raw;
		}
		$pages = array();
		foreach ( $raw['pages'] as $page ) {
			if ( ! is_array( $page ) || ! is_string( $page['type'] ?? null ) || ! is_string( $page['path'] ?? null ) ) {
				$pages[] = $page;
				continue;
			}
			$type  = $page['type'];
			$path  = $page['path'];
			$found = '' !== $path && post_type_exists( $type ) && is_post_type_viewable( $type ) ? get_page_by_path( $path, OBJECT, $type ) : null;
			// get_page_by_path() also searches attachments: only the exported type counts.
			if ( $found instanceof \WP_Post && $type === $found->post_type && 'trash' !== $found->post_status ) {
				$pages[] = array( 'id' => $found->ID );
			} else {
				$pages[] = array(
					'missing' => array(
						'type' => $type,
						'path' => $path,
					),
				);
			}
		}
		$raw['pages'] = $pages;
		return $raw;
	}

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
	 * Check a submitted page list.
	 *
	 * @param mixed     $pages  Submitted list.
	 * @param int[]     $stored Page ids already stored on the snippet.
	 * @return array<int,array<string,mixed>>|\WP_Error
	 */
	private static function normalize_pages( $pages, array $stored ) {
		if ( ! is_array( $pages ) || ! array_is_list( $pages ) ) {
			return self::bad( __( 'Specific pages must be a list of pages.', 'hooksmith' ) );
		}
		if ( ! $pages ) {
			return self::bad( __( 'Choose at least one page, or remove the Specific pages condition.', 'hooksmith' ) );
		}
		if ( count( $pages ) > self::MAX_PAGES ) {
			return self::bad( __( 'At most 100 pages.', 'hooksmith' ) );
		}
		$out  = array();
		$seen = array();
		foreach ( $pages as $page ) {
			if ( is_array( $page ) && isset( $page['id'] ) && is_int( $page['id'] ) && $page['id'] > 0 ) {
				$id = $page['id'];
				if ( ! in_array( $id, $stored, true ) && ! self::viewable( $id ) ) {
					/* translators: %d: page id. */
					return self::bad( sprintf( __( "Page %d doesn't exist or can't be viewed.", 'hooksmith' ), $id ) );
				}
				if ( ! isset( $seen[ $id ] ) ) {
					$seen[ $id ] = true;
					$out[]       = array( 'id' => $id );
				}
			} elseif ( is_array( $page ) && isset( $page['missing'] ) && is_array( $page['missing'] ) && is_string( $page['missing']['type'] ?? null ) && is_string( $page['missing']['path'] ?? null ) ) {
				$out[] = array(
					'missing' => array(
						'type' => $page['missing']['type'],
						'path' => $page['missing']['path'],
					),
				);
			} else {
				return self::bad( __( 'Specific pages must be a list of pages.', 'hooksmith' ) );
			}
		}
		return $out;
	}

	/**
	 * Ids of the chosen pages (not the missing ones).
	 *
	 * @param array<string,mixed> $conditions Conditions.
	 * @return int[]
	 */
	private static function page_ids( array $conditions ): array {
		$ids = array();
		foreach ( is_array( $conditions['pages'] ?? null ) ? $conditions['pages'] : array() as $page ) {
			if ( is_array( $page ) && isset( $page['id'] ) ) {
				$ids[] = (int) $page['id'];
			}
		}
		return $ids;
	}

	/**
	 * Whether an id is an existing, non-trashed item of a viewable post type.
	 *
	 * @param int $id Post id.
	 */
	private static function viewable( int $id ): bool {
		$post = get_post( $id );
		return $post && 'trash' !== $post->post_status && is_post_type_viewable( $post->post_type );
	}

	/**
	 * Whether a placement runs before WordPress knows the page being viewed.
	 *
	 * @param string $hook Hook or @root.
	 */
	private static function is_early( string $hook ): bool {
		if ( in_array( $hook, self::EARLY_HOOKS, true ) ) {
			return true;
		}
		foreach ( self::EARLY_PREFIXES as $prefix ) {
			if ( 0 === strpos( $hook, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Invalid-condition error.
	 *
	 * @param string $message Message.
	 */
	private static function bad( string $message ): \WP_Error {
		return new \WP_Error( 'hksm_bad_condition', $message, array( 'status' => 400 ) );
	}

	/**
	 * Condition-and-placement clash error.
	 *
	 * @param string $message Message.
	 */
	private static function clash( string $message ): \WP_Error {
		return new \WP_Error( 'hksm_condition_placement', $message, array( 'status' => 400 ) );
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
