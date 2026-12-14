<?php
/**
 * What the admin screens do: check capability and nonce, call the engine, say where to go next.
 *
 * @package Hooksmith
 */

namespace Hooksmith;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles every link and form of the admin screens, before any output.
 */
final class Actions {

	/**
	 * Row actions on the list, in the URL's `action`, with `id`.
	 */
	const ROW = array( 'activate', 'deactivate', 'duplicate', 'export', 'clear_error', 'delete' );

	/**
	 * Bulk actions on the list => the Bulk action that does it ('' for export).
	 */
	const BULK = array(
		'activate'   => 'enable',
		'deactivate' => 'disable',
		'move'       => 'move',
		'add_tag'    => 'add_tag',
		'remove_tag' => 'remove_tag',
		'export'     => '',
		'delete'     => 'delete',
	);

	/**
	 * URL args that keep the list as the user filtered it.
	 */
	const LIST_ARGS = array( 's', 'status', 'type', 'folder', 'tag', 'orderby', 'order', 'paged' );

	/**
	 * URL of one of the plugin's pages.
	 *
	 * @param string                   $page Page slug.
	 * @param array<string,int|string> $args Query args.
	 */
	public static function url( string $page = Admin::SLUG, array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => $page ), array_map( 'rawurlencode', array_map( 'strval', $args ) ) ), admin_url( 'admin.php' ) );
	}

	/**
	 * Keep a message for the next screen this user sees.
	 *
	 * @param string $type    success, warning or error.
	 * @param string $message Plain text.
	 */
	public static function flash( string $type, string $message ): void {
		$key      = 'hksm_flash_' . get_current_user_id();
		$messages = (array) get_transient( $key );
		$messages = array_filter( $messages );

		$messages[] = array(
			'type'    => $type,
			'message' => $message,
		);
		set_transient( $key, $messages, MINUTE_IN_SECONDS );
	}

	/**
	 * The kept messages, removing them.
	 *
	 * @return array<int,array{type:string,message:string}>
	 */
	public static function take_flashes(): array {
		$key      = 'hksm_flash_' . get_current_user_id();
		$messages = get_transient( $key );
		if ( ! is_array( $messages ) ) {
			return array();
		}
		delete_transient( $key );
		return array_values( $messages );
	}

	/**
	 * Handle a request to one of the plugin's pages. Inputs are unslashed.
	 *
	 * @param string              $page   Page slug.
	 * @param array<string,mixed> $get    Query args.
	 * @param array<string,mixed> $post   Form fields.
	 * @param array<string,mixed> $files  Uploaded files.
	 * @param string              $method Request method.
	 * @return string|array<string,mixed>|null A URL to redirect to, a download or a refused form, or null to show
	 *                                         the page.
	 */
	public static function handle( string $page, array $get, array $post, array $files = array(), string $method = 'GET' ) {
		if ( ! in_array( $page, Runner::OWN_PAGES, true ) ) {
			return null;
		}
		$id = Admin::SLUG === $page ? (int) ( $get['id'] ?? 0 ) : 0;
		if ( 'POST' !== $method ) {
			return Admin::SLUG === $page ? self::list_action( $get ) : null;
		}
		if ( ! $post && ! $files ) {
			// PHP drops a body larger than post_max_size without saying so.
			self::flash( 'error', __( 'The form was larger than the server accepts, so nothing was saved.', 'hooksmith' ) );
			return self::url( $page, $id ? array( 'id' => $id ) : array() );
		}
		if ( 'hooksmith-import' === $page ) {
			$step = (string) ( $post['hksm_import'] ?? '' );
			if ( 'upload' === $step ) {
				return self::upload( $post, $files );
			}
			return 'confirm' === $step ? self::import( $post ) : null;
		}
		if ( 'hooksmith-folders' === $page ) {
			return isset( $post['hksm_folder'] ) ? self::folder( $post ) : null;
		}
		if ( isset( $post['hksm_save'] ) ) {
			return self::save( $id, $post );
		}
		return isset( $post['hksm_regenerate'] ) ? self::regenerate_key( $post ) : null;
	}

	/**
	 * Read an uploaded export file and hold it for the preview.
	 *
	 * @param array<string,mixed> $post  Form fields.
	 * @param array<string,mixed> $files Uploaded files.
	 */
	private static function upload( array $post, array $files ): string {
		self::check( 'hksm_import', $post );
		$items = self::uploaded_items( (array) ( $files['file'] ?? array() ) );
		if ( is_wp_error( $items ) ) {
			self::flash( 'error', $items->get_error_message() );
			return self::url( 'hooksmith-import' );
		}

		// An option, not a transient: an object cache may drop a large transient without saying so.
		delete_option( Screens::held_option() );
		$held = array(
			'time'  => time(),
			'items' => $items,
		);
		if ( ! add_option( Screens::held_option(), $held, '', false ) ) {
			self::flash( 'error', __( "The file couldn't be held for the preview. Try a smaller file.", 'hooksmith' ) );
			return self::url( 'hooksmith-import' );
		}
		return self::url( 'hooksmith-import', array( 'step' => 'preview' ) );
	}

	/**
	 * The snippet entries of one uploaded file.
	 *
	 * @param array<string,mixed> $file One $_FILES entry. PHP sets tmp_name; a request cannot.
	 * @return array<int,mixed>|\WP_Error
	 */
	private static function uploaded_items( array $file ) {
		$error = (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE );
		$path  = (string) ( $file['tmp_name'] ?? '' );
		/* translators: %s: file size. */
		$too_large = sprintf( __( 'The file is larger than %s.', 'hooksmith' ), size_format( Transfer::max_file_bytes() ) );

		if ( UPLOAD_ERR_NO_FILE === $error ) {
			return new \WP_Error( 'hksm_no_file', __( 'Choose a file to upload.', 'hooksmith' ) );
		}
		if ( UPLOAD_ERR_INI_SIZE === $error || UPLOAD_ERR_FORM_SIZE === $error ) {
			return new \WP_Error( 'hksm_import_too_large', $too_large );
		}
		if ( UPLOAD_ERR_OK !== $error || ! is_readable( $path ) ) {
			return new \WP_Error( 'hksm_upload_failed', __( 'The upload failed. Try again.', 'hooksmith' ) );
		}
		if ( filesize( $path ) > Transfer::max_file_bytes() ) {
			return new \WP_Error( 'hksm_import_too_large', $too_large );
		}
		$items = Transfer::parse( (string) file_get_contents( $path ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local temporary file.
		if ( is_array( $items ) && ! $items ) {
			return new \WP_Error( 'hksm_import_empty', __( 'The file has no snippets.', 'hooksmith' ) );
		}
		return $items;
	}

	/**
	 * Import the ticked entries of the held file.
	 *
	 * @param array<string,mixed> $post Form fields.
	 */
	private static function import( array $post ): string {
		self::check( 'hksm_import_confirm', $post );
		$items = Screens::held();
		$pick  = array_map( 'intval', (array) ( $post['pick'] ?? array() ) );
		if ( null !== $items && ! array_intersect_key( $items, array_flip( $pick ) ) ) {
			self::flash( 'error', __( 'Tick at least one snippet.', 'hooksmith' ) );
			return self::url( 'hooksmith-import', array( 'step' => 'preview' ) );
		}
		// Deleting first means a second click finds nothing and imports nothing.
		if ( null === $items || ! delete_option( Screens::held_option() ) ) {
			self::flash( 'error', __( 'The uploaded file is no longer held. Upload it again.', 'hooksmith' ) );
			return self::url( 'hooksmith-import' );
		}

		$items  = array_intersect_key( $items, array_flip( $pick ) );
		$result = Transfer::import( $items );

		$result['titles'] = array_map( static fn( $item ): string => Screens::item_text( $item, 'title' ), $items );
		set_transient( Screens::result_key(), $result, 10 * MINUTE_IN_SECONDS );
		return self::url( 'hooksmith-import', array( 'step' => 'done' ) );
	}

	/**
	 * Create, rename or delete a folder.
	 *
	 * @param array<string,mixed> $post Form fields.
	 */
	private static function folder( array $post ): string {
		self::check( 'hksm_folders', $post );
		$do   = sanitize_key( $post['hksm_folder'] );
		$id   = (int) ( $post['folder_id'] ?? 0 );
		$name = (string) ( $post['name'] ?? '' );

		if ( 'create' === $do ) {
			$result  = Folders::create( $name );
			$message = __( 'Folder added.', 'hooksmith' );
		} elseif ( 'rename' === $do ) {
			$result  = Folders::rename( $id, $name );
			$message = __( 'Folder renamed.', 'hooksmith' );
		} elseif ( 'delete' === $do ) {
			$result  = Folders::delete( $id );
			$message = __( 'Folder deleted.', 'hooksmith' );
		} else {
			return self::url( 'hooksmith-folders' );
		}

		if ( is_wp_error( $result ) ) {
			self::flash( 'error', $result->get_error_message() );
		} else {
			self::flash( 'success', $message );
		}
		return self::url( 'hooksmith-folders' );
	}

	/**
	 * Save the add/edit form.
	 *
	 * @param int                 $id   Snippet id, 0 for a new one.
	 * @param array<string,mixed> $post Form fields.
	 * @return string|array<string,mixed> Where to go, or the refusal with what was typed.
	 */
	private static function save( int $id, array $post ) {
		self::check( 'hksm_save_' . $id, $post );
		$input = Form::input( $post );
		$row   = $id ? Snippets::update( $id, $input ) : Snippets::create( $input );
		if ( is_wp_error( $row ) ) {
			return array(
				'error' => $row,
				'input' => $input,
			);
		}

		$notices = (array) ( $row['notices'] ?? array() );
		$text    = array( __( 'Snippet saved.', 'hooksmith' ) );
		if ( in_array( 'wrapper_removed', $notices, true ) ) {
			$text[] = 'js' === $row['type']
				? __( 'Removed the outer <script> tags. Hooksmith adds them when it prints the JS.', 'hooksmith' )
				: __( 'Removed the outer <style> tags. Hooksmith adds them when it prints the CSS.', 'hooksmith' );
		}
		if ( in_array( 'placements_merged', $notices, true ) ) {
			$text[] = __( 'Removed a duplicate placement.', 'hooksmith' );
		}
		self::flash( 'success', implode( ' ', $text ) );
		if ( in_array( 'history_failed', $notices, true ) ) {
			self::flash( 'warning', __( "The snippet was saved, but this version couldn't be added to its history.", 'hooksmith' ) );
		}
		$args = array(
			'id'         => $row['id'],
			'hksm_saved' => 1,
		);
		if ( ! $id ) {
			// Tells the script the Add New draft is no longer needed.
			$args['hksm_created'] = 1;
		}
		return self::url( Admin::SLUG, $args );
	}

	/**
	 * Stop unless the user may manage snippets and sent the right nonce.
	 *
	 * @param string              $action  Nonce action.
	 * @param array<string,mixed> $request Fields holding `_wpnonce`.
	 */
	private static function check( string $action, array $request ): void {
		if ( ! current_user_can( capability() ) || ! wp_verify_nonce( (string) ( $request['_wpnonce'] ?? '' ), $action ) ) {
			wp_die( esc_html__( 'You are not allowed to do that. Reload the page and try again.', 'hooksmith' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * A new Safe Mode key.
	 *
	 * @param array<string,mixed> $post Form fields.
	 */
	private static function regenerate_key( array $post ): string {
		self::check( 'hksm_regenerate_key', $post );
		update_option( 'hksm_safe_mode_key', wp_generate_password( 32, false ), false );
		self::flash( 'success', __( 'New Safe Mode link created. The old one no longer works.', 'hooksmith' ) );
		return self::url();
	}

	/**
	 * A row action, a bulk action or the filter form of the list.
	 *
	 * @param array<string,mixed> $get Query args.
	 * @return string|array<string,mixed>|null
	 */
	private static function list_action( array $get ) {
		$action = (string) ( $get['action'] ?? '' );
		if ( '' === $action || '-1' === $action ) {
			$action = (string) ( $get['action2'] ?? '' );
		}
		$filtered = isset( $get['filter_action'] );
		$keep     = array_filter(
			array_intersect_key( $get, array_flip( self::LIST_ARGS ) ),
			static fn( $value ): bool => is_string( $value ) && '' !== $value
		);
		$back     = self::url( Admin::SLUG, $keep );

		if ( ! $filtered && isset( $get['id'] ) && ! isset( $get['snippet'] ) && in_array( $action, self::ROW, true ) ) {
			$id = (int) $get['id'];
			self::check( 'hksm_row_' . $id, $get );
			if ( 'clear_error' === $action && 'edit' === ( $get['hksm_back'] ?? '' ) ) {
				$back = self::url( Admin::SLUG, array( 'id' => $id ) ); // Asked for on the edit screen: stay there.
			}
			return self::row( $action, $id, $back );
		}
		// The list form always carries the referer; filtering and searching submit it without a bulk action.
		if ( ! isset( $get['_wp_http_referer'] ) && ! isset( $get['snippet'] ) ) {
			return null;
		}
		if ( $filtered || ! isset( self::BULK[ $action ] ) ) {
			return $back;
		}
		self::check( 'bulk-snippets', $get );
		return self::bulk( $action, array_map( 'intval', (array) ( $get['snippet'] ?? array() ) ), $get, $back );
	}

	/**
	 * One action on one snippet.
	 *
	 * @param string $action One of ROW.
	 * @param int    $id     Snippet id.
	 * @param string $back   URL of the list.
	 * @return string|array<string,mixed>
	 */
	private static function row( string $action, int $id, string $back ) {
		$row = Store::get( $id );
		if ( ! $row ) {
			self::flash( 'error', __( 'That snippet no longer exists.', 'hooksmith' ) );
			return $back;
		}
		$title = self::title( $row );

		switch ( $action ) {
			case 'export':
				return self::export( array( $id ), $back );

			case 'duplicate':
				$copy = Snippets::duplicate( $id );
				if ( is_wp_error( $copy ) ) {
					self::flash( 'error', $copy->get_error_message() );
					return $back;
				}
				self::flash( 'success', __( 'Snippet duplicated. The copy is switched off.', 'hooksmith' ) );
				return self::url( Admin::SLUG, array( 'id' => $copy['id'] ) );

			case 'delete':
				$result = Snippets::delete( $id );
				/* translators: %s: snippet title. */
				$done = sprintf( __( 'Deleted "%s".', 'hooksmith' ), $title );
				break;

			case 'clear_error':
				$result = Snippets::update( $id, array( 'clear_error' => true ) );
				/* translators: %s: snippet title. */
				$done = sprintf( __( 'Cleared the error of "%s".', 'hooksmith' ), $title );
				break;

			default: // activate, deactivate.
				$result = Snippets::update( $id, array( 'enabled' => 'activate' === $action ) );
				$done   = sprintf(
					/* translators: %s: snippet title. */
					'activate' === $action ? __( '"%s" activated.', 'hooksmith' ) : __( '"%s" deactivated.', 'hooksmith' ),
					$title
				);
		}

		if ( is_wp_error( $result ) ) {
			self::flash( 'error', $title . ': ' . $result->get_error_message() );
		} else {
			self::flash( 'success', $done );
		}
		return $back;
	}

	/**
	 * One action on the ticked snippets.
	 *
	 * @param string              $action Key of BULK.
	 * @param int[]               $ids    Snippet ids.
	 * @param array<string,mixed> $get    Query args.
	 * @param string              $back   URL of the list.
	 * @return string|array<string,mixed>
	 */
	private static function bulk( string $action, array $ids, array $get, string $back ) {
		if ( ! $ids ) {
			self::flash( 'error', __( 'Tick at least one snippet.', 'hooksmith' ) );
			return $back;
		}
		if ( 'export' === $action ) {
			return self::export( $ids, $back );
		}

		// Names are read first: a deleted snippet has none afterwards.
		$titles = array();
		foreach ( Store::get_many( $ids ) as $row ) {
			$titles[ (int) $row['id'] ] = self::title( $row );
		}

		$folder = isset( $get['bulk_folder'] ) && '' !== $get['bulk_folder'] ? (int) $get['bulk_folder'] : -1;
		$result = Bulk::run( self::BULK[ $action ], $ids, $folder, (string) ( $get['bulk_tag'] ?? '' ) );
		if ( is_wp_error( $result ) ) {
			self::flash( 'error', $result->get_error_message() );
			return $back;
		}

		if ( $result['done'] ) {
			$count = count( $result['done'] );
			$text  = array(
				/* translators: %d: number of snippets. */
				'activate'   => _n( 'Activated %d snippet.', 'Activated %d snippets.', $count, 'hooksmith' ),
				/* translators: %d: number of snippets. */
				'deactivate' => _n( 'Deactivated %d snippet.', 'Deactivated %d snippets.', $count, 'hooksmith' ),
				/* translators: %d: number of snippets. */
				'move'       => _n( 'Moved %d snippet.', 'Moved %d snippets.', $count, 'hooksmith' ),
				/* translators: %d: number of snippets. */
				'add_tag'    => _n( 'Tagged %d snippet.', 'Tagged %d snippets.', $count, 'hooksmith' ),
				/* translators: %d: number of snippets. */
				'remove_tag' => _n( 'Removed the tag from %d snippet.', 'Removed the tag from %d snippets.', $count, 'hooksmith' ),
				/* translators: %d: number of snippets. */
				'delete'     => _n( 'Deleted %d snippet.', 'Deleted %d snippets.', $count, 'hooksmith' ),
			);
			self::flash( 'success', sprintf( $text[ $action ], $count ) );
		}
		foreach ( $result['failed'] as $failed ) {
			self::flash( 'error', ( $titles[ $failed['id'] ] ?? '#' . $failed['id'] ) . ': ' . $failed['message'] );
		}
		return $back;
	}

	/**
	 * The export file of some snippets.
	 *
	 * @param int[]  $ids  Snippet ids.
	 * @param string $back URL of the list.
	 * @return string|array<string,mixed>
	 */
	private static function export( array $ids, string $back ) {
		$document = Transfer::export_document( $ids );
		if ( is_wp_error( $document ) ) {
			self::flash( 'error', $document->get_error_message() );
			return $back;
		}
		if ( ! $document['snippets'] ) {
			self::flash( 'error', __( 'Those snippets no longer exist.', 'hooksmith' ) );
			return $back;
		}
		return array(
			'download' => 'hooksmith-' . wp_parse_url( home_url(), PHP_URL_HOST ) . '-' . wp_date( 'Y-m-d' ) . '.json',
			'body'     => Transfer::encode( $document ),
		);
	}

	/**
	 * A snippet's title for messages.
	 *
	 * @param array<string,mixed> $row Store row.
	 */
	private static function title( array $row ): string {
		return '' === (string) $row['title'] ? __( '(untitled)', 'hooksmith' ) : (string) $row['title'];
	}
}
