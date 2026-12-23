<?php
/**
 * Settings: the four settings, Keep data and the per-user switch (SPEC §8 F6, §9).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests;

use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\Settings;
use WP_Error;
use WP_UnitTestCase;
use WP_User;

/**
 * Covers Settings on a single site.
 */
class SettingsTest extends WP_UnitTestCase {

	const DOMAIN = 'performant-customer-portal-for-woocommerce';

	public function set_up() {
		parent::set_up();
		$this->clear_options();
		Settings::forget_cache();
	}

	public function tear_down() {
		$this->clear_options();
		Settings::forget_cache();
		parent::tear_down();
	}

	private function clear_options() {
		foreach ( array( Lifecycle::OPT_SETTINGS, Lifecycle::OPT_KEEP, Lifecycle::OPT_STATE, Lifecycle::OPT_VERSION ) as $option ) {
			delete_option( $option );
		}
	}

	/**
	 * A clean input as the form posts it: every field, checkboxes present only when ticked.
	 *
	 * @param array<string,string> $overrides Fields to replace.
	 * @return array<string,string>
	 */
	private function input( array $overrides = array() ) {
		return array_merge(
			array(
				'label'    => 'Job sites',
				'slug'     => 'job-sites',
				'checkout' => '1',
				'emails'   => '',
			),
			$overrides
		);
	}

	public function test_defaults_when_nothing_is_saved() {
		$this->assertSame(
			array(
				'label'    => 'Job sites',
				'slug'     => 'job-sites',
				'checkout' => true,
				'emails'   => false,
			),
			Settings::get()
		);
		$this->assertSame( 'Job sites', Settings::label() );
		$this->assertSame( 'job-sites', Settings::slug() );
		$this->assertTrue( Settings::checkout() );
		$this->assertFalse( Settings::emails() );
		$this->assertFalse( Settings::keep_data() );
	}

	public function test_a_garbage_option_falls_back_to_the_defaults() {
		update_option( Lifecycle::OPT_SETTINGS, 'not an array', true );
		$this->assertSame( 'job-sites', Settings::slug() );
	}

	public function test_the_default_label_is_translated() {
		$translate = static function ( $translation, $text, $domain ) {
			return ( 'Job sites' === $text && self::DOMAIN === $domain ) ? 'Chantiers' : $translation;
		};
		add_filter( 'gettext', $translate, 10, 3 );

		$this->assertSame( 'Chantiers', Settings::label() );

		remove_filter( 'gettext', $translate, 10 );
	}

	public function test_sanitize_trims_and_cuts_the_label_to_forty_characters() {
		$clean = Settings::sanitize( $this->input( array( 'label' => '  My Jobs  ' ) ) );
		$this->assertSame( 'My Jobs', $clean['label'] );

		$clean = Settings::sanitize( $this->input( array( 'label' => str_repeat( 'a', 41 ) ) ) );
		$this->assertSame( str_repeat( 'a', 40 ), $clean['label'] );
	}

	public function test_sanitize_turns_an_empty_label_into_the_default() {
		$clean = Settings::sanitize( $this->input( array( 'label' => '   ' ) ) );
		$this->assertSame( 'Job sites', $clean['label'] );
	}

	public function test_sanitize_accepts_and_refuses_slugs() {
		$this->assertSame( 'projects-2', Settings::sanitize( $this->input( array( 'slug' => 'projects-2' ) ) )['slug'] );
		$this->assertSame( 'jobs', Settings::sanitize( $this->input( array( 'slug' => ' JOBS ' ) ) )['slug'] );
		$this->assertSame(
			str_repeat( 'a', 40 ),
			Settings::sanitize( $this->input( array( 'slug' => str_repeat( 'a', 40 ) ) ) )['slug']
		);

		foreach ( array( 'Job Sites', 'job_sites', '-jobs', 'jobs-', 'jobs--x', '', str_repeat( 'a', 41 ) ) as $slug ) {
			$result = Settings::sanitize( $this->input( array( 'slug' => $slug ) ) );
			$this->assertInstanceOf( WP_Error::class, $result, "slug '{$slug}' should be refused" );
			$this->assertSame( 'perfportal_bad_slug', $result->get_error_code() );
		}
	}

