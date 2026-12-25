<?php
/**
 * SiteOrdersPage: the job site page's details and actions (SPEC §8 F1, F2).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests\Account;

use Performant\CustomerPortal\Account\Endpoint;
use Performant\CustomerPortal\SiteRepository;

require_once __DIR__ . '/PortalPageTestCase.php';

/**
 * Renders the job site page through Endpoint's dispatch.
 */
class SiteOrdersPageTest extends PortalPageTestCase {

	private function page_html( $id, $view = 'site', $orders_page = 1 ) {
		Endpoint::set_route(
			array(
				'view'        => $view,
				'site'        => SiteRepository::find_for_customer( $id, $this->alice ),
				'orders_page' => $orders_page,
			)
		);
		return $this->capture( array( Endpoint::class, 'content' ) );
	}

	public function test_active_job_site() {
		$html = $this->page_html( $this->smith() );
		$this->assertStringContainsString( '<h2>Smith residence</h2>', $html );
		$this->assertStringContainsString( 'Your reference: J-104', $html );
		$this->assertStringContainsString( '12 Main St', $html );
		$this->assertStringContainsString( 'TORONTO', strtoupper( $html ) );
		$this->assertStringContainsString( 'M4C 1A1', $html );
		$this->assertStringContainsString( '>Active<', $html );
		$this->assertStringContainsString( '>Edit<', $html );
		$this->assertStringContainsString( 'value="archive"', $html );
		$this->assertStringContainsString( 'value="remove"', $html );
		$this->assertStringNotContainsString( 'can&#039;t be removed', $html );
	}

	public function test_any_link_row_hides_remove() {
		foreach ( array( 'completed', 'trash' ) as $i => $status ) {
			$id = $this->smith( array( 'name' => 'Site ' . $status ) );
			$this->link( 10 + $i, $id, $status, '2026-01-01 00:00:00' );
			$html = $this->page_html( $id );
			$this->assertStringNotContainsString( 'value="remove"', $html, $status );
			$this->assertStringContainsString( 'This job site has orders in the store&#039;s records, so it can&#039;t be removed. Archive it instead.', $html, $status );
		}
	}

	public function test_archived_job_site() {
		$id = $this->smith();
		SiteRepository::set_status( $id, $this->alice, 'archived' );
		$html = $this->page_html( $id );
		$this->assertStringContainsString( '>Archived<', $html );
		$this->assertStringContainsString( 'value="restore"', $html );
		$this->assertStringNotContainsString( '>Edit<', $html );
		$this->assertStringNotContainsString( 'Restore it to edit it.', $html );

		$edit = $this->page_html( $id, 'edit' );
		$this->assertStringContainsString( 'Restore it to edit it.', $edit );
		$this->assertStringNotContainsString( 'name="perfportal_action" value="save"', $edit );
	}

	public function test_edit_route_of_active_job_site_draws_the_form() {
		$html = $this->page_html( $this->smith(), 'edit' );
		$this->assertStringContainsString( 'name="perfportal_action" value="save"', $html );
	}

	private function order_rows( $html ) {
		return substr_count( $html, 'class="woocommerce-orders-table__row order"' );
	}

	private function order( $customer, $status, $created ) {
		$order = new \WC_Order();
		$order->set_customer_id( $customer );
		$order->set_status( $status );
		$order->set_total( '12.50' );
		$order->set_date_created( $created );
		$order->save();
		return $order;
	}

	private function linked( $site, $customer, $status, $created ) {
		$order = $this->order( $customer, $status, $created );
		$this->link( $order->get_id(), $site, $status, gmdate( 'Y-m-d H:i:s', strtotime( $created ) ) );
		return $order;
	}

	public function test_lists_orders_newest_first_without_trashed() {
		$site    = $this->smith();
		$first   = $this->linked( $site, $this->alice, 'processing', '2026-01-01 10:00:00' );
		$second  = $this->linked( $site, $this->alice, 'completed', '2026-02-01 10:00:00' );
		$trashed = $this->linked( $site, $this->alice, 'trash', '2026-03-01 10:00:00' );
		$html    = $this->page_html( $site );
		$this->assertSame( 2, $this->order_rows( $html ) );
		$this->assertLessThan( strpos( $html, '#' . $first->get_id() . '<' ), strpos( $html, '#' . $second->get_id() . '<' ) );
		$this->assertStringNotContainsString( '#' . $trashed->get_id() . '<', $html );
		$this->assertStringContainsString( 'Processing', $html );
		$this->assertStringContainsString( 'Completed', $html );
		$this->assertStringContainsString( '12.50', $html );
		$this->assertStringContainsString( esc_url( $second->get_view_order_url() ), $html );
		$this->assertStringContainsString( 'woocommerce-MyAccount-orders', $html );
		$this->assertStringNotContainsString( 'value="remove"', $html );
	}

