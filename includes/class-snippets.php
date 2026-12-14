<?php
/**
 * Snippet create, update, delete and their rules.
 *
 * @package Hooksmith
 */

namespace Hooksmith;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Everything the admin screens do to a snippet goes through here.
 */
final class Snippets {

	/**
	 * Hooks that run before the page starts printing: CSS, JS and HTML placed there would break redirects, REST,
	 * Ajax and login.
	 */
	const NON_OUTPUT_HOOKS = array(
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
		'wp',
		'template_redirect',
		'pre_get_posts',
		'admin_init',
		'admin_menu',
		'current_screen',
		'login_init',
		'rest_api_init',
		'shutdown',
	);

	/**
	 * Hook name prefixes refused for CSS, JS and HTML, as NON_OUTPUT_HOOKS.
	 */
	const NON_OUTPUT_PREFIXES = array( 'wp_ajax_', 'admin_post_', 'rest_' );

	/**
	 * Largest snippet, in bytes.
	 */
	const MAX_CODE_BYTES = 1048576;

	/**
	 * Most tags on one snippet, and longest tag in characters.
	 */
	const MAX_TAGS       = 20;
	const MAX_TAG_LENGTH = 32;

	/**
	 * Every snippet, or those whose title, description, tags or code contain the term (first 200 characters).
	 *
	 * @param string $term Search box text.
	 * @return array<int,array<string,mixed>>
	 */
	public static function search( string $term ): array {
		$term = mb_substr( trim( $term ), 0, 200 );
		return '' === $term ? Store::all() : Store::search( $term );
	}

	/**
	 * Filter and sort stored rows for the list.
	 *
	 * @param array<int,array<string,mixed>> $rows Store rows.
	 * @param array<string,string>           $args status (all, active, inactive, errors), type, folder (-1 any,
	 *                                             0 none), tag ('' any, __untagged__), orderby (name, modified),
	 *                                             order (asc, desc).
	 * @return array<int,array<string,mixed>>
	 */
	public static function filter( array $rows, array $args ): array {
		$status = (string) ( $args['status'] ?? '' );
		$type   = (string) ( $args['type'] ?? '' );
		$folder = '' === (string) ( $args['folder'] ?? '' ) ? -1 : (int) $args['folder'];
		$tag    = mb_strtolower( (string) ( $args['tag'] ?? '' ) );

		$rows = array_filter(
			$rows,
			static function ( array $row ) use ( $status, $type, $folder, $tag ): bool {
				if ( ( 'active' === $status && ! $row['enabled'] ) || ( 'inactive' === $status && $row['enabled'] ) || ( 'errors' === $status && '' === (string) $row['error_message'] ) ) {
					return false;
				}
				if ( ( '' !== $type && $row['type'] !== $type ) || ( -1 !== $folder && (int) $row['folder_id'] !== $folder ) ) {
					return false;
				}
				if ( '' === $tag ) {
					return true;
				}
				return '__untagged__' === $tag ? ! $row['tags'] : in_array( $tag, array_map( 'mb_strtolower', $row['tags'] ), true );
			}
		);

		$by_date = 'modified' === ( $args['orderby'] ?? '' );
		usort(
			$rows,
			static function ( array $a, array $b ) use ( $by_date ): int {
				return $by_date
					? array( $a['updated_at'], $a['id'] ) <=> array( $b['updated_at'], $b['id'] )
					: array( mb_strtolower( $a['title'] ), $a['id'] ) <=> array( mb_strtolower( $b['title'] ), $b['id'] );
			}
		);
		return 'desc' === ( $args['order'] ?? '' ) ? array_reverse( $rows ) : $rows;
	}

	/**
	 * A snippet's stored error as the list and editor show it. Line 0 is an error with no line in the snippet's code.
	 *
	 * @param array<string,mixed> $row Row with error_message and error_line.
	 */
	public static function last_error( array $row ): string {
		$line = (int) $row['error_line'];
		return $line
			/* translators: 1: line number, 2: error message. */
			? sprintf( __( 'Last error (line %1$d): %2$s', 'hooksmith' ), $line, $row['error_message'] )
			/* translators: %s: error message. */
			: sprintf( __( 'Last error: %s', 'hooksmith' ), $row['error_message'] );
	}

