<?php
/**
 * The job sites list (SPEC §8 F1).
 *
 * Override it by copying it to yourtheme/performant-customer-portal/myaccount/job-sites.php.
 * It receives data already scoped to the customer and never queries.
 *
 * @package Performant\CustomerPortal
 *
 * @var array<int,array<string,mixed>>                       $sites          This page's job sites.
 * @var array<int,array{orders:int,open:int,last:?string}>   $counts         Order counts by job site id.
 * @var int                                                  $page           Current page.
 * @var int                                                  $pages          Number of pages.
 * @var string                                               $view           active or archived.
 * @var int                                                  $archived_count Archived job sites.
 * @var bool                                                 $at_cap         Whether the customer has reached the cap.
 * @var int                                                  $cap            The customer cap.
 * @var string                                               $nonce          Nonce for the action forms.
 */

use Performant\CustomerPortal\Account\Endpoint;

defined( 'ABSPATH' ) || exit;

$perfportal_archived = 'archived' === $view;
$perfportal_list_url = $perfportal_archived ? Endpoint::url( '', array( 'view' => 'archived' ) ) : Endpoint::url();
?>
<div class="perfportal-job-sites">
	<p>
		<?php if ( $at_cap ) : ?>
			<?php
			/* translators: %d: the most job sites a customer can have. */
			echo esc_html( sprintf( __( "You've reached %d job sites. Only job sites with no orders in the store's records can be removed.", 'performant-customer-portal-for-woocommerce' ), $cap ) );
			?>
		<?php else : ?>
			<a class="woocommerce-button button" href="<?php echo esc_url( Endpoint::url( 'new/' ) ); ?>"><?php esc_html_e( 'Add a job site', 'performant-customer-portal-for-woocommerce' ); ?></a>
		<?php endif; ?>
		<?php if ( $perfportal_archived ) : ?>
			<a href="<?php echo esc_url( Endpoint::url() ); ?>"><?php esc_html_e( 'Back to job sites', 'performant-customer-portal-for-woocommerce' ); ?></a>
		<?php elseif ( $archived_count > 0 ) : ?>
			<a href="<?php echo esc_url( Endpoint::url( '', array( 'view' => 'archived' ) ) ); ?>">
				<?php
				/* translators: %d: number of archived job sites. */
				echo esc_html( sprintf( __( 'Archived job sites (%d)', 'performant-customer-portal-for-woocommerce' ), $archived_count ) );
				?>
			</a>
		<?php endif; ?>
	</p>

	<?php if ( ! $perfportal_archived ) : ?>
		<form class="perfportal-export" method="post" action="<?php echo esc_url( Endpoint::url() ); ?>">
			<input type="hidden" name="perfportal_nonce" value="<?php echo esc_attr( $nonce ); ?>">
			<input type="hidden" name="perfportal_action" value="export">
			<button type="submit" class="woocommerce-button button export"><?php esc_html_e( 'Export job sites', 'performant-customer-portal-for-woocommerce' ); ?></button>
		</form>
		<p><a class="woocommerce-button button import" href="<?php echo esc_url( Endpoint::url( 'import/' ) ); ?>"><?php esc_html_e( 'Import job sites', 'performant-customer-portal-for-woocommerce' ); ?></a></p>
	<?php endif; ?>

	<?php if ( ! $sites ) : ?>
		<p class="perfportal-empty">
			<?php
			if ( $perfportal_archived ) {
				esc_html_e( 'No archived job sites.', 'performant-customer-portal-for-woocommerce' );
			} else {
				esc_html_e( "You haven't added any job sites yet. Add one, then choose it at checkout to keep each job's orders together.", 'performant-customer-portal-for-woocommerce' );
			}
			?>
		</p>
	<?php else : ?>
		<table class="woocommerce-orders-table shop_table shop_table_responsive my_account_orders account-orders-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Job site', 'performant-customer-portal-for-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Address', 'performant-customer-portal-for-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Orders', 'performant-customer-portal-for-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Open', 'performant-customer-portal-for-woocommerce' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Last order', 'performant-customer-portal-for-woocommerce' ); ?></th>
					<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'performant-customer-portal-for-woocommerce' ); ?></span></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $sites as $perfportal_site ) : ?>
					<?php
					$perfportal_id     = (int) $perfportal_site['id'];
					$perfportal_count  = $counts[ $perfportal_id ] ?? array(
						'orders' => 0,
						'open'   => 0,
						'last'   => null,
					);
					$perfportal_where  = implode( ', ', array_filter( array( (string) $perfportal_site['city'], (string) $perfportal_site['postcode'] ), 'strlen' ) );
					$perfportal_last   = null === $perfportal_count['last'] ? '—' : (string) wp_date( (string) get_option( 'date_format' ), (int) strtotime( $perfportal_count['last'] . ' UTC' ) );
					$perfportal_action = $perfportal_archived ? 'restore' : 'archive';
					?>
					<tr class="woocommerce-orders-table__row">
						<td class="woocommerce-orders-table__cell" data-title="<?php esc_attr_e( 'Job site', 'performant-customer-portal-for-woocommerce' ); ?>">
							<a href="<?php echo esc_url( Endpoint::url( $perfportal_id . '/' ) ); ?>"><?php echo esc_html( (string) $perfportal_site['name'] ); ?></a>
							<?php if ( '' !== (string) $perfportal_site['reference'] ) : ?>
								<br><small><?php echo esc_html( (string) $perfportal_site['reference'] ); ?></small>
							<?php endif; ?>
						</td>
						<td class="woocommerce-orders-table__cell" data-title="<?php esc_attr_e( 'Address', 'performant-customer-portal-for-woocommerce' ); ?>"><?php echo esc_html( $perfportal_where ); ?></td>
						<td class="woocommerce-orders-table__cell" data-title="<?php esc_attr_e( 'Orders', 'performant-customer-portal-for-woocommerce' ); ?>"><?php echo esc_html( number_format_i18n( $perfportal_count['orders'] ) ); ?></td>
						<td class="woocommerce-orders-table__cell" data-title="<?php esc_attr_e( 'Open', 'performant-customer-portal-for-woocommerce' ); ?>"><?php echo esc_html( number_format_i18n( $perfportal_count['open'] ) ); ?></td>
						<td class="woocommerce-orders-table__cell" data-title="<?php esc_attr_e( 'Last order', 'performant-customer-portal-for-woocommerce' ); ?>"><?php echo esc_html( $perfportal_last ); ?></td>
						<td class="woocommerce-orders-table__cell woocommerce-orders-table__cell-order-actions" data-title="<?php esc_attr_e( 'Actions', 'performant-customer-portal-for-woocommerce' ); ?>">
							<a class="woocommerce-button button view" href="<?php echo esc_url( Endpoint::url( $perfportal_id . '/' ) ); ?>"><?php esc_html_e( 'View', 'performant-customer-portal-for-woocommerce' ); ?></a>
							<?php if ( ! $perfportal_archived ) : ?>
								<a class="woocommerce-button button edit" href="<?php echo esc_url( Endpoint::url( $perfportal_id . '/edit/' ) ); ?>"><?php esc_html_e( 'Edit', 'performant-customer-portal-for-woocommerce' ); ?></a>
							<?php endif; ?>
							<form method="post" action="<?php echo esc_url( $perfportal_list_url ); ?>">
								<input type="hidden" name="perfportal_nonce" value="<?php echo esc_attr( $nonce ); ?>">
								<input type="hidden" name="perfportal_action" value="<?php echo esc_attr( $perfportal_action ); ?>">
								<input type="hidden" name="perfportal_site_id" value="<?php echo esc_attr( (string) $perfportal_id ); ?>">
								<input type="hidden" name="perfportal_return" value="list">
								<button type="submit" class="woocommerce-button button <?php echo esc_attr( $perfportal_action ); ?>">
									<?php echo esc_html( $perfportal_archived ? __( 'Restore', 'performant-customer-portal-for-woocommerce' ) : __( 'Archive', 'performant-customer-portal-for-woocommerce' ) ); ?>
								</button>
							</form>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<?php if ( $pages > 1 ) : ?>
			<div class="woocommerce-pagination woocommerce-pagination--without-numbers woocommerce-Pagination">
				<?php if ( $page > 1 ) : ?>
					<a class="woocommerce-button woocommerce-button--previous woocommerce-Button woocommerce-Button--previous button" href="<?php echo esc_url( add_query_arg( 'sites-page', $page - 1, $perfportal_list_url ) ); ?>"><?php esc_html_e( 'Previous', 'performant-customer-portal-for-woocommerce' ); ?></a>
				<?php endif; ?>
				<?php if ( $page < $pages ) : ?>
					<a class="woocommerce-button woocommerce-button--next woocommerce-Button woocommerce-Button--next button" href="<?php echo esc_url( add_query_arg( 'sites-page', $page + 1, $perfportal_list_url ) ); ?>"><?php esc_html_e( 'Next', 'performant-customer-portal-for-woocommerce' ); ?></a>
				<?php endif; ?>
			</div>
		<?php endif; ?>
	<?php endif; ?>

	<p>
		<?php
		printf(
			/* translators: %s: link to the Orders tab, with the text "Orders". */
			esc_html__( 'Orders without a job site are in %s.', 'performant-customer-portal-for-woocommerce' ),
			'<a href="' . esc_url( wc_get_account_endpoint_url( 'orders' ) ) . '">' . esc_html__( 'Orders', 'performant-customer-portal-for-woocommerce' ) . '</a>'
		);
		?>
	</p>
</div>
