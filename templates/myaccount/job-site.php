<?php
/**
 * The job site page: details, actions and its orders (SPEC §8 F1, F2).
 *
 * Override it by copying it to yourtheme/performant-customer-portal/myaccount/job-site.php.
 * It receives data already scoped to the customer and never queries.
 *
 * @package Performant\CustomerPortal
 *
 * @var array<string,mixed> $site      The job site.
 * @var bool                $has_links Whether any order link row points at it (then it can't be removed).
 * @var string              $notice    A notice to show first.
 * @var string              $address   The formatted address (WooCommerce's HTML).
 * @var string              $nonce     Nonce for the action forms.
 * @var array[]             $orders       Rows of this page of orders: number, url, date, status, total.
 * @var int                 $orders_page  The current page of orders.
 * @var int                 $orders_pages How many pages of orders there are.
 */

use Performant\CustomerPortal\Account\Endpoint;

defined( 'ABSPATH' ) || exit;

$perfportal_id       = (int) $site['id'];
$perfportal_archived = 'archived' === $site['status'];
$perfportal_page_url = Endpoint::url( $perfportal_id . '/' );

if ( '' !== $notice ) {
	wc_print_notice( esc_html( $notice ), 'notice' );
}
?>
<section class="perfportal-job-site">
	<h2><?php echo esc_html( (string) $site['name'] ); ?></h2>
	<?php if ( '' !== (string) $site['reference'] ) : ?>
		<p>
			<?php
			/* translators: %s: the customer's own reference for the job site, e.g. J-104. */
			echo esc_html( sprintf( __( 'Your reference: %s', 'performant-customer-portal-for-woocommerce' ), (string) $site['reference'] ) );
			?>
		</p>
	<?php endif; ?>
	<address><?php echo wp_kses_post( $address ); ?></address>
	<p><?php echo esc_html( $perfportal_archived ? __( 'Archived', 'performant-customer-portal-for-woocommerce' ) : __( 'Active', 'performant-customer-portal-for-woocommerce' ) ); ?></p>

	<p>
		<?php if ( ! $perfportal_archived ) : ?>
			<a class="woocommerce-button button edit" href="<?php echo esc_url( Endpoint::url( $perfportal_id . '/edit/' ) ); ?>"><?php esc_html_e( 'Edit', 'performant-customer-portal-for-woocommerce' ); ?></a>
		<?php endif; ?>
	</p>
	<?php
	$perfportal_actions = array( $perfportal_archived ? 'restore' : 'archive' );
	if ( ! $has_links ) {
		$perfportal_actions[] = 'remove';
	}
	$perfportal_labels = array(
		'archive' => __( 'Archive', 'performant-customer-portal-for-woocommerce' ),
		'restore' => __( 'Restore', 'performant-customer-portal-for-woocommerce' ),
		'remove'  => __( 'Remove', 'performant-customer-portal-for-woocommerce' ),
	);
	foreach ( $perfportal_actions as $perfportal_action ) :
		?>
		<form method="post" action="<?php echo esc_url( $perfportal_page_url ); ?>">
			<input type="hidden" name="perfportal_nonce" value="<?php echo esc_attr( $nonce ); ?>">
			<input type="hidden" name="perfportal_action" value="<?php echo esc_attr( $perfportal_action ); ?>">
			<input type="hidden" name="perfportal_site_id" value="<?php echo esc_attr( (string) $perfportal_id ); ?>">
			<input type="hidden" name="perfportal_return" value="site">
			<button type="submit" class="woocommerce-button button <?php echo esc_attr( $perfportal_action ); ?>"><?php echo esc_html( $perfportal_labels[ $perfportal_action ] ); ?></button>
		</form>
	<?php endforeach; ?>
	<?php if ( $has_links ) : ?>
		<p><?php esc_html_e( "This job site has orders in the store's records, so it can't be removed. Archive it instead.", 'performant-customer-portal-for-woocommerce' ); ?></p>
	<?php endif; ?>

	<h3><?php esc_html_e( 'Orders', 'performant-customer-portal-for-woocommerce' ); ?></h3>
	<?php if ( ! $orders ) : ?>
		<div class="woocommerce-message woocommerce-message--info woocommerce-Message woocommerce-Message--info woocommerce-info">
			<?php esc_html_e( 'No orders for this job site yet. Choose it at checkout on your next order.', 'performant-customer-portal-for-woocommerce' ); ?>
		</div>
	<?php else : ?>
		<table class="woocommerce-orders-table woocommerce-MyAccount-orders shop_table shop_table_responsive my_account_orders account-orders-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Order', 'performant-customer-portal-for-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Date', 'performant-customer-portal-for-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'performant-customer-portal-for-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Total', 'performant-customer-portal-for-woocommerce' ); ?></th>
					<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'performant-customer-portal-for-woocommerce' ); ?></span></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $orders as $perfportal_order ) : ?>
					<tr class="woocommerce-orders-table__row order">
						<th class="woocommerce-orders-table__cell" scope="row" data-title="<?php esc_attr_e( 'Order', 'performant-customer-portal-for-woocommerce' ); ?>">
							<a href="<?php echo esc_url( $perfportal_order['url'] ); ?>"><?php echo esc_html( $perfportal_order['number'] ); ?></a>
						</th>
						<td class="woocommerce-orders-table__cell" data-title="<?php esc_attr_e( 'Date', 'performant-customer-portal-for-woocommerce' ); ?>"><?php echo esc_html( $perfportal_order['date'] ); ?></td>
						<td class="woocommerce-orders-table__cell" data-title="<?php esc_attr_e( 'Status', 'performant-customer-portal-for-woocommerce' ); ?>"><?php echo esc_html( $perfportal_order['status'] ); ?></td>
						<td class="woocommerce-orders-table__cell" data-title="<?php esc_attr_e( 'Total', 'performant-customer-portal-for-woocommerce' ); ?>"><?php echo wp_kses_post( $perfportal_order['total'] ); ?></td>
						<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-order-actions" data-title="<?php esc_attr_e( 'Actions', 'performant-customer-portal-for-woocommerce' ); ?>">
							<a class="woocommerce-button button view" href="<?php echo esc_url( $perfportal_order['url'] ); ?>"><?php esc_html_e( 'View', 'performant-customer-portal-for-woocommerce' ); ?></a>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php if ( $orders_pages > 1 ) : ?>
			<div class="woocommerce-pagination woocommerce-pagination--without-numbers woocommerce-Pagination">
				<?php if ( $orders_page > 1 ) : ?>
					<a class="woocommerce-button woocommerce-button--previous woocommerce-Button woocommerce-Button--previous button" href="<?php echo esc_url( add_query_arg( 'orders-page', $orders_page - 1, $perfportal_page_url ) ); ?>"><?php esc_html_e( 'Previous', 'performant-customer-portal-for-woocommerce' ); ?></a>
				<?php endif; ?>
				<?php if ( $orders_page < $orders_pages ) : ?>
					<a class="woocommerce-button woocommerce-button--next woocommerce-Button woocommerce-Button--next button" href="<?php echo esc_url( add_query_arg( 'orders-page', $orders_page + 1, $perfportal_page_url ) ); ?>"><?php esc_html_e( 'Next', 'performant-customer-portal-for-woocommerce' ); ?></a>
				<?php endif; ?>
			</div>
		<?php endif; ?>
	<?php endif; ?>

	<p><a href="<?php echo esc_url( Endpoint::url() ); ?>"><?php esc_html_e( 'Back to job sites', 'performant-customer-portal-for-woocommerce' ); ?></a></p>
</section>