	/**
	 * The text of a snippet's review notes. Unknown codes are skipped.
	 *
	 * @param array<string,mixed> $snippet A prepared snippet (see prepare()).
	 * @return string[]
	 */
	public static function notes( array $snippet ): array {
		$type       = strtoupper( (string) $snippet['type'] );
		$placements = (array) $snippet['placements'];
		$notes      = array();

		foreach ( (array) $snippet['review'] as $code ) {
			switch ( $code ) {
				case 'output_hook':
					$notes[] = sprintf(
						/* translators: 1: snippet type (CSS, JS or HTML), 2: hook name. */
						__( '%1$s on "%2$s" can print before the page starts. Move it to a page hook. Saving is refused until you do.', 'hooksmith' ),
						$type,
						(string) self::refused_output_hook( (string) $snippet['type'], array_values( $placements ) )
					);
					break;
				case 'wrapper':
					/* translators: %s: tag name, style or script. */
					$notes[] = sprintf( __( 'The code is wrapped in <%s> tags. Saving removes them.', 'hooksmith' ), 'js' === $snippet['type'] ? 'script' : 'style' );
					break;
				case 'duplicate':
					$notes[] = __( 'Two placements are the same. Saving merges them.', 'hooksmith' );
					break;
				case 'returns_value':
					$notes[] = __( 'This snippet returns a value. Since this update, filters and shortcodes use it. Check it, then save to clear this note.', 'hooksmith' );
					break;
				case 'root_earlier':
					$notes[] = __( "Root now runs before other plugins load. Check it doesn't call another plugin's functions, then save to clear this note.", 'hooksmith' );
					break;
				case 'pages_missing':
					$missing = Conditions::missing_count( (array) ( $snippet['conditions'] ?? array() ) )[0];
					$notes[] = sprintf(
						/* translators: %d: condition values not found. */
						_n( "%d condition value wasn't found on this site. Choose it again or remove it.", "%d condition values weren't found on this site. Choose them again or remove them.", $missing, 'hooksmith' ),
						$missing
					);
					break;
				case 'shortcode_clash':
					foreach ( array_filter( array_column( $placements, 'shortcode' ) ) as $name ) {
						if ( shortcode_exists( (string) $name ) ) {
							/* translators: %s: shortcode name. */
							$notes[] = sprintf( __( '[%s] is also registered by WordPress, the theme or another plugin; one of them replaces the other. Rename it.', 'hooksmith' ), $name );
						}
					}
					break;
			}
		}
		return $notes;
	}

	/**
	 * Check and clean the fields of a create or update. Only the keys that were sent are returned; unknown ones
	 * are dropped.
	 *
	 * @param array<string,mixed> $input Unslashed input.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function validate( array $input ) {
		$name = self::bad_name( $input );
		if ( $name ) {
			return $name;
		}
		$args   = self::args();
		$input  = array_intersect_key( $input, $args );
		$schema = array(
			'type'       => 'object',
			'properties' => $args,
		);
		$valid  = rest_validate_value_from_schema( $input, $schema, 'snippet' );
		if ( is_wp_error( $valid ) ) {
			return self::bad_param( $valid->get_error_message() );
		}
		if ( strlen( (string) ( $input['code'] ?? '' ) ) > self::MAX_CODE_BYTES ) {
			return self::code_too_large();
		}
		return self::clean( (array) rest_sanitize_value_from_schema( $input, $schema, 'snippet' ) );
	}

	/**
	 * A hook or shortcode name the schema would refuse, said plainly: its own answer is the pattern. Null when
	 * the names are fine; anything that isn't a string is left to the schema.
	 *
	 * @param array<string,mixed> $input Input holding `placements`.
	 */
	private static function bad_name( array $input ): ?\WP_Error {
		$properties = self::args()['placements']['items']['properties'];
		$messages   = array(
			/* translators: %s: hook name as typed. */
			'hook'      => __( '"%s" can\'t be a hook name. Use letters, numbers and _ - / . only, with no spaces.', 'hooksmith' ),
			/* translators: %s: shortcode name as typed. */
			'shortcode' => __( '"%s" can\'t be a shortcode name. Use lowercase letters, numbers, _ and - only.', 'hooksmith' ),
		);
		foreach ( (array) ( $input['placements'] ?? array() ) as $placement ) {
			if ( ! is_array( $placement ) ) {
				continue;
			}
			if ( isset( $placement['hook'] ) && '' === $placement['hook'] ) {
				return self::bad_param( __( 'Enter a name for the custom hook.', 'hooksmith' ) );
			}
			foreach ( $messages as $key => $message ) {
				$value = $placement[ $key ] ?? null;
				if ( is_string( $value ) && ! preg_match( '#' . $properties[ $key ]['pattern'] . '#u', $value ) ) {
					return self::bad_param( sprintf( $message, $value ) );
				}
			}
		}
		return null;
	}

	/**
	 * Create a snippet.
	 *
	 * @param array<string,mixed> $input Unslashed input.
	 * @return array<string,mixed>|\WP_Error Saved row.
	 */
	public static function create( array $input ) {
		$params = self::validate( $input );
		return is_wp_error( $params ) ? $params : self::save( null, $params );
	}

	/**
	 * Update the fields that were sent.
	 *
	 * @param int                 $id    Snippet id.
	 * @param array<string,mixed> $input Unslashed input.
	 * @return array<string,mixed>|\WP_Error Saved row.
	 */
	public static function update( int $id, array $input ) {
		$existing = Store::get( $id );
		if ( ! $existing ) {
			return self::not_found();
		}
		$params = self::validate( $input );
		return is_wp_error( $params ) ? $params : self::save( $existing, $params );
	}

