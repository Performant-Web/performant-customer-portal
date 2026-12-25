<?php
/**
 * The Checkout block's inner block: its scripts and the job sites it is given (SPEC §9, F3).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Checkout;

use Performant\CustomerPortal\SiteValidator;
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
	 * Front-end scripts: for a logged-in customer the setting and the filter allow, with or without job sites (F8).
	 *
	 * @return string[]
	 */
	public function get_script_handles() {
		return SiteChoice::active_for( get_current_user_id() ) ? array( self::HANDLE ) : array();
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
	 * The job sites: id, text and the seven address fields; never a customer id. `canSave` is true under the
	 * customer cap (counted from the sites offered, no extra query; the server checks the cap on submit anyway).
	 * Nothing for a guest, the setting off or the filter refusing.
	 *
	 * @return array<string,mixed>
	 */
	public function get_script_data() {
		if ( ! SiteChoice::active_for( get_current_user_id() ) ) {
			return array();
		}
		$sites = $this->sites();
		return array(
			'sites'   => $sites,
			'canSave' => count( $sites ) < SiteValidator::customer_cap(),
		);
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
