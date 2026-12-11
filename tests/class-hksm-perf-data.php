<?php
/**
 * Seed data for the search performance tests and the local perf-seed script.
 *
 * @package Hooksmith
 */

use Hooksmith\Folders;
use Hooksmith\Store;

final class HKSM_Perf_Data {

	const SMALL  = 2048;
	const MEDIUM = 102400;
	const LARGE  = 1048576;

	/**
	 * The five search cases of spec §7.8.1, keyed by case number.
	 */
	const TERMS = array(
		1 => 'zebratitle',
		2 => 'needleinlastlarge',
		3 => 'nomatchxyzzy',
		4 => 'perfcommon',
		5 => '50%_off',
	);

	/**
	 * Deterministic filler of exactly $bytes bytes, with $insert in the last 100 bytes. The filler never contains
	 * a search term.
	 */
	public static function code( string $type, int $bytes, string $insert = '' ): string {
		$lines = array(
			'php'  => "\$hksm_perf_value = strlen( 'lorem ipsum dolor sit amet' ); // filler\n",
			'css'  => ".lorem-ipsum { color: #123456; margin: 0 auto; } /* filler */\n",
			'js'   => "var loremIpsum = [ 1, 2, 3 ].map( function ( n ) { return n * 2; } );\n",
			'html' => "<p class=\"lorem\">Lorem ipsum dolor sit amet, filler text.</p>\n",
		);
		$line   = $lines[ $type ];
		$head   = $bytes - 100;
		$filler = substr( str_repeat( $line, (int) ceil( $head / strlen( $line ) ) ), 0, $head );
		return $filler . str_pad( $insert, 100, ' ' );
	}

	/**
	 * Insert switched-off snippets: $small, $medium and $large of them, plus 10 folders and 20 tags spread over
	 * them. Returns the ids and, for each search case, the ids it must find (ascending).
	 *
	 * @return array{ids:int[],terms:array<int,int[]>}
	 */
	public static function seed( int $small, int $medium, int $large, string $title_prefix = '', int $small_bytes = self::SMALL ): array {
		$folders = array();
		for ( $f = 1; $f <= 10; $f++ ) {
			$folders[] = Folders::id_for_name( sprintf( '%sFolder %02d', $title_prefix, $f ) );
		}

		$plan = array();
		for ( $i = 0; $i < $small; $i++ ) {
			$plan[] = array( 'bytes' => $small_bytes, 'type' => array( 'php', 'css', 'js', 'html' )[ $i % 4 ] );
		}
		for ( $i = 0; $i < $medium; $i++ ) {
			$plan[] = array( 'bytes' => self::MEDIUM, 'type' => array( 'php', 'css', 'js', 'html' )[ $i % 4 ] );
		}
		for ( $i = 0; $i < $large; $i++ ) {
			$plan[] = array( 'bytes' => self::LARGE, 'type' => array( 'php', 'js' )[ $i % 2 ] );
		}

		$last  = count( $plan ) - 1;
		$ids   = array();
		$terms = array_fill_keys( array_keys( self::TERMS ), array() );
		foreach ( $plan as $i => $item ) {
			$insert = ' perfcommon ';
			if ( 1 === $i ) {
				$insert .= '50%_off ';
			} elseif ( 2 === $i ) {
				$insert .= '50 percent off ';
			}
			if ( $i === $last ) {
				$insert .= 'needleinlastlarge ';
			}
			$id = Store::insert(
				array(
					'title'      => sprintf( '%sPerf snippet %04d%s', $title_prefix, $i, 0 === $i ? ' zebratitle' : '' ),
					'type'       => $item['type'],
					'code'       => self::code( $item['type'], $item['bytes'], $insert ),
					'enabled'    => false,
					'placements' => array(
						array(
							'hook'      => 'php' === $item['type'] ? 'plugins_loaded' : 'wp_head',
							'priority'  => 10,
							'shortcode' => '',
						),
					),
					'folder_id'  => 0 === $i % 11 ? 0 : $folders[ ( $i % 11 ) - 1 ],
					'tags'       => array( sprintf( 'tag-%02d', $i % 20 + 1 ), sprintf( 'tag-%02d', ( $i + 7 ) % 20 + 1 ) ),
				)
			);
			$ids[] = $id;
			if ( 0 === $i ) {
				$terms[1][] = $id;
			}
			if ( 1 === $i ) {
				$terms[5][] = $id;
			}
			if ( $i === $last ) {
				$terms[2][] = $id;
			}
			$terms[4][] = $id;
		}
		return array(
			'ids'   => $ids,
			'terms' => $terms,
		);
	}
}