	/**
	 * A switched-off copy, checked and compiled like any new snippet.
	 *
	 * @param int $id Snippet id.
	 * @return array<string,mixed>|\WP_Error Saved row.
	 */
	public static function duplicate( int $id ) {
		$source = Store::get( $id );
		if ( ! $source ) {
			return self::not_found();
		}
		return self::save(
			null,
			array(
				/* translators: %s: title of the snippet being copied. */
				'title'       => mb_substr( sprintf( __( 'Copy of %s', 'hooksmith' ), $source['title'] ), 0, 255 ),
				'description' => $source['description'],
				'type'        => $source['type'],
				'code'        => $source['code'],
				'placements'  => $source['placements'],
				'folder_id'   => Folders::exists( (int) $source['folder_id'] ) ? (int) $source['folder_id'] : 0,
				'tags'        => $source['tags'],
				'conditions'  => $source['conditions'],
				'output'      => $source['output'],
				'enabled'     => false,
			),
			true,
			$source['conditions']
		);
	}

	/**
	 * Delete a snippet and its compiled file.
	 *
	 * @param int $id Snippet id.
	 * @return true|\WP_Error
	 */
	public static function delete( int $id ) {
		$row = Store::get( $id );
		if ( ! $row ) {
			return self::not_found();
		}
		if ( ! self::discard( $row ) ) {
			return self::db_error( __( 'The snippet could not be deleted.', 'hooksmith' ) );
		}
		Store::rebuild_manifest();
		return true;
	}

	/**
	 * Delete a snippet's row and every file made for it. The caller rebuilds the manifest afterwards: the files
	 * go best effort, and one left behind can't run once the manifest no longer names it.
	 *
	 * @param array<string,mixed> $row Store row.
	 * @return bool False when the database refused; no file is touched then.
	 */
	public static function discard( array $row ): bool {
		if ( ! Store::delete( $row['id'] ) ) {
			return false;
		}
		Compiler::remove( $row['id'], (string) $row['file_hash'] );
		Assets::remove( $row['id'] );
		Condition_Code::prune( $row['id'], array() );
		return true;
	}

	/**
	 * A snippet's versions, newest first, without code.
	 *
	 * @param int $id Snippet id.
	 * @return array<int,array<string,mixed>>|\WP_Error
	 */
	public static function revisions( int $id ) {
		$row = Store::get( $id );
		if ( ! $row ) {
			return self::not_found();
		}
		$items = array();
		foreach ( Revisions::for_snippet( $row['id'] ) as $i => $revision ) {
			$current = false;
			if ( 0 === $i ) {
				$newest  = Revisions::get( $row['id'], (int) $revision['id'] );
				$current = $newest && Revisions::matches( $newest, $row );
			}
			$items[] = self::revision_out( $revision, $current );
		}
		return $items;
	}

	/**
	 * One version with its code and placements.
	 *
	 * @param int $id          Snippet id.
	 * @param int $revision_id Revision id.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function revision( int $id, int $revision_id ) {
		$row = Store::get( $id );
		if ( ! $row ) {
			return self::not_found();
		}
		$revision = Revisions::get( $row['id'], $revision_id );
		if ( ! $revision ) {
			return self::not_found();
		}
		$newest = Revisions::for_snippet( $row['id'] )[0] ?? null;
		$out    = self::revision_out( $revision, $newest && (int) $newest['id'] === (int) $revision['id'] && Revisions::matches( $revision, $row ) );

		$out['code']       = (string) $revision['code'];
		$out['placements'] = $revision['placements'];
		return $out;
	}

	/**
	 * A stored row with typed fields, its error grouped and its review notes.
	 *
	 * @param array<string,mixed> $row      Store row.
	 * @param bool                $with_code Include the code.
	 * @return array<string,mixed>
	 */
	public static function prepare( array $row, bool $with_code ): array {
		$out = array(
			'id'          => (int) $row['id'],
			'title'       => (string) $row['title'],
			'description' => (string) $row['description'],
			'type'        => (string) $row['type'],
			'placements'  => $row['placements'],
			'enabled'     => (bool) $row['enabled'],
			'error'       => '' === (string) $row['error_message'] ? null : array(
				'message' => (string) $row['error_message'],
				'line'    => (int) $row['error_line'],
				'at'      => (string) $row['error_at'],
			),
			'updated_at'  => (string) $row['updated_at'],
			'folder_id'   => (int) $row['folder_id'],
			'tags'        => array_values( (array) $row['tags'] ),
			'conditions'  => $row['conditions'],
			'output'      => (string) $row['output'],
			'review'      => self::review( $row ),
		);
		if ( $with_code ) {
			$out['code']        = (string) $row['code'];
			$out['page_labels'] = Conditions::page_labels( $row['conditions'] );
		}
		if ( isset( $row['notices'] ) ) {
			$out['notices'] = array_values( (array) $row['notices'] );
		}
		return $out;
	}

	/**
	 * Review notes for a row: the stored ones, plus shortcode_clash while an enabled snippet's shortcode name is
	 * registered by WordPress, the theme or another plugin (snippets don't run on Hooksmith's own pages).
	 *
	 * @param array<string,mixed> $row Store row.
	 * @return string[]
	 */
	private static function review( array $row ): array {
		$review = Review::get( (int) $row['id'] );
		if ( $row['enabled'] ) {
			foreach ( (array) $row['placements'] as $placement ) {
				if ( '@shortcode' === ( $placement['hook'] ?? '' ) && shortcode_exists( (string) ( $placement['shortcode'] ?? '' ) ) ) {
					$review[] = 'shortcode_clash';
					break;
				}
			}
		}
		return $review;
	}

