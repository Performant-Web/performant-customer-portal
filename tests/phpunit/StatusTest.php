<?php
/**
 * Status: the header line (SPEC §8 F6).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests;

use Performant\CustomerPortal\Core\Jobs;
use Performant\CustomerPortal\Jobs\RepairJob;
use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\SiteRepository;
use Performant\CustomerPortal\Status;
use Performant\CustomerPortal\Tests\Account\PortalPageTestCase;

require_once __DIR__ . '/Account/PortalPageTestCase.php';

/**
 * Each line in its condition, and the order they win in.
 */
class StatusTest extends PortalPageTestCase {

	public function set_up() {
		parent::set_up();
		$args = array(
			'post_type'   => 'page',
			'post_status' => 'publish',
		);
		$page = self::factory()->post->create( $args );
		update_option( 'woocommerce_myaccount_page_id', $page );
	}

	public function tear_down() {
		delete_option( 'perfportal_settings' );
		parent::tear_down();
	}

	private function bob_site( int $user, string $name ): int {
		$fields = array(
			'name'    => $name,
			'country' => 'CA',
		);
		return SiteRepository::insert( $user, $fields );
	}

	public function test_grey_when_nothing() {
		$line = Status::line();
		$this->assertSame( 'grey', $line['colour'] );
		$this->assertStringStartsWith( 'No job sites yet.', $line['text'] );
		$this->assertArrayHasKey( 'link', $line );
	}

	public function test_red_one_tables_missing_wins_over_slug_collision() {
		update_option( 'perfportal_settings', array( 'slug' => 'orders' ) );
		delete_option( Lifecycle::OPT_VERSION );
		Lifecycle::set_state( 'table_error', 'boom' );
		$line = Status::line();
		$this->assertSame( 'red', $line['colour'] );
		$this->assertSame( "The plugin's tables could not be created: boom", $line['text'] );
	}

	public function test_red_two_no_page_wins_over_green() {
		$this->smith();
		update_option( 'woocommerce_myaccount_page_id', 0 );
		$line = Status::line();
		$this->assertSame( 'red', $line['colour'] );
		$this->assertStringContainsString( 'no My account page', $line['text'] );
		$this->assertStringContainsString( 'tab=advanced', $line['link']['url'] );
	}

	public function test_red_three_slug_collision() {
		update_option( 'perfportal_settings', array( 'slug' => 'orders' ) );
		$line = Status::line();
		$this->assertSame( 'red', $line['colour'] );
		$this->assertSame( 'The address “orders” is already used by another My account page. Choose another address below.', $line['text'] );
	}

	public function test_amber_cap() {
		$this->smith();
		add_filter( 'perfportal_max_sites', static fn() => 1 );
		$line = Status::line();
		$this->assertSame( 'amber', $line['colour'] );
		$this->assertStringContainsString( 'perfportal_max_sites', $line['text'] );
		$this->assertStringContainsString( 'reached 1.', $line['text'] );
	}

	public function test_green_counts() {
		$bob = self::factory()->user->create();
		$a   = $this->smith();
		$this->smith( array( 'name' => 'Second' ) );
		$c = $this->bob_site( $bob, 'Third' );
		SiteRepository::set_status( $c, $bob, 'archived' );
		global $wpdb;
		foreach ( array( 'processing', 'completed', 'trash' ) as $i => $status ) {
			$row = array(
				'order_id'    => 100 + $i,
				'site_id'     => $a,
				'customer_id' => $this->alice,
				'status'      => $status,
				'created_gmt' => '2026-01-01 00:00:00',
			);
			$wpdb->insert( Lifecycle::links_table(), $row ); // phpcs:ignore WordPress.DB
		}
		$line = Status::line();
		$this->assertSame( 'green', $line['colour'] );
		$this->assertSame( '3 job sites saved by 2 customers. 2 orders are filed under a job site.', $line['text'] );
	}

	public function test_amber_repair_running_with_cancel() {
		RepairJob::start();
		$line = Status::line();
		$this->assertSame( 'amber', $line['colour'] );
		$this->assertSame( 'Checking order links: 0 of 0.', $line['text'] );
		$this->assertSame( 'perfportal_repair_cancel', $line['button'] );
	}

	public function test_amber_not_fully_checked_with_repair_button() {
		Lifecycle::set_state( 'repair', array( 'result' => 'cancelled' ) );
		$line = Status::line();
		$this->assertSame( 'amber', $line['colour'] );
		$this->assertSame( 'Order links were not fully checked: Cancelled.', $line['text'] );
		$this->assertSame( 'perfportal_repair', $line['button'] );
		Lifecycle::set_state( 'repair', array( 'result' => 'boom' ) );
		$this->assertSame( 'Order links were not fully checked: boom.', Status::line()['text'] );
		Lifecycle::set_state( 'repair', array( 'result' => 'done' ) );
		$this->assertSame( 'grey', Status::line()['colour'] );
	}

	public function test_running_beats_failed_beats_cap_and_green_but_loses_to_red() {
		$this->smith();
		add_filter( 'perfportal_max_sites', static fn() => 1 );
		$this->assertStringContainsString( 'reached 1', Status::line()['text'] );
		Lifecycle::set_state( 'repair', array( 'result' => 'cancelled' ) );
		$this->assertStringStartsWith( 'Order links were not fully checked', Status::line()['text'] );
		RepairJob::start();
		$this->assertStringStartsWith( 'Checking order links', Status::line()['text'] );
		update_option( 'woocommerce_myaccount_page_id', 0 );
		$this->assertSame( 'red', Status::line()['colour'] );
		Jobs::cancel( RepairJob::NAME );
	}

	public function test_diagnostics_holds_every_field_and_site_health_the_same() {
		$this->bob_site( 5, 'Secret Depot' );
		$d = Status::diagnostics();
		foreach ( array( 'Plugin version', 'WooCommerce version', 'WordPress version', 'PHP version', 'Database version', 'Web server', 'HPOS', 'HPOS compatibility sync', 'Checkout page', 'My account page', 'Endpoint slug', 'Menu label', 'Offer job sites at checkout', 'Show the job site in order emails', 'Keep data', 'Table version', 'Job sites active', 'Job sites archived', 'Customers with job sites', 'Linked orders', 'Last table error', 'Status', 'Home URL', 'Theme', 'Active plugins' ) as $key ) {
			$this->assertArrayHasKey( $key, $d );
		}
		$this->assertSame( '1', $d['Job sites active'] );
		$this->assertSame( 'Set', $d['My account page'] );
		$this->assertSame( 'None', $d['Last table error'] );
		$this->assertStringNotContainsString( 'Secret Depot', Status::diagnostics_text() );
		$info = Status::site_health( array() );
		$this->assertSame( 'Performant Customer Portal', $info['performant-customer-portal']['label'] );
		$this->assertCount( count( $d ), $info['performant-customer-portal']['fields'] );
		$this->assertFalse( $info['performant-customer-portal']['fields']['jobsitesactive']['private'] ?? false );
	}

	public function test_diagnostics_without_the_table() {
		delete_option( Lifecycle::OPT_VERSION );
		Lifecycle::set_state( 'table_error', 'boom' );
		$d = Status::diagnostics();
		$this->assertSame( '0', $d['Job sites active'] );
		$this->assertSame( 'Not installed', $d['Table version'] );
		$this->assertSame( 'boom', $d['Last table error'] );
		Lifecycle::set_state( 'table_error', null );
		Lifecycle::install();
	}
}
