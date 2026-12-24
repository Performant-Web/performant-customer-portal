<?php
/**
 * EmailLine: the job site line in WooCommerce's order emails (SPEC §8 F5).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests\Emails;

use Performant\CustomerPortal\Lifecycle;
use Performant\CustomerPortal\Settings;
use Performant\CustomerPortal\Tests\Account\PortalPageTestCase;

require_once dirname( __DIR__ ) . '/Account/PortalPageTestCase.php';

/**
 * Renders the real WooCommerce emails; nothing is delivered.
 */
class EmailLineTest extends PortalPageTestCase {

	/**
	 * Messages captured at wp_mail.
	 *
	 * @var string[]
	 */
	private $sent = array();

	/**
	 * Queries of ours seen.
	 *
	 * @var int
	 */
	private $queries = 0;

	/**
	 * Outbound HTTP request URLs seen.
	 *
	 * @var string[]
	 */
	private $http = array();

	public function set_up() {
		parent::set_up();
		\Performant\CustomerPortal\Emails\EmailLine::register();
		add_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10, 2 );
		$this->setting( true );
	}

	public function tear_down() {
		remove_all_filters( 'perfportal_enabled_for_user' );
		remove_all_filters( 'perfportal_site_label' );
		remove_filter( 'pre_wp_mail', array( $this, 'capture_mail' ), 10 );
		remove_filter( 'query', array( $this, 'count_query' ) );
		remove_filter( 'pre_http_request', array( $this, 'record_http' ), 10 );
		delete_option( Lifecycle::OPT_SETTINGS );
		Settings::forget_cache();
		parent::tear_down();
	}

	public function capture_mail( $pre, $atts ) {
		$this->sent[] = (string) $atts['message'];
		return true;
	}

	public function count_query( $sql ) {
		if ( false !== strpos( $sql, Lifecycle::links_table() ) || false !== strpos( $sql, Lifecycle::sites_table() ) ) {
			++$this->queries;
		}
		return $sql;
	}

	private function setting( $on ) {
		update_option( Lifecycle::OPT_SETTINGS, array( 'emails' => $on ) );
		Settings::forget_cache();
	}

	private function order( $customer = null ) {
		$order = new \WC_Order();
		$order->set_customer_id( $customer ?? $this->alice );
		$order->set_billing_email( 'alice@example.com' );
		$order->set_status( 'processing' );
		$order->save();
		return $order;
	}

	/**
	 * Both emails of an order, in one format: customer processing and admin new order.
	 *
	 * @param \WC_Order $order Order.
	 * @param bool      $plain Plain text.
	 * @return string[]
	 */
	private function emails( $order, $plain ) {
		$out     = array();
		$classes = array( 'WC_Email_Customer_Processing_Order', 'WC_Email_New_Order' );
		foreach ( $classes as $class ) {
			$email             = WC()->mailer()->get_emails()[ $class ];
			$email->object     = $order;
			$email->email_type = $plain ? 'plain' : 'html';
			$out[]             = $email->get_content();
		}
		return $out;
	}

	private function linked() {
		$order = $this->order();
		$this->link( $order->get_id(), $this->smith(), 'processing', '2026-01-01 00:00:00' );
		return $order;
	}

	public function test_setting_off_prints_nothing() {
		$this->setting( false );
		$order = $this->linked();
		foreach ( array( false, true ) as $plain ) {
			foreach ( $this->emails( $order, $plain ) as $body ) {
				$this->assertStringNotContainsString( 'Job site', $body );
			}
		}
	}

	public function test_line_once_in_each_email_and_format() {
		$order = $this->linked();
		foreach ( array( false, true ) as $plain ) {
			$emails = $this->emails( $order, $plain );
			$this->assertCount( 2, $emails );
			foreach ( $emails as $body ) {
				$this->assertSame( 1, substr_count( $body, 'Job site: Smith residence (J-104)' ) );
			}
		}
	}

	public function test_no_reference_no_brackets() {
		$order = $this->order();
		$this->link( $order->get_id(), $this->smith( array( 'reference' => '' ) ), 'processing', '2026-01-01 00:00:00' );
		$this->assertStringContainsString( 'Job site: Smith residence<', $this->emails( $order, false )[0] );
	}

	public function test_link_of_another_customer_prints_nothing() {
		global $wpdb;
		$order = $this->linked();
		$bob   = self::factory()->user->create();
		$wpdb->update( Lifecycle::links_table(), array( 'customer_id' => $bob ), array( 'order_id' => $order->get_id() ) ); // phpcs:ignore WordPress.DB
		foreach ( array( false, true ) as $plain ) {
			foreach ( $this->emails( $order, $plain ) as $body ) {
				$this->assertStringNotContainsString( 'Job site', $body );
			}
		}
	}

	public function test_disabled_user_and_guest() {
		$order = $this->linked();
		add_filter( 'perfportal_enabled_for_user', '__return_false' );
		Settings::forget_cache();
		foreach ( $this->emails( $order, false ) as $body ) {
			$this->assertStringNotContainsString( 'Job site', $body );
		}
		remove_all_filters( 'perfportal_enabled_for_user' );
		Settings::forget_cache();
		$guest = $this->order( 0 );
		add_filter( 'query', array( $this, 'count_query' ) );
		foreach ( $this->emails( $guest, false ) as $body ) {
			$this->assertStringNotContainsString( 'Job site', $body );
		}
		$this->assertSame( 0, $this->queries );
	}

	public function test_special_characters() {
		$order = $this->order();
		$this->link( $order->get_id(), $this->smith( array( 'name' => 'Smith & "Sons" 🏠' ) ), 'processing', '2026-01-01 00:00:00' );
		$html = $this->emails( $order, false )[0];
		$this->assertStringContainsString( 'Job site: Smith &amp; &quot;Sons&quot; 🏠 (J-104)', $html );
		$this->assertStringNotContainsString( '&amp;amp;', $html );
		$this->assertStringContainsString( 'Job site: Smith & "Sons" 🏠 (J-104)', $this->emails( $order, true )[0] );
	}

	public function test_label_filter_and_no_mail_of_ours() {
		$order = $this->linked();
		add_filter( 'perfportal_site_label', fn( $label, $site, $context ) => $context . ':' . $label, 10, 3 );
		$this->assertStringContainsString( 'Job site: email:Smith residence (J-104)', $this->emails( $order, false )[0] );
		$this->assertSame( array(), $this->sent, 'Rendering an email sends none.' );
	}

	public function test_triggered_emails_are_the_only_mail_and_no_http() {
		$order     = $this->linked();
		$mailers   = WC()->mailer()->get_emails();
		$triggered = array( $mailers['WC_Email_Customer_Processing_Order'], $mailers['WC_Email_New_Order'] );
		foreach ( $triggered as $email ) {
			$this->assertTrue( $email->is_enabled(), get_class( $email ) . ' must be enabled for the count to mean anything.' );
		}
		add_filter( 'pre_http_request', array( $this, 'record_http' ), 10, 3 );
		foreach ( $triggered as $email ) {
			$email->trigger( $order->get_id() );
		}
		remove_filter( 'pre_http_request', array( $this, 'record_http' ), 10 );
		$this->assertCount( count( $triggered ), $this->sent, 'One wp_mail call per email WooCommerce triggered.' );
		$this->assertSame( array(), $this->http, 'No outbound HTTP request.' );
		$this->assertStringContainsString( 'Job site: Smith residence (J-104)', $this->sent[0] );
	}

	public function record_http( $pre, $args, $url ) {
		$this->http[] = $url;
		return $pre;
	}
}