	/**
	 * Validate, compile and store a snippet.
	 *
	 * @param array<string,mixed>|null $existing Current row, or null to create.
	 * @param array<string,mixed>      $params   Validated request params.
	 * @param bool                     $rebuild  Rebuild the manifest. Only callers that don't change an existing
	 *                                           snippet's code pass false, and rebuild once themselves.
	 * @param array<string,mixed>|null $stored_conditions Conditions to treat as already stored when creating: a
	 *                                           copy keeps its source's pages without a lookup.
	 * @return array<string,mixed>|\WP_Error Saved row.
	 */
	public static function save( ?array $existing, array $params, bool $rebuild = true, ?array $stored_conditions = null ) {
		$fields = array( 'title', 'description', 'type', 'code', 'placements', 'enabled', 'folder_id', 'tags', 'conditions', 'output' );
		$base   = $existing ? array_intersect_key( $existing, array_flip( $fields ) ) : array(
			'title'       => '',
			'description' => '',
			'type'        => 'php',
			'code'        => '',
			'placements'  => null,
			'enabled'     => true,
			'folder_id'   => 0,
			'tags'        => array(),
			'conditions'  => Conditions::DEFAULTS,
			'output'      => 'inline',
		);
		$data   = array_merge( $base, array_intersect_key( $params, array_flip( $fields ) ) );

		$data['folder_id'] = (int) $data['folder_id'];
		if ( 0 !== $data['folder_id'] && ! Folders::exists( $data['folder_id'] ) ) {
			if ( array_key_exists( 'folder_id', $params ) ) {
				return new \WP_Error( 'hksm_bad_folder', __( 'That folder does not exist.', 'hooksmith' ), array( 'status' => 400 ) );
			}
			// The stored folder is gone: never let that block a save, such as switching the snippet off.
			$data['folder_id'] = 0;
		}
		$tags = self::normalize_tags( (array) $data['tags'] );
		if ( is_wp_error( $tags ) ) {
			return $tags;
		}
		$data['tags'] = $tags;

		if ( ! in_array( $data['output'], array( 'inline', 'file' ), true ) ) {
			return self::bad_param( __( 'Choose Inline or File output.', 'hooksmith' ) );
		}
		if ( 'css' !== $data['type'] && 'js' !== $data['type'] ) {
			$data['output'] = 'inline';
		}

		$notices = array();
		if ( ! $existing || array_key_exists( 'code', $params ) ) {
			$unwrapped = self::strip_wrapper( (string) $data['type'], (string) $data['code'] );
			if ( is_wp_error( $unwrapped ) ) {
				// A stored snippet wrapped before 2c can still be saved off unchanged, so turning it off always works.
				if ( ! $existing || $data['enabled'] || $data['code'] !== $existing['code'] ) {
					return $unwrapped;
				}
			} elseif ( $unwrapped['stripped'] ) {
				$data['code'] = $unwrapped['code'];
				$notices[]    = 'wrapper_removed';
			}
		}

		if ( null === $data['placements'] ) {
			$data['placements'] = array(
				array(
					'hook'      => 'php' === $data['type'] ? 'plugins_loaded' : 'wp_head',
					'priority'  => 10,
					'shortcode' => '',
				),
			);
		}
		$data['placements'] = self::normalize_placements( (array) $data['placements'] );

		if ( ! $existing || array_key_exists( 'placements', $params ) ) {
			list( $data['placements'], $merged ) = self::merge_placements( $data['placements'] );
			if ( $merged ) {
				$notices[] = 'placements_merged';
			}
		}

		// Conditions: normalized when sent; checked against the placements only when creating or when either
		// actually changes, so title-only, switch-off and bulk saves never run these checks.
		$stored = $existing ? $existing['conditions'] : ( $stored_conditions ?? Conditions::DEFAULTS );
		if ( array_key_exists( 'conditions', $params ) ) {
			$conditions = Conditions::normalize( (array) $params['conditions'], $stored );
			if ( is_wp_error( $conditions ) ) {
				return $conditions;
			}
			$data['conditions'] = $conditions;
		} else {
			$data['conditions'] = $stored;
		}
		$moved = $existing && self::normalize_placements( (array) $existing['placements'] ) !== $data['placements'];
		if ( ! $existing || $existing['conditions'] !== $data['conditions'] || $moved ) {
			$clash = Conditions::placement_clash( $data['conditions'], $data['placements'] );
			if ( null !== $clash ) {
				return $clash;
			}
		}

		// Saves that leave the snippet off, or change only its title, description, folder or tags, are never
		// refused by the output-hook and shortcode rules, so turning a snippet off always works.
		$will_be_on = (bool) $data['enabled'];
		$turning_on = $will_be_on && ( ! $existing || ! $existing['enabled'] );
		$sets_code  = (bool) array_intersect_key( $params, array_flip( array( 'code', 'type', 'placements' ) ) );

		$valid = self::check_placements(
			$data['type'],
			$data['placements'],
			$existing ? (int) $existing['id'] : 0,
			$will_be_on,
			$will_be_on && ( $turning_on || array_key_exists( 'placements', $params ) )
		);
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		if ( ! $existing || ( $will_be_on && ( $sets_code || $turning_on ) ) ) {
			$refused = self::refused_output_hook( (string) $data['type'], $data['placements'] );
			if ( null !== $refused ) {
				return new \WP_Error(
					'hksm_output_hook',
					sprintf(
						/* translators: 1: snippet type (CSS, JS or HTML), 2: hook name. */
						__( '%1$s can\'t run on "%2$s": it would print before the page starts and break redirects, REST and login. Choose a page hook such as Frontend head.', 'hooksmith' ),
						strtoupper( (string) $data['type'] ),
						$refused
					),
					array( 'status' => 400 )
				);
			}
		}

		if ( ! empty( $params['enabled'] ) || ! empty( $params['clear_error'] ) ) {
			$data['error_message'] = '';
			$data['error_line']    = 0;
			$data['error_at']      = null;
		}

		// A name clash only breaks the site once the code runs, so check whenever enabled code is new to it.
		$goes_live = $data['enabled'] && ( ! $existing || ! $existing['enabled'] || $data['code'] !== $existing['code'] || $data['type'] !== $existing['type'] );
		if ( $goes_live ) {
			$names = Compiler::check_names( $data['type'], $data['code'], Store::enabled_php( $existing ? (int) $existing['id'] : 0 ) );
			if ( is_wp_error( $names ) ) {
				return $names;
			}
		}

		if ( ! $existing ) {
			// Check first: a compile error PHP cannot catch ends the request, and must not leave a row behind.
			$checked = Compiler::check( $data['type'], $data['code'] );
			if ( is_wp_error( $checked ) ) {
				return $checked;
			}
			$id = Store::insert( $data );
			if ( ! $id ) {
				return self::db_error( __( 'The snippet could not be saved.', 'hooksmith' ) );
			}
			$compiled = Compiler::compile( $id, $data['type'], $data['code'] );
			if ( is_wp_error( $compiled ) ) {
				Store::delete( $id );
				return $compiled;
			}
			$written = Store::update( $id, array( 'file_hash' => $compiled['hash'] ) )
				? Condition_Code::write_all( $id, $data['conditions'] )
				: self::db_error( __( 'The snippet could not be saved.', 'hooksmith' ) );
			if ( is_wp_error( $written ) ) {
				Store::delete( $id );
				Compiler::remove( $id, $compiled['hash'] );
				Condition_Code::prune( $id, array() );
				return $written;
			}
		} else {
			$id = (int) $existing['id'];
			// Before the row and manifest name them, so a concurrent request never meets a missing file.
			if ( $data['conditions'] !== $existing['conditions'] ) {
				$written = Condition_Code::write_all( $id, $data['conditions'] );
				if ( is_wp_error( $written ) ) {
					return $written;
				}
			}
			if ( $data['code'] !== $existing['code'] || $data['type'] !== $existing['type'] ) {
				$compiled = Compiler::compile( $id, $data['type'], $data['code'] );
				if ( is_wp_error( $compiled ) ) {
					return $compiled;
				}
				$data['file_hash']     = $compiled['hash'];
				$data['error_message'] = '';
				$data['error_line']    = 0;
				$data['error_at']      = null;
			}
			if ( ! Store::update( $id, $data ) ) {
				// The row still names the old files: drop only what was written for this save.
				if ( isset( $data['file_hash'] ) && $data['file_hash'] !== $existing['file_hash'] ) {
					Compiler::remove( $id, $data['file_hash'] );
				}
				Condition_Code::prune( $id, $existing['conditions'] );
				return self::db_error( __( 'The snippet could not be saved.', 'hooksmith' ) );
			}
		}
		// Going back to an earlier version makes its file the newest again, so pruning keeps it.
		if ( 'file' === $data['output'] ) {
			Assets::touch( $id, $data['type'], $data['code'] );
		}

		if ( $rebuild ) {
			Store::rebuild_manifest();
			// Only once the manifest points at the new file, so a concurrent request never meets a missing file.
			if ( $existing && isset( $data['file_hash'] ) && $data['file_hash'] !== $existing['file_hash'] ) {
				Compiler::remove( $id, (string) $existing['file_hash'] );
			}
		}
		if ( $existing && $data['conditions'] !== $existing['conditions'] ) {
			Condition_Code::prune( $id, $data['conditions'] );
		}
		$row = Store::get( $id );
		if ( ! $row ) {
			return self::not_found();
		}
		if ( ( $row['enabled'] || '' === $row['error_message'] ) && in_array( $id, Store::disabled_ids(), true ) ) {
			Store::set_disabled_ids( array_diff( Store::disabled_ids(), array( $id ) ) );
		}
		if ( array_intersect_key( $params, array_flip( array( 'code', 'type', 'placements', 'conditions' ) ) ) ) {
			Review::after_save( $row );
		}
		// History is secondary: a version that can't be kept only adds a warning, never fails the save.
		if ( ! Revisions::record( $existing, $row ) ) {
			$notices[] = 'history_failed';
		}
		$row['notices'] = $notices;
		return $row;
	}

