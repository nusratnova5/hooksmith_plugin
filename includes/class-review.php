<?php
/**
 * Review notes: what an existing snippet should be checked for after the format-2 upgrade.
 *
 * @package Hooksmith
 */

namespace Hooksmith;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Notes live in one option, id => reason codes, built once when a site upgrades from compiled format '1'. The
 * editor shows the text for each code. Only admin requests read it.
 */
final class Review {

	const OPTION = 'hksm_review';

	/**
	 * Reasons that apply to one stored snippet, in display order.
	 *
	 * @param array<string,mixed> $row Store row.
	 * @return string[]
	 */
	public static function reasons( array $row ): array {
		$type       = (string) $row['type'];
		$code       = (string) $row['code'];
		$placements = array_values( (array) $row['placements'] );
		$hooks      = array_column( $placements, 'hook' );
		$reasons    = array();

		if ( null !== Snippets::refused_output_hook( $type, $placements ) ) {
			$reasons[] = 'output_hook';
		}
		// Only a wrapper a save would remove: one with attributes is refused on save, and that error explains it.
		$unwrapped = Snippets::strip_wrapper( $type, $code );
		if ( is_array( $unwrapped ) && $unwrapped['stripped'] ) {
			$reasons[] = 'wrapper';
		}
		if ( Snippets::merge_placements( $placements )[1] ) {
			$reasons[] = 'duplicate';
		}
		if ( 'php' === $type && array_diff( $hooks, array( '@root' ) ) && Compiler::returns_value( $code ) ) {
			$reasons[] = 'returns_value';
		}
		if ( 'php' === $type && in_array( '@root', $hooks, true ) ) {
			$reasons[] = 'root_earlier';
		}
		if ( Conditions::missing_count( (array) ( $row['conditions'] ?? array() ) )[0] > 0 ) {
			$reasons[] = 'pages_missing';
		}
		return $reasons;
	}

	/**
	 * Build the notes for every snippet on the current site.
	 */
	public static function build(): void {
		$notes = array();
		$ids   = array_map( 'intval', array_column( Store::all(), 'id' ) );
		foreach ( $ids ? Store::get_many( $ids ) : array() as $row ) { // Full rows: the list columns leave out the code.
			$reasons = self::reasons( $row );
			if ( $reasons ) {
				$notes[ (int) $row['id'] ] = $reasons;
			}
		}
		self::write( $notes );
	}

	/**
	 * Stored notes for one snippet.
	 *
	 * @param int $id Snippet id.
	 * @return string[]
	 */
	public static function get( int $id ): array {
		return array_values( (array) ( self::all()[ $id ] ?? array() ) );
	}

	/**
	 * After a save that sent code, type or placements: the snippet counts as reviewed. Only output_hook can
	 * still apply, on a snippet saved while off.
	 *
	 * @param array<string,mixed> $row Saved row.
	 */
	public static function after_save( array $row ): void {
		$id    = (int) $row['id'];
		$notes = self::all();
		$keep  = null !== Snippets::refused_output_hook( (string) $row['type'], array_values( (array) $row['placements'] ) ) ? array( 'output_hook' ) : array();
		if ( Conditions::missing_count( (array) ( $row['conditions'] ?? array() ) )[0] > 0 ) {
			$keep[] = 'pages_missing';
		}
		if ( ( $notes[ $id ] ?? array() ) === $keep ) {
			return;
		}
		if ( $keep ) {
			$notes[ $id ] = $keep;
		} else {
			unset( $notes[ $id ] );
		}
		self::write( $notes );
	}

	/**
	 * Drop a deleted snippet's notes.
	 *
	 * @param int $id Snippet id.
	 */
	public static function forget( int $id ): void {
		$notes = self::all();
		if ( isset( $notes[ $id ] ) ) {
			unset( $notes[ $id ] );
			self::write( $notes );
		}
	}

	/**
	 * All notes.
	 *
	 * @return array<int,string[]>
	 */
	private static function all(): array {
		return (array) get_option( self::OPTION, array() );
	}

	/**
	 * Store the notes, or delete the option when there are none.
	 *
	 * @param array<int,string[]> $notes Notes.
	 */
	private static function write( array $notes ): void {
		if ( $notes ) {
			update_option( self::OPTION, $notes, false );
		} else {
			delete_option( self::OPTION );
		}
	}
}
