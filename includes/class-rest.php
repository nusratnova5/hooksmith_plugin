<?php
/**
 * REST API: hooksmith/v1.
 *
 * @package Hooksmith
 */

namespace Hooksmith;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * REST routes for the admin app.
 */
final class Rest {

	/**
	 * Hooks that run before the page starts printing: CSS, JS and HTML placed there would break redirects, REST,
	 * Ajax and login. Mirrored in src/utils.js for the editor's inline warning; this list is the authority.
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

	const NS = 'hooksmith/v1';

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
	 * Register the routes.
	 */
	public static function register(): void {
		$can = array( self::class, 'can_manage' );

		register_rest_route(
			self::NS,
			'/snippets',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'list_snippets' ),
					'permission_callback' => $can,
					'args'                => array(
						'search' => array(
							'type'      => 'string',
							'maxLength' => 200,
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( self::class, 'create_snippet' ),
					'permission_callback' => $can,
					'args'                => self::snippet_args(),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/snippets/(?P<id>\d+)',
			array(
				'args' => array(
					'id' => array( 'type' => 'integer' ),
				),
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'get_snippet' ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( self::class, 'update_snippet' ),
					'permission_callback' => $can,
					'args'                => self::snippet_args(),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( self::class, 'delete_snippet' ),
					'permission_callback' => $can,
				),
			)
		);

		register_rest_route(
			self::NS,
			'/snippets/(?P<id>\d+)/revisions',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'list_revisions' ),
				'permission_callback' => $can,
				'args'                => array(
					'id' => array( 'type' => 'integer' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/snippets/(?P<id>\d+)/revisions/(?P<revision_id>\d+)',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'get_revision' ),
				'permission_callback' => $can,
				'args'                => array(
					'id'          => array( 'type' => 'integer' ),
					'revision_id' => array( 'type' => 'integer' ),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/snippets/export',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( Transfer::class, 'export' ),
				'permission_callback' => $can,
				'args'                => Transfer::export_args(),
			)
		);

		register_rest_route(
			self::NS,
			'/snippets/import',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( Transfer::class, 'import' ),
				'permission_callback' => $can,
			)
		);

		register_rest_route(
			self::NS,
			'/snippets/bulk',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( Bulk::class, 'handle' ),
				'permission_callback' => $can,
				'args'                => Bulk::args(),
			)
		);