	/**
	 * Remove one pasted <style> (CSS) or <script> (JS) element around the whole code. Hooksmith adds its own tags
	 * when it prints, so the wrapper would end up nested. Tags with attributes that would be lost are refused;
	 * several blocks, or tags in the middle, are left alone.
	 *
	 * @param string $type Snippet type.
	 * @param string $code Code as typed.
	 * @return array{code:string,stripped:bool}|\WP_Error
	 */
	public static function strip_wrapper( string $type, string $code ) {
		$same = array(
			'code'     => $code,
			'stripped' => false,
		);
		if ( 'css' === $type ) {
			$tag   = 'style';
			$types = array( 'text/css' );
		} elseif ( 'js' === $type ) {
			$tag   = 'script';
			$types = array( 'text/javascript', 'application/javascript' );
		} else {
			return $same;
		}

		$trimmed = trim( str_starts_with( $code, "\xEF\xBB\xBF" ) ? substr( $code, 3 ) : $code );
		if ( ! preg_match( '#^<' . $tag . '\b([^>]*)>(.*)</' . $tag . '\s*>$#is', $trimmed, $match ) || false !== stripos( $match[2], '</' . $tag ) ) {
			return $same;
		}

		$attributes = wp_kses_hair( $match[1], wp_allowed_protocols() );
		$names      = array_map( 'strtolower', array_map( 'strval', array_keys( $attributes ) ) );
		if ( 'script' === $tag && in_array( 'src', $names, true ) ) {
			return new \WP_Error( 'hksm_wrapper_attributes', __( 'This is a link to an external script. Use an HTML snippet for it.', 'hooksmith' ), array( 'status' => 400 ) );
		}
		$lost = '' !== trim( $match[1] ) && ! $attributes;
		foreach ( $attributes as $name => $attribute ) {
			$name = strtolower( (string) $name );
			if ( 'id' === $name || ( 'type' === $name && in_array( strtolower( trim( (string) $attribute['value'] ) ), $types, true ) ) ) {
				continue;
			}
			$lost = true;
		}
		if ( $lost ) {
			return new \WP_Error(
				'hksm_wrapper_attributes',
				/* translators: %s: tag name, style or script. */
				sprintf( __( 'This <%s> tag has attributes that would be lost. Remove the tags, or use an HTML snippet to keep them.', 'hooksmith' ), $tag ),
				array( 'status' => 400 )
			);
		}

		return array(
			'code'     => trim( $match[2] ),
			'stripped' => true,
		);
	}

