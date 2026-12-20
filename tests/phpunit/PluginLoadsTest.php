<?php
/**
 * Smoke test: the plugin bootstraps inside WordPress.
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Tests;

use Performant\CustomerPortal\Plugin;
use WP_UnitTestCase;

/**
 * Covers the bootstrap file.
 */
class PluginLoadsTest extends WP_UnitTestCase {

	public function test_constants_are_defined() {
		$this->assertTrue( defined( 'PERFPORTAL_VERSION' ) );
		$this->assertTrue( defined( 'PERFPORTAL_FILE' ) );
		$this->assertTrue( defined( 'PERFPORTAL_DIR' ) );
		$this->assertFileExists( PERFPORTAL_FILE );
	}

	public function test_version_constant_matches_the_header_and_the_readme() {
		$data = get_plugin_data( PERFPORTAL_FILE, false, false );
		$this->assertSame( $data['Version'], PERFPORTAL_VERSION );
		$this->assertStringContainsString( 'Stable tag: ' . PERFPORTAL_VERSION . "\n", (string) file_get_contents( PERFPORTAL_DIR . '/readme.txt' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local file.
	}

	public function test_classes_autoload() {
		$this->assertTrue( class_exists( Plugin::class ) );
	}

	public function test_boot_runs_once() {
		Plugin::boot();
		$this->assertSame( 1, did_action( 'perfportal_loaded' ) );
	}

	public function test_woocommerce_features_are_declared_compatible() {
		if ( ! class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			$this->markTestSkipped( 'WooCommerce is not loaded.' );
		}
		$basename = plugin_basename( PERFPORTAL_FILE );
		foreach ( array( 'custom_order_tables', 'cart_checkout_blocks' ) as $feature ) {
			$compatible = \Automattic\WooCommerce\Utilities\FeaturesUtil::get_compatible_plugins_for_feature( $feature );
			$this->assertContains( $basename, $compatible['compatible'], $feature );
		}
	}
}
