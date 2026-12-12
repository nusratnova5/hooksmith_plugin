<?php
/**
 * Phase 2c: Hooksmith stays first in each site's active_plugins (§7.4.4).
 *
 * @package Hooksmith
 */

use Hooksmith\Runner;

class Test_Load_Order extends HKSM_TestCase {

	private $me;

	public function set_up() {
		parent::set_up();
		$this->me = plugin_basename( HKSM_FILE );
	}

	/**
	 * Store a value the way another tool would, bypassing update_option() and its filters.
	 */
	private function store_raw( array $list ): void {
		global $wpdb;
		update_option( 'active_plugins', array( 'placeholder/placeholder.php' ) );
		$wpdb->update( $wpdb->options, array( 'option_value' => serialize( $list ) ), array( 'option_name' => 'active_plugins' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'active_plugins', 'options' );
		$this->assertSame( $list, get_option( 'active_plugins' ) );
	}

	private function writes( callable $fn ): int {
		$count = 0;
		$watch = static function ( $name ) use ( &$count ) {
			if ( 'active_plugins' === $name ) {
				++$count;
			}
		};
		add_action( 'updated_option', $watch );
		$fn();
		remove_action( 'updated_option', $watch );
		return $count;
	}

	public function test_L00_basename() {
		$this->assertSame( 'hooksmith/hooksmith.php', $this->me );
		$this->assertSame( 10, has_filter( 'pre_update_option_active_plugins', 'Hooksmith\keep_first' ) );
		$this->assertFalse( has_filter( 'pre_update_site_option_active_sitewide_plugins' ) );
	}

	public function test_L01_moved_first_on_write() {
		update_option( 'active_plugins', array( 'a/a.php', $this->me, 'z/z.php' ) );
		$this->assertSame( array( $this->me, 'a/a.php', 'z/z.php' ), get_option( 'active_plugins' ) );
	}

	public function test_L02_sorted_write_kept_first() {
		$list   = array( $this->me, 'z/z.php', 'a/a.php' );
		$list[] = 'b/b.php';
		sort( $list );
		update_option( 'active_plugins', $list );
		$this->assertSame( array( $this->me, 'a/a.php', 'b/b.php', 'z/z.php' ), get_option( 'active_plugins' ) );
	}

	public function test_L03_activate_plugin_keeps_first() {
		if ( ! function_exists( 'activate_plugin' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		// The fixture lives inside the plugin, so nothing is written outside the repository. get_plugins() only scans
		// one folder deep: list it there through the plugins cache.
		$fixture = dirname( $this->me ) . '/tests/fixtures/plugins/hksm-fixture/hksm-fixture.php';
		wp_cache_set( 'plugins', array( '' => array( $fixture => get_plugin_data( WP_PLUGIN_DIR . '/' . $fixture, false, false ) ) ), 'plugins' );
		update_option( 'active_plugins', array( 'a/a.php', $this->me ) );

		$this->assertNull( activate_plugin( $fixture, '', false, true ) );
		$this->assertSame( array( $this->me, 'a/a.php', $fixture ), get_option( 'active_plugins' ) );
		wp_cache_delete( 'plugins', 'plugins' );
	}

	public function test_L04_without_hooksmith_unchanged() {
		update_option( 'active_plugins', array( 'z/z.php', 'a/a.php' ) );
		$this->assertSame( array( 'z/z.php', 'a/a.php' ), get_option( 'active_plugins' ) );
	}

	public function test_L05_already_first_unchanged() {
		$l = array( 'hooksmith/hooksmith.php', 'a/a.php' );
		$this->assertSame( $l, \Hooksmith\keep_first( $l ) );
		update_option( 'active_plugins', $l );
		$this->assertSame( 0, $this->writes( fn() => update_option( 'active_plugins', $l ) ) );
	}

	public function test_L06_repair_writes_once() {
		$this->store_raw( array( 'a/a.php', $this->me, 'z/z.php' ) );
		$this->assertSame( 1, $this->writes( '\Hooksmith\maybe_upgrade' ) );
		$this->assertSame( array( $this->me, 'a/a.php', 'z/z.php' ), get_option( 'active_plugins' ) );
	}

	public function test_L07_repair_no_write_when_first() {
		$this->store_raw( array( $this->me, 'a/a.php' ) );
		$this->assertSame(
			0,
			$this->writes(
				function () {
					\Hooksmith\maybe_upgrade();
					\Hooksmith\maybe_upgrade();
				}
			)
		);
	}

	public function test_L08_competitor_no_loop() {
		$this->store_raw( array( 'a/a.php', $this->me ) );
		add_filter(
			'pre_update_option_active_plugins',
			static function ( $plugins ) {
				return array_values( array_unique( array_merge( array( 'a/a.php' ), (array) $plugins ) ) );
			},
			20
		);
		$this->assertSame(
			0,
			$this->writes(
				function () {
					\Hooksmith\maybe_upgrade();
					\Hooksmith\maybe_upgrade();
				}
			)
		);
		$this->assertSame( array( 'a/a.php', $this->me ), get_option( 'active_plugins' ) );
	}

	public function test_L09_non_array_or_empty() {
		$this->assertSame( false, \Hooksmith\keep_first( false ) );
		$this->assertSame( '', \Hooksmith\keep_first( '' ) );
		$this->assertSame( array(), \Hooksmith\keep_first( array() ) );
		$this->store_raw( array() );
		\Hooksmith\repair_load_order();
		$this->assertSame( array(), get_option( 'active_plugins' ) );
	}

	public function test_L10_network_active_untouched() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		$sitewide = array(
			'z/z.php'  => 1700000000,
			$this->me  => 1700000100,
			'a/a.php'  => 1700000200,
		);
		update_site_option( 'active_sitewide_plugins', $sitewide );
		$this->assertSame( $sitewide, get_site_option( 'active_sitewide_plugins' ) );

		update_option( 'active_plugins', array( 'z/z.php', 'a/a.php' ) );
		$this->assertSame( array( 'z/z.php', 'a/a.php' ), get_option( 'active_plugins' ) );

		$this->store_raw( array( 'a/a.php', $this->me ) );
		$this->assertSame( 0, $this->writes( '\Hooksmith\repair_load_order' ) );
		$this->assertSame( array( 'a/a.php', $this->me ), get_option( 'active_plugins' ) );
		delete_site_option( 'active_sitewide_plugins' );
	}

	public function test_L11_per_site_lists() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}
		update_option( 'active_plugins', array( $this->me, 'b/b.php' ) );
		$blog = self::factory()->blog->create();
		switch_to_blog( $blog );
		update_option( 'active_plugins', array( 'a/a.php', $this->me ) );
		$this->assertSame( array( $this->me, 'a/a.php' ), get_option( 'active_plugins' ) );
		restore_current_blog();
		$this->assertSame( array( $this->me, 'b/b.php' ), get_option( 'active_plugins' ) );
	}

	public function test_L12_no_front_end_write() {
		$this->store_raw( array( 'a/a.php', $this->me ) );
		$this->assertSame(
			0,
			$this->writes(
				function () {
					Runner::boot();
					do_action( 'wp_loaded' );
				}
			)
		);
	}

	public function test_L13_gaps_and_duplicates() {
		$this->assertSame(
			array( 'hooksmith/hooksmith.php', 'a/a.php', 'z/z.php' ),
			\Hooksmith\keep_first(
				array(
					1 => 'a/a.php',
					3 => 'hooksmith/hooksmith.php',
					4 => 'z/z.php',
					7 => 'hooksmith/hooksmith.php',
				)
			)
		);
	}
}
