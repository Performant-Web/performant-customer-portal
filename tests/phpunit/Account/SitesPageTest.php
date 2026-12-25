<?php
/**
 * SitesPage: the list and the forms (SPEC §8 F1, §10).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests\Account;

use Performant\CustomerPortal\Account\Endpoint;
use Performant\CustomerPortal\Account\SitesPage;
use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\SiteRepository;

require_once __DIR__ . '/PortalPageTestCase.php';

/**
 * Renders the templates against real tables.
 */
class SitesPageTest extends PortalPageTestCase {

	private function list_html( $view = 'list', $page = 1 ) {
		return $this->capture(
			function () use ( $view, $page ) {
				SitesPage::render_list(
					array(
						'view' => $view,
						'page' => $page,
					)
				);
			}
		);
	}

	public function test_empty_list() {
		$html = $this->list_html();
		$this->assertStringContainsString( 'You haven&#039;t added any job sites yet. Add one, then choose it at checkout to keep each job&#039;s orders together.', $html );
		$this->assertStringContainsString( 'Add a job site', $html );
		$this->assertStringContainsString( esc_url( Endpoint::url( 'new/' ) ), $html );
		$this->assertStringNotContainsString( 'Archived job sites (', $html );
		$this->assertStringContainsString( 'Orders without a job site are in <a href="' . esc_url( wc_get_account_endpoint_url( 'orders' ) ) . '">Orders</a>.', $html );
	}

	public function test_one_row_without_orders() {
		$this->smith();
		$html = $this->list_html();
		$this->assertSame( 1, $this->row_count( $html ) );
		$this->assertStringContainsString( 'Smith residence', $html );
		$this->assertStringContainsString( 'J-104', $html );
		$this->assertStringContainsString( 'Toronto, M4C 1A1', $html );
		$this->assertMatchesRegularExpression( '#data-title="Orders">0</td>#', $html );
		$this->assertMatchesRegularExpression( '#data-title="Open">0</td>#', $html );
		$this->assertMatchesRegularExpression( '#data-title="Last order">—</td>#', $html );
		$this->assertStringContainsString( '>Edit<', $html );
		$this->assertStringContainsString( 'name="perfportal_action" value="archive"', $html );
	}

	/**
	 * Themes whose responsive table CSS hides `tbody th` dropped the name on phones (#123): the first cell is a td.
	 */
	public function test_first_cell_is_a_labelled_td_with_the_name_and_reference() {
		$this->smith();
		$this->smith(
			array(
				'name'      => 'Lake house',
				'reference' => '',
			)
		);
		$dom = new \DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8"?>' . $this->list_html() );
		libxml_clear_errors();
		$xpath = new \DOMXPath( $dom );
		$this->assertSame( 0, $xpath->query( '//tbody//th' )->length );
		$first = '//tbody/tr/*[1][self::td][@class="woocommerce-orders-table__cell"][@data-title="Job site"]';
		$this->assertSame( 2, $xpath->query( $first )->length );
		$this->assertSame( 2, $xpath->query( $first . '/*[1][self::a]' )->length );
		$texts = array();
		foreach ( $xpath->query( $first ) as $cell ) {
			$texts[] = trim( preg_replace( '/\s+/', ' ', $xpath->evaluate( 'string(.)', $cell ) ) );
		}
		sort( $texts );
		$this->assertSame( array( 'Lake house', 'Smith residence J-104' ), $texts );
	}

	public function test_row_counts_and_last_order_date() {
		$site = $this->smith();
		$this->link( 1, $site, 'processing', '2026-03-01 10:00:00' );
		$this->link( 2, $site, 'completed', '2026-05-09 10:00:00' );
		$html = $this->list_html();
		$this->assertMatchesRegularExpression( '#data-title="Orders">2</td>#', $html );
		$this->assertMatchesRegularExpression( '#data-title="Open">1</td>#', $html );
		$date = wp_date( get_option( 'date_format' ), strtotime( '2026-05-09 10:00:00 UTC' ) );
		$this->assertStringContainsString( 'data-title="Last order">' . esc_html( $date ) . '</td>', $html );
	}

