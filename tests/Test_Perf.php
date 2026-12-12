<?php
/**
 * Search performance and front-end isolation (spec §7.8.1). Excluded from the default run: composer test:perf.
 *
 * @package Hooksmith
 */

use Hooksmith\Folders;
use Hooksmith\Runner;
use Hooksmith\Store;

#[\PHPUnit\Framework\Attributes\Group('perf')]
class Test_Perf extends HKSM_TestCase {

	/**
	 * Rows of the results table, printed to stderr after each test.
	 *
	 * @var string[]
	 */
	private $rows = array();

	public function set_up() {
		parent::set_up();
		$this->login_admin();
	}

	public function tear_down() {
		if ( $this->rows ) {
			fwrite( STDERR, "\n| Test | Set | Case | Median ms | Slowest ms | Queries | On table | Peak mem KB | Response KB |\n|---|---|---|---|---|---|---|---|---|\n" . implode( "\n", $this->rows ) . "\n" );
		}
		parent::tear_down();
	}

	/**
	 * Run one GET request 1 + 7 times and measure the last 7.
	 *
	 * @return array{ids:int[],median:float,max:float,queries:int,table:int,memory:int,bytes:int,keys:string[]}
	 */
	private function measure( array $query ): array {
		global $wpdb;
		$this->rest( 'GET', '/snippets', array(), $query ); // Warm-up.

		$times  = array();
		$memory = 0;
		$table  = 0;
		$count  = 0;
		$data   = array();
		$watch  = static function ( $sql ) use ( &$table ) {
			if ( false !== strpos( (string) $sql, Store::table() ) ) {
				++$table;
			}
			return $sql;
		};
		for ( $run = 0; $run < 7; $run++ ) {
			$table  = 0;
			$before = $wpdb->num_queries;
			if ( function_exists( 'memory_reset_peak_usage' ) ) {
				memory_reset_peak_usage();
			}
			$base = memory_get_usage();
			add_filter( 'query', $watch );
			$start    = hrtime( true );
			$response = $this->rest( 'GET', '/snippets', array(), $query );
			$times[]  = ( hrtime( true ) - $start ) / 1e6;
			remove_filter( 'query', $watch );
			$memory = max( $memory, memory_get_peak_usage() - $base );
			$count  = $wpdb->num_queries - $before;
			$data   = $response->get_data();
		}
		sort( $times );
		return array(
			'ids'     => array_column( $data, 'id' ),
			'median'  => $times[3],
			'max'     => $times[6],
			'queries' => $count,
			'table'   => $table,
			'memory'  => $memory,
			'bytes'   => strlen( (string) wp_json_encode( $data ) ),
			'keys'    => $data ? array_keys( $data[0] ) : array(),
		);
	}

	private function record( string $set, string $case, array $m ): void {
		$this->rows[] = sprintf(
			'| %s | %s | %s | %.1f | %.1f | %d | %d | %d | %.1f |',
			$this->name(),
			$set,
			$case,
			$m['median'],
			$m['max'],
			$m['queries'],
			$m['table'],
			(int) round( $m['memory'] / 1024 ),
			$m['bytes'] / 1024
		);
	}

	private function search_set( string $set, int $small, int $medium, int $large, bool $gated ): void {
		$seed = HKSM_Perf_Data::seed( $small, $medium, $large );
		foreach ( HKSM_Perf_Data::TERMS as $case => $term ) {
			$m = $this->measure( array( 'search' => $term ) );
			$this->record( $set, "$case `$term`", $m );
			$this->assertSame( $seed['terms'][ $case ], $m['ids'], "$set case $case ids" );
			$this->assertNotContains( 'code', $m['keys'] );
			$this->assertSame( 1, $m['table'], "$set case $case: one query on the snippets table" );
			if ( $gated ) {
				$this->assertLessThanOrEqual( 250, $m['median'], "$set case $case median" );
				$this->assertLessThanOrEqual( 500, $m['max'], "$set case $case slowest" );
				$this->assertLessThan( 102400, $m['bytes'], "$set case $case response size" );
				if ( function_exists( 'memory_reset_peak_usage' ) ) {
					$this->assertLessThan( 2097152, $m['memory'], "$set case $case memory" );
				}
			}
		}
	}

	public function test_search_s50() {
		$this->search_set( 'S50', 40, 8, 2, false );
	}

	public function test_search_s100() {
		$this->search_set( 'S100', 80, 15, 5, true );
	}

	public function test_s1000_recorded() {
		$seed = HKSM_Perf_Data::seed( 990, 0, 10, '', 5120 );
		foreach ( array( 2, 3, 4 ) as $case ) {
			$m = $this->measure( array( 'search' => HKSM_Perf_Data::TERMS[ $case ] ) );
			$this->record( 'S1000', "$case `" . HKSM_Perf_Data::TERMS[ $case ] . '`', $m );
			$this->assertSame( $seed['terms'][ $case ], $m['ids'] );
		}
		$list = $this->measure( array() );
		$this->record( 'S1000', 'GET /snippets', $list );
		$this->assertCount( 1000, $list['ids'] );
	}

