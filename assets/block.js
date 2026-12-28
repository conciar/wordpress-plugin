( function ( blocks, element, editor, components, i18n ) {
	var el = element.createElement;
	var __ = i18n.__;
	var data = window.conciarBlock || { types: [], forms: [] };

	blocks.registerBlockType( 'conciar/widget', {
		apiVersion: 3,
		title: 'Conciar',
		description: __( 'Let visitors book or contact you.', 'conciar' ),
		category: 'widgets',
		icon: 'calendar-alt',
		supports: { html: false },
		attributes: {
			type: { type: 'string', default: '' },
			form: { type: 'string', default: '' },
			button: { type: 'string', default: '' },
			open: { type: 'boolean', default: false },
		},
		edit: function ( props ) {
			var a = props.attributes;
			var type = a.type || ( data.types[ 0 ] && data.types[ 0 ].value ) || '';
			var chosen = data.types.filter( function ( t ) {
				return t.value === type;
			} )[ 0 ];
			var fields = [
				el( components.SelectControl, {
					key: 'type',
					label: __( 'Show', 'conciar' ),
					value: type,
					options: data.types,
					onChange: function ( v ) {
						props.setAttributes( { type: v } );
					},
				} ),
			];

			if ( type === 'form' ) {
				fields.push(
					el( components.SelectControl, {
						key: 'form',
						label: __( 'Form', 'conciar' ),
						value: a.form,
						options: data.forms,
						onChange: function ( v ) {
							props.setAttributes( { form: v } );
						},
					} )
				);
			} else {
				fields.push(
					el( components.TextControl, {
						key: 'button',
						label: __( 'Button text', 'conciar' ),
						value: a.button,
						placeholder: __( 'Book now', 'conciar' ),
						onChange: function ( v ) {
							props.setAttributes( { button: v } );
						},
					} ),
					el( components.ToggleControl, {
						key: 'open',
						label: __( 'Open right away', 'conciar' ),
						checked: a.open,
						onChange: function ( v ) {
							props.setAttributes( { open: v } );
						},
					} )
				);
			}

			return el(
				'div',
				editor.useBlockProps(),
				el( editor.InspectorControls, null, el( components.PanelBody, { title: 'Conciar' }, fields ) ),
				el(
					components.Placeholder,
					{
						icon: 'calendar-alt',
						label: 'Conciar',
						instructions: chosen
							? chosen.label + '. ' + __( 'Visitors see it on the page itself.', 'conciar' )
							: __( 'Connect your site first, on the Conciar page in the menu.', 'conciar' ),
					}
				)
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.components, window.wp.i18n );
