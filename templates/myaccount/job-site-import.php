<?php
/**
 * The job sites import page (SPEC §8 F9).
 *
 * Override it by copying it to yourtheme/performant-customer-portal/myaccount/job-site-import.php.
 *
 * @package Performant\CustomerPortal
 *
 * @var string $action Where the form posts to.
 * @var string $back   The job sites list.
 * @var string $nonce  Nonce for the form.
 */

defined( 'ABSPATH' ) || exit;
?>
<form method="post" action="<?php echo esc_url( $action ); ?>" enctype="multipart/form-data">
	<p><?php esc_html_e( 'Choose a CSV file exported from this page, up to 100 KB, with the columns name, address_1, city and country. Every row is added as a new active job site, and nothing is added unless every row is valid.', 'performant-customer-portal-for-woocommerce' ); ?></p>
	<p>
		<label for="perfportal_file"><?php esc_html_e( 'CSV file', 'performant-customer-portal-for-woocommerce' ); ?></label>
		<input type="file" id="perfportal_file" name="perfportal_file" accept=".csv,text/csv">
	</p>
	<p>
		<input type="hidden" name="perfportal_nonce" value="<?php echo esc_attr( $nonce ); ?>">
		<input type="hidden" name="perfportal_action" value="import">
		<button type="submit" class="woocommerce-button button"><?php esc_html_e( 'Import job sites', 'performant-customer-portal-for-woocommerce' ); ?></button>
		<a href="<?php echo esc_url( $back ); ?>"><?php esc_html_e( 'Cancel', 'performant-customer-portal-for-woocommerce' ); ?></a>
	</p>
</form>