	public function test_list_load_s100_recorded() {
		HKSM_Perf_Data::seed( 80, 15, 5 );
		$list = $this->measure( array() );
		$this->record( 'S100', 'GET /snippets', $list );
		$this->assertCount( 100, $list['ids'] );
		$this->assertNotContains( 'code', $list['keys'] );
	}

	public function test_front_end_zero_queries_with_s100() {
		global $wpdb;
		HKSM_Perf_Data::seed( 80, 15, 5 );
		for ( $i = 0; $i < 25; $i++ ) {
			$this->make_snippet( array( 'type' => 'css', 'code' => ".c$i{color:red}" ) );
			$this->make_snippet( array( 'code' => 'echo "";', 'placements' => array( array( 'hook' => 'wp_head', 'priority' => 10, 'shortcode' => '' ) ) ) );
		}
		// P-01: one snippet warns and one throws an \Exception on every request; both were recorded by an earlier one.
		$head  = array( array( 'hook' => 'wp_head', 'priority' => 10, 'shortcode' => '' ) );
		$warns = $this->make_snippet( array( 'code' => '$x = $hksm_p01_undefined;', 'placements' => $head ) );
		$throw = $this->make_snippet( array( 'code' => "throw new \\Exception( 'p01' );", 'placements' => $head ) );
		$this->front_end_request( Store::manifest() );
		$this->assertSame( 'Warning: Undefined variable $hksm_p01_undefined', Store::get( $warns )['error_message'] );
		$this->assertSame( 'p01', Store::get( $throw )['error_message'] );

		$manifest = Store::manifest();
		$this->assertCount( 52, $manifest );
		$q = $wpdb->num_queries;
		$this->assertSame( $manifest, Store::manifest() );
		$this->front_end_request( $manifest );
		$this->assertSame( $q, $wpdb->num_queries );
	}

	public function test_C50_p01_with_conditions() {
		global $wpdb;
		HKSM_Perf_Data::seed( 80, 15, 5 );
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$head = array( array( 'hook' => 'wp_head', 'priority' => 10, 'shortcode' => '' ) );
		$sets = array(
			array( 'where' => 'front' ),
			array( 'who' => 'out' ),
			array( 'pages' => array( array( 'id' => $page ) ) ),
			array( 'urls' => array( '/*' ) ),
			array(
				'where' => 'admin',
				'who'   => 'in',
			),
		);
		foreach ( $sets as $i => $set ) {
			$this->make_snippet( array( 'type' => 'css', 'code' => ".k$i{color:red}", 'conditions' => array_merge( \Hooksmith\Conditions::DEFAULTS, $set ) ) );
			$this->make_snippet( array( 'code' => 'echo "";', 'placements' => $head, 'conditions' => array_merge( \Hooksmith\Conditions::DEFAULTS, $set ) ) );
		}
		wp_set_current_user( 0 );
		$this->go_to( get_permalink( $page ) );
		$manifest = Store::manifest();
		$this->front_end_request( $manifest );

		$q = $wpdb->num_queries;
		$this->assertSame( $manifest, Store::manifest() );
		$this->front_end_request( $manifest );
		$this->assertSame( $q, $wpdb->num_queries );
	}

	/**
	 * Run the manifest and print wp_head as a front-end request would, with warnings reported (the test
	 * environment's default level leaves them out) and kept out of PHPUnit's own handler.
	 */
	private function front_end_request( array $manifest ): void {
		Runner::reset();
		remove_all_actions( 'wp_head' );
		$level = error_reporting( E_ALL );
		set_error_handler( static fn() => true );
		try {
			Runner::run( $manifest );
			ob_start();
			do_action( 'wp_head' );
			ob_end_clean();
		} finally {
			restore_error_handler();
			error_reporting( $level );
		}
	}

	public function test_P02_call_overhead() {
		$this->make_snippet( array( 'code' => 'return $args[0];', 'placements' => array( array( 'hook' => 'hksm_p02', 'priority' => 10, 'shortcode' => '' ) ) ) );
		Runner::run( Store::manifest() );
		$plain = static fn( $value ) => $value;
		add_filter( 'hksm_p02_plain', $plain );

		$n    = 10000;
		$time = static function ( callable $loop ) use ( $n ): float {
			$runs = array();
			for ( $r = 0; $r < 5; $r++ ) {
				$start = hrtime( true );
				$loop( $n );
				$runs[] = ( hrtime( true ) - $start ) / 1000 / $n; // µs per call.
			}
			sort( $runs );
			return $runs[2];
		};
		$this->assertSame( 'v', apply_filters( 'hksm_p02', 'v' ) );
		$snippet = $time(
			static function ( int $n ) {
				for ( $i = 0; $i < $n; $i++ ) {
					apply_filters( 'hksm_p02', 'v' );
				}
			}
		);
		$filter  = $time(
			static function ( int $n ) {
				for ( $i = 0; $i < $n; $i++ ) {
					apply_filters( 'hksm_p02_plain', 'v' );
				}
			}
		);
		$direct  = $time(
			static function ( int $n ) use ( $plain ) {
				for ( $i = 0; $i < $n; $i++ ) {
					$plain( 'v' );
				}
			}
		);
		fwrite( STDERR, sprintf( "\nP-02 PHP %s: snippet filter %.3f µs/call, plain filter %.3f, direct closure %.3f; overhead vs direct %.3f µs, vs plain filter %.3f µs\n", PHP_VERSION, $snippet, $filter, $direct, $snippet - $direct, $snippet - $filter ) );
		$this->assertLessThan( 2.0, $snippet - $direct );
	}

