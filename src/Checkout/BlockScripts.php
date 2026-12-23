<?php
/**
 * The Checkout block's inner block: its scripts and the job sites it is given (SPEC §9, F3).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Checkout;

use Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface;

/**
 * Registered on woocommerce_blocks_checkout_block_registration. Loaded only when WooCommerce Blocks is.
 */
final class BlockScripts implements IntegrationInterface {

	const HANDLE = 'perfportal-checkout-block';

	/**
	 * Integration name; the data reaches the script as the setting `performant-portal_data`.
	 *
	 * @return string
	 */
	public function get_name() {
		return BlockIntegration::NAMESPACE_ID;
	}

	/**
	 * Register the block type and the scripts.
	 *
	 * @return void
	 */
	public function initialize() {
		register_block_type( dirname( PERFPORTAL_FILE ) . '/assets/blocks/job-site/block.json' );
		$deps = array( 'wc-blocks-checkout', 'wc-settings', 'wp-data', 'wp-element', 'wp-i18n' );
		// @phpstan-ignore argument.type
		wp_register_script( self::HANDLE, plugins_url( 'assets/js/checkout-block.js', PERFPORTAL_FILE ), $deps, PERFPORTAL_VERSION, true );
		// @phpstan-ignore argument.type
		wp_register_script( self::HANDLE . '-editor', plugins_url( 'assets/js/checkout-block-editor.js', PERFPORTAL_FILE ), array( 'wc-blocks-checkout', 'wp-block-editor', 'wp-blocks', 'wp-element', 'wp-i18n' ), PERFPORTAL_VERSION, true );
		wp_set_script_translations( self::HANDLE, 'performant-customer-portal-for-woocommerce' );
	}

	/**
	 * Front-end scripts: only for a customer with job sites (§15 question 2 records the guest fallback).
	 *
	 * @return string[]
	 */
	public function get_script_handles() {
		return $this->sites() ? array( self::HANDLE ) : array();
	}

	/**
	 * Editor scripts: the shop manager sees the block in the editor, for any shopper.
	 *
	 * @return string[]
	 */
	public function get_editor_script_handles() {
		return array( self::HANDLE . '-editor' );
	}

	/**
	 * The job sites: id, text and the seven address fields; never a customer id, never for a guest.
	 *
	 * @return array<string,mixed>
	 */
	public function get_script_data() {
		return array( 'sites' => $this->sites() );
	}

	/**
	 * The offered sites in the script's shape.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function sites(): array {
		$out = array();
		foreach ( SiteChoice::offered( get_current_user_id() ) as $site ) {
			$head  = array(
				'id'    => (int) $site['id'],
				'label' => ClassicField::label( $site ),
			);
			$out[] = $head + array_intersect_key( $site, array_flip( ClassicField::ADDRESS ) );
		}
		return $out;
	}
}