	/**
	 * First placement a CSS, JS or HTML snippet may not print on, or null. PHP may echo anywhere.
	 *
	 * @param string                                                     $type       Snippet type.
	 * @param array<int,array{hook:string,priority:int,shortcode:string}> $placements Placements.
	 */
	public static function refused_output_hook( string $type, array $placements ): ?string {
		if ( 'php' === $type ) {
			return null;
		}
		foreach ( $placements as $placement ) {
			$hook = $placement['hook'];
			if ( '@root' === $hook || in_array( $hook, self::NON_OUTPUT_HOOKS, true ) ) {
				return $hook;
			}
			foreach ( self::NON_OUTPUT_PREFIXES as $prefix ) {
				if ( str_starts_with( $hook, $prefix ) ) {
					return $hook;
				}
			}
		}
		return null;
	}

	/**
	 * Drop placements that would run the snippet twice for one event, keeping the first in list order: the same
	 * hook and priority, the same shortcode name, or a second Root placement.
	 *
	 * @param array<int,array{hook:string,priority:int,shortcode:string}> $placements Normalized placements.
	 * @return array{0:array<int,array{hook:string,priority:int,shortcode:string}>,1:bool} Merged list, whether anything merged.
	 */
	public static function merge_placements( array $placements ): array {
		$seen = array();
		$out  = array();
		foreach ( $placements as $placement ) {
			if ( '@root' === $placement['hook'] ) {
				$key = '@root';
			} elseif ( '@shortcode' === $placement['hook'] ) {
				$key = '@shortcode ' . $placement['shortcode'];
			} else {
				$key = $placement['hook'] . ' ' . $placement['priority'];
			}
			if ( ! isset( $seen[ $key ] ) ) {
				$seen[ $key ] = true;
				$out[]        = $placement;
			}
		}
		return array( $out, count( $out ) !== count( $placements ) );
	}

