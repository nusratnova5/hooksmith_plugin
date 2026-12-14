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
	 * No conditions: runs wherever its placements run. Otherwise a list of groups, each a list of
	 * { r, op, v } rules: any group, all its rules.
	 */
	const DEFAULTS = array( 'groups' => array() );

	/**
	 * Most groups, rules in a group, items in a list, URL paths in a rule, and characters in one path.
	 */
	const MAX_GROUPS      = 10;
	const MAX_GROUP_RULES = 10;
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
	 * Check and normalize submitted conditions. The groups sent replace the stored ones. Values already stored are
	 * kept exactly, with no lookup, so a page deleted since it was chosen never blocks a save.
	 *
	 * @param array<string,mixed> $raw    Submitted { groups }.
	 * @param array<string,mixed> $stored Current conditions (DEFAULTS when creating; the source's when copying).
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function normalize( array $raw, array $stored ) {
		if ( ! empty( $raw['incomplete'] ) ) {
			return self::bad( __( "The form arrived incomplete, so nothing was saved. Use fewer rules or raise PHP's max_input_vars.", 'hooksmith' ) );
		}
		$groups = $raw['groups'] ?? null;
		if ( ! is_array( $groups ) || ! array_is_list( $groups ) ) {
			return self::bad( __( 'Conditions must be a list of groups.', 'hooksmith' ) );
		}
		if ( count( $groups ) > self::MAX_GROUPS ) {
			return self::bad( __( 'At most 10 condition groups.', 'hooksmith' ) );
		}
		$out = array();
		$php = 0;
		foreach ( $groups as $g => $group ) {
			if ( ! is_array( $group ) || ! array_is_list( $group ) || ! $group ) {
				return self::bad( __( 'A condition group needs at least one rule.', 'hooksmith' ) );
			}
			if ( count( $group ) > self::MAX_GROUP_RULES ) {
				return self::bad( __( 'At most 10 rules in a group.', 'hooksmith' ) );
			}
			$rules = array();
			foreach ( $group as $i => $rule ) {
				$type = is_array( $rule ) && is_string( $rule['r'] ?? null ) ? $rule['r'] : '';
				$rule = Rules::normalize( '' === $type ? array() : $rule, self::values( $stored, $type ) );
				if ( is_wp_error( $rule ) ) {
					return 'php' === $type ? self::locate( $rule, $g + 1, $i + 1 ) : $rule;
				}
				if ( 'php' === $type && ++$php > Condition_Code::MAX_RULES ) {
					return self::bad( __( 'At most 5 PHP code rules.', 'hooksmith' ) );
				}
				$rules[] = $rule;
			}
			$out[] = $rules;
		}
		return array( 'groups' => $out );
	}

	/**
	 * A PHP rule's error, naming the rule it is in. Its line is one of the condition, not of the snippet's code,
	 * so it goes in the message and not in the data the editor jumps to.
	 *
	 * @param \WP_Error $error Error.
	 * @param int       $group Group number, from 1.
	 * @param int       $rule  Rule number in the group, from 1.
	 */
	private static function locate( \WP_Error $error, int $group, int $rule ): \WP_Error {
		$data = (array) $error->get_error_data();
		$line = (int) ( $data['line'] ?? 0 );
		unset( $data['line'] );
		$where = $line
			/* translators: 1: group number, 2: rule number, 3: line number. */
			? sprintf( __( 'PHP condition (group %1$d, rule %2$d, line %3$d)', 'hooksmith' ), $group, $rule, $line )
			/* translators: 1: group number, 2: rule number. */
			: sprintf( __( 'PHP condition (group %1$d, rule %2$d)', 'hooksmith' ), $group, $rule );
		return new \WP_Error( $error->get_error_code(), $where . ': ' . $error->get_error_message(), $data );
	}

	/**
	 * Every stored value of one rule type, across all groups.
	 *
	 * @param array<string,mixed> $conditions Conditions.
	 * @param string              $type       Rule type.
	 * @return array<int,mixed>
	 */
	private static function values( array $conditions, string $type ): array {
		$out = array();
		foreach ( (array) ( $conditions['groups'] ?? array() ) as $group ) {
			foreach ( (array) $group as $rule ) {
				if ( ( $rule['r'] ?? '' ) === $type ) {
					$value = $rule['v'] ?? null;
					$out   = array_merge( $out, is_array( $value ) ? array_values( $value ) : array( $value ) );
				}
			}
		}
		return $out;
	}

	/**
	 * A rule its placements can never satisfy: a visitor rule before WordPress identifies the visitor, a content
	 * rule before WordPress knows the page, or a content rule in a group that only matches the admin. The first
	 * clash found.
	 *
	 * @param array<string,mixed>            $conditions Normalized conditions.
	 * @param array<int,array<string,mixed>> $placements Normalized placements.
	 */
	public static function placement_clash( array $conditions, array $placements ): ?\WP_Error {
		$groups  = (array) ( $conditions['groups'] ?? array() );
		$visitor = false;
		$content = false;
		foreach ( $groups as $group ) {
			$pages = false;
			$admin = false;
			foreach ( $group as $rule ) {
				$pages   = $pages || in_array( $rule['r'], Rules::CONTENT, true );
				$visitor = $visitor || in_array( $rule['r'], Rules::VISITOR, true );
				$admin   = $admin || ( 'where' === $rule['r'] && ( 'is' === $rule['op'] ? 'admin' : 'front' ) === $rule['v'] );
			}
			if ( $pages && $admin ) {
				return self::clash( __( "Page and content rules can't be in a group that only matches the admin: no page is viewed there.", 'hooksmith' ) );
			}
			$content = $content || $pages;
		}
		foreach ( $placements as $placement ) {
			$hook = (string) ( $placement['hook'] ?? '' );
			if ( $visitor && in_array( $hook, self::WHO_EARLY_HOOKS, true ) ) {
				return self::clash(
					sprintf(
						/* translators: %s: placement name. */
						__( "Login status, User and User role rules can't be used with %s: WordPress hasn't identified the visitor yet. Use Init or a later placement.", 'hooksmith' ),
						self::placement_label( $hook )
					)
				);
			}
			if ( $content && self::is_early( $hook ) ) {
				return self::clash(
					sprintf(
						/* translators: %s: placement name. */
						__( "Page and content rules can't be used with %s: WordPress doesn't know the page yet. Use a later placement such as Frontend head.", 'hooksmith' ),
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
		return ! empty( $conditions['groups'] );
	}

	/**
	 * Values not found on this site after an import, and all list values: [missing, total].
	 *
	 * @param array<string,mixed> $conditions Conditions.
	 * @return array{0:int,1:int}
	 */
	public static function missing_count( array $conditions ): array {
		$gone  = 0;
		$total = 0;
		foreach ( (array) ( $conditions['groups'] ?? array() ) as $group ) {
			foreach ( (array) $group as $rule ) {
				foreach ( is_array( $rule['v'] ?? null ) ? $rule['v'] : array() as $value ) {
					++$total;
					$gone += is_array( $value ) && isset( $value['missing'] ) ? 1 : 0;
				}
			}
		}
		return array( $gone, $total );
	}

	/**
	 * Titles of the chosen pages for the editor, "(deleted page)" for one deleted or trashed since.
	 *
	 * @param array<string,mixed> $conditions Conditions.
	 * @return array<int,string>
	 */
	public static function page_labels( array $conditions ): array {
		$labels = array();
		foreach ( self::values( $conditions, 'page' ) as $page ) {
			if ( ! isset( $page['id'] ) ) {
				continue;
			}
			$id            = (int) $page['id'];
			$post          = get_post( $id );
			$labels[ $id ] = $post && 'trash' !== $post->post_status
				? ( '' === $post->post_title ? '#' . $id : $post->post_title )
				: __( '(deleted page)', 'hooksmith' );
		}
		return $labels;
	}

	/**
	 * Stored JSON as conditions. An empty column means none. Anything else that can't be read gives a rule that
	 * never matches: damaged conditions must not make a snippet run everywhere.
	 *
	 * @param string $json Column value.
	 * @return array<string,mixed>
	 */
	public static function from_db( string $json ): array {
		if ( '' === $json ) {
			return self::DEFAULTS;
		}
		$never = array(
			'groups' => array(
				array(
					array(
						'r'  => 'url',
						'op' => 'is',
						'v'  => array(),
					),
				),
			),
		);
		$c     = json_decode( $json, true );
		if ( ! is_array( $c ) ) {
			return $never;
		}
		if ( ! array_key_exists( 'groups', $c ) ) {
			return array_diff_key( $c, array_flip( array( 'where', 'who', 'pages', 'urls' ) ) ) ? $never : self::from_legacy( $c );
		}
		if ( ! is_array( $c['groups'] ) ) {
			return $never;
		}
		foreach ( $c['groups'] as $group ) {
			if ( ! is_array( $group ) ) {
				return $never;
			}
			foreach ( $group as $rule ) {
				if ( ! is_array( $rule ) || ! is_string( $rule['r'] ?? null ) || ! is_string( $rule['op'] ?? null ) || ! array_key_exists( 'v', $rule ) ) {
					return $never;
				}
			}
		}
		return array( 'groups' => array_values( $c['groups'] ) );
	}

	/**
	 * The step 2 shape ( where, who, pages, urls ) as one group.
	 *
	 * @param array<string,mixed> $old Old conditions, full or partial.
	 * @return array<string,mixed>
	 */
	public static function from_legacy( array $old ): array {
		$group = array();
		foreach ( array(
			'where' => 'where',
			'who'   => 'login',
			'pages' => 'page',
			'urls'  => 'url',
		) as $key => $type ) {
			$value = $old[ $key ] ?? null;
			if ( null !== $value && 'any' !== $value ) {
				$group[] = array(
					'r'  => $type,
					'op' => 'is',
					'v'  => $value,
				);
			}
		}
		return array( 'groups' => $group ? array( $group ) : array() );
	}

	/**
	 * The compact form the manifest keeps, or null without conditions. Each group's rules are ordered cheapest
	 * first; missing values are left out and the rule is marked. The empty `r` makes an older Hooksmith, which
	 * reads it as "no URL rule matches", run nothing.
	 *
	 * @param array<string,mixed> $conditions Conditions.
	 * @return array<string,mixed>|null
	 */
	public static function for_manifest( array $conditions ): ?array {
		if ( ! self::has_any( $conditions ) ) {
			return null;
		}
		$groups = array();
		foreach ( $conditions['groups'] as $group ) {
			$rules = array_map( array( Rules::class, 'compact' ), array_values( $group ) );
			usort( $rules, static fn( array $a, array $b ): int => Rules::cost( $a['r'] ) <=> Rules::cost( $b['r'] ) );
			$groups[] = $rules;
		}
		return array(
			'g' => $groups,
			'r' => array(),
		);
	}

	/**
	 * Whether a snippet's conditions match the current request. Anything that can't be checked yet doesn't
	 * match. Reads memory only.
	 *
	 * @param array<string,mixed>|null $c   Compact conditions from the manifest.
	 * @param callable|null            $php Runs a PHP rule's file, given its hash. Without it such a rule is unknown.
	 */
	public static function matches( ?array $c, ?callable $php = null ): bool {
		if ( null === $c ) {
			return true;
		}
		if ( isset( $c['g'] ) ) {
			return self::matches_groups( $c['g'], $php );
		}
		// A manifest written before the upgrade, met before it is rebuilt.
		$group = array();
		foreach ( array(
			'w' => 'where',
			'u' => 'login',
			'r' => 'url',
			'p' => 'page',
		) as $key => $type ) {
			if ( array_key_exists( $key, $c ) ) {
				$group[] = array(
					'r'  => $type,
					'op' => 'is',
					'v'  => $c[ $key ],
				);
			}
		}
		return ! $group || self::matches_groups( array( $group ), $php );
	}

	/**
	 * Whether any group matches. A group matches when every one of its rules answers yes.
	 *
	 * @param array<int,array<int,array<string,mixed>>> $groups Manifest groups.
	 * @param callable|null                             $php    Runs a PHP rule's file.
	 */
	public static function matches_groups( array $groups, ?callable $php = null ): bool {
		foreach ( $groups as $group ) {
			foreach ( $group as $rule ) {
				if ( true !== self::answer( $rule, $php ) ) {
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
	 * @param callable|null       $php  Runs a PHP rule's file.
	 */
	private static function answer( array $rule, ?callable $php ): ?bool {
		$is = Rules::evaluate( $rule, $php );
		if ( null === $is || 'not' !== ( $rule['op'] ?? 'is' ) ) {
			return $is;
		}
		return empty( $rule['m'] ) ? ! $is : null;
	}

	/**
	 * Conditions as an export file carries them: values travel by name or path, never by id. Null without
	 * conditions.
	 *
	 * @param array<string,mixed> $conditions Conditions.
	 * @return array<string,mixed>|null
	 */
	public static function export( array $conditions ): ?array {
		if ( ! self::has_any( $conditions ) ) {
			return null;
		}
		return array( 'groups' => self::each_rule( $conditions['groups'], array( Rules::class, 'export' ) ) );
	}

	/**
	 * Conditions from an export file, with each value looked up on this site. Files of versions 1 and 2 have the
	 * step 2 shape. Entries of the wrong shape are left for normalize() to refuse.
	 *
	 * @param array<string,mixed> $raw Conditions from the file.
	 * @return array<string,mixed>
	 */
	public static function import( array $raw ): array {
		if ( ! array_key_exists( 'groups', $raw ) ) {
			$raw = self::from_legacy( $raw );
		}
		if ( is_array( $raw['groups'] ) ) {
			$raw['groups'] = self::each_rule( $raw['groups'], array( Rules::class, 'import' ) );
		}
		return $raw;
	}

	/**
	 * Run a callback on every well-formed rule.
	 *
	 * @param array<int,mixed> $groups Groups.
	 * @param callable         $change Rule in, rule out.
	 * @return array<int,mixed>
	 */
	private static function each_rule( array $groups, callable $change ): array {
		return array_map(
			static fn( $group ) => is_array( $group ) ? array_map( static fn( $rule ) => is_array( $rule ) ? $change( $rule ) : $rule, $group ) : $group,
			$groups
		);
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
	public static function bad( string $message ): \WP_Error {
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
