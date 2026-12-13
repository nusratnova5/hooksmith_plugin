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
 * GET /snippets/export and POST /snippets/import. The file never holds ids, status, hashes, errors, dates or
 * secrets. Imports always arrive switched off and go through Snippets::save(), like any new snippet.
 */
final class Transfer {

	const FORMAT  = 'hooksmith-snippets';
	const VERSION = 2;

	/**
	 * Export versions an import accepts. Version 1 files have no conditions.
	 */
	const READS = array( 1, 2 );

	/**
	 * Largest export, and largest import file the browser accepts: 10 MB.
	 */
	const MAX_FILE_BYTES = 10485760;

	/**
	 * Most snippets in one import file and one import request.
	 */
	const MAX_SNIPPETS = 200;

	/**
	 * Largest import request body, whatever post_max_size allows: 8 MB.
	 */
	const REQUEST_CAP = 8388608;

	/**
	 * Most ids in one export.
	 */
	const MAX_IDS = 500;

	/**
	 * Largest import request body: the smaller of 8 MB and 80% of post_max_size (0 means no PHP limit).
	 *
	 * @param string|null $post_max_size A post_max_size value; null reads the PHP setting.
	 */
	public static function import_request_max( ?string $post_max_size = null ): int {
		$bytes = (int) wp_convert_hr_to_bytes( null === $post_max_size ? (string) ini_get( 'post_max_size' ) : $post_max_size );
		return $bytes > 0 ? (int) min( self::REQUEST_CAP, (int) floor( $bytes * 0.8 ) ) : self::REQUEST_CAP;
	}

	/**
	 * Export route args.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function export_args(): array {
		return array(
			'ids' => array(
				'type'     => 'string',
				'required' => true,
				'pattern'  => '^\d+(,\d+)*$',
			),
		);
	}

	/**
	 * GET /snippets/export?ids=1,2,3.
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function export( \WP_REST_Request $request ) {
		$ids = array_values( array_unique( array_map( 'intval', explode( ',', (string) $request['ids'] ) ) ) );
		if ( count( $ids ) > self::MAX_IDS ) {
			return new \WP_Error(
				'hksm_bad_ids',
				/* translators: %d: maximum number of snippets. */
				sprintf( __( 'Export at most %d snippets at a time.', 'hooksmith' ), self::MAX_IDS ),
				array( 'status' => 400 )
			);
		}

		// Measure before loading any code, so an oversized export never fills PHP's memory.
		if ( Store::code_bytes( $ids ) > self::MAX_FILE_BYTES ) {
			return self::too_large();
		}
		$document = self::document( Store::get_many( $ids ) );
		if ( strlen( (string) wp_json_encode( $document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) > self::MAX_FILE_BYTES ) {
			return self::too_large();
		}
		return new \WP_REST_Response( $document );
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
					return $out;
				},
				$rows
			),
		);
	}

	/**
	 * POST /snippets/import: one batch of the snippets chosen in the browser's preview.
	 *
	 * @param \WP_REST_Request<array<string,mixed>> $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function import( \WP_REST_Request $request ) {
		if ( strlen( $request->get_body() ) > self::import_request_max() ) {
			return new \WP_Error(
				'hksm_import_too_large',
				__( 'This import request is larger than the server accepts. Import fewer snippets at a time.', 'hooksmith' ),
				array( 'status' => 413 )
			);
		}

		$body = $request->get_json_params();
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

		$created = array();
		$failed  = array();
		foreach ( array_values( $body['snippets'] ) as $index => $item ) {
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
				$created[] = $entry;
			}
		}

		Store::rebuild_manifest();
		return new \WP_REST_Response(
			array(
				'created' => $created,
				'failed'  => $failed,
			)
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
		$folder = Folders::id_for_name( (string) ( $params['folder'] ?? '' ) );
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
