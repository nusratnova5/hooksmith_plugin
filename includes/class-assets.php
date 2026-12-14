<?php
/**
 * Public CSS and JS files, for snippets that load as a link instead of printing inline.
 *
 * @package Hooksmith
 */

namespace Hooksmith;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.WP.AlternativeFunctions -- Plain file functions on purpose, as in the compiler.

/**
 * Files live in their own public folder; the compiled snippets' folder stays closed to the web. A file name holds
 * the content hash, so a URL's content never changes and browsers can cache it.
 */
final class Assets {

	/**
	 * Versions kept per snippet, so page-cached HTML keeps its styles after an edit.
	 */
	const KEEP = 5;

	/**
	 * Only snippet assets can be requested, so no other file placed here (PHP included) can be reached or run.
	 */
	private const HTACCESS = <<<'RULES'
<IfModule mod_authz_core.c>
	Require all denied
	<FilesMatch "^[0-9]+-[a-f0-9]{12}\.(css|js)$">
		Require all granted
	</FilesMatch>
</IfModule>
<IfModule !mod_authz_core.c>
	Order deny,allow
	Deny from all
	<FilesMatch "^[0-9]+-[a-f0-9]{12}\.(css|js)$">
		Allow from all
	</FilesMatch>
</IfModule>

RULES;

	/**
	 * Folder for the current site (no trailing slash).
	 */
	public static function dir(): string {
		return wp_upload_dir( null, false )['basedir'] . '/hooksmith-assets';
	}

	/**
	 * File name of one version of a snippet's code.
	 *
	 * @param int    $id   Snippet id.
	 * @param string $type css|js.
	 * @param string $code The code.
	 */
	public static function filename( int $id, string $type, string $code ): string {
		return $id . '-' . substr( hash( 'sha256', $code ), 0, 12 ) . '.' . ( 'css' === $type ? 'css' : 'js' );
	}

	/**
	 * URL of the file holding exactly this code, writing it when it is missing or was changed.
	 *
	 * @param int    $id   Snippet id.
	 * @param string $type css|js.
	 * @param string $code The verified code.
	 * @return string|null Null when the file can't be written: print the code inline instead.
	 */
	public static function url( int $id, string $type, string $code ): ?string {
		$name = self::filename( $id, $type, $code );
		$path = self::dir() . '/' . $name;
		if ( ! is_file( $path ) || hash_file( 'sha256', $path ) !== hash( 'sha256', $code ) ) {
			if ( ! self::write( $path, $code ) ) {
				return null;
			}
			self::prune( $id );
		}
		return set_url_scheme( wp_upload_dir( null, false )['baseurl'] . '/hooksmith-assets/' . $name );
	}

	/**
	 * Mark a version that already has a file as the newest, when a save makes it current again.
	 *
	 * @param int    $id   Snippet id.
	 * @param string $type css|js.
	 * @param string $code The code.
	 */
	public static function touch( int $id, string $type, string $code ): void {
		$path = self::dir() . '/' . self::filename( $id, $type, $code );
		if ( is_file( $path ) && wp_is_writable( $path ) ) {
			touch( $path );
		}
	}

	/**
	 * Delete every file of a snippet.
	 *
	 * @param int $id Snippet id.
	 */
	public static function remove( int $id ): void {
		array_map( 'wp_delete_file', self::files( $id ) );
	}

	/**
	 * A snippet's files, in no particular order.
	 *
	 * @param int $id Snippet id.
	 * @return string[]
	 */
	private static function files( int $id ): array {
		return array_merge(
			(array) glob( self::dir() . "/{$id}-*.css" ),
			(array) glob( self::dir() . "/{$id}-*.js" )
		);
	}

	/**
	 * Keep the newest KEEP versions of a snippet.
	 *
	 * @param int $id Snippet id.
	 */
	private static function prune( int $id ): void {
		$times = array();
		clearstatcache();
		foreach ( self::files( $id ) as $file ) {
			$times[ $file ] = (int) filemtime( $file );
		}
		arsort( $times );
		array_map( 'wp_delete_file', array_keys( array_slice( $times, self::KEEP, null, true ) ) );
	}

	/**
	 * Create the folder and its guards. False when a guard can't be put in place: nothing is published then.
	 */
	private static function guard(): bool {
		$dir = self::dir();
		if ( ! wp_mkdir_p( $dir ) || ! wp_is_writable( $dir ) ) {
			return false;
		}
		foreach ( array(
			'.htaccess'  => self::HTACCESS,
			'index.html' => '',
		) as $name => $content ) {
			$path = "$dir/$name";
			if ( is_file( $path ) && file_get_contents( $path ) === $content ) {
				continue;
			}
			if ( ( file_exists( $path ) && ! wp_is_writable( $path ) ) || false === file_put_contents( $path, $content, LOCK_EX ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Write through a temporary file, so a half-written asset is never served.
	 *
	 * @param string $path    Final path.
	 * @param string $content Content.
	 */
	private static function write( string $path, string $content ): bool {
		if ( ! self::guard() ) {
			return false;
		}
		$tmp = $path . '.' . bin2hex( random_bytes( 6 ) ) . '.tmp';
		if ( strlen( $content ) !== file_put_contents( $tmp, $content ) || ! rename( $tmp, $path ) ) {
			wp_delete_file( $tmp );
			return false;
		}
		return true;
	}
}