	public function test_paging_and_query_budget() {
		$this->many( 21 );
		$ours  = 0;
		$count = function ( $sql ) use ( &$ours ) {
			if ( false !== strpos( $sql, Lifecycle::sites_table() ) || false !== strpos( $sql, Lifecycle::links_table() ) ) {
				++$ours;
			}
			return $sql;
		};
		add_filter( 'query', $count );
		$first = $this->list_html( 'list', 1 );
		remove_filter( 'query', $count );
		$this->assertLessThanOrEqual( 3, $ours );
		$this->assertSame( 20, $this->row_count( $first ) );
		$this->assertStringContainsString( 'sites-page=2', $first );
		$second = $this->list_html( 'list', 2 );
		$this->assertSame( 1, $this->row_count( $second ) );
		$this->assertStringContainsString( 'Site 021', $second );
		$this->assertStringContainsString( 'Previous', $second );
	}

	public function test_archived_view() {
		$this->smith();
		$id = $this->smith( array( 'name' => 'Old yard' ) );
		SiteRepository::set_status( $id, $this->alice, 'archived' );
		$this->assertStringContainsString( 'Archived job sites (1)', $this->list_html() );
		$html = $this->list_html( 'archived' );
		$this->assertSame( 1, $this->row_count( $html ) );
		$this->assertStringContainsString( 'Old yard', $html );
		$this->assertStringContainsString( 'name="perfportal_action" value="restore"', $html );
		$this->assertStringNotContainsString( '>Edit<', $html );
		$this->assertStringContainsString( 'Back to job sites', $html );
	}

	public function test_no_archived_job_sites() {
		$this->smith();
		$this->assertStringContainsString( 'No archived job sites.', $this->list_html( 'archived' ) );
	}

	public function test_customer_cap_replaces_add() {
		$this->many( 200 );
		$html = $this->list_html();
		$this->assertStringContainsString( 'You&#039;ve reached 200 job sites. Only job sites with no orders in the store&#039;s records can be removed.', $html );
		$this->assertStringNotContainsString( 'Add a job site', $html );
	}

	public function test_form_for_canada_with_errors_refilled() {
		$html = $this->capture(
			function () {
				SitesPage::render_form(
					array( 'view' => 'new' ),
					array(
						'name'    => 'Bob\'s "big" yard & co 🏗',
						'country' => 'CA',
						'city'    => '',
					),
					array( 'city' => 'Enter the town / city.' )
				);
			}
		);
		$this->assertStringContainsString( 'name="shipping_state"', $html );
		$this->assertStringContainsString( 'Ontario', $html );
		$this->assertStringNotContainsString( 'shipping_first_name', $html );
		$this->assertStringContainsString( 'value="Bob&#039;s &quot;big&quot; yard &amp; co 🏗"', $html );
		$this->assertStringNotContainsString( '"big" yard', $html );
		$this->assertMatchesRegularExpression( '#aria-describedby="shipping_city-error".*<span class="checkout-inline-error-message" id="shipping_city-error" role="alert">Enter the town / city.</span>#s', $html );
		$this->assertStringContainsString( 'name="perfportal_action" value="save"', $html );
		$this->assertStringContainsString( 'name="perfportal_site_id" value="0"', $html );
		$this->assertStringContainsString( 'Save job site', $html );
	}

	public function test_edit_form_is_filled_from_the_job_site() {
		$id   = $this->smith();
		$html = $this->capture(
			function () use ( $id ) {
				SitesPage::render_form(
					array(
						'view' => 'edit',
						'site' => SiteRepository::find_for_customer( $id, $this->alice ),
					)
				);
			}
		);
		$this->assertStringContainsString( 'value="Smith residence"', $html );
		$this->assertStringContainsString( 'name="perfportal_site_id" value="' . $id . '"', $html );
		$this->assertStringContainsString( esc_url( Endpoint::url( $id . '/' ) ), $html );
	}

