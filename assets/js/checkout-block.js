// The Job site inner block of the Checkout block (SPEC F3). Plain script: no build step.
( function () {
	const { registerCheckoutBlock } = window.wc.blocksCheckout;
	const { getSetting } = window.wc.wcSettings;
	const { createElement: h, useState, useEffect } = window.wp.element;
	const { select, dispatch, useSelect } = window.wp.data;
	const { __ } = window.wp.i18n;
	const NS = 'performant-portal';
	const data = getSetting( NS + '_data', {} ) || {};
	const sites = data.sites || [];
	const canSave = !! data.canSave;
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

	// Whether the delivery address exists to be saved: same guards as fillDelivery().
	function hasDelivery( sel ) {
		return (
			sel( 'wc/store/cart' ).getNeedsShipping() &&
			! sel( 'wc/store/checkout' ).prefersCollection() &&
			! getSetting( 'forcedBillingAddress', false )
		);
	}

	function textField( id, label, value, onInput, required ) {
		return h(
			'p',
			{ key: id },
			h( 'label', { htmlFor: id }, label ),
			h( 'input', {
				id,
				type: 'text',
				value,
				required,
				maxLength: 100,
				onChange: ( e ) => onInput( e.target.value ),
			} )
		);
	}

	// F8: "Save this delivery address as a job site"; null clears it.
	function SaveControl( { show } ) {
		const [ ticked, setTicked ] = useState( false );
		const [ name, setName ] = useState( '' );
		const [ reference, setReference ] = useState( '' );
		const send = ( on, n, r ) => {
			const extension = select( 'wc/store/checkout' ).getExtensionData();
			const current = ( extension && extension[ NS ] ) || {};
			dispatch( 'wc/store/checkout' ).setExtensionData( NS, {
				...current,
				new_site: on ? { name: n, reference: r } : null,
			} );
		};
		const delivery = useSelect( hasDelivery, [] );
		const visible = show && canSave && delivery;
		useEffect( () => {
			send( visible && ticked, name, reference );
		}, [ visible, ticked, name, reference ] );
		if ( ! visible ) {
			return null;
		}
		return h(
			'div',
			{ className: 'wc-block-components-address-form__perfportal-save' },
			h(
				'label',
				null,
				h( 'input', {
					type: 'checkbox',
					checked: ticked,
					onChange: ( e ) => setTicked( e.target.checked ),
				} ),
				' ',
				__(
					'Save this delivery address as a job site',
					'performant-customer-portal-for-woocommerce'
				)
			),
			ticked &&
				textField(
					'perfportal-new-site-name',
					__(
						'Job site name',
						'performant-customer-portal-for-woocommerce'
					),
					name,
					setName,
					true
				),
			ticked &&
				textField(
					'perfportal-new-site-reference',
					__(
						'Your reference (job or PO number)',
						'performant-customer-portal-for-woocommerce'
					),
					reference,
					setReference,
					false
				)
		);
	}

	function JobSite() {
		const [ value, setValue ] = useState( '0' );
		const onChange = ( event ) => {
			const id = parseInt( event.target.value, 10 ) || 0;
			setValue( String( id ) );
			const extension = select( 'wc/store/checkout' ).getExtensionData();
			dispatch( 'wc/store/checkout' ).setExtensionData( NS, {
				...( ( extension && extension[ NS ] ) || {} ),
				site_id: id,
			} );
			fillDelivery( sites.find( ( s ) => s.id === id ) );
		};
		if ( ! sites.length ) {
			return h( SaveControl, { show: true } );
		}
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
			),
			h( SaveControl, { show: value === '0' } )
		);
	}

	registerCheckoutBlock( {
		metadata: {
			name: NS + '/job-site',
			parent: [ 'woocommerce/checkout-shipping-address-block' ],
		},
		component: sites.length || canSave ? JobSite : () => null,
	} );
} )();