	/**
	 * The fields a snippet accepts, as a JSON schema.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function args(): array {
		return array(
			'title'       => array(
				'type'      => 'string',
				'maxLength' => 255,
			),
			'description' => array(
				'type' => 'string',
			),
			'type'        => array(
				'type' => 'string',
				'enum' => array( 'php', 'css', 'js', 'html' ),
			),
			'code'        => array(
				'type' => 'string',
			),
			'placements'  => array(
				'type'     => 'array',
				'minItems' => 1,
				'items'    => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'required'             => array( 'hook' ),
					'properties'           => array(
						'hook'      => array(
							'type'    => 'string',
							'pattern' => '^(@root|@shortcode|[A-Za-z0-9_\-\/.]+)$',
						),
						'priority'  => array( 'type' => 'integer' ),
						'shortcode' => array(
							'type'    => 'string',
							'pattern' => '^[a-z0-9_-]*$',
						),
					),
				),
			),
			'enabled'     => array( 'type' => 'boolean' ),
			'folder_id'   => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
			'tags'        => array(
				'type'     => 'array',
				'maxItems' => 100,
				'items'    => array( 'type' => 'string' ),
			),
			'clear_error' => array( 'type' => 'boolean' ),
			'conditions'  => array( 'type' => 'object' ),
			'output'      => array(
				'type' => 'string',
				'enum' => array( 'inline', 'file' ),
			),
		);
	}

	/**
	 * Clean a tag list: sanitize and trim each, drop empty ones, drop duplicates ignoring case (first spelling
	 * wins). At most MAX_TAGS tags of at most MAX_TAG_LENGTH characters each.
	 *
	 * @param array<int,mixed> $tags Tags.
	 * @return string[]|\WP_Error
	 */
	public static function normalize_tags( array $tags ) {
		$out  = array();
		$seen = array();
		foreach ( $tags as $tag ) {
			$tag = trim( sanitize_text_field( (string) $tag ) );
			if ( '' === $tag ) {
				continue;
			}
			if ( mb_strlen( $tag ) > self::MAX_TAG_LENGTH ) {
				return self::bad_tags(
					/* translators: %d: maximum number of characters. */
					sprintf( __( 'A tag can have at most %d characters.', 'hooksmith' ), self::MAX_TAG_LENGTH )
				);
			}
			$key = mb_strtolower( $tag );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$out[]        = $tag;
		}
		if ( count( $out ) > self::MAX_TAGS ) {
			return self::bad_tags(
				/* translators: %d: maximum number of tags. */
				sprintf( __( 'A snippet can have at most %d tags.', 'hooksmith' ), self::MAX_TAGS )
			);
		}
		return $out;
	}

	/**
	 * Tag error.
	 *
	 * @param string $message Message.
	 */
	private static function bad_tags( string $message ): \WP_Error {
		return new \WP_Error( 'hksm_bad_tags', $message, array( 'status' => 400 ) );
	}

	/**
	 * Check one imported snippet against the same rules as create, and return params ready for save().
	 * `type` and `code` are required; `folder` is a folder name. Unknown keys (id, enabled, ...) are dropped.
	 *
	 * @param mixed $item Item from an import file.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function validate_snippet( $item ) {
		if ( ! is_array( $item ) || ( $item && wp_is_numeric_array( $item ) ) ) {
			return new \WP_Error( 'hksm_bad_item', __( 'This entry is not a snippet.', 'hooksmith' ), array( 'status' => 400 ) );
		}
		$fields     = array( 'title', 'description', 'type', 'code', 'placements', 'tags', 'conditions', 'output' );
		$properties = array_intersect_key( self::args(), array_flip( $fields ) );

		$properties['folder'] = array(
			'type'      => 'string',
			'maxLength' => Folders::MAX_NAME,
		);
		$schema               = array(
			'type'       => 'object',
			'required'   => array( 'type', 'code' ),
			'properties' => $properties,
		);

		$item = array_intersect_key( $item, $properties );
		$name = self::bad_name( $item );
		if ( $name ) {
			return $name;
		}
		$valid = rest_validate_value_from_schema( $item, $schema, 'snippet' );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		if ( strlen( (string) $item['code'] ) > self::MAX_CODE_BYTES ) {
			return self::code_too_large();
		}

		$params = (array) rest_sanitize_value_from_schema( $item, $schema, 'snippet' );
		return self::clean( $params );
	}

	/**
	 * Fill defaults and drop shortcode names that don't apply.
	 *
	 * @param array<int,mixed> $placements Placements.
	 * @return array<int,array{hook:string,priority:int,shortcode:string}>
	 */
	public static function normalize_placements( array $placements ): array {
		$out = array();
		foreach ( $placements as $placement ) {
			$placement = (array) $placement;
			$hook      = (string) ( $placement['hook'] ?? '' );
			$out[]     = array(
				'hook'      => $hook,
				'priority'  => (int) ( $placement['priority'] ?? 10 ),
				'shortcode' => '@shortcode' === $hook ? (string) ( $placement['shortcode'] ?? '' ) : '',
			);
		}
		return $out;
	}

