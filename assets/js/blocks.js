( function () {
	const { registerPaymentMethod } = window.wc.wcBlocksRegistry;
	const { getSetting } = window.wc.wcSettings;
	const { createElement } = window.wp.element;
	const { decodeEntities } = window.wp.htmlEntities;

	const settings = getSetting( 'cryptodax_data', {} );
	const title = decodeEntities( settings.title || 'Pay with crypto (CryptoDAX)' );
	const description = decodeEntities( settings.description || '' );

	const Content = () => createElement( 'div', null, description );
	const Label = () =>
		createElement(
			'span',
			{ style: { display: 'inline-flex', alignItems: 'center', gap: '8px', width: '100%' } },
			settings.icon
				? createElement( 'img', {
						src: settings.icon,
						alt: 'CryptoDAX',
						width: 24,
						height: 24,
						style: { width: '24px', height: '24px', borderRadius: '5px' },
				  } )
				: null,
			createElement( 'span', null, title )
		);

	registerPaymentMethod( {
		name: 'cryptodax',
		label: createElement( Label ),
		content: createElement( Content ),
		edit: createElement( Content ),
		canMakePayment: () => true,
		ariaLabel: title,
		supports: { features: settings.supports || [ 'products' ] },
	} );
} )();
