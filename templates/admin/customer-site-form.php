<?php
/**
 * The add and edit form of a job site for shop staff (SPEC §8 F11), in WooCommerce's address form markup.
 *
 * Override it by copying it to yourtheme/performant-customer-portal/admin/customer-site-form.php.
 * It receives data already scoped to the customer and never queries.
 *
 * @package Performant\CustomerPortal
 *
 * @var array<string,array<string,mixed>> $fields     Field definitions by column (SiteValidator::fields()).
 * @var array<string,string>              $values     Values by column.
 * @var array<string,string>              $errors     Field errors by column.
 * @var int                               $customer   Customer user id.
 * @var int                               $site_id    The job site being edited, 0 for a new one.
 * @var string                            $form_error An error for the whole form.
 * @var string                            $cancel_url Where Cancel leads.
 * @var string                            $nonce      Nonce for the save action, keyed to the customer.
 * @var string                            $action_url The page's own address, where the form posts.
 */

defined( 'ABSPATH' ) || exit;

if ( '' !== $form_error ) {
	echo '<div class="notice notice-error inline"><p>' . esc_html( $form_error ) . '</p></div>';
}
?>
<form method="post" action="<?php echo esc_url( $action_url ); ?>" novalidate>
	<div class="woocommerce-address-fields">
		<div class="woocommerce-address-fields__field-wrapper">
			<?php
			foreach ( $fields as $perfportal_column => $perfportal_field ) {
				$perfportal_key   = (string) $perfportal_field['input'];
				$perfportal_error = $errors[ $perfportal_column ] ?? '';
				unset( $perfportal_field['input'] );
				$perfportal_field['country'] = $values['country'] ?? '';
				$perfportal_field['return']  = true;
				if ( '' !== $perfportal_error ) {
					$perfportal_field['class']             = array_merge( (array) ( $perfportal_field['class'] ?? array() ), array( 'woocommerce-invalid' ) );
					$perfportal_field['custom_attributes'] = array_merge(
						(array) ( $perfportal_field['custom_attributes'] ?? array() ),
						array(
							'aria-invalid'     => 'true',
							'aria-describedby' => $perfportal_key . '-error',
						)
					);
				}
				$perfportal_html = woocommerce_form_field( $perfportal_key, $perfportal_field, $values[ $perfportal_column ] ?? '' );
				if ( '' !== $perfportal_error ) {
					$perfportal_message = '<span class="checkout-inline-error-message" id="' . esc_attr( $perfportal_key . '-error' ) . '" role="alert">' . esc_html( $perfportal_error ) . '</span>';
					$perfportal_cut     = strrpos( (string) $perfportal_html, '</p>' );
					$perfportal_html    = false === $perfportal_cut ? $perfportal_html . $perfportal_message : substr_replace( (string) $perfportal_html, $perfportal_message, $perfportal_cut, 0 );
				}
				echo $perfportal_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- woocommerce_form_field() escapes its markup; the error is escaped above.
			}
			?>
		</div>
		<p>
			<input type="hidden" name="perfportal_action" value="save">
			<input type="hidden" name="perfportal_nonce" value="<?php echo esc_attr( $nonce ); ?>">
			<input type="hidden" name="perfportal_site_id" value="<?php echo esc_attr( (string) $site_id ); ?>">
			<button type="submit" class="button button-primary" name="perfportal_save" value="1"><?php esc_html_e( 'Save job site', 'performant-customer-portal-for-woocommerce' ); ?></button>
			<a href="<?php echo esc_url( $cancel_url ); ?>"><?php esc_html_e( 'Cancel', 'performant-customer-portal-for-woocommerce' ); ?></a>
		</p>
	</div>
</form>
