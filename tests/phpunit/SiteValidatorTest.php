<?php
/**
 * SiteValidator: fields, locale rules, caps (SPEC §8 F1).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests;

use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\SiteRepository;
use Performant\CustomerPortal\SiteValidator;
use WP_UnitTestCase;

/**
 * Covers SiteValidator with WooCommerce loaded and a store shipping to CA, GB and US.
 */
class SiteValidatorTest extends WP_UnitTestCase {

	const ALICE = 11;
	const BOB   = 12;

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::sites_table() . '`, `' . Lifecycle::links_table() . '`' ); // phpcs:ignore WordPress.DB
		Lifecycle::install();
		update_option( 'woocommerce_allowed_countries', 'specific' );
		update_option( 'woocommerce_specific_allowed_countries', array( 'CA', 'GB', 'US' ) );
		update_option( 'woocommerce_ship_to_countries', '' );
		WC()->countries = new \WC_Countries();
	}

	public function tear_down() {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS `' . Lifecycle::sites_table() . '`, `' . Lifecycle::links_table() . '`' ); // phpcs:ignore WordPress.DB
		delete_option( Lifecycle::OPT_VERSION );
		delete_option( Lifecycle::OPT_STATE );
		parent::tear_down();
	}

	private function post( $over = array() ) {
		return array_merge(
			array(
				'perfportal_name'      => 'Smith residence',
				'perfportal_reference' => 'J-104',
				'shipping_address_1'   => '12 Oak St',
				'shipping_city'        => 'Toronto',
				'shipping_state'       => 'ON',
				'shipping_postcode'    => 'm4c1a1',
				'shipping_country'     => 'CA',
			),
			$over
		);
	}

	private function add( $customer, $name ) {
		return SiteRepository::insert(
			$customer,
			array(
				'name'      => $name,
				'address_1' => '1 Main St',
				'city'      => 'Leeds',
				'country'   => 'GB',
			)
		);
	}

	public function test_a_good_form_has_no_errors_and_formats_the_postcode() {
		$result = SiteValidator::validate( $this->post(), self::ALICE );
		$this->assertSame( array(), $result['errors'] );
		$this->assertSame( 'M4C 1A1', $result['fields']['postcode'] );
		$this->assertSame( 'Smith residence', $result['fields']['name'] );
	}

	public function test_locale_rules() {
		$r = SiteValidator::validate( $this->post( array( 'shipping_state' => '' ) ), self::ALICE );
		$this->assertSame( 'Choose a state or county.', $r['errors']['state'] );

		$gb = $this->post(
			array(
				'shipping_country'  => 'GB',
				'shipping_state'    => '',
				'shipping_postcode' => 'LS1 4AP',
			)
		);
		$this->assertSame( array(), SiteValidator::validate( $gb, self::ALICE )['errors'] );

		$us = $this->post(
			array(
				'shipping_country'  => 'US',
				'shipping_state'    => 'ZZ',
				'shipping_postcode' => '90210',
			)
		);
		$this->assertArrayHasKey( 'state', SiteValidator::validate( $us, self::ALICE )['errors'] );

		$r = SiteValidator::validate( $this->post( array( 'shipping_postcode' => '12345' ) ), self::ALICE );
		$this->assertSame( 'Enter a valid postcode.', $r['errors']['postcode'] );

		$r = SiteValidator::validate( $this->post( array( 'shipping_country' => 'FR' ) ), self::ALICE );
		$this->assertSame( array( 'country' => 'Choose a country the store delivers to.' ), $r['errors'] );
	}

	public function test_required_fields_and_lengths() {
		$r = SiteValidator::validate( $this->post( array( 'perfportal_name' => '' ) ), self::ALICE );
		$this->assertSame( 'Enter a name for the job site.', $r['errors']['name'] );

		$r = SiteValidator::validate( $this->post( array( 'perfportal_name' => str_repeat( 'a', 101 ) ) ), self::ALICE );
		$this->assertSame( 'Job site name can be at most 100 characters.', $r['errors']['name'] );

		$r = SiteValidator::validate( $this->post( array( 'shipping_city' => '' ) ), self::ALICE );
		$this->assertStringStartsWith( 'Enter the ', $r['errors']['city'] );
	}

	public function test_name_unique_among_active_ignoring_case_except_itself() {
		$id = $this->add( self::ALICE, 'Smith Residence' );
		$r  = SiteValidator::validate( $this->post( array( 'perfportal_name' => 'smith residence' ) ), self::ALICE );
		$this->assertSame( 'You already have a job site called “smith residence”.', $r['errors']['name'] );
		$r = SiteValidator::validate( $this->post( array( 'perfportal_name' => 'Smith Residence' ) ), self::ALICE, $id );
		$this->assertArrayNotHasKey( 'name', $r['errors'] );
		$r = SiteValidator::validate( $this->post( array( 'perfportal_name' => 'Smith Residence' ) ), self::BOB );
		$this->assertArrayNotHasKey( 'name', $r['errors'] );
	}

	public function test_fields_for_a_country() {
		$fields = SiteValidator::fields( 'CA' );
		foreach ( array( 'first_name', 'last_name', 'phone' ) as $gone ) {
			$this->assertArrayNotHasKey( $gone, $fields );
		}
		$this->assertSame( array( 'name', 'reference' ), array_slice( array_keys( $fields ), 0, 2 ) );
		$this->assertSame( 'shipping_city', $fields['city']['input'] );
		$this->assertSame( 100, $fields['city']['maxlength'] );
		$this->assertArrayHasKey( 'ON', $fields['state']['options'] );
	}

	public function test_caps() {
		for ( $i = 0; $i < 200; $i++ ) {
			$this->add( self::ALICE, 'Site ' . $i );
		}
		$queries = array();
		add_filter(
			'query',
			function ( $sql ) use ( &$queries ) {
				$queries[] = $sql;
				return $sql;
			}
		);
		$this->assertSame( 'customer', SiteValidator::cap_reached( self::ALICE ) );
		foreach ( $queries as $sql ) {
			$this->assertStringNotContainsString( 'COUNT(*) FROM', str_replace( 'COUNT(*) AS n', '', $sql ) );
		}

		add_filter( 'perfportal_max_sites_per_customer', fn() => 300 );
		add_filter( 'perfportal_max_sites', fn() => 3 );
		$this->assertSame( 'store', SiteValidator::cap_reached( self::BOB ) );
		$this->assertSame( 300, SiteValidator::customer_cap() );
		$this->assertSame( 3, SiteValidator::store_cap() );
	}

	public function test_restore_error() {
		$id = $this->add( self::ALICE, 'Home' );
		SiteRepository::set_status( $id, self::ALICE, 'archived' );
		$site = SiteRepository::find_for_customer( $id, self::ALICE );
		$this->assertSame( '', SiteValidator::restore_error( $site, self::ALICE ) );
		$this->add( self::ALICE, 'home' );
		$this->assertSame( 'You already have an active job site called “Home”. Rename one first.', SiteValidator::restore_error( $site, self::ALICE ) );
	}
}
