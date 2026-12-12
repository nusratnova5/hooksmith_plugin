<?php
/**
 * Base test case: fresh site setup and an empty temp uploads dir per test.
 *
 * @package Hooksmith
 */

use Hooksmith\Compiler;
use Hooksmith\Store;

abstract class HKSM_TestCase extends WP_UnitTestCase {

	/**
	 * Shortcodes before the test: shortcodes a test's snippets register must not leak into later tests.
	 *
	 * @var array<string,callable>
	 */
	private $shortcodes = array();

	public function set_up() {
		parent::set_up();
		$this->shortcodes = $GLOBALS['shortcode_tags'];
		self::empty_dir( HKSM_TESTS_UPLOADS );
		\Hooksmith\setup_site();
		if ( class_exists( '\Hooksmith\Runner' ) ) {
			\Hooksmith\Runner::reset();
		}
	}

	public function tear_down() {
		$GLOBALS['shortcode_tags'] = $this->shortcodes;
		if ( $this->history_breaker ) {
			remove_filter( 'query', $this->history_breaker );
			$this->history_breaker = null;
		}
		parent::tear_down();
	}

	/**
	 * Filter installed by break_history(), removed in tear_down().
	 *
	 * @var callable|null
	 */
	private $history_breaker = null;

	/**
	 * Whether a table exists. SHOW TABLES can't be used: the test library makes tables temporary.
	 */
	protected function has_table( string $table ): bool {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		$exists     = (bool) $wpdb->get_results( $wpdb->prepare( 'DESCRIBE %i', $table ) );
		$wpdb->suppress_errors( $suppressed );
		return $exists;
	}

	/**
	 * Raw revision rows of a snippet, newest first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	protected function revision_rows( int $snippet_id ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE snippet_id = %d ORDER BY id DESC', \Hooksmith\Revisions::table(), $snippet_id ), ARRAY_A );
	}

	/**
	 * Make queries on the revisions table fail in the database itself, by pointing them at a table that doesn't
	 * exist. $what: 'all', 'insert', 'first_insert' (only the next INSERT) or 'delete'.
	 */
	protected function break_history( string $what ): void {
		$table = \Hooksmith\Revisions::table();
		$done  = false;

		$this->history_breaker = static function ( $query ) use ( $table, $what, &$done ) {
			if ( ! is_string( $query ) || false === strpos( $query, $table ) ) {
				return $query;
			}
			$verb = strtoupper( strtok( ltrim( $query ), " \n\t" ) );
			$hit  = 'all' === $what
				|| ( 'insert' === $what && 'INSERT' === $verb )
				|| ( 'delete' === $what && 'DELETE' === $verb )
				|| ( 'first_insert' === $what && 'INSERT' === $verb && ! $done );
			if ( ! $hit ) {
				return $query;
			}
			if ( 'first_insert' === $what ) {
				$done = true;
			}
			return str_replace( $table, $table . '_broken', $query );
		};
		add_filter( 'query', $this->history_breaker );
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
	 * A site as Phase 2a left it: compiled format '1' and the nine rows of test plan U. Returns ids by key.
	 *
	 * @return array<string,int>
	 */
	protected function make_2a_fixture(): array {
		$at   = static fn( string $hook, int $priority = 10, string $shortcode = '' ): array => array(
			'hook'      => $hook,
			'priority'  => $priority,
			'shortcode' => $shortcode,
		);
		$rows = array(
			'css_init'     => array( 'css', 'body{color:red}', array( $at( 'init' ) ), true ),
			'wrapped'      => array( 'css', '<style>a{}</style>', array( $at( 'wp_head' ) ), true ),
			'js_twice'     => array( 'js', 'x();', array( $at( 'wp_footer' ), $at( 'wp_footer' ) ), true ),
			'return_false' => array( 'php', "\$GLOBALS['hksm_u_ran'][] = 'return_false';\nreturn false;", array( $at( 'the_content' ) ), true ),
			'sc_return'    => array( 'php', "\$out = 'sc-out';\nreturn \$out;", array( $at( '@shortcode', 10, 'hksm_u_sc' ) ), true ),
			'php_init'     => array( 'php', "\$GLOBALS['hksm_u_ran'][] = 'php_init';", array( $at( 'init' ) ), true ),
			'root'         => array( 'php', "\$GLOBALS['hksm_u_ran'][] = 'root';", array( $at( '@root' ) ), true ),
			'gallery'      => array( 'html', '<b>g</b>', array( $at( '@shortcode', 10, 'gallery' ) ), true ),
			'css_init_off' => array( 'css', 'body{color:blue}', array( $at( 'init' ) ), false ),
		);
		// Format 1 had no shortcode variables on the opening line.
		$format2 = " if ( \\Hooksmith\\Runner::in_shortcode() ) { [ \$atts, \$content, \$tag ] = \$args + array( '', null, '' ); }";
		$ids     = array();
		foreach ( $rows as $key => list( $type, $code, $placements, $enabled ) ) {
			$id      = Store::insert(
				array(
					'title'      => $key,
					'type'       => $type,
					'code'       => $code,
					'placements' => $placements,
					'enabled'    => $enabled,
				)
			);
			$content = str_replace( $format2, '', (string) Compiler::build( $type, $code ) );
			$hash    = hash( 'sha256', $content );
			file_put_contents( Compiler::path( Compiler::filename( $id, $hash ) ), $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			Store::update( $id, array( 'file_hash' => $hash ) );
			$ids[ $key ] = $id;
		}
		Store::rebuild_manifest();
		update_option( 'hksm_compiler_version', '1', true );
		delete_option( 'hksm_review' );
		return $ids;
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
