<?php
/**
 * Bulk actions on several snippets.
 *
 * @package Hooksmith
 */

namespace Hooksmith;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Enable, disable, move, tag, untag or delete several snippets in one request. Each id is handled on its own
 * and reported; the manifest is rebuilt once at the end. Export is not here: it changes nothing and is handled
 * on its own.
 */
final class Bulk {

	/**
	 * Most ids in one request.
	 */
	const MAX_IDS = 500;

	const ACTIONS = array( 'enable', 'disable', 'move', 'add_tag', 'remove_tag', 'delete' );

	/**
	 * Apply one action to several snippets.
	 *
	 * @param string            $action One of ACTIONS.
	 * @param array<int,mixed>  $ids    Snippet ids.
	 * @param int               $folder Folder id for move (0 is No folder, -1 none chosen).
	 * @param string            $tag    Tag for add_tag and remove_tag.
	 * @return array{done:int[],failed:array<int,array<string,mixed>>}|\WP_Error
	 */
	public static function run( string $action, array $ids, int $folder = -1, string $tag = '' ) {
		if ( ! in_array( $action, self::ACTIONS, true ) ) {
			return new \WP_Error( 'hksm_bad_action', __( 'Choose a bulk action.', 'hooksmith' ), array( 'status' => 400 ) );
		}
		// Ascending ids make the outcome predictable: when two selected snippets clash, the first one wins.
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		sort( $ids );
		if ( ! $ids || count( $ids ) > self::MAX_IDS || $ids[0] < 1 ) {
			/* translators: %d: maximum number of snippets. */
			return new \WP_Error( 'hksm_bad_ids', sprintf( __( 'Choose between 1 and %d snippets.', 'hooksmith' ), self::MAX_IDS ), array( 'status' => 400 ) );
		}

		if ( 'move' === $action && $folder < 0 ) {
			return new \WP_Error( 'hksm_bad_folder', __( 'Choose a folder.', 'hooksmith' ), array( 'status' => 400 ) );
		}
		if ( 'move' === $action && 0 !== $folder && ! Folders::exists( $folder ) ) {
			return new \WP_Error( 'hksm_bad_folder', __( 'That folder does not exist.', 'hooksmith' ), array( 'status' => 400 ) );
		}
		if ( 'add_tag' === $action || 'remove_tag' === $action ) {
			$tags = Snippets::normalize_tags( array( $tag ) );
			if ( is_wp_error( $tags ) ) {
				return $tags;
			}
			if ( 1 !== count( $tags ) ) {
				return new \WP_Error( 'hksm_bad_tags', __( 'Enter a tag.', 'hooksmith' ), array( 'status' => 400 ) );
			}
			$tag = $tags[0];
		}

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
		return array(
			'done'   => $done,
			'failed' => $failed,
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
				Assets::remove( $id );
				Condition_Code::prune( $id, array() );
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
