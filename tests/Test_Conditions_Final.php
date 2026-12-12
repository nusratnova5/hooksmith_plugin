<?php
/**
 * Step 2 final review fixes.
 *
 * @package Hooksmith
 */

use Hooksmith\Conditions;
use Hooksmith\Store;

class Test_Conditions_Final extends HKSM_TestCase {

	public function set_up() {
		parent::set_up();
		$this->login_admin();
	}

	public function test_F1_import_never_binds_an_attachment() {
		self::factory()->attachment->create( array( 'post_name' => 'about', 'post_title' => 'About image', 'post_mime_type' => 'image/jpeg' ) );
		$data = $this->rest(
			'POST',
			'/snippets/import',
			array(
				'format'   => 'hooksmith-snippets',
				'version'  => 2,
				'snippets' => array(
					array(
						'title'      => 'I',
						'type'       => 'css',
						'code'       => 'a{}',
						'placements' => array( array( 'hook' => 'wp_head', 'priority' => 10, 'shortcode' => '' ) ),
						'conditions' => array( 'pages' => array( array( 'type' => 'page', 'path' => 'about' ) ) ),
					),
				),
			)
		)->get_data();
		$row = Store::get( (int) $data['created'][0]['id'] );
		$this->assertSame( array( array( 'missing' => array( 'type' => 'page', 'path' => 'about' ) ) ), $row['conditions']['pages'] );
	}

	public static function encoded_rules(): array {
		return array(
			'%25'   => array( '/sale-50%25', '/sale-50%' ),
			'%3F'   => array( '/what%3F', '/what?' ),
			'%23'   => array( '/tag%23x', '/tag#x' ),
			'%2541' => array( '/x/%2541', '/x/%41' ),
		);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider( 'encoded_rules' )]
	public function test_F2_stored_rule_survives_a_resend( string $typed, string $stored ) {
		$response = $this->rest(
			'POST',
			'/snippets',
			array(
				'title'      => 'R',
				'type'       => 'css',
				'code'       => 'a{}',
				'conditions' => array_merge( Conditions::DEFAULTS, array( 'urls' => array( $typed ) ) ),
			)
		);
		$this->assertSame( 201, $response->get_status() );
		$saved = $response->get_data();
		$this->assertSame( array( $stored ), $saved['conditions']['urls'] );

		$again = $this->rest( 'PUT', '/snippets/' . $saved['id'], array( 'title' => 'R2', 'enabled' => false, 'conditions' => $saved['conditions'] ) );
		$this->assertSame( 200, $again->get_status(), wp_json_encode( $again->get_data() ) );
		$this->assertSame( array( $stored ), Store::get( $saved['id'] )['conditions']['urls'] );
	}

	public function test_F3_rebuild_before_upgrade_keeps_manifest() {
		global $wpdb;
		$id = $this->make_snippet( array( 'type' => 'css', 'code' => 'a{}' ) );
		$this->assertCount( 1, Store::manifest() );
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP COLUMN conditions', Store::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		update_option( 'hksm_db_version', '3' );
		$suppressed = $wpdb->suppress_errors( true );
		try {
			Store::rebuild_manifest();
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}
		$this->assertSame( array( $id ), wp_list_pluck( Store::manifest(), 'id' ) );
		\Hooksmith\maybe_upgrade();
		$this->assertSame( Store::DB_VERSION, get_option( 'hksm_db_version' ) );
	}
}
