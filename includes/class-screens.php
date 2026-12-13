<?php
/**
 * The Folders screen.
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
}