		register_rest_route(
			self::NS,
			'/snippets/(?P<id>\d+)/duplicate',
			array(
				'args'                => array(
					'id' => array( 'type' => 'integer' ),
				),
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'duplicate_snippet' ),
				'permission_callback' => $can,
			)
		);

		register_rest_route(
			self::NS,
			'/folders',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'list_folders' ),
					'permission_callback' => $can,
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( self::class, 'create_folder' ),
					'permission_callback' => $can,
					'args'                => self::folder_args(),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/folders/(?P<id>\d+)',
			array(
				'args' => array(
					'id' => array( 'type' => 'integer' ),
				),
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( self::class, 'rename_folder' ),
					'permission_callback' => $can,
					'args'                => self::folder_args(),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( self::class, 'delete_folder' ),
					'permission_callback' => $can,
				),
			)
		);

		register_rest_route(
			self::NS,
			'/safe-mode-key',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'regenerate_key' ),
				'permission_callback' => $can,
			)
		);
	}

	/**
	 * Permission check for every route.
	 */
	public static function can_manage(): bool {
		return current_user_can( capability() );
	}

	/**
	 * GET /snippets, optionally narrowed by a search term matched against title, description, tags and code.
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request Request.
	 */
	public static function list_snippets( \WP_REST_Request $request ): \WP_REST_Response {
		$search = trim( (string) $request['search'] );
		$rows   = '' === $search ? Store::all() : Store::search( $search );
		return new \WP_REST_Response(
			array_map(
				static function ( array $row ): array {
					return self::prepare( $row, false );
				},
				$rows
			)
		);
	}

	/**
	 * POST /snippets.
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function create_snippet( \WP_REST_Request $request ) {
		$row = self::save( null, self::params( $request ) );
		return is_wp_error( $row ) ? $row : new \WP_REST_Response( self::prepare( $row, true ), 201 );
	}

	/**
	 * GET /snippets/{id}.
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function get_snippet( \WP_REST_Request $request ) {
		$row = Store::get( (int) $request['id'] );
		return $row ? new \WP_REST_Response( self::prepare( $row, true ) ) : self::not_found();
	}

	/**
	 * PUT /snippets/{id}.
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function update_snippet( \WP_REST_Request $request ) {
		$existing = Store::get( (int) $request['id'] );
		if ( ! $existing ) {
			return self::not_found();
		}
		$row = self::save( $existing, self::params( $request ) );
		return is_wp_error( $row ) ? $row : new \WP_REST_Response( self::prepare( $row, true ) );
	}

	/**
	 * DELETE /snippets/{id}.
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function delete_snippet( \WP_REST_Request $request ) {
		$row = Store::get( (int) $request['id'] );
		if ( ! $row ) {
			return self::not_found();
		}
		Store::delete( $row['id'] );
		Compiler::remove( $row['id'], (string) $row['file_hash'] );
		Store::rebuild_manifest();
		return new \WP_REST_Response(
			array(
				'deleted' => true,
				'id'      => $row['id'],
			)
		);
	}

	/**
	 * GET /snippets/{id}/revisions: newest first, without code.
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function list_revisions( \WP_REST_Request $request ) {
		$row = Store::get( (int) $request['id'] );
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
		return new \WP_REST_Response( $items );
	}

	/**
	 * GET /snippets/{id}/revisions/{revision_id}: one version with its code.
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function get_revision( \WP_REST_Request $request ) {
		$row = Store::get( (int) $request['id'] );
		if ( ! $row ) {
			return self::not_found();
		}
		$revision = Revisions::get( $row['id'], (int) $request['revision_id'] );
		if ( ! $revision ) {
			return self::not_found();
		}
		$newest = Revisions::for_snippet( $row['id'] )[0] ?? null;
		$out    = self::revision_out( $revision, $newest && (int) $newest['id'] === (int) $revision['id'] && Revisions::matches( $revision, $row ) );

		$out['code']       = (string) $revision['code'];
		$out['placements'] = $revision['placements'];
		return new \WP_REST_Response( $out );
	}

	/**
	 * A revision as the admin app gets it.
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
	 * POST /snippets/{id}/duplicate: a switched-off copy, checked and compiled like any new snippet.
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function duplicate_snippet( \WP_REST_Request $request ) {
		$source = Store::get( (int) $request['id'] );
		if ( ! $source ) {
			return self::not_found();
		}
		$row = self::save(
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
				'enabled'     => false,
			),
			true,
			$source['conditions']
		);
		return is_wp_error( $row ) ? $row : new \WP_REST_Response( self::prepare( $row, true ), 201 );
	}

	/**
	 * GET /folders.
	 */
	public static function list_folders(): \WP_REST_Response {
		return new \WP_REST_Response( Folders::all() );
	}

	/**
	 * POST /folders.
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function create_folder( \WP_REST_Request $request ) {
		$folder = Folders::create( (string) $request['name'] );
		return is_wp_error( $folder ) ? $folder : new \WP_REST_Response( $folder, 201 );
	}

	/**
	 * PUT /folders/{id}.
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rename_folder( \WP_REST_Request $request ) {
		$folder = Folders::rename( (int) $request['id'], (string) $request['name'] );
		return is_wp_error( $folder ) ? $folder : new \WP_REST_Response( $folder );
	}

	/**
	 * DELETE /folders/{id}: its snippets move to "No folder".
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function delete_folder( \WP_REST_Request $request ) {
		$id      = (int) $request['id'];
		$deleted = Folders::delete( $id );
		return is_wp_error( $deleted ) ? $deleted : new \WP_REST_Response(
			array(
				'deleted' => true,
				'id'      => $id,
			)
		);
	}

	/**
	 * Args for creating or renaming a folder.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function folder_args(): array {
		return array(
			'name' => array(
				'type'     => 'string',
				'required' => true,
			),
		);
	}

	/**
	 * POST /safe-mode-key: replace the Safe Mode key.
	 */
	public static function regenerate_key(): \WP_REST_Response {
		update_option( 'hksm_safe_mode_key', wp_generate_password( 32, false ), false );
		return new \WP_REST_Response( array( 'url' => Runner::safe_mode_url() ) );
	}

	/**
	 * Shape a row for the API.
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
	 * registered by WordPress, the theme or another plugin (snippets don't run on Hooksmith's own routes).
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
		$fields = array( 'title', 'description', 'type', 'code', 'placements', 'enabled', 'folder_id', 'tags', 'conditions' );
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
		);
		$data   = array_merge( $base, array_intersect_key( $params, array_flip( $fields ) ) );

		$data['folder_id'] = (int) $data['folder_id'];
		if ( 0 !== $data['folder_id'] && ! Folders::exists( $data['folder_id'] ) ) {
			if ( ! array_key_exists( 'folder_id', $params ) ) {
				// The stored folder is gone: never let that block a save, such as switching the snippet off.
				$data['folder_id'] = 0;
			}
		}
		if ( 0 !== $data['folder_id'] && ! Folders::exists( $data['folder_id'] ) ) {
			return new \WP_Error( 'hksm_bad_folder', __( 'That folder does not exist.', 'hooksmith' ), array( 'status' => 400 ) );
		}
		$tags = self::normalize_tags( (array) $data['tags'] );
		if ( is_wp_error( $tags ) ) {
			return $tags;
		}
		$data['tags'] = $tags;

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
				return new \WP_Error( 'hksm_db_error', __( 'The snippet could not be saved.', 'hooksmith' ), array( 'status' => 500 ) );
			}
			$compiled = Compiler::compile( $id, $data['type'], $data['code'] );
			if ( is_wp_error( $compiled ) ) {
				Store::delete( $id );
				return $compiled;
			}
			Store::update( $id, array( 'file_hash' => $compiled['hash'] ) );
		} else {
			$id = (int) $existing['id'];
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
			Store::update( $id, $data );
		}

		if ( $rebuild ) {
			Store::rebuild_manifest();
			// Only once the manifest points at the new file, so a concurrent request never meets a missing file.
			if ( $existing && isset( $data['file_hash'] ) && $data['file_hash'] !== $existing['file_hash'] ) {
				Compiler::remove( $id, (string) $existing['file_hash'] );
			}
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
	 * Route args with JSON-schema validation.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function snippet_args(): array {
		return array(
			'title'       => array(
				'type'              => 'string',
				'maxLength'         => 255,
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'description' => array(
				'type'              => 'string',
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'sanitize_textarea_field',
			),
			'type'        => array(
				'type' => 'string',
				'enum' => array( 'php', 'css', 'js', 'html' ),
			),
			'code'        => array(
				'type'              => 'string',
				'validate_callback' => array( self::class, 'validate_code' ),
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
		$fields     = array( 'title', 'description', 'type', 'code', 'placements', 'tags', 'conditions' );
		$properties = array();
		foreach ( array_intersect_key( self::snippet_args(), array_flip( $fields ) ) as $key => $arg ) {
			$properties[ $key ] = array_diff_key( $arg, array_flip( array( 'validate_callback', 'sanitize_callback' ) ) );
		}
		$properties['folder'] = array(
			'type'      => 'string',
			'maxLength' => Folders::MAX_NAME,
		);
		$schema               = array(
			'type'       => 'object',
			'required'   => array( 'type', 'code' ),
			'properties' => $properties,
		);

		$item  = array_intersect_key( $item, $properties );
		$valid = rest_validate_value_from_schema( $item, $schema, 'snippet' );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		if ( strlen( (string) $item['code'] ) > self::MAX_CODE_BYTES ) {
			return new \WP_Error(
				'rest_invalid_param',
				/* translators: %d: size limit in bytes. */
				sprintf( __( 'Code is larger than %d bytes.', 'hooksmith' ), self::MAX_CODE_BYTES ),
				array( 'status' => 400 )
			);
		}

		$params = (array) rest_sanitize_value_from_schema( $item, $schema, 'snippet' );
		if ( isset( $params['title'] ) ) {
			$params['title'] = sanitize_text_field( (string) $params['title'] );
		}
		if ( isset( $params['description'] ) ) {
			$params['description'] = sanitize_textarea_field( (string) $params['description'] );
		}
		return $params;
	}

	/**
	 * Code must be a string of at most MAX_CODE_BYTES bytes.
	 *
	 * @param mixed                                 $value   Value.
	 * @param \WP_REST_Request<array<string,mixed>> $request Request.
	 * @param string                                $param   Param name.
	 * @return true|\WP_Error
	 */
	public static function validate_code( $value, \WP_REST_Request $request, string $param ) {
		$valid = rest_validate_request_arg( $value, $request, $param );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		if ( strlen( (string) $value ) > self::MAX_CODE_BYTES ) {
			return new \WP_Error(
				'rest_invalid_param',
				/* translators: %d: size limit in bytes. */
				sprintf( __( 'Code is larger than %d bytes.', 'hooksmith' ), self::MAX_CODE_BYTES ),
				array( 'status' => 400 )
			);
		}
		return true;
	}

	/**
	 * Only the params this request actually sent (partial updates).
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request Request.
	 * @return array<string,mixed>
	 */
	private static function params( \WP_REST_Request $request ): array {
		$params = array();
		foreach ( array( 'title', 'description', 'type', 'code', 'placements', 'enabled', 'folder_id', 'tags', 'clear_error', 'conditions' ) as $key ) {
			if ( $request->has_param( $key ) ) {
				$params[ $key ] = $request->get_param( $key );
			}
		}
		return $params;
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

		// Snippets never run on Hooksmith's own REST routes, so here only WordPress, the theme and other plugins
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
	 * Placement error.
	 *
	 * @param string $message Message.
	 */
	private static function bad_placement( string $message ): \WP_Error {
		return new \WP_Error( 'hksm_bad_placement', $message, array( 'status' => 400 ) );
	}

	/**
	 * Not-found error.
	 */
	private static function not_found(): \WP_Error {
		return new \WP_Error( 'hksm_not_found', __( 'Snippet not found.', 'hooksmith' ), array( 'status' => 404 ) );
	}
}
