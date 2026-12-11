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
		$manifest = Store::manifest();
		$this->assertCount( 50, $manifest );
		remove_all_actions( 'wp_head' );
		$q = $wpdb->num_queries;
		$this->assertSame( $manifest, Store::manifest() );
		Runner::run( $manifest );
		ob_start();
		do_action( 'wp_head' );
		ob_end_clean();
		$this->assertSame( $q, $wpdb->num_queries );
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
