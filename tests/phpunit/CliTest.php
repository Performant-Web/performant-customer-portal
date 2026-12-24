<?php
/**
 * Cli: the run_* methods behind the wp performant-portal commands (SPEC §8 F6).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests;

use Performant\CustomerPortal\Cli;
use Performant\CustomerPortal\Jobs\RepairJob;
use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\OrderLinks;
use Performant\CustomerPortal\SiteRepository;
use Performant\CustomerPortal\Status;
use Performant\CustomerPortal\Tests\Account\PortalPageTestCase;

require_once __DIR__ . '/Account/PortalPageTestCase.php';
require_once dirname( __DIR__ ) . '/fixtures/portal/PortalFixture.php';

/**
 * Exit codes, rows and messages, on the portal fixture.
 */
class CliTest extends PortalPageTestCase {

	/**
	 * Fixture ids.
	 *
	 * @var array<string,mixed>
	 */
	private $ids;

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WC_Order' ) ) {
			$this->markTestSkipped( 'WooCommerce is not loaded.' );
		}
		wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class )->create_database_tables();
		RepairJob::register();
		$page = self::factory()->post->create(
			array(
				'post_type'   => 'page',
				'post_status' => 'publish',
			)
		);
		update_option( 'woocommerce_myaccount_page_id', $page );
		$this->ids = PortalFixture::create();
	}

	public function tear_down() {
		remove_all_filters( 'query' );
		Lifecycle::install();
		PortalFixture::destroy();
		parent::tear_down();
	}

	public function test_unknown_customer_exits_2() {
		$out = Cli::run_sites_list( array( 'customer' => 'nobody@example.com' ) );
		$this->assertSame( 2, $out['code'] );
		$this->assertSame( array( 'No customer with that id or email.' ), $out['messages'] );
	}

	public function test_missing_customer_and_bad_values_exit_2() {
		$alice = (string) $this->ids['users']['alice'];
		$this->assertSame( 2, Cli::run_sites_list( array() )['code'] );
		$this->assertSame( 2, Cli::run_sites_list( array( 'customer' => $alice, 'status' => 'nope' ) )['code'] ); // phpcs:ignore WordPress.Arrays
		$this->assertSame( 2, Cli::run_sites_list( array( 'customer' => $alice, 'format' => 'xml' ) )['code'] ); // phpcs:ignore WordPress.Arrays
	}

	public function test_alice_by_email_lists_her_active_sites() {
		$out = Cli::run_sites_list( array( 'customer' => get_userdata( $this->ids['users']['alice'] )->user_email ) );
		$this->assertSame( 0, $out['code'] );
		$this->assertSame( array( 'id', 'name', 'reference', 'city', 'postcode', 'country', 'status', 'orders', 'open' ), $out['fields'] );
		$this->assertSame( array( 'Lake house', 'Smith residence' ), array_column( $out['items'], 'name' ) );
		$smith  = $out['items'][1];
		$counts = OrderLinks::counts_for_sites( $this->ids['users']['alice'], array( $this->ids['sites']['smith'] ) )[ $this->ids['sites']['smith'] ];
		$this->assertSame( (string) $this->ids['sites']['smith'], $smith['id'] );
		$this->assertSame( 'J-104', $smith['reference'] );
		$this->assertSame( '', $out['items'][0]['reference'] );
		$this->assertSame( 'active', $smith['status'] );
		$this->assertSame( (string) $counts['orders'], $smith['orders'] );
		$this->assertSame( (string) $counts['open'], $smith['open'] );
		$this->assertGreaterThan( 0, $counts['orders'] );
	}

	public function test_status_all_lists_archived_last_and_never_bobs() {
		$out = Cli::run_sites_list(
			array(
				'customer' => (string) $this->ids['users']['alice'],
				'status'   => 'all',
			)
		);
		$this->assertSame( array( 'Lake house', 'Smith residence', 'Old job' ), array_column( $out['items'], 'name' ) );
	}

	public function test_customer_without_sites_exits_0_with_no_rows() {
		$out = Cli::run_sites_list( array( 'customer' => (string) $this->ids['users']['admin'] ) );
		$this->assertSame( 0, $out['code'] );
		$this->assertSame( array(), $out['items'] );
	}

	public function test_status_matches_the_header() {
		$out    = Cli::run_status();
		$counts = SiteRepository::store_counts();
		$this->assertSame( 0, $out['code'] );
		$this->assertSame( 'green: ' . Status::line()['text'], $out['messages'][0] );
		$this->assertSame( (string) $counts['sites'], $out['items'][0]['sites'] );
		$this->assertSame( (string) $counts['customers'], $out['items'][0]['customers'] );
		$this->assertSame( (string) OrderLinks::count_listed(), $out['items'][0]['orders'] );
	}

	public function test_status_refuses_an_unknown_format_with_exit_2() {
		$out = Cli::run_status( 'xml' );
		$this->assertSame( 2, $out['code'] );
		$this->assertSame( "Unknown format 'xml'. Use one of: table, json, csv.", $out['messages'][0] );
		$this->assertNull( $out['items'] );
	}

	public function test_status_accepts_json() {
		$this->assertSame( 0, Cli::run_status( 'json' )['code'] );
	}

	private function stale_links(): void {
		global $wpdb;
		$bobs = wc_create_order( array( 'customer_id' => $this->ids['users']['bob'] ) );
		foreach ( array( 999999, $bobs->get_id() ) as $order_id ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB
				Lifecycle::links_table(),
				array(
					'order_id'    => $order_id,
					'site_id'     => $this->ids['sites']['smith'],
					'customer_id' => $this->ids['users']['alice'],
					'status'      => 'processing',
					'created_gmt' => '2026-01-01 00:00:00',
				)
			);
		}
	}

	public function test_repair_deletes_stale_links() {
		$this->stale_links();
		$out = Cli::run_repair();
		$this->assertSame( 0, $out['code'] );
		$this->assertStringContainsString( 'deleted 2.', implode( ' ', $out['messages'] ) );
		global $wpdb;
		$this->assertSame( 0, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . Lifecycle::links_table() . '` WHERE order_id = 999999' ) ); // phpcs:ignore WordPress.DB
	}

	public function test_repair_cancels_a_background_run() {
		RepairJob::start();
		$out = Cli::run_repair();
		$this->assertSame( 0, $out['code'] );
		$this->assertSame( 'A background repair was running. It was cancelled, and the repair runs here.', $out['messages'][0] );
		$this->assertFalse( RepairJob::status()['running'] );
	}

	public function test_missing_tables_are_created() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::sites_table() . '`, `' . Lifecycle::links_table() . '`' ); // phpcs:ignore WordPress.DB
		delete_option( Lifecycle::OPT_VERSION );
		$out = Cli::run_status();
		$this->assertSame( 0, $out['code'] );
		$this->assertTrue( Lifecycle::ready() );
	}

	public function test_failing_table_creation_exits_1_with_the_red_text() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::sites_table() . '`, `' . Lifecycle::links_table() . '`' ); // phpcs:ignore WordPress.DB
		delete_option( Lifecycle::OPT_VERSION );
		add_filter(
			'query',
			static function ( $sql ) {
				return 0 === stripos( ltrim( $sql ), 'CREATE TABLE' ) ? 'CREATE TABLE broken (' : $sql;
			}
		);
		$out = Cli::run_status();
		$this->assertSame( 1, $out['code'] );
		$this->assertStringStartsWith( "The plugin's tables could not be created: ", $out['messages'][0] );
	}
}
