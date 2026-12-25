/* global perfportalSites, jQuery */
// Fills the delivery address from the chosen job site (SPEC F3), and shows the save-as-job-site control (F8).
// Names, phone and billing are never touched.
( function ( $ ) {
	const FIELDS = [
		'state',
		'company',
		'address_1',
		'address_2',
		'city',
		'postcode',
	];

	const $control = $( '#perfportal-save-site' );
	const $tick = $( '#perfportal_save_site' );
	const $fields = $( '#perfportal-save-site-fields' );

	// The control is for "No job site" and a delivery address: not while a job site or local pickup is chosen.
	function refresh() {
		const picked = Number( $( '#perfportal_site_id' ).val() || 0 ) > 0;
		const pickup =
			$(
				'input.shipping_method[type=hidden], input.shipping_method:checked'
			).filter( function () {
				return /^(local_pickup|pickup_location)/.test( this.value );
			} ).length > 0;
		$control.toggle( ! picked && ! pickup );
		$fields.toggle( $tick.prop( 'checked' ) );
	}

	$tick.on( 'change', refresh );
	$( document.body ).on( 'updated_checkout', refresh );
	refresh();

	$( '#perfportal_site_id' ).on( 'change', function () {
		refresh();
		const site = perfportalSites[ this.value ];
		const $country = $( '#shipping_country' );

		if ( ! site || ! $country.length ) {
			return;
		}
		const $box = $( '#ship-to-different-address-checkbox' );
		if ( $box.length && ! $box.prop( 'checked' ) ) {
			$box.prop( 'checked', true ).trigger( 'change' );
		}
		// Country first: WooCommerce rebuilds the state field when it changes.
		$country.val( site.country ).trigger( 'change' );
		FIELDS.forEach( function ( name ) {
			$( '#shipping_' + name )
				.val( site[ name ] )
				.trigger( 'change' );
		} );
		$( document.body ).trigger( 'update_checkout' );
	} );
} )( jQuery );
