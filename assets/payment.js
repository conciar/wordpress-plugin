// "Pay online" in the block checkout. Nothing to fill in: the customer goes to Conciar's payment page.
( function () {
	const { createElement } = window.wp.element;
	const { decodeEntities } = window.wp.htmlEntities;
	const settings = window.wc.wcSettings.getSetting( 'conciar_data', {} );
	const title = decodeEntities( settings.title || '' );
	const Description = () => decodeEntities( settings.description || '' );

	window.wc.wcBlocksRegistry.registerPaymentMethod( {
		name: 'conciar',
		label: createElement( 'span', null, title ),
		ariaLabel: title,
		content: createElement( Description ),
		edit: createElement( Description ),
		canMakePayment: () => true,
		supports: { features: settings.supports || [ 'products' ] },
	} );
} )();
