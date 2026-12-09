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
		foreach ( array( 'hksm_db_version', 'hksm_manifest', 'hksm_safe_mode_key', 'hksm_restored' ) as $option ) {
			delete_option( $option );
		}
		self::empty_dir( HKSM_TESTS_UPLOADS );
	}

	private function notices(): string {
		ob_start();
		Admin::notices();
		return (string) ob_get_clean();
	}

	public function test_activate_creates_everything() {
		$this->drop_everything();
		$this->assertFalse( $this->table_exists() );
		\Hooksmith\activate( false );
		$this->assertTrue( $this->table_exists() );
		$this->assertSame( 32, strlen( get_option( 'hksm_safe_mode_key' ) ) );
		$this->assertSame( Store::DB_VERSION, get_option( 'hksm_db_version' ) );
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
	}

	public function test_uninstall_removes_everything() {
		$this->make_snippet( array( 'code' => 'echo 1;' ) );
		update_option( 'hksm_restored', array( 1 ), false );
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', plugin_basename( HKSM_FILE ) );
		}
		require dirname( __DIR__ ) . '/uninstall.php';
		$this->assertFalse( $this->table_exists() );
		foreach ( array( 'hksm_db_version', 'hksm_manifest', 'hksm_safe_mode_key', 'hksm_restored' ) as $option ) {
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
}