	public function test_sanitize_reads_checkboxes_by_presence() {
		$clean = Settings::sanitize(
			$this->input(
				array(
					'checkout' => '',
					'emails'   => '1',
				)
			)
		);
		$this->assertFalse( $clean['checkout'] );
		$this->assertTrue( $clean['emails'] );
	}

	public function test_saving_the_defaults_stores_an_empty_array() {
		Settings::save( Settings::sanitize( $this->input() ), false );
		$this->assertSame( array(), get_option( Lifecycle::OPT_SETTINGS ) );
	}

	public function test_saving_changed_values_stores_only_those_keys() {
		Settings::save(
			Settings::sanitize(
				$this->input(
					array(
						'label'  => 'Sites',
						'emails' => '1',
					)
				)
			),
			false
		);
		$stored = get_option( Lifecycle::OPT_SETTINGS );
		$this->assertSame( array( 'label', 'emails' ), array_keys( $stored ) );
		$this->assertSame( 'Sites', Settings::label() );
		$this->assertTrue( Settings::emails() );
	}

	public function test_keep_data_is_stored_with_autoload_off() {
		Settings::save( Settings::sanitize( $this->input() ), true );
		$this->assertTrue( Settings::keep_data() );
		$this->assertSame( 'off', $this->autoload_of( Lifecycle::OPT_KEEP ) );
		$this->assertSame( 'on', $this->autoload_of( Lifecycle::OPT_SETTINGS ) );
	}

	private function autoload_of( $option ) {
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", $option ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_a_slug_change_schedules_a_rewrite_flush_and_a_label_change_does_not() {
		Settings::save( Settings::sanitize( $this->input( array( 'label' => 'Sites' ) ) ), false );
		$this->assertArrayNotHasKey( 'flush_rewrite', Lifecycle::state() );

		Settings::save( Settings::sanitize( $this->input( array( 'slug' => 'projects' ) ) ), false );
		$this->assertTrue( Lifecycle::state()['flush_rewrite'] );
	}

	public function test_the_largest_settings_fit_under_500_bytes_with_the_version() {
		update_option( Lifecycle::OPT_VERSION, Lifecycle::DB_VERSION, true );
		Settings::save(
			Settings::sanitize(
				$this->input(
					array(
						'label'    => str_repeat( 'W', 40 ),
						'slug'     => str_repeat( 'w', 40 ),
						'checkout' => '1',
						'emails'   => '1',
					)
				)
			),
			false
		);
		$bytes = strlen( maybe_serialize( get_option( Lifecycle::OPT_SETTINGS ) ) ) + strlen( maybe_serialize( get_option( Lifecycle::OPT_VERSION ) ) );
		$this->assertLessThan( 500, $bytes );
	}

	public function test_enabled_for_user_is_false_for_zero_and_true_for_a_subscriber() {
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->assertFalse( Settings::enabled_for_user( 0 ) );
		$this->assertTrue( Settings::enabled_for_user( $user_id ) );
	}

	public function test_enabled_for_user_is_false_for_a_user_that_does_not_exist() {
		$this->assertFalse( Settings::enabled_for_user( 987654 ) );
	}

	public function test_the_filter_can_refuse_a_customer_and_receives_the_user() {
		$user_id  = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$received = null;
		$refuse   = static function ( $enabled, $user ) use ( &$received ) {
			$received = $user;
			return false;
		};
		add_filter( 'perfportal_enabled_for_user', $refuse, 10, 2 );

		$this->assertFalse( Settings::enabled_for_user( $user_id ) );
		$this->assertInstanceOf( WP_User::class, $received );
		$this->assertSame( $user_id, $received->ID );

		remove_filter( 'perfportal_enabled_for_user', $refuse, 10 );
	}
}
