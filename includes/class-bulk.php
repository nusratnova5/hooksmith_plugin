<?php
/**
 * Bulk actions on several snippets: POST /snippets/bulk.
 *
 * @package Hooksmith
 */

namespace Hooksmith;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Enable, disable, move, tag, untag or delete several snippets in one request. Each id is handled on its own
 * and reported; the manifest is rebuilt once at the end. Export is not here: it changes nothing and has its
 * own route.
 */
final class Bulk {

	/**
	 * Most ids in one request.
	 */
	const MAX_IDS = 500;

	const ACTIONS = array( 'enable', 'disable', 'move', 'add_tag', 'remove_tag', 'delete' );

	/**
	 * Route args.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function args(): array {
		return array(
			'ids'       => array(
				'type'     => 'array',
				'required' => true,
				'minItems' => 1,
				'maxItems' => self::MAX_IDS,
				'items'    => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
			),
			'action'    => array(
				'type'     => 'string',
				'required' => true,
				'enum'     => self::ACTIONS,
			),
			'folder_id' => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
			'tag'       => array( 'type' => 'string' ),
		);
	}

	/**
	 * POST /snippets/bulk.
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function handle( \WP_REST_Request $request ) {
		$action = (string) $request['action'];
		$folder = 0;
		$tag    = '';

		if ( 'move' === $action ) {
			$folder = $request->has_param( 'folder_id' ) ? (int) $request['folder_id'] : -1;
			if ( 0 !== $folder && ! Folders::exists( $folder ) ) {
				return new \WP_Error( 'hksm_bad_folder', __( 'That folder does not exist.', 'hooksmith' ), array( 'status' => 400 ) );
			}
		}
		if ( 'add_tag' === $action || 'remove_tag' === $action ) {
			$tags = Snippets::normalize_tags( array( (string) $request['tag'] ) );
			if ( is_wp_error( $tags ) ) {
				return $tags;
			}
			if ( 1 !== count( $tags ) ) {
				return new \WP_Error( 'hksm_bad_tags', __( 'Enter a tag.', 'hooksmith' ), array( 'status' => 400 ) );
			}
			$tag = $tags[0];
		}

		// Ascending ids make the outcome predictable: when two selected snippets clash, the first one wins.
		$ids = array_values( array_unique( array_map( 'intval', (array) $request['ids'] ) ) );
		sort( $ids );

		$done   = array();
		$failed = array();
		foreach ( $ids as $id ) {
			$result = self::apply( $id, $action, $folder, $tag );
			if ( is_wp_error( $result ) ) {
				$failed[] = array(
					'id'      => $id,
					'code'    => (string) $result->get_error_code(),
					'message' => $result->get_error_message(),
				);
			} else {
				$done[] = $id;
			}
		}

		Store::rebuild_manifest();
		return new \WP_REST_Response(
			array(
				'done'   => $done,
				'failed' => $failed,
			)
		);
	}

	/**
	 * Apply one action to one snippet.
	 *
	 * @param int    $id     Snippet id.
	 * @param string $action Action.
	 * @param int    $folder Folder id, for move.
	 * @param string $tag    Normalized tag, for add_tag and remove_tag.
	 * @return true|\WP_Error
	 */
	private static function apply( int $id, string $action, int $folder, string $tag ) {
		$row = Store::get( $id );
		if ( ! $row ) {
			return new \WP_Error( 'hksm_not_found', __( 'No longer exists.', 'hooksmith' ) );
		}

		switch ( $action ) {
			case 'enable':
			case 'disable':
				// The same path as a single toggle: enabling runs the name-clash and shortcode checks.
				$saved = Snippets::save( $row, array( 'enabled' => 'enable' === $action ), false );
				return is_wp_error( $saved ) ? $saved : true;

			case 'move':
				return self::write( $id, array( 'folder_id' => $folder ) );

			case 'add_tag':
				$tags = Snippets::normalize_tags( array_merge( $row['tags'], array( $tag ) ) );
				return is_wp_error( $tags ) ? $tags : self::write( $id, array( 'tags' => $tags ) );

			case 'remove_tag':
				$key  = mb_strtolower( $tag );
				$tags = array_values(
					array_filter(
						$row['tags'],
						static function ( string $existing ) use ( $key ): bool {
							return mb_strtolower( $existing ) !== $key;
						}
					)
				);
				return self::write( $id, array( 'tags' => $tags ) );

			default: // delete.
				if ( ! Store::delete( $id ) ) {
					return new \WP_Error( 'hksm_delete_failed', __( 'The snippet could not be deleted.', 'hooksmith' ) );
				}
				// Best effort, as in a single delete: the rebuilt manifest no longer names the file, so it can't run.
				Compiler::remove( $id, (string) $row['file_hash'] );
				return true;
		}
	}

	/**
	 * Update fields that don't touch the code.
	 *
	 * @param int                 $id   Snippet id.
	 * @param array<string,mixed> $data Fields.
	 * @return true|\WP_Error
	 */
	private static function write( int $id, array $data ) {
		return Store::update( $id, $data ) ? true : new \WP_Error( 'hksm_db_error', __( 'The snippet could not be saved.', 'hooksmith' ) );
	}
}
