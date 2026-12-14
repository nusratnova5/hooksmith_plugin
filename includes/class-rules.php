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
		'where'     => array( 'is', 'not' ),
		'login'     => array( 'is' ),
		'page'      => array( 'is', 'not' ),
		'url'       => array( 'is', 'not' ),
		'post_type' => array( 'is', 'not' ),
		'parent'    => array( 'is', 'not' ),
		'term'      => array( 'is', 'not' ),
		'user'      => array( 'is', 'not' ),
		'role'      => array( 'is', 'not' ),
		'device'    => array( 'is' ),
		'time'      => array( 'is', 'not' ),
		'day'       => array( 'is', 'not' ),
		'php'       => array( 'is' ),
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
	 * A time of day as typed and stored.
	 */
	const CLOCK = '/^([01]\d|2[0-3]):[0-5]\d$/';

	/**
	 * The moment time and day rules read; null means now. Tests set it.
	 *
	 * @var int|null
	 */
	private static $now = null;

	/**
	 * Fix the moment time and day rules read.
	 *
	 * @param int|null $timestamp Unix time, or null for now.
	 */
	public static function set_time( ?int $timestamp ): void {
		self::$now = $timestamp;
	}

	/**
	 * The rule types the editor offers, in its order: label, operators, how the value is entered, and whether the
	 * answer differs between visitors (which a page cache ignores).
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function types(): array {
		return array(
			'where'     => array(
				'label'   => __( 'Where', 'hooksmith' ),
				'ops'     => self::OPS['where'],
				'input'   => 'select',
				'choices' => array(
					'front' => __( 'Front end', 'hooksmith' ),
					'admin' => __( 'Admin', 'hooksmith' ),
				),
			),
			'login'     => array(
				'label'   => __( 'Login status', 'hooksmith' ),
				'ops'     => self::OPS['login'],
				'input'   => 'select',
				'choices' => array(
					'in'  => __( 'Logged in', 'hooksmith' ),
					'out' => __( 'Logged out', 'hooksmith' ),
				),
				'varies'  => true,
			),
			'page'      => array(
				'label'       => __( 'Page', 'hooksmith' ),
				'ops'         => self::OPS['page'],
				'input'       => 'search',
				'source'      => 'post',
				'placeholder' => __( 'Search pages…', 'hooksmith' ),
			),
			'url'       => array(
				'label' => __( 'URL', 'hooksmith' ),
				'ops'   => self::OPS['url'],
				'input' => 'urls',
			),
			'post_type' => array(
				'label'   => __( 'Post type', 'hooksmith' ),
				'ops'     => self::OPS['post_type'],
				'input'   => 'checks',
				'choices' => self::post_types(),
			),
			'parent'    => array(
				'label'       => __( 'Page parent', 'hooksmith' ),
				'ops'         => self::OPS['parent'],
				'input'       => 'search',
				'source'      => 'post',
				'placeholder' => __( 'Search parent pages…', 'hooksmith' ),
			),
			'term'      => array(
				'label'       => __( 'Taxonomy term', 'hooksmith' ),
				'ops'         => self::OPS['term'],
				'input'       => 'search',
				'source'      => 'term',
				'placeholder' => __( 'Search terms…', 'hooksmith' ),
			),
			'user'      => array(
				'label'       => __( 'User', 'hooksmith' ),
				'ops'         => self::OPS['user'],
				'input'       => 'search',
				'source'      => 'user',
				'placeholder' => __( 'Search users…', 'hooksmith' ),
				'varies'      => true,
			),
			'role'      => array(
				'label'   => __( 'User role', 'hooksmith' ),
				'ops'     => self::OPS['role'],
				'input'   => 'checks',
				'choices' => array_map( 'translate_user_role', wp_roles()->get_names() ),
				'varies'  => true,
			),
			'device'    => array(
				'label'   => __( 'Device', 'hooksmith' ),
				'ops'     => self::OPS['device'],
				'input'   => 'select',
				'choices' => array(
					'mobile'  => __( 'Mobile (and tablets)', 'hooksmith' ),
					'desktop' => __( 'Desktop', 'hooksmith' ),
				),
				'varies'  => true,
			),
			'time'      => array(
				'label'  => __( 'Time', 'hooksmith' ),
				'ops'    => self::OPS['time'],
				'input'  => 'time',
				'varies' => true,
			),
			'day'       => array(
				'label'   => __( 'Day of week', 'hooksmith' ),
				'ops'     => self::OPS['day'],
				'input'   => 'checks',
				'choices' => array_map( array( $GLOBALS['wp_locale'], 'get_weekday' ), range( 0, 6 ) ),
				'numeric' => true,
				'varies'  => true,
			),
			'php'       => array(
				'label'  => __( 'PHP code', 'hooksmith' ),
				'ops'    => self::OPS['php'],
				'input'  => 'code',
				'varies' => true,
			),
		);
	}

	/**
	 * Viewable post types, name => label.
	 *
	 * @return array<string,string>
	 */
	private static function post_types(): array {
		$out = array();
		foreach ( get_post_types( array(), 'objects' ) as $name => $type ) {
			if ( is_post_type_viewable( $type ) ) {
				$out[ $name ] = (string) $type->labels->singular_name;
			}
		}
		return $out;
	}

	/**
	 * Names of a list rule's chosen values, in their order.
	 *
	 * @param array<string,mixed> $rule Stored rule.
	 * @return array<int,string>
	 */
	public static function labels( array $rule ): array {
		$type = (string) ( $rule['r'] ?? '' );
		$out  = array();
		foreach ( array_values( (array) ( $rule['v'] ?? array() ) ) as $item ) {
			if ( isset( $item['missing'] ) ) {
				$what  = implode( ' ', (array) $item['missing'] );
				$out[] = 'page' === $type || 'parent' === $type
					/* translators: %s: post type and path of a page. */
					? sprintf( __( 'Page not found: %s', 'hooksmith' ), $what )
					/* translators: %s: name of what was not found. */
					: sprintf( __( 'Not found: %s', 'hooksmith' ), $what );
			} elseif ( 'term' === $type ) {
				$term  = get_term( (int) ( $item['id'] ?? 0 ), (string) ( $item['tax'] ?? '' ) );
				$out[] = $term instanceof \WP_Term ? $term->name : __( '(deleted term)', 'hooksmith' );
			} elseif ( is_string( $item ) || is_int( $item ) ) {
				$out[] = (string) $item;
			} elseif ( 'user' === $type ) {
				$user  = get_userdata( (int) ( $item['id'] ?? 0 ) );
				$out[] = $user ? $user->user_login : __( '(deleted user)', 'hooksmith' );
			} else {
				$id    = (int) ( $item['id'] ?? 0 );
				$post  = get_post( $id );
				$out[] = $post && 'trash' !== $post->post_status
					? ( '' === $post->post_title ? '#' . $id : $post->post_title )
					: __( '(deleted page)', 'hooksmith' );
			}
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
				$value = self::normalize_pages( $value, $kept, __( 'A Page rule needs a list of pages.', 'hooksmith' ), __( 'Choose at least one page, or remove the Page rule.', 'hooksmith' ) );
				break;
			case 'parent':
				$value = self::normalize_pages( $value, $kept, __( 'A Page parent rule needs a list of pages.', 'hooksmith' ), __( 'Choose at least one parent page, or remove the Page parent rule.', 'hooksmith' ) );
				break;
			case 'post_type':
				$value = self::normalize_names(
					$value,
					$kept,
					'is_post_type_viewable',
					__( 'Choose at least one post type, or remove the Post type rule.', 'hooksmith' ),
					/* translators: %s: post type name. */
					__( "Post type %s doesn't exist or can't be viewed.", 'hooksmith' )
				);
				break;
			case 'term':
				$value = self::normalize_terms( $value, $kept );
				break;
			case 'user':
				$value = self::normalize_users( $value, $kept );
				break;
			case 'role':
				$value = self::normalize_names(
					$value,
					$kept,
					static fn( string $role ): bool => wp_roles()->is_role( $role ),
					__( 'Choose at least one role, or remove the User role rule.', 'hooksmith' ),
					/* translators: %s: role name. */
					__( "Role %s doesn't exist.", 'hooksmith' )
				);
				break;
			case 'php':
				if ( ! is_string( $value ) || '' === trim( $value ) ) {
					return Conditions::bad( __( 'Write the PHP condition, or remove the PHP code rule.', 'hooksmith' ) );
				}
				if ( strlen( $value ) > Condition_Code::MAX_BYTES ) {
					return Conditions::bad( __( 'A PHP condition can be at most 10 KB.', 'hooksmith' ) );
				}
				if ( ! mb_check_encoding( $value, 'UTF-8' ) ) {
					return Conditions::bad( __( 'A PHP condition must be valid UTF-8 text.', 'hooksmith' ) );
				}
				if ( ! in_array( $value, $kept, true ) ) {
					$checked = Condition_Code::check( $value );
					if ( is_wp_error( $checked ) ) {
						return $checked;
					}
				}
				break;
			case 'device':
				if ( 'mobile' !== $value && 'desktop' !== $value ) {
					return Conditions::bad( __( 'Device must be Mobile or Desktop.', 'hooksmith' ) );
				}
				break;
			case 'day':
				if ( ! is_array( $value ) || ! $value || array_filter( $value, static fn( $day ): bool => ! is_int( $day ) || $day < 0 || $day > 6 ) ) {
					return Conditions::bad( __( 'Choose at least one day, or remove the Day of week rule.', 'hooksmith' ) );
				}
				$value = array_values( array_unique( $value ) );
				break;
			case 'time':
				$from = is_array( $value ) ? ( $value['from'] ?? null ) : null;
				$to   = is_array( $value ) ? ( $value['to'] ?? null ) : null;
				if ( ! is_string( $from ) || ! is_string( $to ) || ! preg_match( self::CLOCK, $from ) || ! preg_match( self::CLOCK, $to ) || $from === $to ) {
					return Conditions::bad( __( 'A Time rule needs two different times, such as 09:00 and 17:00.', 'hooksmith' ) );
				}
				$value = array(
					'from' => $from,
					'to'   => $to,
				);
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
	 * @param string           $shape Message for a value that isn't a page list.
	 * @param string           $none  Message for an empty list.
	 * @return array<int,array<string,mixed>>|\WP_Error
	 */
	private static function normalize_pages( $pages, array $kept, string $shape, string $none ) {
		$stored = array_column( $kept, 'id' );
		return self::normalize_list(
			$pages,
			$shape,
			$none,
			static function ( $page ) use ( $stored, $shape ) {
				if ( is_array( $page ) && isset( $page['id'] ) && is_int( $page['id'] ) && $page['id'] > 0 ) {
					$id = $page['id'];
					if ( ! in_array( $id, $stored, true ) && ! self::viewable( $id ) ) {
						/* translators: %d: page id. */
						return Conditions::bad( sprintf( __( "Page %d doesn't exist or can't be viewed.", 'hooksmith' ), $id ) );
					}
					return array( 'id' => $id );
				}
				if ( is_array( $page ) && is_string( $page['missing']['type'] ?? null ) && is_string( $page['missing']['path'] ?? null ) ) {
					return array(
						'missing' => array(
							'type' => $page['missing']['type'],
							'path' => $page['missing']['path'],
						),
					);
				}
				return Conditions::bad( $shape );
			}
		);
	}

	/**
	 * Check a list of names (post types, roles).
	 *
	 * @param mixed            $names   Submitted list.
	 * @param array<int,mixed> $kept    Stored entries, kept even if they no longer exist.
	 * @param callable         $exists  Whether a name is usable.
	 * @param string           $none    Message for an empty list.
	 * @param string           $unknown Message for a name that isn't, with %s.
	 * @return array<int,mixed>|\WP_Error
	 */
	private static function normalize_names( $names, array $kept, callable $exists, string $none, string $unknown ) {
		return self::normalize_list(
			$names,
			$none,
			$none,
			static function ( $name ) use ( $kept, $exists, $none, $unknown ) {
				if ( is_array( $name ) && is_string( $name['missing']['name'] ?? null ) ) {
					return array( 'missing' => array( 'name' => $name['missing']['name'] ) );
				}
				if ( ! is_string( $name ) || '' === $name ) {
					return Conditions::bad( $none );
				}
				return in_array( $name, $kept, true ) || $exists( $name ) ? $name : Conditions::bad( sprintf( $unknown, $name ) );
			}
		);
	}

	/**
	 * Check a submitted term list.
	 *
	 * @param mixed            $terms Submitted list.
	 * @param array<int,mixed> $kept  Stored entries.
	 * @return array<int,array<string,mixed>>|\WP_Error
	 */
	private static function normalize_terms( $terms, array $kept ) {
		$shape = __( 'A Taxonomy term rule needs a list of terms.', 'hooksmith' );
		return self::normalize_list(
			$terms,
			$shape,
			__( 'Choose at least one term, or remove the Taxonomy term rule.', 'hooksmith' ),
			static function ( $term ) use ( $kept, $shape ) {
				if ( is_array( $term ) && is_int( $term['id'] ?? null ) && is_string( $term['tax'] ?? null ) ) {
					$entry = array(
						'id'  => $term['id'],
						'tax' => $term['tax'],
					);
					if ( in_array( $entry, $kept, true ) || ( taxonomy_exists( $entry['tax'] ) && get_term( $entry['id'], $entry['tax'] ) instanceof \WP_Term ) ) {
						return $entry;
					}
					/* translators: %d: term id. */
					return Conditions::bad( sprintf( __( "Term %d doesn't exist.", 'hooksmith' ), $entry['id'] ) );
				}
				if ( is_array( $term ) && is_string( $term['missing']['taxonomy'] ?? null ) && is_string( $term['missing']['slug'] ?? null ) ) {
					return array(
						'missing' => array(
							'taxonomy' => $term['missing']['taxonomy'],
							'slug'     => $term['missing']['slug'],
						),
					);
				}
				return Conditions::bad( $shape );
			}
		);
	}

	/**
	 * Check a submitted user list.
	 *
	 * @param mixed            $users Submitted list.
	 * @param array<int,mixed> $kept  Stored entries.
	 * @return array<int,array<string,mixed>>|\WP_Error
	 */
	private static function normalize_users( $users, array $kept ) {
		$shape  = __( 'A User rule needs a list of users.', 'hooksmith' );
		$stored = array_column( $kept, 'id' );
		return self::normalize_list(
			$users,
			$shape,
			__( 'Choose at least one user, or remove the User rule.', 'hooksmith' ),
			static function ( $user ) use ( $stored, $shape ) {
				if ( is_array( $user ) && is_int( $user['id'] ?? null ) && $user['id'] > 0 ) {
					if ( in_array( $user['id'], $stored, true ) || get_userdata( $user['id'] ) ) {
						return array( 'id' => $user['id'] );
					}
					/* translators: %d: user id. */
					return Conditions::bad( sprintf( __( "User %d doesn't exist.", 'hooksmith' ), $user['id'] ) );
				}
				if ( is_array( $user ) && is_string( $user['missing']['login'] ?? null ) ) {
					return array( 'missing' => array( 'login' => $user['missing']['login'] ) );
				}
				return Conditions::bad( $shape );
			}
		);
	}

	/**
	 * A list of at most MAX_PAGES entries, each checked, duplicates merged.
	 *
	 * @param mixed    $items Submitted list.
	 * @param string   $shape Message when it isn't a list.
	 * @param string   $none  Message when it is empty.
	 * @param callable $check Entry in, entry or WP_Error out.
	 * @return array<int,mixed>|\WP_Error
	 */
	private static function normalize_list( $items, string $shape, string $none, callable $check ) {
		if ( ! is_array( $items ) || ! array_is_list( $items ) ) {
			return Conditions::bad( $shape );
		}
		if ( ! $items ) {
			return Conditions::bad( $none );
		}
		if ( count( $items ) > Conditions::MAX_PAGES ) {
			return Conditions::bad( __( 'At most 100 items in a rule.', 'hooksmith' ) );
		}
		$out = array();
		foreach ( $items as $item ) {
			$item = $check( $item );
			if ( is_wp_error( $item ) ) {
				return $item;
			}
			if ( ! in_array( $item, $out, true ) ) {
				$out[] = $item;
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
	 * A stored rule as the manifest keeps it: list values that weren't found are left out and the rule marked.
	 *
	 * @param array<string,mixed> $rule Stored rule.
	 * @return array<string,mixed>
	 */
	public static function compact( array $rule ): array {
		if ( 'php' === $rule['r'] ) {
			$rule['v'] = is_string( $rule['v'] ) ? Condition_Code::hash( $rule['v'] ) : '';
			return $rule;
		}
		if ( ! is_array( $rule['v'] ) || in_array( $rule['r'], array( 'url', 'time', 'day' ), true ) ) {
			return $rule;
		}
		$found = array();
		foreach ( $rule['v'] as $item ) {
			if ( is_array( $item ) && isset( $item['missing'] ) ) {
				$rule['m'] = true;
			} elseif ( 'term' === $rule['r'] ) {
				$found[] = array( (string) $item['tax'], (int) $item['id'] );
			} else {
				$found[] = is_array( $item ) ? (int) $item['id'] : $item;
			}
		}
		$rule['v'] = $found;
		return $rule;
	}

	/**
	 * A stored rule as an export file carries it: posts by type and path, terms by taxonomy and slug. One that
	 * was deleted stays as an empty pair, so a rule never loses its value in an export.
	 *
	 * @param array<string,mixed> $rule Stored rule.
	 * @return array<string,mixed>
	 */
	public static function export( array $rule ): array {
		$type = $rule['r'] ?? '';
		if ( 'page' !== $type && 'parent' !== $type && 'term' !== $type && 'user' !== $type ) {
			return $rule;
		}
		$out = array();
		foreach ( (array) $rule['v'] as $item ) {
			if ( isset( $item['missing'] ) ) {
				$out[] = array_map( 'strval', $item['missing'] );
			} elseif ( 'user' === $type ) {
				$user  = get_userdata( (int) $item['id'] );
				$out[] = array( 'login' => $user ? $user->user_login : '' );
			} elseif ( 'term' === $type ) {
				$term  = get_term( (int) $item['id'], (string) $item['tax'] );
				$out[] = array(
					'taxonomy' => (string) $item['tax'],
					'slug'     => $term instanceof \WP_Term ? $term->slug : '',
				);
			} else {
				$post  = get_post( (int) ( $item['id'] ?? 0 ) );
				$out[] = $post && 'trash' !== $post->post_status
					? array(
						'type' => $post->post_type,
						'path' => (string) get_page_uri( $post ),
					)
					: array(
						'type' => '',
						'path' => '',
					);
			}
		}
		$rule['v'] = $out;
		return $rule;
	}

	/**
	 * A rule from an export file, with each value looked up on this site by name. Not found → a missing entry
	 * that never matches. An entry that carries an id instead of a name is refused by normalize().
	 *
	 * @param array<string,mixed> $rule Rule from the file.
	 * @return array<string,mixed>
	 */
	public static function import( array $rule ): array {
		$type = $rule['r'] ?? '';
		if ( ! is_array( $rule['v'] ?? null ) || ! in_array( $type, array( 'page', 'parent', 'term', 'post_type', 'user', 'role' ), true ) ) {
			return $rule;
		}
		$rule['v'] = array_map(
			static function ( $item ) use ( $type ) {
				if ( 'post_type' === $type ) {
					return is_string( $item ) && ! is_post_type_viewable( $item ) ? array( 'missing' => array( 'name' => $item ) ) : $item;
				}
				if ( 'role' === $type ) {
					return is_string( $item ) && ! wp_roles()->is_role( $item ) ? array( 'missing' => array( 'name' => $item ) ) : $item;
				}
				if ( 'user' === $type ) {
					return self::import_user( $item );
				}
				return 'term' === $type ? self::import_term( $item ) : self::import_page( $item );
			},
			$rule['v']
		);
		return $rule;
	}

	/**
	 * A page from a file.
	 *
	 * @param mixed $page { type, path }.
	 * @return mixed
	 */
	private static function import_page( $page ) {
		if ( ! is_array( $page ) || ! is_string( $page['type'] ?? null ) || ! is_string( $page['path'] ?? null ) ) {
			return false;
		}
		$type  = $page['type'];
		$path  = $page['path'];
		$found = '' !== $path && post_type_exists( $type ) && is_post_type_viewable( $type ) ? get_page_by_path( $path, OBJECT, $type ) : null;
		// get_page_by_path() also searches attachments: only the exported type counts.
		return $found instanceof \WP_Post && $type === $found->post_type && 'trash' !== $found->post_status
			? array( 'id' => $found->ID )
			: array(
				'missing' => array(
					'type' => $type,
					'path' => $path,
				),
			);
	}

	/**
	 * A user from a file.
	 *
	 * @param mixed $user { login }.
	 * @return mixed
	 */
	private static function import_user( $user ) {
		if ( ! is_array( $user ) || ! is_string( $user['login'] ?? null ) ) {
			return false;
		}
		$found = '' !== $user['login'] ? get_user_by( 'login', $user['login'] ) : false;
		return $found ? array( 'id' => $found->ID ) : array( 'missing' => array( 'login' => $user['login'] ) );
	}

	/**
	 * A term from a file.
	 *
	 * @param mixed $term { taxonomy, slug }.
	 * @return mixed
	 */
	private static function import_term( $term ) {
		if ( ! is_array( $term ) || ! is_string( $term['taxonomy'] ?? null ) || ! is_string( $term['slug'] ?? null ) ) {
			return false;
		}
		$found = '' !== $term['slug'] && taxonomy_exists( $term['taxonomy'] ) ? get_term_by( 'slug', $term['slug'], $term['taxonomy'] ) : false;
		return $found instanceof \WP_Term
			? array(
				'id'  => $found->term_id,
				'tax' => $term['taxonomy'],
			)
			: array(
				'missing' => array(
					'taxonomy' => $term['taxonomy'],
					'slug'     => $term['slug'],
				),
			);
	}

	/**
	 * The "is" answer of a manifest rule. Reads memory only.
	 *
	 * @param array<string,mixed> $rule { r, op, v }.
	 *
	 * A PHP rule is answered by $php, which gets the hash of its file.
	 *
	 * @param callable|null $php Runs a PHP rule file.
	 */
	public static function evaluate( array $rule, ?callable $php = null ): ?bool {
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
			case 'post_type':
				$post = self::viewed();
				if ( false === $post ) {
					return null;
				}
				return null !== $post && in_array( $post->post_type, (array) $value, true );
			case 'parent':
				$post = self::viewed();
				if ( false === $post ) {
					return null;
				}
				return null !== $post && in_array( $post->post_parent, (array) $value, true );
			case 'term':
				$post = self::viewed();
				if ( false === $post ) {
					return null;
				}
				return null === $post ? false : self::has_term( $post, (array) $value );
			case 'user':
				return did_action( 'set_current_user' ) ? in_array( wp_get_current_user()->ID, (array) $value, true ) : null;
			case 'role':
				return did_action( 'set_current_user' ) ? (bool) array_intersect( (array) wp_get_current_user()->roles, (array) $value ) : null;
			case 'php':
				return $php && is_string( $value ) && '' !== $value ? (bool) $php( $value ) : null;
			case 'device':
				return 'mobile' === $value || 'desktop' === $value ? wp_is_mobile() === ( 'mobile' === $value ) : null;
			case 'day':
				return in_array( (int) wp_date( 'w', self::$now ), (array) $value, true );
			case 'time':
				if ( ! isset( $value['from'], $value['to'] ) ) {
					return null;
				}
				$clock = (string) wp_date( 'H:i', self::$now );
				// "HH:MM" strings order as times do. A range that ends before it starts crosses midnight.
				return $value['from'] < $value['to']
					? $clock >= $value['from'] && $clock < $value['to']
					: $clock >= $value['from'] || $clock < $value['to'];
		}
		return null;
	}

	/**
	 * Whether a post has any of some terms, read from the object cache only: has_term() may query. A taxonomy
	 * that is gone, or terms that aren't cached, make the answer unknown.
	 *
	 * @param \WP_Post                          $post  Viewed post.
	 * @param array<int,array{0:string,1:int}>  $terms Taxonomy and term id pairs.
	 */
	private static function has_term( \WP_Post $post, array $terms ): ?bool {
		$answer = false;
		foreach ( $terms as list( $taxonomy, $id ) ) {
			if ( ! taxonomy_exists( $taxonomy ) ) {
				$answer = null;
				continue;
			}
			if ( ! is_object_in_taxonomy( $post->post_type, $taxonomy ) ) {
				continue;
			}
			$cached = wp_cache_get( $post->ID, $taxonomy . '_relationships' );
			if ( ! is_array( $cached ) ) {
				$answer = null;
				continue;
			}
			if ( in_array( $id, array_map( 'intval', $cached ), true ) ) {
				return true;
			}
		}
		return $answer;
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
