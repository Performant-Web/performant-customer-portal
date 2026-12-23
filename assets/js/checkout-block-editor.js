// The Job site block in the block editor: a locked placeholder inside the Checkout block's shipping address.
( function () {
	const { registerBlockType } = window.wp.blocks;
	const { createElement: h } = window.wp.element;
	const { __ } = window.wp.i18n;
	const { useBlockProps } = window.wp.blockEditor;

	function Edit() {
		return h(
			'div',
			useBlockProps(),
			h(
				'strong',
				null,
				__( 'Job site', 'performant-customer-portal-for-woocommerce' )
			),
			h(
				'p',
				null,
				__(
					'Customers with saved job sites choose one here.',
					'performant-customer-portal-for-woocommerce'
				)
			)
		);
	}

	function Save() {
		return h( 'div', window.wp.blockEditor.useBlockProps.save() );
	}

	registerBlockType( 'performant-portal/job-site', {
		edit: Edit,
		save: Save,
	} );
} )();
