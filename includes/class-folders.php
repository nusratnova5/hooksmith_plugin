<?php
/**
 * Folders: one level, kept in a single option.
 *
 * @package Hooksmith
 */

namespace Hooksmith;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The folder list. Folders only group snippets in the admin; they never affect what runs.
 */
final class Folders {

	const OPTION = 'hksm_folders';

	/**
	 * Longest folder name, in characters.
	 */
	const MAX_NAME = 64;

	/**
	 * All folders, sorted by name ignoring case, then by id.
	 *
	 * @return array<int,array{id:int,name:string}>
	 */
	public static function all(): array {
		$items = self::read()['items'];
		usort(
			$items,
			static function ( array $a, array $b ): int {
				return array( mb_strtolower( $a['name'] ), $a['id'] ) <=> array( mb_strtolower( $b['name'] ), $b['id'] );
			}
		);
		return $items;
	}

	/**
	 * Whether a folder exists. 0 ("No folder") is not a folder.
	 *
	 * @param int $id Folder id.
	 */
	public static function exists( int $id ): bool {
		return $id > 0 && null !== self::find( $id );
	}

	/**
	 * Create a folder.
	 *
	 * @param string $name Folder name.
	 * @return array{id:int,name:string}|\WP_Error
	 */
	public static function create( string $name ) {
		$data = self::read();
		$name = self::clean_name( $name, $data['items'], 0 );
		if ( is_wp_error( $name ) ) {
			return $name;
		}
		$folder = array(
			'id'   => $data['next_id'],
			'name' => $name,
		);

		$data['items'][] = $folder;
		++$data['next_id'];
		self::write( $data );
		return $folder;
	}

	/**
	 * Rename a folder.
	 *
	 * @param int    $id   Folder id.
	 * @param string $name New name.
	 * @return array{id:int,name:string}|\WP_Error
	 */
	public static function rename( int $id, string $name ) {
		$data = self::read();
		$name = self::clean_name( $name, $data['items'], $id );
		if ( is_wp_error( $name ) ) {
			return $name;
		}
		foreach ( $data['items'] as $i => $folder ) {
			if ( $folder['id'] === $id ) {
				$data['items'][ $i ]['name'] = $name;
				self::write( $data );
				return $data['items'][ $i ];
			}
		}
		return self::not_found();
	}

	/**
	 * Delete a folder. Its snippets move to "No folder"; none are deleted.
	 *
	 * @param int $id Folder id.
	 * @return true|\WP_Error
	 */
	public static function delete( int $id ) {
		if ( ! self::exists( $id ) ) {
			return self::not_found();
		}
		Store::clear_folder( $id );
		$data          = self::read();
		$data['items'] = array_values(
			array_filter(
				$data['items'],
				static function ( array $folder ) use ( $id ): bool {
					return $folder['id'] !== $id;
				}
			)
		);
		self::write( $data );
		return true;
	}

	/**
	 * The id of the folder with this name, ignoring case and surrounding spaces, creating it when missing.
	 * An empty name means "No folder" (0).
	 *
	 * @param string $name Folder name.
	 * @return int|\WP_Error
	 */
	public static function id_for_name( string $name ) {
		$name = trim( sanitize_text_field( $name ) );
		if ( '' === $name ) {
			return 0;
		}
		foreach ( self::read()['items'] as $folder ) {
			if ( mb_strtolower( $folder['name'] ) === mb_strtolower( $name ) ) {
				return $folder['id'];
			}
		}
		$folder = self::create( $name );
		return is_wp_error( $folder ) ? $folder : $folder['id'];
	}

	/**
	 * One folder, or null.
	 *
	 * @param int $id Folder id.
	 * @return array{id:int,name:string}|null
	 */
	private static function find( int $id ): ?array {
		foreach ( self::read()['items'] as $folder ) {
			if ( $folder['id'] === $id ) {
				return $folder;
			}
		}
		return null;
	}

	/**
	 * Sanitize and check a name: 1-64 characters, unique ignoring case.
	 *
	 * @param string                                  $name   Name.
	 * @param array<int,array{id:int,name:string}> $items  Current folders.
	 * @param int                                     $except Folder being renamed (0 when creating).
	 * @return string|\WP_Error
	 */
	private static function clean_name( string $name, array $items, int $except ) {
		$name   = trim( sanitize_text_field( $name ) );
		$length = mb_strlen( $name );
		if ( 0 === $length || $length > self::MAX_NAME ) {
			return new \WP_Error(
				'hksm_bad_folder_name',
				/* translators: %d: maximum number of characters. */
				sprintf( __( 'A folder name needs 1 to %d characters.', 'hooksmith' ), self::MAX_NAME ),
				array( 'status' => 400 )
			);
		}
		foreach ( $items as $folder ) {
			if ( $folder['id'] !== $except && mb_strtolower( $folder['name'] ) === mb_strtolower( $name ) ) {
				return new \WP_Error(
					'hksm_folder_exists',
					/* translators: %s: folder name. */
					sprintf( __( 'A folder named "%s" already exists.', 'hooksmith' ), $folder['name'] ),
					array( 'status' => 400 )
				);
			}
		}
		return $name;
	}

	/**
	 * Read the option, repairing anything malformed.
	 *
	 * @return array{next_id:int,items:array<int,array{id:int,name:string}>}
	 */
	private static function read(): array {
		$data  = get_option( self::OPTION );
		$items = array();
		$max   = 0;
		foreach ( is_array( $data ) && isset( $data['items'] ) && is_array( $data['items'] ) ? $data['items'] : array() as $folder ) {
			if ( is_array( $folder ) && isset( $folder['id'], $folder['name'] ) ) {
				$items[] = array(
					'id'   => (int) $folder['id'],
					'name' => (string) $folder['name'],
				);
				$max     = max( $max, (int) $folder['id'] );
			}
		}
		$next = is_array( $data ) && isset( $data['next_id'] ) ? (int) $data['next_id'] : 1;
		return array(
			'next_id' => max( $next, $max + 1 ),
			'items'   => $items,
		);
	}

	/**
	 * Write the option. Never autoloaded: the front end never needs it.
	 *
	 * @param array{next_id:int,items:array<int,array{id:int,name:string}>} $data Folder data.
	 */
	private static function write( array $data ): void {
		update_option( self::OPTION, $data, false );
	}

	/**
	 * Folder-not-found error.
	 */
	private static function not_found(): \WP_Error {
		return new \WP_Error( 'hksm_folder_not_found', __( 'Folder not found.', 'hooksmith' ), array( 'status' => 404 ) );
	}
}
