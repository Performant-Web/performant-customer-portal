/* global perfportalSites, jQuery */
// Fills the delivery address from the chosen job site (SPEC F3). Names, phone and billing are never touched.
( function ( $ ) {
	const FIELDS = [
		'state',
		'company',
		'address_1',
		'address_2',
		'city',
		'postcode',
	];

	$( '#perfportal_site_id' ).on( 'change', function () {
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
