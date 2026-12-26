<?php
/**
 * Plugin entry point.
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §9, ROADMAP).
 */
final class Plugin {

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Hook everything up, once.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		Lifecycle::register();
		Account\Endpoint::register();
		Account\SiteExport::register();
		Account\SiteImport::register();
		Account\SiteForms::register();
		Http\NoCache::register();
		Checkout\SiteChoice::register();
		Checkout\SiteSaver::register();
		Checkout\ClassicField::register();
		Checkout\BlockIntegration::register();
		OrderLinkUpkeep::register();
		Emails\EmailLine::register();
		Privacy::register();
		Jobs\RepairJob::register();
		Cli::register();
		Status::register();

		if ( ! is_admin() ) {
			Account\OrderDisplay::register();
		}

		if ( is_admin() ) {
			Admin\Screen::register();
			Admin\CustomerSites::register();
			Admin\OrderScreen::register();
			Admin\OrdersFilter::register();
		}

		// The action fires only when WooCommerce is active, at its init, which comes after plugins_loaded.
		add_action( 'before_woocommerce_init', array( self::class, 'declare_woocommerce_compatibility' ) );

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfportal_loaded' );
	}

	/**
	 * Tell WooCommerce the plugin works with its order tables (HPOS) and the cart and checkout blocks
	 * (STANDARDS §7.3).
	 */
	public static function declare_woocommerce_compatibility(): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', PERFPORTAL_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', PERFPORTAL_FILE, true );
		}
	}
}