	/**
	 * Check placements fit the type, and shortcode names are free.
	 *
	 * @param string                                                     $type       Snippet type.
	 * @param array<int,array{hook:string,priority:int,shortcode:string}> $placements Placements.
	 * @param int                                                        $id         Snippet id (0 when creating).
	 * @param bool                                                       $enabled    Whether the snippet will be enabled.
	 * @param bool                                                       $registered Also refuse names WordPress, the theme or
	 *                                                                               another plugin registered.
	 * @return true|\WP_Error
	 */
	private static function check_placements( string $type, array $placements, int $id, bool $enabled, bool $registered ) {
		$mine = array();
		foreach ( $placements as $placement ) {
			$hook = $placement['hook'];
			if ( '@root' === $hook && 'php' !== $type ) {
				return self::bad_placement( __( '"Root" is only available for PHP snippets.', 'hooksmith' ) );
			}
			if ( '@shortcode' === $hook ) {
				if ( ! in_array( $type, array( 'php', 'html' ), true ) ) {
					return self::bad_placement( __( 'Shortcodes are only available for PHP and HTML snippets.', 'hooksmith' ) );
				}
				if ( '' === $placement['shortcode'] ) {
					return self::bad_placement( __( 'A shortcode placement needs a shortcode name.', 'hooksmith' ) );
				}
				$mine[] = $placement['shortcode'];
			}
		}

		if ( ! $enabled || ! $mine ) {
			return true;
		}

		foreach ( Store::all() as $row ) {
			if ( $row['id'] === $id || ! $row['enabled'] ) {
				continue;
			}
			foreach ( $row['placements'] as $placement ) {
				if ( '@shortcode' === ( $placement['hook'] ?? '' ) && in_array( $placement['shortcode'] ?? '', $mine, true ) ) {
					return new \WP_Error(
						'hksm_shortcode_taken',
						sprintf(
							/* translators: 1: shortcode name, 2: snippet title. */
							__( 'The shortcode [%1$s] is already used by the enabled snippet "%2$s".', 'hooksmith' ),
							$placement['shortcode'],
							$row['title']
						),
						array( 'status' => 400 )
					);
				}
			}
		}

		// Snippets never run on Hooksmith's own screens, so here only WordPress, the theme and other plugins
		// have registered shortcodes.
		if ( $registered ) {
			foreach ( $mine as $name ) {
				if ( shortcode_exists( $name ) ) {
					return new \WP_Error(
						'hksm_shortcode_exists',
						/* translators: %s: shortcode name. */
						sprintf( __( '[%s] is already registered by WordPress, the theme or another plugin. Choose another name.', 'hooksmith' ), $name ),
						array( 'status' => 400 )
					);
				}
			}
		}
		return true;
	}

	/**
	 * A revision as the admin screens use it.
	 *
	 * @param array<string,mixed> $revision Revision row.
	 * @param bool                $current  Whether it is what the snippet holds now.
	 * @return array<string,mixed>
	 */
	private static function revision_out( array $revision, bool $current ): array {
		$user_id = (int) $revision['user_id'];
		$user    = $user_id ? get_userdata( $user_id ) : false;
		if ( ! $user_id ) {
			$name = __( 'Before history', 'hooksmith' );
		} elseif ( $user ) {
			$name = $user->display_name;
		} else {
			$name = __( 'Deleted user', 'hooksmith' );
		}
		return array(
			'id'         => (int) $revision['id'],
			'created_at' => gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $revision['created_at'] . ' UTC' ) ),
			'user'       => array(
				'id'   => $user_id,
				'name' => $name,
			),
			'type'       => (string) $revision['type'],
			'current'    => $current,
		);
	}

	/**
	 * Placement error.
	 *
	 * @param string $message Message.
	 */
	private static function bad_placement( string $message ): \WP_Error {
		return new \WP_Error( 'hksm_bad_placement', $message, array( 'status' => 400 ) );
	}

	/**
	 * The database refused a write.
	 *
	 * @param string $message Message.
	 */
	private static function db_error( string $message ): \WP_Error {
		return new \WP_Error( 'hksm_db_error', $message, array( 'status' => 500 ) );
	}

	/**
	 * Not-found error.
	 */
	private static function not_found(): \WP_Error {
		return new \WP_Error( 'hksm_not_found', __( 'Snippet not found.', 'hooksmith' ), array( 'status' => 404 ) );
	}

	/**
	 * Sanitise the text fields.
	 *
	 * @param array<string,mixed> $params Validated params.
	 * @return array<string,mixed>
	 */
	private static function clean( array $params ): array {
		if ( isset( $params['title'] ) ) {
			$params['title'] = sanitize_text_field( (string) $params['title'] );
		}
		if ( isset( $params['description'] ) ) {
			$params['description'] = sanitize_textarea_field( (string) $params['description'] );
		}
		return $params;
	}

	/**
	 * Invalid input.
	 *
	 * @param string $message Message.
	 */
	private static function bad_param( string $message ): \WP_Error {
		return new \WP_Error( 'rest_invalid_param', $message, array( 'status' => 400 ) );
	}

	/**
	 * Code over the size limit.
	 */
	private static function code_too_large(): \WP_Error {
		/* translators: %d: size limit in bytes. */
		return self::bad_param( sprintf( __( 'Code is larger than %d bytes.', 'hooksmith' ), self::MAX_CODE_BYTES ) );
	}
}
