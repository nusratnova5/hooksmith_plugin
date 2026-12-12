<?php
/**
 * Lifecycle, uninstall and admin shell tests.
 *
 * @package Hooksmith
 */

use Hooksmith\Admin;
use Hooksmith\Compiler;
use Hooksmith\Store;

class Test_Lifecycle extends HKSM_TestCase {

	private static $admin;
	private static $editor;

	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ) {
		self::$admin  = $factory->user->create( array( 'role' => 'administrator' ) );
		self::$editor = $factory->user->create( array( 'role' => 'editor' ) );
		if ( is_multisite() ) {
			grant_super_admin( self::$admin );
		}
	}

	public function tear_down() {
		unset( $_GET['hksm_safe_mode'] );
		parent::tear_down();
	}

	private function table_exists(): bool {
		global $wpdb;
		$wpdb->suppress_errors( true );
		$exists = (bool) $wpdb->get_results( $wpdb->prepare( 'DESCRIBE %i', Store::table() ) );
		$wpdb->suppress_errors( false );
		return $exists;
	}

	private function drop_everything(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', Store::table() ) );
		foreach ( array( 'hksm_db_version', 'hksm_compiler_version', 'hksm_recompiling', 'hksm_manifest', 'hksm_safe_mode_key', 'hksm_restored' ) as $option ) {
			delete_option( $option );
		}
		self::empty_dir( HKSM_TESTS_UPLOADS );
	}

	private function notices(): string {
		ob_start();
		Admin::notices();
		return (string) ob_get_clean();
	}

	private function set_tokenizer( ?bool $value ): void {
		$prop = new ReflectionProperty( Compiler::class, 'tokenizer' );
		$prop->setValue( null, $value );
	}

	public function test_V01_header_minimums() {
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$data = get_plugin_data( HKSM_FILE, false, false );
		$this->assertSame( '8.3', $data['RequiresPHP'] );
		$this->assertSame( '6.6', $data['RequiresWP'] );
	}

	public function test_V02_activation_stops_on_missing_extension() {
		$this->expectException( WPDieException::class );
		$this->expectExceptionMessageMatches( '/hksm_fake_ext/' );
		\Hooksmith\check_extensions( array( 'tokenizer', 'hksm_fake_ext' ) );
	}

	public function test_V02b_present_extensions_pass() {
		\Hooksmith\check_extensions();
		$this->assertSame( array(), \Hooksmith\missing_extensions() );
		$this->assertSame( array( 'hksm_fake_ext' ), \Hooksmith\missing_extensions( array( 'tokenizer', 'hksm_fake_ext' ) ) );
	}

	public function test_V03_admin_notice_names_missing() {
		$this->assertStringContainsString( 'mbstring', Admin::extension_notice( array( 'mbstring' ) ) );
		$this->assertSame( '', Admin::extension_notice( array() ) );
		wp_set_current_user( self::$admin );
		$this->assertStringNotContainsString( 'PHP extensions', $this->notices() );
	}

	public function test_V06_recompile_without_tokenizer_keeps_old_file() {
		$id     = $this->make_snippet( array( 'code' => 'echo 1;' ) );
		$legacy = $this->make_legacy( $id, 'echo 1;' );
		update_option( 'hksm_compiler_version', '1' );
		$this->set_tokenizer( false );
		try {
			\Hooksmith\recompile_all();
		} finally {
			$this->set_tokenizer( null );
		}
		$this->assertSame( $legacy, Store::get( $id )['file_hash'] );
		$this->assertFileExists( $this->snippet_path( $id ) );
	}

	private function table_queries( callable $fn ): int {
		$count = 0;
		$watch = static function ( $query ) use ( &$count ) {
			if ( false !== strpos( (string) $query, Store::table() ) ) {
				++$count;
			}
			return $query;
		};
		add_filter( 'query', $watch );
		$fn();
		remove_filter( 'query', $watch );
		return $count;
	}

	private function manifest_err( int $id ): ?string {
		foreach ( Store::manifest() as $entry ) {
			if ( $entry['id'] === $id ) {
				return $entry['err'] ?? null;
			}
		}
		return null;
	}

	public function test_N10_record_error_rebuilds_manifest_with_hash() {
		$id = $this->make_snippet( array( 'code' => 'echo 1;' ) );
		$this->assertSame( '', $this->manifest_err( $id ) );
		Store::record_error( $id, 'Warning: x', 2, false );
		$this->assertSame( 12, strlen( Store::error_hash( 'Warning: x', 2 ) ) );
		$this->assertSame( substr( hash( 'sha256', "Warning: x\n2" ), 0, 12 ), Store::error_hash( 'Warning: x', 2 ) );
		$this->assertSame( '', Store::error_hash( '', 0 ) );
		$this->assertSame( Store::error_hash( 'Warning: x', 2 ), $this->manifest_err( $id ) );
		$writes = did_action( 'update_option_hksm_manifest' );
		Store::record_error( $id, 'Warning: x', 2, false );
		$this->assertSame( $writes, did_action( 'update_option_hksm_manifest' ) );
	}

	public function test_A02_disable_adds_to_list() {
		$id = $this->make_snippet( array( 'code' => 'echo 1;' ) );
		Store::record_error( $id, 'boom', 1, true );
		$this->assertSame( array( $id ), Store::disabled_ids() );
		$this->assertNotContains( $id, wp_list_pluck( Store::manifest(), 'id' ) );
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'clearing_actions' )]
	public function test_A03_enable_clear_delete_remove_from_list( string $action ) {
		wp_set_current_user( self::$admin );
		$id = $this->make_snippet( array( 'code' => 'echo 1;' ) );
		Store::record_error( $id, 'boom', 1, true );
		if ( 'delete' === $action ) {
			$response = $this->rest( 'DELETE', "/snippets/$id" );
		} else {
			$response = $this->rest( 'PUT', "/snippets/$id", array( $action => true ) );
		}
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array(), Store::disabled_ids() );
	}

	public static function clearing_actions(): array {
		return array(
			'enable'      => array( 'enabled' ),
			'clear error' => array( 'clear_error' ),
			'delete'      => array( 'delete' ),
		);
	}

	public function test_A01_no_snippet_query_without_errors() {
		wp_set_current_user( self::$admin );
		$this->make_snippet( array( 'code' => 'echo 1;' ) );
		$this->assertSame( 0, $this->table_queries( fn() => $this->notices() ) );
	}

	public function test_A04_stale_ids_repaired() {
		wp_set_current_user( self::$admin );
		$on = $this->make_snippet( array( 'code' => 'echo 1;' ) );
		Store::set_disabled_ids( array( $on, 999 ) );
		$this->assertStringNotContainsString( 'switched off these snippets', $this->notices() );
		$this->assertSame( array(), Store::disabled_ids() );
	}

	public function test_A02b_notice_lists_switched_off() {
		wp_set_current_user( self::$admin );
		$id = $this->make_snippet( array( 'title' => 'Broken one', 'code' => 'echo 1;' ) );
		Store::record_error( $id, 'boom', 1, true );
		$html = $this->notices();
		$this->assertStringContainsString( 'Broken one', $html );
		$this->assertStringContainsString( 'boom', $html );
	}

	public function test_A05_restored_notice_uses_named_rows() {
		wp_set_current_user( self::$admin );
		$id = $this->make_snippet( array( 'title' => 'Restored one', 'code' => 'echo 1;' ) );
		update_option( 'hksm_restored', array( $id ), false );
		$this->assertStringContainsString( 'Restored one', $this->notices() );
		$this->assertFalse( get_option( 'hksm_restored' ) );
	}

	public function test_A06_upgrade_rebuilds_list() {
		$id = $this->make_snippet( array( 'code' => 'echo 1;' ) );
		Store::update(
			$id,
			array(
				'enabled'       => false,
				'error_message' => 'old',
			)
		);
		delete_option( 'hksm_disabled_ids' );
		update_option( 'hksm_compiler_version', '1' );
		\Hooksmith\setup_site();
		$this->assertSame( array( $id ), Store::disabled_ids() );
	}

	public function test_A07_multisite_per_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$blog = self::factory()->blog->create();
		switch_to_blog( $blog );
		\Hooksmith\setup_site();
		$id = $this->make_snippet( array( 'code' => 'echo 1;' ) );
		Store::record_error( $id, 'boom', 1, true );
		$this->assertSame( array( $id ), Store::disabled_ids() );
		restore_current_blog();
		$this->assertSame( array(), Store::disabled_ids() );
	}

	public function test_activate_creates_everything() {
		$this->drop_everything();
		$this->assertFalse( $this->table_exists() );
		\Hooksmith\activate( false );
		$this->assertTrue( $this->table_exists() );
		$this->assertSame( 32, strlen( get_option( 'hksm_safe_mode_key' ) ) );
		$this->assertSame( Store::DB_VERSION, get_option( 'hksm_db_version' ) );
		$this->assertSame( Compiler::VERSION, get_option( 'hksm_compiler_version' ) );
		$this->assertSame( array(), get_option( 'hksm_manifest' ) );
		$this->assertFileExists( Compiler::dir() . '/.htaccess' );
		$this->assertFileExists( Compiler::dir() . '/index.php' );
	}

	public function test_activation_hook_registered() {
		$this->assertSame( 10, has_action( 'activate_' . plugin_basename( HKSM_FILE ), 'Hooksmith\activate' ) );
	}

	public function test_maybe_upgrade_runs_on_version_change() {
		update_option( 'hksm_db_version', '0' );
		\Hooksmith\maybe_upgrade();
		$this->assertSame( Store::DB_VERSION, get_option( 'hksm_db_version' ) );
		$this->assertSame( 10, has_action( 'admin_init', 'Hooksmith\maybe_upgrade' ) );
	}

	/**
	 * Replace a snippet's file with one an older compiler could have written: valid and matching its stored hash,
	 * but not what the current compiler builds.
	 */
	private function make_legacy( int $id, string $body ): string {
		$legacy = "<?php\n// Older format.\nif ( ! defined( 'ABSPATH' ) ) { exit; }\nreturn static function ( ...\$args ) {\n{$body}\n};\n";
		$hash   = hash( 'sha256', $legacy );
		$old    = $this->snippet_path( $id );
		file_put_contents( Compiler::path( Compiler::filename( $id, $hash ) ), $legacy );
		if ( is_file( $old ) ) {
			unlink( $old );
		}
		Store::update( $id, array( 'file_hash' => $hash ) );
		return $hash;
	}

	public function test_snippets_are_recompiled_when_the_compiler_changes() {
		$ok     = $this->make_snippet( array( 'code' => 'echo 1;' ) );
		$fresh  = Store::get( $ok )['file_hash'];
		$legacy = $this->make_legacy( $ok, 'echo 1;' );
		// Code the current compiler rejects keeps running from its old file rather than going dark.
		$rejected        = $this->make_snippet( array( 'code' => 'echo 2;' ) );
		$rejected_legacy = $this->make_legacy( $rejected, 'echo 2;' );
		Store::update( $rejected, array( 'code' => 'echo 2; }' ) );
		Store::rebuild_manifest();
		delete_option( 'hksm_compiler_version' );

		\Hooksmith\maybe_upgrade();

		$this->assertSame( $fresh, Store::get( $ok )['file_hash'] );
		$this->assertFileExists( $this->snippet_path( $ok ) );
		$this->assertFileDoesNotExist( Compiler::path( Compiler::filename( $ok, $legacy ) ) );
		$this->assertSame( $rejected_legacy, Store::get( $rejected )['file_hash'] );
		$this->assertFileExists( $this->snippet_path( $rejected ) );
		$this->assertEqualSets( array( $fresh, $rejected_legacy ), wp_list_pluck( Store::manifest(), 'hash' ) );
		$this->assertSame( Compiler::VERSION, get_option( 'hksm_compiler_version' ) );
	}

	public function test_recompile_skips_a_snippet_whose_compile_ended_the_last_attempt() {
		$crashed        = $this->make_snippet( array( 'code' => 'echo 1;' ) );
		$crashed_legacy = $this->make_legacy( $crashed, 'echo 1;' );
		$next           = $this->make_snippet( array( 'code' => 'echo 2;' ) );
		$next_fresh     = Store::get( $next )['file_hash'];
		$this->make_legacy( $next, 'echo 2;' );
		Store::rebuild_manifest();
		delete_option( 'hksm_compiler_version' );
		update_option( 'hksm_recompiling', array( $crashed ), false ); // Its compile ended the previous request.

		\Hooksmith\maybe_upgrade();

		$this->assertSame( $crashed_legacy, Store::get( $crashed )['file_hash'], 'It keeps its old file instead of ending the request again.' );
		$this->assertFileExists( $this->snippet_path( $crashed ) );
		$this->assertSame( $next_fresh, Store::get( $next )['file_hash'], 'The snippets after it are still recompiled.' );
		$this->assertSame( Compiler::VERSION, get_option( 'hksm_compiler_version' ) );
		$this->assertFalse( get_option( 'hksm_recompiling' ) );
	}

	public function test_fatal_during_upgrade_recompile_is_reported_as_such() {
		$compiling = new ReflectionProperty( Compiler::class, 'compiling' );
		$compiling->setValue( null, array( 'tmp' => Compiler::path( '5-0123456789ab.php.0a0b0c0d0e0f.tmp' ) ) );
		update_option( 'hksm_recompiling', array( 5 ), false );
		$GLOBALS['wp_current_filter'][] = 'admin_init';
		try {
			$error   = array(
				'type'    => E_COMPILE_ERROR,
				'message' => 'Something PHP cannot catch',
				'file'    => Compiler::path( '5-0123456789ab.php.0a0b0c0d0e0f.tmp' ),
				'line'    => 6,
			);
			$message = \Hooksmith\on_fatal_message( '<p>Critical error.</p>', $error );
			$args    = \Hooksmith\on_fatal_args( array( 'response' => 500 ), $error );
		} finally {
			array_pop( $GLOBALS['wp_current_filter'] );
			$compiling->setValue( null, null );
		}
		$this->assertStringContainsString( 'could not update snippet #5', $message );
		$this->assertStringNotContainsString( 'could not be saved', $message );
		$this->assertSame( 500, $args['response'], 'An admin page failing is not a rejected save.' );
	}

	public function test_recompile_does_not_overwrite_a_concurrent_save() {
		global $wpdb;
		$id     = $this->make_snippet( array( 'code' => 'echo "old";' ) );
		$legacy = $this->make_legacy( $id, 'echo "old";' );
		Store::rebuild_manifest();
		delete_option( 'hksm_compiler_version' );
		$saved = Compiler::compile( $id, 'php', 'echo "new";' );
		$table = Store::table();
		// The save lands after the recompile compiled the old code, just before it records the new file.
		$save = static function ( $query ) use ( $wpdb, $table, $id, $saved, &$save ) {
			if ( 0 === strpos( $query, "UPDATE `$table` SET `file_hash`" ) ) {
				remove_filter( 'query', $save );
				$wpdb->update(
					$table,
					array(
						'code'      => 'echo "new";',
						'file_hash' => $saved['hash'],
					),
					array( 'id' => $id )
				);
			}
			return $query;
		};
		add_filter( 'query', $save );

		\Hooksmith\maybe_upgrade();
		remove_filter( 'query', $save );

		$this->assertSame( $saved['hash'], Store::get( $id )['file_hash'], 'The saved code keeps running.' );
		$this->assertSame( array( $saved['hash'] ), wp_list_pluck( Store::manifest(), 'hash' ) );
		$this->assertFileExists( Compiler::path( $saved['file'] ) );
		$this->assertNotSame( $legacy, Store::get( $id )['file_hash'] );
	}

	public function test_recompile_leaves_updated_at_alone() {
		$id = $this->make_snippet( array( 'code' => 'echo 1;' ) );
		$this->make_legacy( $id, 'echo 1;' );
		global $wpdb;
		$wpdb->update( Store::table(), array( 'updated_at' => '2020-01-01 00:00:00' ), array( 'id' => $id ) );
		delete_option( 'hksm_compiler_version' );

		\Hooksmith\maybe_upgrade();

		$this->assertNotSame( '', Store::get( $id )['file_hash'] );
		$this->assertFileExists( $this->snippet_path( $id ) );
		$this->assertSame( '2020-01-01 00:00:00', Store::get( $id )['updated_at'] );
	}

	public function test_network_activate_sets_up_every_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$site = self::factory()->blog->create();
		\Hooksmith\activate( true );
		switch_to_blog( $site );
		$this->assertSame( 32, strlen( get_option( 'hksm_safe_mode_key' ) ) );
		$this->assertTrue( $this->table_exists() );
		restore_current_blog();
	}

	public function test_deleted_site_drops_snippets_table() {
		$this->assertContains( Store::table(), apply_filters( 'wpmu_drop_tables', array(), get_current_blog_id() ) );
		$this->assertContains( \Hooksmith\Revisions::table(), apply_filters( 'wpmu_drop_tables', array(), get_current_blog_id() ) ); // H-23
	}

	public function test_uninstall_removes_everything() {
		$this->make_snippet( array( 'code' => 'echo 1;' ) );
		update_option( 'hksm_restored', array( 1 ), false );
		update_option( 'hksm_folders', array( 'next_id' => 2, 'items' => array( array( 'id' => 1, 'name' => 'A' ) ) ), false );
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', plugin_basename( HKSM_FILE ) );
		}
		require dirname( __DIR__ ) . '/uninstall.php';
		$this->assertFalse( $this->table_exists() );
		$this->assertFalse( $this->has_table( \Hooksmith\Revisions::table() ) ); // H-23
		foreach ( array( 'hksm_db_version', 'hksm_compiler_version', 'hksm_recompiling', 'hksm_manifest', 'hksm_safe_mode_key', 'hksm_restored', 'hksm_folders' ) as $option ) {
			$this->assertFalse( get_option( $option ), $option );
		}
		$this->assertDirectoryDoesNotExist( Compiler::dir() );
	}

	public function test_menu_registered_with_capability() {
		global $menu;
		wp_set_current_user( self::$admin );
		Admin::register();
		do_action( 'admin_menu' );
		$items = wp_list_filter( (array) $menu, array( 2 => 'hooksmith' ) );
		$this->assertCount( 1, $items );
		$item = array_values( $items )[0];
		$this->assertSame( \Hooksmith\capability(), $item[1] );
		$this->assertSame( 'dashicons-editor-code', $item[6] );
	}

	public function test_render_outputs_mount_point() {
		ob_start();
		Admin::render();
		$this->assertStringContainsString( '<div id="hooksmith-root"></div>', ob_get_clean() );
	}

	public function test_enqueue_only_on_own_page() {
		Admin::enqueue( 'index.php' );
		$this->assertFalse( wp_script_is( 'hooksmith-admin', 'enqueued' ) );
	}

	public function test_enqueue_loads_built_app_on_own_page() {
		if ( ! file_exists( HKSM_DIR . 'build/index.asset.php' ) ) {
			$this->markTestSkipped( 'Run npm run build first.' );
		}
		Admin::enqueue( 'toplevel_page_hooksmith' );
		$this->assertTrue( wp_script_is( 'hooksmith-admin', 'enqueued' ) );
		$this->assertTrue( wp_style_is( 'hooksmith-admin', 'enqueued' ) );
		$this->assertStringEndsWith( 'build/style-index.css', wp_styles()->registered['hooksmith-admin']->src );
		$before = implode( '', (array) wp_scripts()->get_data( 'hooksmith-admin', 'before' ) );
		$this->assertStringContainsString( 'window.hooksmithData', $before );
		$this->assertStringContainsString( 'hksm_safe_mode', $before );
	}

	public function test_notice_lists_disabled_snippet_escaped() {
		wp_set_current_user( self::$admin );
		$id = $this->make_snippet( array( 'title' => '<img src=x>', 'code' => 'echo 1;' ) );
		Store::record_error( $id, 'Bad <script>', 2, true );
		$out = $this->notices();
		$this->assertStringContainsString( '&lt;img', $out );
		$this->assertStringNotContainsString( '<img', $out );
		$this->assertStringNotContainsString( '<script>', $out );
		$this->assertStringContainsString( 'page=hooksmith', $out );
	}

	public function test_no_notice_for_enabled_or_errorless_snippets() {
		wp_set_current_user( self::$admin );
		$this->make_snippet( array( 'code' => 'echo 1;' ) );
		$this->make_snippet( array( 'code' => 'echo 2;', 'enabled' => false ) );
		$this->assertSame( '', $this->notices() );
	}

	public function test_notice_lists_restored_then_clears() {
		wp_set_current_user( self::$admin );
		$id = $this->make_snippet( array( 'title' => 'Restored one', 'code' => 'echo 1;' ) );
		update_option( 'hksm_restored', array( $id ), false );
		$this->assertStringContainsString( 'Restored one', $this->notices() );
		$this->assertFalse( get_option( 'hksm_restored' ) );
		$this->assertSame( '', $this->notices() );
	}

	public function test_notice_safe_mode_active() {
		wp_set_current_user( self::$admin );
		$_GET['hksm_safe_mode'] = get_option( 'hksm_safe_mode_key' );
		$out = $this->notices();
		$this->assertStringContainsString( 'Safe Mode', $out );
		$this->assertStringContainsString( 'hksm_safe_mode=off', $out );
		$this->assertStringNotContainsString( get_option( 'hksm_safe_mode_key' ), $out );
	}

	public function test_notices_hidden_for_editor() {
		wp_set_current_user( self::$editor );
		$id = $this->make_snippet( array( 'code' => 'echo 1;' ) );
		Store::record_error( $id, 'Bad', 2, true );
		update_option( 'hksm_restored', array( $id ), false );
		$_GET['hksm_safe_mode'] = get_option( 'hksm_safe_mode_key' );
		$this->assertSame( '', $this->notices() );
	}

	public function test_C03_upgrade_from_v3_adds_conditions() {
		global $wpdb;
		$table = Store::table();
		$id    = $this->make_snippet( array( 'title' => 'Before conditions' ) );
		try {
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN conditions', $table ) );
			update_option( 'hksm_db_version', '3' );

			\Hooksmith\maybe_upgrade();

			$this->assertSame( Store::DB_VERSION, get_option( 'hksm_db_version' ) );
			$this->assertSame( '4', Store::DB_VERSION );
			$columns = $wpdb->get_col( $wpdb->prepare( 'DESCRIBE %i', $table ) );
			$this->assertContains( 'conditions', $columns );
			$row = Store::get( $id );
			$this->assertSame( 'Before conditions', $row['title'] );
			$this->assertSame( \Hooksmith\Conditions::DEFAULTS, $row['conditions'] );
		} finally {
			\Hooksmith\setup_site();
		}
	}

	public function test_upgrade_from_v1_adds_columns() {
		global $wpdb;
		$table = Store::table();
		try {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
			$wpdb->query(
				"CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  title varchar(255) NOT NULL DEFAULT '',
  description text NOT NULL,
  type varchar(10) NOT NULL DEFAULT 'php',
  code longtext NOT NULL,
  placements longtext NOT NULL,
  enabled tinyint(1) NOT NULL DEFAULT 0,
  file_hash char(64) NOT NULL DEFAULT '',
  error_message text NOT NULL,
  error_line int(11) NOT NULL DEFAULT 0,
  error_at datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY enabled (enabled)
) " . $wpdb->get_charset_collate()
			);
			$wpdb->insert(
				$table,
				array(
					'title'         => 'Old',
					'description'   => '',
					'code'          => 'echo 1;',
					'placements'    => '[]',
					'error_message' => '',
					'created_at'    => '2026-01-01 00:00:00',
					'updated_at'    => '2026-01-01 00:00:00',
				)
			);
			$id = (int) $wpdb->insert_id;
			update_option( 'hksm_db_version', '1' );

			\Hooksmith\maybe_upgrade();

			$this->assertSame( Store::DB_VERSION, get_option( 'hksm_db_version' ) );
			$row = Store::get( $id );
			$this->assertSame( 0, $row['folder_id'] );
			$this->assertSame( array(), $row['tags'] );
			$this->assertSame( 'Old', $row['title'] );
			$index = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Key_name = %s', $table, 'folder_id' ) );
			$this->assertNotEmpty( $index );
		} finally {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
			\Hooksmith\setup_site();
		}
	}
}