	public function test_P03_manifest_growth() {
		HKSM_Perf_Data::seed( 80, 15, 5 );
		for ( $i = 0; $i < 48; $i++ ) {
			$this->make_snippet( array( 'type' => 'css', 'code' => ".g$i{color:red}" ) );
		}
		Store::record_error( $this->make_snippet( array( 'code' => 'echo 1;' ) ), 'Warning: Undefined variable $x', 1, false );
		Store::record_error( $this->make_snippet( array( 'code' => 'echo 2;' ) ), 'p03', 1, false );
		$manifest = Store::manifest();
		$without  = array_map(
			static function ( array $entry ): array {
				unset( $entry['err'] );
				return $entry;
			},
			$manifest
		);
		$growth   = strlen( serialize( $manifest ) ) - strlen( serialize( $without ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		fwrite( STDERR, sprintf( "\nP-03: manifest %d bytes for %d enabled snippets; err adds %d bytes (%.1f per snippet)\n", strlen( serialize( $manifest ) ), count( $manifest ), $growth, $growth / count( $manifest ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		$this->assertLessThanOrEqual( 20 * count( $manifest ), $growth );
	}

	public function test_P04_admin_notices_no_query() {
		HKSM_Perf_Data::seed( 80, 15, 5 );
		for ( $i = 0; $i < 20; $i++ ) {
			$this->make_snippet( array( 'type' => 'css', 'code' => ".n$i{color:red}" ) );
		}
		$table = 0;
		$watch = static function ( $sql ) use ( &$table ) {
			if ( false !== strpos( (string) $sql, Store::table() ) ) {
				++$table;
			}
			return $sql;
		};
		add_filter( 'query', $watch );
		ob_start();
		\Hooksmith\Admin::notices();
		$out = (string) ob_get_clean();
		remove_filter( 'query', $watch );
		$this->assertSame( 0, $table );
		$this->assertSame( '', $out );
	}

	public function test_folders_not_autoloaded() {
		Folders::create( 'Perf folder' );
		wp_cache_delete( 'alloptions', 'options' );
		$this->assertArrayNotHasKey( Folders::OPTION, wp_load_alloptions() );
	}

	public function test_manifest_bytes_ignore_folders_and_tags() {
		$ids = array();
		for ( $i = 0; $i < 50; $i++ ) {
			$ids[] = $this->make_snippet( array( 'type' => 'css', 'code' => ".m$i{color:red}" ) );
		}
		$before = serialize( Store::manifest() );
		$folder = Folders::create( 'Perf' );
		foreach ( $ids as $id ) {
			Store::update(
				$id,
				array(
					'folder_id' => $folder['id'],
					'tags'      => array( 'a', 'b', 'Café' ),
				)
			);
		}
		Store::rebuild_manifest();
		$this->assertSame( $before, serialize( Store::manifest() ) );
	}

	public function test_import_memory_recorded() {
		$line = "\$hksm_perf_value = strlen( 'lorem ipsum dolor sit amet' ); // filler\n";
		$code = str_repeat( $line, (int) floor( 1048000 / strlen( $line ) ) ); // Whole lines, just under 1 MB.
		if ( function_exists( 'memory_reset_peak_usage' ) ) {
			memory_reset_peak_usage();
		}
		$base     = memory_get_usage();
		$start    = hrtime( true );
		$response = $this->rest(
			'POST',
			'/snippets/import',
			array(
				'format'   => 'hooksmith-snippets',
				'version'  => 1,
				'snippets' => array(
					array(
						'title' => 'Big',
						'type'  => 'php',
						'code'  => $code,
					),
				),
			)
		);
		$ms     = ( hrtime( true ) - $start ) / 1e6;
		$memory = memory_get_peak_usage() - $base;
		$this->assertCount( 1, $response->get_data()['created'], wp_json_encode( $response->get_data()['failed'] ) );
		$this->rows[] = sprintf( '| %s | 1 MB PHP | import | %.1f | – | – | – | %d | – |', $this->name(), $ms, (int) round( $memory / 1024 ) );
	}
}
