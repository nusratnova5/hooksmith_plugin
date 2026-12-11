<?php
/**
 * Base test case: fresh site setup and an empty temp uploads dir per test.
 *
 * @package Hooksmith
 */

use Hooksmith\Compiler;
use Hooksmith\Store;

abstract class HKSM_TestCase extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		self::empty_dir( HKSM_TESTS_UPLOADS );
		\Hooksmith\setup_site();
		if ( class_exists( '\Hooksmith\Runner' ) ) {
			\Hooksmith\Runner::reset();
		}
	}

	protected static function empty_dir( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		@chmod( $dir, 0755 );
		$items = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $items as $item ) {
			if ( $item->isDir() ) {
				@chmod( $item->getPathname(), 0755 );
				rmdir( $item->getPathname() );
			} else {
				unlink( $item->getPathname() );
			}
		}
	}

	/**
	 * Insert, compile and enable a snippet the way a save does.
	 */
	protected function make_snippet( array $o = array() ): int {
		$o  = array_merge(
			array(
				'title'      => 'Snippet',
				'type'       => 'php',
				'code'       => '',
				'enabled'    => true,
				'placements' => null,
			),
			$o
		);
		if ( null === $o['placements'] ) {
			$o['placements'] = array(
				array(
					'hook'      => 'php' === $o['type'] ? 'plugins_loaded' : 'wp_head',
					'priority'  => 10,
					'shortcode' => '',
				),
			);
		}
		$id = Store::insert( $o );
		$this->assertGreaterThan( 0, $id );
		$compiled = Compiler::compile( $id, $o['type'], $o['code'] );
		$this->assertIsArray( $compiled, is_wp_error( $compiled ) ? $compiled->get_error_message() : '' );
		Store::update( $id, array( 'file_hash' => $compiled['hash'] ) );
		Store::rebuild_manifest();
		return $id;
	}

	/**
	 * Send a request to a hooksmith/v1 route.
	 */
	protected function rest( string $method, string $route, array $body = array(), array $query = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/hooksmith/v1' . $route );
		if ( $query ) {
			$request->set_query_params( $query );
		}
		if ( $body ) {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( wp_json_encode( $body ) );
		}
		return rest_do_request( $request );
	}

	/**
	 * Log in as a new administrator (super admin on multisite).
	 */
	protected function login_admin(): int {
		$id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $id );
		}
		wp_set_current_user( $id );
		return $id;
	}

	/**
	 * Log in as a user who must be refused: an editor, or a plain administrator on multisite.
	 */
	protected function login_refused(): int {
		$id = self::factory()->user->create( array( 'role' => is_multisite() ? 'administrator' : 'editor' ) );
		wp_set_current_user( $id );
		return $id;
	}

	protected function snippet_path( int $id ): string {
		$row = Store::get( $id );
		return Compiler::path( Compiler::filename( $id, $row['file_hash'] ) );
	}

	protected function skip_if_root(): void {
		if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
			$this->markTestSkipped( 'Permissions are not enforced for root.' );
		}
	}
}
