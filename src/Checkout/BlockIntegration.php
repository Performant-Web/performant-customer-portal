<?php
/**
 * The Checkout block's server side: the Store API schema, the check and the link (SPEC §9, F3).
 *
 * @package Performant\CustomerPortal
 */

namespace Performant\CustomerPortal\Checkout;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;

/**
 * Registers `performant-portal.site_id` on the checkout request and acts on it.
 */
final class BlockIntegration {

	const NAMESPACE_ID = 'performant-portal';

	const ROUTE = '/wc/store/v1/checkout';

	/**
	 * The user logged in when the checkout request started.
	 *
	 * @var int
	 */
	private static int $request_user = 0;

	/**
	 * Hook the block checkout.
	 */
	public static function register(): void {
		if ( did_action( 'woocommerce_blocks_loaded' ) ) {
			self::on_blocks_loaded();
		} else {
			add_action( 'woocommerce_blocks_loaded', array( self::class, 'on_blocks_loaded' ) );
		}
		add_action( 'woocommerce_blocks_checkout_block_registration', array( self::class, 'register_block' ) );
		add_filter( 'rest_request_before_callbacks', array( self::class, 'record_user' ), 10, 3 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( self::class, 'on_update_order' ), 10, 2 );
	}

	/**
	 * Hand WooCommerce the inner block's integration.
	 *
	 * @param mixed $registry The checkout block's integration registry.
	 */
	public static function register_block( $registry ): void {
		if ( is_object( $registry ) && method_exists( $registry, 'register' ) ) {
			$registry->register( new BlockScripts() );
		}
	}

	/**
	 * Register the schema: two optional properties, in no response (no data_callback, empty context).
	 */
	public static function on_blocks_loaded(): void {
		if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
			return;
		}
		woocommerce_store_api_register_endpoint_data(
			array(
				'endpoint'        => 'checkout', // CheckoutSchema::IDENTIFIER.
				'namespace'       => self::NAMESPACE_ID,
				'schema_callback' => array( self::class, 'schema' ),
				'schema_type'     => ARRAY_A,
			)
		);
	}

	/**
	 * The extension's schema.
	 *
	 * @return array<string,mixed>
	 */
	public static function schema(): array {
		return array(
			'site_id'  => array(
				'description' => __( 'The job site chosen for the order.', 'performant-customer-portal-for-woocommerce' ),
				'type'        => array( 'integer', 'null' ),
				'context'     => array(),
				'optional'    => true,
				'arg_options' => array(
					'sanitize_callback' => static fn( $value ) => null === $value ? null : absint( $value ),
				),
			),
			'new_site' => array(
				'description' => __( 'A job site to save from the delivery address.', 'performant-customer-portal-for-woocommerce' ),
				'type'        => array( 'object', 'null' ),
				'context'     => array(),
				'optional'    => true,
				'properties'  => array(
					'name'      => array(
						'type'    => 'string',
						'context' => array(),
					),
					'reference' => array(
						'type'    => 'string',
						'context' => array(),
					),
				),
			),
		);
	}

	/**
	 * Remember who was logged in before WooCommerce can create and log in a user during this request.
	 *
	 * @param mixed $response Response so far.
	 * @param mixed $handler  Route handler.
	 * @param mixed $request  The request.
	 * @return mixed The response, untouched.
	 */
	public static function record_user( $response, $handler, $request ) {
		unset( $handler );
		if ( $request instanceof \WP_REST_Request && self::ROUTE === $request->get_route() ) {
			self::$request_user = get_current_user_id();
		}
		return $response;
	}

	/**
	 * Forget the recorded user.
	 */
	public static function forget(): void {
		self::$request_user = 0;
	}

	/**
	 * Check the choice and write the link, on every submission (the draft order is reused).
	 *
	 * @param mixed $order   The order.
	 * @param mixed $request The Store API request.
	 * @throws RouteException When the job site can't be used.
	 */
	public static function on_update_order( $order, $request ): void {
		if ( ! $order instanceof \WC_Order || ! $request instanceof \WP_REST_Request ) {
			return;
		}
		$extensions = $request['extensions'];
		$raw        = is_array( $extensions ) && is_array( $extensions[ self::NAMESPACE_ID ] ?? null ) ? ( $extensions[ self::NAMESPACE_ID ]['site_id'] ?? 0 ) : 0;
		$result     = SiteChoice::check( $raw, self::$request_user );
		if ( 'refused' === $result['state'] ) {
			throw new RouteException( 'perfportal_site', __( "That job site can't be used. Choose another, or No job site.", 'performant-customer-portal-for-woocommerce' ), 400 ); // phpcs:ignore WordPress.Security.EscapeOutput -- Not HTML; the Store API returns it as JSON.
		}
		// Checked before F3's write: a retry's draft is still linked to the job site the first try saved.
		$saving = self::check_new_site( $order, is_array( $extensions ) ? ( $extensions[ self::NAMESPACE_ID ] ?? null ) : null, $result['site_id'] );
		SiteChoice::write( $order, false );
		if ( $saving ) {
			SiteSaver::save( $order );
		}
	}

	/**
	 * F8: check `new_site` and keep the decision for SiteSaver::save(); anything but an object with a string name is "not ticked".
	 *
	 * @param \WC_Order $order   The draft order.
	 * @param mixed     $data     Our extension data.
	 * @param int       $chosen   The job site chosen, 0 for none.
	 * @return bool Whether new_site was sent, so save() is to run.
	 * @throws RouteException When the delivery address can't be saved.
	 */
	private static function check_new_site( \WC_Order $order, $data, int $chosen ): bool {
		SiteSaver::forget();
		$new_site = is_array( $data ) ? ( $data['new_site'] ?? null ) : null;
		if ( ! is_array( $new_site ) || ! is_string( $new_site['name'] ?? null ) ) {
			return false;
		}
		// The Store API fills an object property that was not sent with empty strings: that is "not ticked" too.
		if ( '' === trim( $new_site['name'] ) && '' === trim( (string) ( is_string( $new_site['reference'] ?? null ) ? $new_site['reference'] : '' ) ) ) {
			return false;
		}
		$error = SiteSaver::check_block( $order, $new_site, self::$request_user, $chosen );
		if ( '' !== $error ) {
			throw new RouteException( 'perfportal_new_site', $error, 400 ); // phpcs:ignore WordPress.Security.EscapeOutput -- Not HTML; the Store API returns it as JSON.
		}
		return true;
	}
}