	/**
	 * Themes whose responsive table CSS hides `tbody th` dropped the order number on phones (#123).
	 */
	public function test_first_cell_is_a_labelled_td_with_the_order_number() {
		$site  = $this->smith();
		$order = $this->linked( $site, $this->alice, 'processing', '2026-01-01 10:00:00' );
		$dom   = new \DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8"?>' . $this->page_html( $site ) );
		libxml_clear_errors();
		$xpath = new \DOMXPath( $dom );
		$this->assertSame( 0, $xpath->query( '//tbody//th' )->length );
		$this->assertSame( 1, $xpath->query( '//tbody/tr' )->length );
		$links = $xpath->query( '//tbody/tr/*[1][self::td][@class="woocommerce-orders-table__cell"][@data-title="Order"]/*[1][self::a]' );
		$this->assertSame( 1, $links->length );
		$this->assertSame( '#' . $order->get_id(), trim( $xpath->evaluate( 'string(.)', $links->item( 0 ) ) ) );
		$this->assertSame( $order->get_view_order_url(), $links->item( 0 )->getAttribute( 'href' ) );
	}

	public function test_pages_of_twenty() {
		$site = $this->smith();
		for ( $i = 1; $i <= 45; $i++ ) {
			$this->linked( $site, $this->alice, 'completed', gmdate( 'Y-m-d H:i:s', 1700000000 + $i * 60 ) );
		}
		$this->assertSame( 20, $this->order_rows( $this->page_html( $site, 'site', 1 ) ) );
		$this->assertSame( 20, $this->order_rows( $this->page_html( $site, 'site', 2 ) ) );
		$last = $this->page_html( $site, 'site', 3 );
		$this->assertSame( 5, $this->order_rows( $last ) );
		$this->assertStringContainsString( 'orders-page=2', $last );
		$past = $this->page_html( $site, 'site', 4 );
		$this->assertSame( 0, $this->order_rows( $past ) );
		$this->assertStringContainsString( 'No orders for this job site yet.', $past );
	}

	public function test_another_customers_order_is_left_out() {
		$site = $this->smith();
		$bob  = self::factory()->user->create();
		$this->linked( $site, $bob, 'completed', '2026-01-01 10:00:00' );
		$html = $this->page_html( $site );
		$this->assertSame( 0, $this->order_rows( $html ) );
		$this->assertStringContainsString( 'Choose it at checkout on your next order.', $html );
	}

	public function test_empty_shows_remove_and_archived_still_lists() {
		$site = $this->smith();
		$html = $this->page_html( $site );
		$this->assertStringContainsString( 'No orders for this job site yet. Choose it at checkout on your next order.', $html );
		$this->assertStringContainsString( 'value="remove"', $html );

		$this->linked( $site, $this->alice, 'completed', '2026-01-01 10:00:00' );
		SiteRepository::set_status( $site, $this->alice, 'archived' );
		$this->assertSame( 1, $this->order_rows( $this->page_html( $site ) ) );
	}

	public function test_queries_of_ours_for_a_page_of_twenty() {
		$site = $this->smith();
		for ( $i = 1; $i <= 20; $i++ ) {
			$this->linked( $site, $this->alice, 'completed', gmdate( 'Y-m-d H:i:s', 1700000000 + $i * 60 ) );
		}
		$n      = 0;
		$filter = function ( $sql ) use ( &$n ) {
			if ( false !== strpos( $sql, \Performant\CustomerPortal\Lifecycle::links_table() ) || false !== strpos( $sql, \Performant\CustomerPortal\Lifecycle::sites_table() ) ) {
				++$n;
			}
			return $sql;
		};
		add_filter( 'query', $filter );
		$this->page_html( $site );
		remove_filter( 'query', $filter );
		$this->assertLessThanOrEqual( 3, $n, 'the job site, the page of ids and one count' );
	}
}
