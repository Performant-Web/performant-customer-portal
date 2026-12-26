<?php
/**
 * A customer's job sites, for shop staff (SPEC §8 F11).
 *
 * Override it by copying it to yourtheme/performant-customer-portal/admin/customer-sites.php.
 * It receives data already scoped to the customer and never queries.
 *
 * @package Performant\CustomerPortal
 *
 * @var int                                                $customer       Customer user id.
 * @var string                                             $name           Customer display name.
 * @var array<int,array<string,mixed>>                     $sites          This page's job sites.
 * @var array<int,array{orders:int,open:int,last:?string}> $counts         Order counts by job site id.
 * @var int                                                $page           Current page.
 * @var int                                                $pages          Number of pages.
 * @var string                                             $view           active or archived.
 * @var int                                                $total          All the customer's job sites.
 * @var int                                                $archived_count Archived job sites.
 * @var bool                                               $at_cap         Whether the customer has reached the cap.
 * @var int                                                $cap            The customer cap.
 * @var array<string,string>                               $nonces         Nonce for each action, keyed to the customer.
 * @var string                                             $action_url     The page's own address, where the forms post.
 */

use Performant\CustomerPortal\Admin\CustomerSites;

defined( 'ABSPATH' ) || exit;

$perfportal_archived = 'archived' === $view;
$perfportal_list_url = CustomerSites::url( $customer, $perfportal_archived ? array( 'view' => 'archived' ) : array() );
?>
<p>
	<?php if ( $at_cap ) : ?>
		<?php
		/* translators: %d: the most job sites a customer can have. */
		echo esc_html( sprintf( __( "This customer has %d job sites. Only job sites with no orders in the store's records can be removed.", 'performant-customer-portal-for-woocommerce' ), $cap ) );
		?>
	<?php else : ?>
		<a class="button button-primary" href="<?php echo esc_url( CustomerSites::url( $customer, array( 'view' => 'new' ) ) ); ?>"><?php esc_html_e( 'Add a job site', 'performant-customer-portal-for-woocommerce' ); ?></a>
	<?php endif; ?>
	<?php if ( $perfportal_archived ) : ?>
		<a href="<?php echo esc_url( CustomerSites::url( $customer ) ); ?>"><?php esc_html_e( 'Back to job sites', 'performant-customer-portal-for-woocommerce' ); ?></a>
	<?php elseif ( $archived_count > 0 ) : ?>
		<a href="<?php echo esc_url( CustomerSites::url( $customer, array( 'view' => 'archived' ) ) ); ?>">
			<?php
			/* translators: %d: number of archived job sites. */
			echo esc_html( sprintf( __( 'Archived job sites (%d)', 'performant-customer-portal-for-woocommerce' ), $archived_count ) );
			?>
		</a>
	<?php endif; ?>
</p>

<?php if ( ! $sites ) : ?>
	<p class="perfportal-empty">
		<?php
		if ( $perfportal_archived ) {
			esc_html_e( 'No archived job sites.', 'performant-customer-portal-for-woocommerce' );
		} elseif ( 0 === $total ) {
			/* translators: %s: the customer's name. */
			echo esc_html( sprintf( __( "%s hasn't added any job sites yet.", 'performant-customer-portal-for-woocommerce' ), $name ) );
		} else {
			esc_html_e( 'No active job sites.', 'performant-customer-portal-for-woocommerce' );
		}
		?>
	</p>
<?php else : ?>
	<table class="wp-list-table widefat fixed striped">
		<thead>
			<tr>
				<th scope="col"><?php esc_html_e( 'Job site', 'performant-customer-portal-for-woocommerce' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Reference', 'performant-customer-portal-for-woocommerce' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Address', 'performant-customer-portal-for-woocommerce' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Orders', 'performant-customer-portal-for-woocommerce' ); ?></th>
				<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'performant-customer-portal-for-woocommerce' ); ?></span></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $sites as $perfportal_site ) : ?>
				<?php
				$perfportal_id    = (int) $perfportal_site['id'];
				$perfportal_count = $counts[ $perfportal_id ] ?? array( 'orders' => 0 );
				$perfportal_where = implode( ', ', array_filter( array( (string) $perfportal_site['address_1'], (string) $perfportal_site['city'], (string) $perfportal_site['postcode'] ), 'strlen' ) );
				$perfportal_acts  = $perfportal_archived ? array( 'restore' => __( 'Restore', 'performant-customer-portal-for-woocommerce' ) ) : array( 'archive' => __( 'Archive', 'performant-customer-portal-for-woocommerce' ) );
				$perfportal_acts += array( 'remove' => __( 'Remove', 'performant-customer-portal-for-woocommerce' ) );
				?>
				<tr>
					<td><?php echo esc_html( (string) $perfportal_site['name'] ); ?></td>
					<td><?php echo esc_html( (string) $perfportal_site['reference'] ); ?></td>
					<td><?php echo esc_html( $perfportal_where ); ?></td>
					<td><?php echo esc_html( number_format_i18n( $perfportal_count['orders'] ) ); ?></td>
					<td>
						<?php if ( ! $perfportal_archived ) : ?>
							<a class="button" href="<?php echo esc_url( CustomerSites::url( $customer, array( 'view' => 'edit', 'site' => (string) $perfportal_id ) ) ); ?>"><?php esc_html_e( 'Edit', 'performant-customer-portal-for-woocommerce' ); ?></a>
						<?php endif; ?>
						<?php foreach ( $perfportal_acts as $perfportal_action => $perfportal_label ) : ?>
							<form method="post" action="<?php echo esc_url( $action_url ); ?>" style="display:inline">
								<input type="hidden" name="perfportal_action" value="<?php echo esc_attr( $perfportal_action ); ?>">
								<input type="hidden" name="perfportal_nonce" value="<?php echo esc_attr( $nonces[ $perfportal_action ] ); ?>">
								<input type="hidden" name="perfportal_site_id" value="<?php echo esc_attr( (string) $perfportal_id ); ?>">
								<button type="submit" class="button"><?php echo esc_html( $perfportal_label ); ?></button>
							</form>
						<?php endforeach; ?>
					</td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>

	<?php if ( $pages > 1 ) : ?>
		<p>
			<?php if ( $page > 1 ) : ?>
				<a class="button" href="<?php echo esc_url( add_query_arg( 'paged', $page - 1, $perfportal_list_url ) ); ?>"><?php esc_html_e( 'Previous', 'performant-customer-portal-for-woocommerce' ); ?></a>
			<?php endif; ?>
			<?php if ( $page < $pages ) : ?>
				<a class="button" href="<?php echo esc_url( add_query_arg( 'paged', $page + 1, $perfportal_list_url ) ); ?>"><?php esc_html_e( 'Next', 'performant-customer-portal-for-woocommerce' ); ?></a>
			<?php endif; ?>
		</p>
	<?php endif; ?>
<?php endif; ?>
