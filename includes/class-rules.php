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
	 * Operators each rule type allows.
	 */
	const OPS = array(
		'where' => array( 'is', 'not' ),
		'login' => array( 'is' ),
		'page'  => array( 'is', 'not' ),
		'url'   => array( 'is', 'not' ),
	);

	/**
	 * Cheapest first: the order rules of a group are checked in.
	 */
	const COST = array( 'where', 'device', 'day', 'time', 'url', 'login', 'user', 'role', 'page', 'post_type', 'parent', 'term', 'php' );

	/**
	 * Rules that read the viewed post.
	 */
	const CONTENT = array( 'page', 'post_type', 'parent', 'term' );

	/**
	 * Rules that need WordPress to have identified the visitor.
	 */
	const VISITOR = array( 'login', 'user', 'role' );

	/**
	 * The rule types the editor offers, in its order: label, operators, how the value is entered, and whether the
	 * answer differs between visitors (which a page cache ignores).
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function types(): array {
		return array(
			'where' => array(
				'label'   => __( 'Where', 'hooksmith' ),
				'ops'     => self::OPS['where'],
				'input'   => 'select',
				'choices' => array(
					'front' => __( 'Front end', 'hooksmith' ),
					'admin' => __( 'Admin', 'hooksmith' ),
				),
			),
			'login' => array(
				'label'   => __( 'Login status', 'hooksmith' ),
				'ops'     => self::OPS['login'],
				'input'   => 'select',
				'choices' => array(
					'in'  => __( 'Logged in', 'hooksmith' ),
					'out' => __( 'Logged out', 'hooksmith' ),
				),
				'varies'  => true,
			),
			'page'  => array(
				'label'       => __( 'Page', 'hooksmith' ),
				'ops'         => self::OPS['page'],
				'input'       => 'search',
				'source'      => 'post',
				'placeholder' => __( 'Search pages…', 'hooksmith' ),
			),
			'url'   => array(
				'label' => __( 'URL', 'hooksmith' ),
				'ops'   => self::OPS['url'],
				'input' => 'urls',
			),
		);
	}

	/**
	 * Names of a list rule's chosen values, in their order.
	 *
	 * @param array<string,mixed> $rule Stored rule.
	 * @return array<int,string>
	 */
	public static function labels( array $rule ): array {
		$out = array();
		foreach ( array_values( (array) ( $rule['v'] ?? array() ) ) as $item ) {
			if ( isset( $item['missing'] ) ) {
				/* translators: %s: what was not found, such as a post type and path. */
				$out[] = sprintf( __( 'Page not found: %s', 'hooksmith' ), implode( ' ', (array) $item['missing'] ) );
				continue;
			}
			$id    = (int) ( $item['id'] ?? 0 );
			$post  = get_post( $id );
			$out[] = $post && 'trash' !== $post->post_status
				? ( '' === $post->post_title ? '#' . $id : $post->post_title )
				: __( '(deleted page)', 'hooksmith' );
		}
		return $out;
	}

	/**
	 * Position in COST.
	 *
	 * @param string $type Rule type.
	 */
	public static function cost( string $type ): int {
		$at = array_search( $type, self::COST, true );
		return false === $at ? count( self::COST ) : (int) $at;
	}

	/**
	 * Check one submitted rule.
	 *
	 * @param array<string,mixed> $rule { r, op, v }.
	 * @param array<int,mixed>    $kept Values already stored for this rule type, kept without a lookup.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function normalize( array $rule, array $kept ) {
		$type  = (string) ( $rule['r'] ?? '' );
		$op    = $rule['op'] ?? 'is';
		$value = $rule['v'] ?? null;
		if ( ! isset( self::OPS[ $type ] ) ) {
			return Conditions::bad( __( 'This kind of rule is not known.', 'hooksmith' ) );
		}
		if ( ! in_array( $op, self::OPS[ $type ], true ) ) {
			return Conditions::bad( __( "That operator can't be used with this rule.", 'hooksmith' ) );
		}
		switch ( $type ) {
			case 'where':
				if ( 'front' !== $value && 'admin' !== $value ) {
					return Conditions::bad( __( 'Where must be Front end or Admin.', 'hooksmith' ) );
				}
				break;
			case 'login':
				if ( 'in' !== $value && 'out' !== $value ) {
					return Conditions::bad( __( 'Login status must be Logged in or Logged out.', 'hooksmith' ) );
				}
				break;
			case 'url':
				$value = self::normalize_urls( $value, $kept );
				break;
			case 'page':
				$value = self::normalize_pages( $value, $kept );
				break;
		}
		if ( is_wp_error( $value ) ) {
			return $value;
		}
		return array(
			'r'  => $type,
			'op' => $op,
			'v'  => $value,
		);
	}

	/**
	 * URL paths, normalized. Stored ones are already decoded: normalizing them again would decode twice.
	 *
	 * @param mixed            $urls Submitted list.
	 * @param array<int,mixed> $kept Stored paths.
	 * @return string[]|\WP_Error
	 */
	private static function normalize_urls( $urls, array $kept ) {
		if ( ! is_array( $urls ) || ! array_is_list( $urls ) ) {
			return Conditions::bad( __( 'A URL rule needs a list of paths.', 'hooksmith' ) );
		}
		if ( ! $urls ) {
			return Conditions::bad( __( 'Add at least one URL path, or remove the URL rule.', 'hooksmith' ) );
		}
		if ( count( $urls ) > Conditions::MAX_RULES ) {
			return Conditions::bad( __( 'At most 50 URL rules.', 'hooksmith' ) );
		}
		$out = array();
		foreach ( $urls as $input ) {
			if ( ! is_string( $input ) ) {
				return Conditions::bad( __( 'A URL rule needs a list of paths.', 'hooksmith' ) );
			}
			if ( in_array( $input, $kept, true ) ) {
				$out[] = $input;
				continue;
			}
			$path = Conditions::normalize_rule( $input );
			if ( is_wp_error( $path ) ) {
				return $path;
			}
			$out[] = $path;
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Check a submitted page list.
	 *
	 * @param mixed            $pages Submitted list.
	 * @param array<int,mixed> $kept  Stored entries.
	 * @return array<int,array<string,mixed>>|\WP_Error
	 */
	private static function normalize_pages( $pages, array $kept ) {
		$shape = __( 'A Page rule needs a list of pages.', 'hooksmith' );
		if ( ! is_array( $pages ) || ! array_is_list( $pages ) ) {
			return Conditions::bad( $shape );
		}
		if ( ! $pages ) {
			return Conditions::bad( __( 'Choose at least one page, or remove the Page rule.', 'hooksmith' ) );
		}
		if ( count( $pages ) > Conditions::MAX_PAGES ) {
			return Conditions::bad( __( 'At most 100 pages.', 'hooksmith' ) );
		}
		$stored = array_column( $kept, 'id' );
		$out    = array();
		$seen   = array();
		foreach ( $pages as $page ) {
			if ( is_array( $page ) && isset( $page['id'] ) && is_int( $page['id'] ) && $page['id'] > 0 ) {
				$id = $page['id'];
				if ( ! in_array( $id, $stored, true ) && ! self::viewable( $id ) ) {
					/* translators: %d: page id. */
					return Conditions::bad( sprintf( __( "Page %d doesn't exist or can't be viewed.", 'hooksmith' ), $id ) );
				}
				if ( ! isset( $seen[ $id ] ) ) {
					$seen[ $id ] = true;
					$out[]       = array( 'id' => $id );
				}
			} elseif ( is_array( $page ) && is_string( $page['missing']['type'] ?? null ) && is_string( $page['missing']['path'] ?? null ) ) {
				$out[] = array(
					'missing' => array(
						'type' => $page['missing']['type'],
						'path' => $page['missing']['path'],
					),
				);
			} else {
				return Conditions::bad( $shape );
			}
		}
		return $out;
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
	 * A stored rule as the manifest keeps it.
	 *
	 * @param array<string,mixed> $rule Stored rule.
	 * @return array<string,mixed>
	 */
	public static function compact( array $rule ): array {
		if ( 'page' !== $rule['r'] ) {
			return $rule;
		}
		$pages     = (array) $rule['v'];
		$rule['v'] = array_map( 'intval', array_column( $pages, 'id' ) );
		if ( count( $rule['v'] ) !== count( $pages ) ) {
			$rule['m'] = true;
		}
		return $rule;
	}

	/**
	 * A stored rule as an export file carries it. A deleted page stays as an empty pair, so a rule never loses
	 * its value in an export.
	 *
	 * @param array<string,mixed> $rule Stored rule.
	 * @return array<string,mixed>
	 */
	public static function export( array $rule ): array {
		if ( 'page' !== ( $rule['r'] ?? '' ) ) {
			return $rule;
		}
		$pages = array();
		foreach ( (array) $rule['v'] as $page ) {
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
		$rule['v'] = $pages;
		return $rule;
	}

	/**
	 * A rule from an export file, with each page looked up on this site by type and path. Not found, an empty
	 * path or a type this site can't show → a missing entry that never matches. An entry that isn't a type and
	 * path pair (an id, say) is refused by normalize().
	 *
	 * @param array<string,mixed> $rule Rule from the file.
	 * @return array<string,mixed>
	 */
	public static function import( array $rule ): array {
		if ( 'page' !== ( $rule['r'] ?? '' ) || ! is_array( $rule['v'] ?? null ) ) {
			return $rule;
		}
		$pages = array();
		foreach ( $rule['v'] as $page ) {
			if ( ! is_array( $page ) || ! is_string( $page['type'] ?? null ) || ! is_string( $page['path'] ?? null ) ) {
				$pages[] = false;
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
		$rule['v'] = $pages;
		return $rule;
	}

	/**
	 * The "is" answer of a manifest rule. Reads memory only.
	 *
	 * @param array<string,mixed> $rule { r, op, v }.
	 */
	public static function evaluate( array $rule ): ?bool {
		$value = $rule['v'] ?? null;
		switch ( $rule['r'] ?? '' ) {
			case 'where':
				if ( ( defined( 'WP_CLI' ) && WP_CLI ) || ( 'front' !== $value && 'admin' !== $value ) ) {
					return null;
				}
				// admin-ajax.php counts as both: front-end forms and dashboard features share it.
				return 'admin' === $value ? is_admin() : ( ! is_admin() || wp_doing_ajax() );
			case 'login':
				// Never make WordPress identify the visitor early: other plugins' logins must get their say first.
				return did_action( 'set_current_user' ) && ( 'in' === $value || 'out' === $value ) ? is_user_logged_in() === ( 'in' === $value ) : null;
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
