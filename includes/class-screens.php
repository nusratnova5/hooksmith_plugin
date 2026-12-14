<?php
/**
 * The Folders and Import screens.
 *
 * @package Hooksmith
 */

namespace Hooksmith;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Screens other than the list and the snippet form.
 */
final class Screens {

	/**
	 * Add on the left, the folders on the right.
	 */
	public static function folders(): void {
		$counts = array_count_values( array_map( 'intval', array_column( Store::all(), 'folder_id' ) ) );
		$url    = Actions::url( 'hooksmith-folders' );

		echo '<div class="hksm-columns"><div><h2>' . esc_html__( 'Add folder', 'hooksmith' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( $url ) . '">';
		wp_nonce_field( 'hksm_folders' );
		echo '<p><input type="text" name="name" class="widefat" maxlength="' . esc_attr( (string) Folders::MAX_NAME ) . '" required aria-label="' . esc_attr__( 'Folder name', 'hooksmith' ) . '"></p>';
		echo '<p><button type="submit" class="button button-primary" name="hksm_folder" value="create">' . esc_html__( 'Add folder', 'hooksmith' ) . '</button></p>';
		echo '</form></div>';

		echo '<div><table class="widefat striped"><thead><tr><th>' . esc_html__( 'Name', 'hooksmith' ) . '</th><th>' . esc_html__( 'Snippets', 'hooksmith' ) . '</th></tr></thead><tbody>';
		$folders = Folders::all();
		if ( ! $folders ) {
			echo '<tr><td colspan="2">' . esc_html__( 'No folders yet.', 'hooksmith' ) . '</td></tr>';
		}
		foreach ( $folders as $folder ) {
			$count = (int) ( $counts[ $folder['id'] ] ?? 0 );
			/* translators: %d: number of snippets. */
			$confirm = sprintf( _n( 'Delete this folder? Its %d snippet moves to "No folder".', 'Delete this folder? Its %d snippets move to "No folder".', $count, 'hooksmith' ), $count );
			$list    = Actions::url( Admin::SLUG, array( 'folder' => $folder['id'] ) );

			echo '<tr><td><form method="post" action="' . esc_url( $url ) . '">';
			wp_nonce_field( 'hksm_folders' );
			echo '<input type="hidden" name="folder_id" value="' . esc_attr( (string) $folder['id'] ) . '">';
			echo '<input type="text" name="name" value="' . esc_attr( $folder['name'] ) . '" maxlength="' . esc_attr( (string) Folders::MAX_NAME ) . '" required aria-label="' . esc_attr__( 'Folder name', 'hooksmith' ) . '"> ';
			echo '<button type="submit" class="button" name="hksm_folder" value="rename">' . esc_html__( 'Rename', 'hooksmith' ) . '</button> ';
			echo '<button type="submit" class="button-link button-link-delete hksm-confirm" name="hksm_folder" value="delete" formnovalidate data-confirm="' . esc_attr( $confirm ) . '">' . esc_html__( 'Delete', 'hooksmith' ) . '</button>';
			echo '</form></td><td><a href="' . esc_url( $list ) . '">' . esc_html( number_format_i18n( $count ) ) . '</a></td></tr>';
		}
		echo '</tbody></table></div></div>';
	}

	/**
	 * Upload form, preview of an uploaded file, or what was just imported.
	 */
	public static function import(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Which step to show.
		$step = isset( $_GET['step'] ) ? sanitize_key( $_GET['step'] ) : '';

		if ( 'preview' === $step ) {
			$items = self::held();
			if ( null !== $items ) {
				self::preview( $items );
				return;
			}
			wp_admin_notice( esc_html__( 'The uploaded file is no longer held. Upload it again.', 'hooksmith' ), array( 'type' => 'warning' ) );
		} elseif ( 'done' === $step ) {
			$result = get_transient( self::result_key() );
			if ( is_array( $result ) ) {
				self::import_result( $result );
				return;
			}
		}
		self::upload_form();
	}

	/**
	 * Name of the transient that holds what an import did, for the page that shows it.
	 */
	public static function result_key(): string {
		return 'hksm_import_result_' . get_current_user_id();
	}

	/**
	 * Name of the option that holds an uploaded file between preview and import.
	 */
	public static function held_option(): string {
		return 'hksm_import_' . get_current_user_id();
	}

	/**
	 * The held entries, or null when there are none or they are over an hour old.
	 *
	 * @return array<int,mixed>|null
	 */
	public static function held(): ?array {
		$held = get_option( self::held_option() );
		if ( ! is_array( $held ) || ! isset( $held['items'], $held['time'] ) || (int) $held['time'] < time() - HOUR_IN_SECONDS ) {
			delete_option( self::held_option() );
			return null;
		}
		return (array) $held['items'];
	}

	/**
	 * One text field of an entry from a file, which can hold anything.
	 *
	 * @param mixed  $item Entry.
	 * @param string $key  Field.
	 */
	public static function item_text( $item, string $key ): string {
		return is_array( $item ) && is_scalar( $item[ $key ] ?? null ) ? (string) $item[ $key ] : '';
	}

	/**
	 * Choose a file.
	 */
	private static function upload_form(): void {
		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: file size, 2: number of snippets. */
				__( 'Choose a Hooksmith export file, up to %1$s and %2$d snippets. Imported snippets are switched off.', 'hooksmith' ),
				size_format( Transfer::max_file_bytes() ),
				Transfer::MAX_SNIPPETS
			)
		) . '</p>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( Actions::url( 'hooksmith-import' ) ) . '">';
		wp_nonce_field( 'hksm_import' );
		echo '<input type="file" name="file" accept=".json,application/json" required aria-label="' . esc_attr__( 'Export file', 'hooksmith' ) . '"> ';
		echo '<button type="submit" class="button button-primary" name="hksm_import" value="upload">' . esc_html__( 'Upload', 'hooksmith' ) . '</button>';
		echo '</form>';
	}

	/**
	 * Tick the snippets to import.
	 *
	 * @param array<int,mixed> $items Entries.
	 */
	private static function preview( array $items ): void {
		$existing = array();
		foreach ( Store::all() as $row ) {
			$existing += array( self::title_key( (string) $row['title'] ) => $row );
		}

		echo '<p>' . esc_html__( 'Imported snippets are switched off.', 'hooksmith' ) . '</p>';
		echo '<form method="post" action="' . esc_url( Actions::url( 'hooksmith-import' ) ) . '">';
		wp_nonce_field( 'hksm_import_confirm' );
		echo '<table class="widefat striped"><thead><tr><th></th><th>' . esc_html__( 'Title', 'hooksmith' ) . '</th><th>' . esc_html__( 'Type', 'hooksmith' ) . '</th><th>' . esc_html__( 'Folder', 'hooksmith' ) . '</th></tr></thead><tbody>';
		foreach ( $items as $index => $item ) {
			$title = self::item_text( $item, 'title' );
			$same  = $existing[ self::title_key( $title ) ] ?? null;

			echo '<tr><td><input type="checkbox" name="pick[]" value="' . esc_attr( (string) $index ) . '" id="hksm-pick-' . esc_attr( (string) $index ) . '" checked></td>';
			echo '<td><label for="hksm-pick-' . esc_attr( (string) $index ) . '">' . esc_html( '' !== $title ? $title : __( '(untitled)', 'hooksmith' ) ) . '</label>';
			if ( $same && '' !== $title ) {
				$text = $same['enabled']
					/* translators: %d: snippet id. */
					? __( 'A snippet with this title already exists (#%d, on).', 'hooksmith' )
					/* translators: %d: snippet id. */
					: __( 'A snippet with this title already exists (#%d, off).', 'hooksmith' );
				echo '<p class="hksm-note">' . esc_html( sprintf( $text, $same['id'] ) ) . '</p>';
			}
			echo '</td><td>' . esc_html( strtoupper( self::item_text( $item, 'type' ) ) ) . '</td><td>' . esc_html( self::item_text( $item, 'folder' ) ) . '</td></tr>';
		}
		echo '</tbody></table><p><button type="submit" class="button button-primary" name="hksm_import" value="confirm">' . esc_html__( 'Import the ticked snippets', 'hooksmith' ) . '</button> ';
		echo '<a class="button" href="' . esc_url( Actions::url( 'hooksmith-import' ) ) . '">' . esc_html__( 'Cancel', 'hooksmith' ) . '</a></p></form>';
	}

	/**
	 * How two titles are compared.
	 *
	 * @param string $title Title.
	 */
	private static function title_key( string $title ): string {
		return mb_strtolower( sanitize_text_field( $title ) );
	}

	/**
	 * What was imported, and what was refused and why.
	 *
	 * @param array<string,mixed> $result From Transfer::import(), plus the titles by index.
	 */
	private static function import_result( array $result ): void {
		$created = $result['created'];
		$failed  = $result['failed'];
		$title   = static function ( int $index ) use ( $result ): string {
			$text = (string) ( $result['titles'][ $index ] ?? '' );
			return '' !== $text ? $text : __( '(untitled)', 'hooksmith' );
		};

		/* translators: 1: number imported, 2: number that failed. */
		echo '<p><strong>' . esc_html( sprintf( __( 'Imported: %1$d. Failed: %2$d.', 'hooksmith' ), count( $created ), count( $failed ) ) ) . '</strong></p>';
		$lost = count( array_filter( $created, static fn( array $c ): bool => ! empty( $c['history_failed'] ) ) );
		if ( $lost ) {
			/* translators: %d: number of imported snippets. */
			echo '<p class="hksm-note">' . esc_html( sprintf( _n( "Version history couldn't be saved for %d imported snippet.", "Version history couldn't be saved for %d imported snippets.", $lost, 'hooksmith' ), $lost ) ) . '</p>';
		}
		if ( $created ) {
			echo '<h2>' . esc_html__( 'Imported', 'hooksmith' ) . '</h2><ul>';
			foreach ( $created as $entry ) {
				echo '<li><a href="' . esc_url( Actions::url( Admin::SLUG, array( 'id' => $entry['id'] ) ) ) . '">' . esc_html( $title( (int) $entry['index'] ) ) . '</a>';
				if ( ! empty( $entry['has_php'] ) ) {
					echo ' <strong class="hksm-note">' . esc_html__( 'Contains PHP conditions. Read them before switching on.', 'hooksmith' ) . '</strong>';
				}
				echo '</li>';
			}
			echo '</ul>';
		}
		if ( $failed ) {
			echo '<h2>' . esc_html__( 'Failed', 'hooksmith' ) . '</h2><ul>';
			foreach ( $failed as $entry ) {
				/* translators: %d: line number. */
				$line = $entry['line'] ? ' ' . sprintf( __( '(line %d)', 'hooksmith' ), $entry['line'] ) : '';
				echo '<li><strong>' . esc_html( $title( (int) $entry['index'] ) ) . '</strong>: ' . esc_html( $entry['message'] . $line ) . '</li>';
			}
			echo '</ul>';
		}
		echo '<p><a class="button" href="' . esc_url( Actions::url() ) . '">' . esc_html__( 'Back to the snippets', 'hooksmith' ) . '</a></p>';
	}
}
