( function ( wp ) {
	'use strict';
	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var PanelBody = wp.components.PanelBody;
	var TextControl = wp.components.TextControl;
	var ServerSideRender = wp.serverSideRender;

	wp.blocks.registerBlockType( 'nordicsearch/search-form', {
		edit: function ( props ) {
			var blockProps = useBlockProps();
			return el(
				'div',
				blockProps,
				el(
					InspectorControls,
					null,
					el(
						PanelBody,
						{ title: __( 'Settings', 'nordicsearch' ) },
						el( TextControl, {
							label: __( 'Placeholder', 'nordicsearch' ),
							value: props.attributes.placeholder,
							onChange: function ( value ) {
								props.setAttributes( { placeholder: value } );
							},
						} )
					)
				),
				ServerSideRender
					? el( ServerSideRender, { block: 'nordicsearch/search-form', attributes: props.attributes } )
					: el( 'p', null, __( 'NordicSearch', 'nordicsearch' ) )
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp );
