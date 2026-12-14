<?php
/**
 * Export and import of snippets as JSON.
 *
 * @package Hooksmith
 */

namespace Hooksmith;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The export file never holds ids, status, hashes, errors, dates or
 * secrets. Imports always arrive switched off and go through Snippets::save(), like any new snippet.
 */
final class Transfer {

	const FORMAT  = 'hooksmith-snippets';
	const VERSION = 3;

	/**
	 * Export versions an import accepts. Version 1 files have no conditions; version 2 has no groups.
	 */
	const READS = array( 1, 2, 3 );

	/**
	 * Largest export, and largest import file accepted: 10 MB.
	 */
	const MAX_FILE_BYTES = 10485760;

	/**
	 * Most snippets in one import file and one import request.
	 */
	const MAX_SNIPPETS = 200;


	/**
	 * Most ids in one export.
	 */
	const MAX_IDS = 500;

	/**
	 * Largest import file this server accepts.
	 */
	public static function max_file_bytes(): int {
		return (int) min( self::MAX_FILE_BYTES, wp_max_upload_size() );
	}

	/**
	 * The export document for some snippets.
	 *
	 * @param array<int,mixed> $ids Snippet ids.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function export_document( array $ids ) {
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		if ( ! $ids || count( $ids ) > self::MAX_IDS ) {
			/* translators: %d: maximum number of snippets. */
			return new \WP_Error( 'hksm_bad_ids', sprintf( __( 'Export between 1 and %d snippets at a time.', 'hooksmith' ), self::MAX_IDS ), array( 'status' => 400 ) );
		}

		// Measure before loading any code, so an oversized export never fills PHP's memory.
		if ( Store::code_bytes( $ids ) > self::MAX_FILE_BYTES ) {
			return self::too_large();
		}
		$document = self::document( Store::get_many( $ids ) );
		if ( strlen( self::encode( $document ) ) > self::MAX_FILE_BYTES ) {
			return self::too_large();
		}
		return $document;
	}

	/**
	 * The text of an export file.
	 *
	 * @param array<string,mixed> $document Export document.
	 */
	public static function encode( array $document ): string {
		return (string) wp_json_encode( $document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * The export document for some rows.
	 *
	 * @param array<int,array<string,mixed>> $rows Full rows, with code.
	 * @return array<string,mixed>
	 */
	public static function document( array $rows ): array {
		$folders = array_column( Folders::all(), 'name', 'id' );
		return array(
			'format'      => self::FORMAT,
			'version'     => self::VERSION,
			'exported_at' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'snippets'    => array_map(
				static function ( array $row ) use ( $folders ): array {
					$out        = array(
						'title'       => (string) $row['title'],
						'description' => (string) $row['description'],
						'type'        => (string) $row['type'],
						'code'        => (string) $row['code'],
						'placements'  => $row['placements'],
						'folder'      => (string) ( $folders[ $row['folder_id'] ] ?? '' ),
						'tags'        => $row['tags'],
					);
					$conditions = Conditions::export( (array) ( $row['conditions'] ?? array() ) );
					if ( null !== $conditions ) {
						$out['conditions'] = $conditions;
					}
					if ( 'file' === ( $row['output'] ?? '' ) ) {
						$out['output'] = 'file';
					}
					return $out;
				},
				$rows
			),
		);
	}

	/**
	 * The snippet entries of an export file's text.
	 *
	 * @param string $json File contents.
	 * @return array<int,mixed>|\WP_Error
	 */
	public static function parse( string $json ) {
		if ( strlen( $json ) > self::MAX_FILE_BYTES ) {
			return new \WP_Error( 'hksm_import_too_large', __( 'The file is larger than 10 MB.', 'hooksmith' ), array( 'status' => 413 ) );
		}
		$body = json_decode( $json, true );
		if ( ! is_array( $body ) || self::FORMAT !== ( $body['format'] ?? null ) || ! in_array( $body['version'] ?? null, self::READS, true ) || ! isset( $body['snippets'] ) || ! is_array( $body['snippets'] ) || ! wp_is_numeric_array( $body['snippets'] ) ) {
			return new \WP_Error( 'hksm_bad_format', __( 'This is not a Hooksmith export file.', 'hooksmith' ), array( 'status' => 400 ) );
		}
		if ( count( $body['snippets'] ) > self::MAX_SNIPPETS ) {
			return new \WP_Error(
				'hksm_import_too_many',
				/* translators: %d: maximum number of snippets. */
				sprintf( __( 'Import at most %d snippets at a time.', 'hooksmith' ), self::MAX_SNIPPETS ),
				array( 'status' => 400 )
			);
		}
		return array_values( $body['snippets'] );
	}

	/**
	 * Save each entry as a new snippet, switched off.
	 *
	 * @param array<int,mixed> $items Entries from parse(). Keys are reported back as the index.
	 * @return array{created:array<int,array<string,mixed>>,failed:array<int,array<string,mixed>>}
	 */
	public static function import( array $items ): array {
		$created = array();
		$failed  = array();
		foreach ( $items as $index => $item ) {
			$result = self::import_one( $item );
			if ( is_wp_error( $result ) ) {
				$data     = $result->get_error_data();
				$failed[] = array(
					'index'   => $index,
					'code'    => (string) $result->get_error_code(),
					'message' => $result->get_error_message(),
					'line'    => is_array( $data ) && isset( $data['line'] ) ? (int) $data['line'] : 0,
				);
			} else {
				$entry = array(
					'index' => $index,
					'id'    => (int) $result['id'],
				);
				if ( in_array( 'history_failed', (array) ( $result['notices'] ?? array() ), true ) ) {
					$entry['history_failed'] = true;
				}
				if ( Condition_Code::codes( (array) ( $result['conditions'] ?? array() ) ) ) {
					$entry['has_php'] = true;
				}
				$created[] = $entry;
			}
		}

		Store::rebuild_manifest();
		return array(
			'created' => $created,
			'failed'  => $failed,
		);
	}

	/**
	 * Validate and save one imported snippet, switched off.
	 *
	 * @param mixed $item Item from the file.
	 * @return array<string,mixed>|\WP_Error The saved row, with its save notices.
	 */
	private static function import_one( $item ) {
		$params = Snippets::validate_snippet( $item );
		if ( is_wp_error( $params ) ) {
			return $params;
		}
		$folders = array_column( Folders::all(), 'id' );
		$folder  = Folders::id_for_name( (string) ( $params['folder'] ?? '' ) );
		if ( is_wp_error( $folder ) ) {
			return $folder;
		}
		unset( $params['folder'] );
		$params['folder_id'] = $folder;
		if ( isset( $params['conditions'] ) && is_array( $params['conditions'] ) ) {
			$params['conditions'] = Conditions::import( $params['conditions'] );
		}
		$params['enabled'] = false;

		$row = Snippets::save( null, $params, false );
		if ( is_wp_error( $row ) && $folder && ! in_array( $folder, $folders, true ) ) {
			Folders::delete( $folder ); // Made for this snippet only.
		}
		return $row;
	}

	/**
	 * Export-too-large error.
	 */
	private static function too_large(): \WP_Error {
		return new \WP_Error(
			'hksm_export_too_large',
			__( 'The selected snippets add up to more than 10 MB. Export fewer at a time.', 'hooksmith' ),
			array( 'status' => 413 )
		);
	}
}
