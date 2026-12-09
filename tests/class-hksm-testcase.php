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
