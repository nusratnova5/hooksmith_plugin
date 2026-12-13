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

	const NS = 'hooksmith/v1';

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
					'args'                => Snippets::args(),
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
					'args'                => Snippets::args(),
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
					return Snippets::prepare( $row, false );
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
		$row = Snippets::create( self::params( $request ) );
		return is_wp_error( $row ) ? $row : new \WP_REST_Response( Snippets::prepare( $row, true ), 201 );
	}

	/**
	 * GET /snippets/{id}.
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function get_snippet( \WP_REST_Request $request ) {
		$row = Store::get( (int) $request['id'] );
		return $row ? new \WP_REST_Response( Snippets::prepare( $row, true ) ) : self::not_found();
	}

	/**
	 * PUT /snippets/{id}.
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function update_snippet( \WP_REST_Request $request ) {
		$row = Snippets::update( (int) $request['id'], self::params( $request ) );
		return is_wp_error( $row ) ? $row : new \WP_REST_Response( Snippets::prepare( $row, true ) );
	}

	/**
	 * DELETE /snippets/{id}.
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function delete_snippet( \WP_REST_Request $request ) {
		$id      = (int) $request['id'];
		$deleted = Snippets::delete( $id );
		return is_wp_error( $deleted ) ? $deleted : new \WP_REST_Response(
			array(
				'deleted' => true,
				'id'      => $id,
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
		$items = Snippets::revisions( (int) $request['id'] );
		return is_wp_error( $items ) ? $items : new \WP_REST_Response( $items );
	}

	/**
	 * GET /snippets/{id}/revisions/{revision_id}: one version with its code.
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function get_revision( \WP_REST_Request $request ) {
		$out = Snippets::revision( (int) $request['id'], (int) $request['revision_id'] );
		return is_wp_error( $out ) ? $out : new \WP_REST_Response( $out );
	}

	/**
	 * POST /snippets/{id}/duplicate: a switched-off copy, checked and compiled like any new snippet.
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function duplicate_snippet( \WP_REST_Request $request ) {
		$row = Snippets::duplicate( (int) $request['id'] );
		return is_wp_error( $row ) ? $row : new \WP_REST_Response( Snippets::prepare( $row, true ), 201 );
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
	 * Not-found error.
	 */
	private static function not_found(): \WP_Error {
		return new \WP_Error( 'hksm_not_found', __( 'Snippet not found.', 'hooksmith' ), array( 'status' => 404 ) );
	}
}
