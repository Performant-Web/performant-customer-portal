// The Job site inner block of the Checkout block (SPEC F3). Plain script: no build step.
( function () {
	const { registerCheckoutBlock } = window.wc.blocksCheckout;
	const { getSetting } = window.wc.wcSettings;
	const { createElement: h, useState } = window.wp.element;
	const { select, dispatch } = window.wp.data;
	const { __ } = window.wp.i18n;
	const NS = 'performant-portal';
	const sites = ( getSetting( NS + '_data', {} ) || {} ).sites || [];
	// Names and phone are never touched; country goes first, the state list depends on it.
	const FIELDS = [
		'country',
		'company',
		'address_1',
		'address_2',
		'city',
		'state',
		'postcode',
	];

	function fillDelivery( site ) {
		const checkout = select( 'wc/store/checkout' );
		// Local pickup, "force shipping to the billing address" or a cart that needs no
		// shipping leave no delivery fields: change nothing.
		if (
			! site ||
			! select( 'wc/store/cart' ).getNeedsShipping() ||
			checkout.prefersCollection() ||
			getSetting( 'forcedBillingAddress', false )
		) {
			return;
		}
		// Untick first, so the billing address the shopper had stays as it was.
		if ( checkout.getUseShippingAsBilling() ) {
			dispatch( 'wc/store/checkout' ).__internalSetUseShippingAsBilling(
				false
			);
		}
		const address = {};
		FIELDS.forEach( ( name ) => {
			address[ name ] = site[ name ] || '';
		} );
		dispatch( 'wc/store/cart' ).setShippingAddress( address );
	}

	function JobSite() {
		const [ value, setValue ] = useState( '0' );
		const onChange = ( event ) => {
			const id = parseInt( event.target.value, 10 ) || 0;
			setValue( String( id ) );
			dispatch( 'wc/store/checkout' ).setExtensionData( NS, {
				site_id: id,
			} );
			fillDelivery( sites.find( ( s ) => s.id === id ) );
		};
		const options = sites.map( ( s ) =>
			h( 'option', { key: s.id, value: String( s.id ) }, s.label )
		);
		return h(
			'div',
			{ className: 'wc-block-components-address-form__perfportal-site' },
			h(
				'div',
				{ className: 'wc-blocks-components-select' },
				h(
					'div',
					{ className: 'wc-blocks-components-select__container' },
					h(
						'label',
						{
							htmlFor: 'perfportal-site-id',
							className: 'wc-blocks-components-select__label',
						},
						__(
							'Job site',
							'performant-customer-portal-for-woocommerce'
						)
					),
					h(
						'select',
						{
							id: 'perfportal-site-id',
							className: 'wc-blocks-components-select__select',
							size: 1,
							value,
							onChange,
							'aria-describedby': 'perfportal-site-help',
						},
						h(
							'option',
							{ value: '0' },
							__(
								'No job site',
								'performant-customer-portal-for-woocommerce'
							)
						),
						options
					)
				)
			),
			h(
				'p',
				{ id: 'perfportal-site-help' },
				__(
					'Orders for the same job site are grouped in My account → Job sites.',
					'performant-customer-portal-for-woocommerce'
				)
			)
		);
	}

	registerCheckoutBlock( {
		metadata: {
			name: NS + '/job-site',
			parent: [ 'woocommerce/checkout-shipping-address-block' ],
		},
		component: sites.length ? JobSite : () => null,
	} );
} )();