	public function test_edit_form_asks_for_a_country_the_store_no_longer_ships_to() {
		update_option( 'woocommerce_allowed_countries', 'specific' );
		update_option( 'woocommerce_specific_allowed_countries', array( 'CA' ) );
		$id   = SiteRepository::insert(
			$this->alice,
			array(
				'name'    => 'Miami yard',
				'country' => 'US',
			)
		);
		$html = $this->capture(
			function () use ( $id ) {
				SitesPage::render_form(
					array(
						'view' => 'edit',
						'site' => SiteRepository::find_for_customer( $id, $this->alice ),
					)
				);
			}
		);
		$this->assertDoesNotMatchRegularExpression( '#<option value="[^"]+"[^>]*selected#', $html );
		$this->assertMatchesRegularExpression( '#<select[^>]*name="shipping_country"#', $html );
		$this->assertMatchesRegularExpression( '#<select[^>]*name="shipping_country"[^>]*class="[^"]*\bcountry_to_state\b#', $html );
		$this->assertMatchesRegularExpression( '#<p class="[^"]*\baddress-field\b[^"]*"[^>]*id="shipping_country_field"#', $html );
		$this->assertMatchesRegularExpression( '#<option value=""[^>]*>Select a country / region…</option>#', $html );
		$this->assertStringContainsString( 'value="Miami yard"', $html );
	}

	public function test_list_still_shows_a_job_site_in_a_country_no_longer_shipped_to() {
		update_option( 'woocommerce_allowed_countries', 'specific' );
		update_option( 'woocommerce_specific_allowed_countries', array( 'CA' ) );
		$us = SiteRepository::insert(
			$this->alice,
			array(
				'name'      => 'Miami yard',
				'address_1' => '1 Ocean Dr',
				'city'      => 'Miami',
				'postcode'  => '33101',
				'country'   => 'US',
			)
		);
		$this->link( 1, $us, 'completed', '2026-05-09 10:00:00' );
		$this->link( 2, $us, 'processing', '2026-05-10 10:00:00' );
		$html = $this->list_html();
		$this->assertSame( 1, $this->row_count( $html ) );
		$this->assertStringContainsString( 'Miami yard', $html );
		$this->assertStringContainsString( 'Miami, 33101', $html );
		$this->assertMatchesRegularExpression( '#data-title="Orders">2</td>#', $html );
		$this->assertMatchesRegularExpression( '#data-title="Open">1</td>#', $html );
	}

	public function test_form_error_is_a_notice() {
		$html = $this->capture(
			function () {
				SitesPage::render_form( array( 'view' => 'new' ), null, array(), 'The store has reached its limit.' );
			}
		);
		$this->assertStringContainsString( 'woocommerce-error', $html );
		$this->assertStringContainsString( 'The store has reached its limit.', $html );
	}

	public function test_endpoint_dispatches_the_list() {
		Endpoint::set_route(
			array(
				'view' => 'list',
				'page' => 1,
			)
		);
		$html = $this->capture( array( Endpoint::class, 'content' ) );
		$this->assertStringContainsString( 'Add a job site', $html );
	}

	public function test_theme_override_is_used() {
		$theme = get_temp_dir() . 'perfportal-theme-' . wp_generate_password( 6, false );
		wp_mkdir_p( $theme . '/performant-customer-portal/myaccount' );
		file_put_contents( $theme . '/performant-customer-portal/myaccount/job-sites.php', '<p>THEME OVERRIDE</p>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$dir = function () use ( $theme ) {
			return $theme;
		};
		add_filter( 'stylesheet_directory', $dir );
		add_filter( 'template_directory', $dir );
		wp_cache_flush();
		$html = $this->list_html();
		remove_filter( 'stylesheet_directory', $dir );
		remove_filter( 'template_directory', $dir );
		unlink( $theme . '/performant-customer-portal/myaccount/job-sites.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->assertStringContainsString( 'THEME OVERRIDE', $html );
	}
}
