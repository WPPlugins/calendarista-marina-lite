/**
 * Gutenberg block wrapping the [calendarista_marina_map] shortcode.
 *
 * Deliberately buildless: plain wp.* globals, registered as a DYNAMIC block
 * (save() returns null) so the server's render_callback delegates to
 * MapShortcode — one rendering path, and existing shortcode users and block
 * users can never drift apart. The editor shows a Placeholder rather than
 * the live map: the bundle targets the front end and a static stand-in keeps
 * the editor fast and honest.
 *
 * The property is CHOSEN BY NAME. The list is inlined by MapBlock so the
 * picker costs no request and works for any editor, whether or not they hold
 * the Calendarista capability; if it is missing (a site with no properties
 * yet, or a stale cache) the field degrades to the numeric id it always was.
 */
/* global wp */
(function (wp) {
	'use strict';

	var el = wp.element.createElement;
	var useEffect = wp.element.useEffect;
	var __ = wp.i18n.__;
	var sprintf = wp.i18n.sprintf;

	// The same filled tent as the WP admin menu, currentColor so the editor
	// palette recolors it.
	var tentIcon = el(
		'svg',
		{ width: 24, height: 24, viewBox: '0 0 24 24', 'aria-hidden': true },
		el( 'path', { d: 'M11 14l4 6h6L12 4 3 20h6l4-6z', fill: 'currentColor' } )
	);

	function properties() {
		var data = window.calendaristaMarinaBlock;
		return data && Array.isArray( data.properties ) ? data.properties : [];
	}

	function nameOf( list, id ) {
		for ( var i = 0; i < list.length; i++ ) {
			if ( list[ i ].id === id ) {
				return list[ i ].name;
			}
		}
		return '';
	}

	wp.blocks.registerBlockType( 'calendarista-marina/map', {
		apiVersion: 2,
		// Brand first, matching the sibling plugin's 'Calendarista Solo Booking
		// Form'. 'Marina map' alone said nothing about whose plugin it is,
		// and an inserter full of generic nouns is where a brand disappears.
		title: __( 'Calendarista Marina Map', 'calendarista-marina-lite' ),
		description: __( 'The interactive marina map your guests use to pick a berth and book.', 'calendarista-marina-lite' ),
		category: 'widgets',
		icon: tentIcon,
		keywords: [
			__( 'marina', 'calendarista-marina-lite' ),
			__( 'booking', 'calendarista-marina-lite' ),
			__( 'map', 'calendarista-marina-lite' ),
			'calendarista',
		],
		attributes: {
			property: { type: 'number', default: 0 },
			// Display options — mirrored in MapBlock.php, applied by
			// MapShortcode::options on the server (one rendering path).
			startView: { type: 'string', default: 'map' },
			showMap: { type: 'boolean', default: true },
			showFilters: { type: 'boolean', default: true },
			showVessel: { type: 'boolean', default: true },
			frame: { type: 'string', default: 'card' },
			corners: { type: 'string', default: 'rounded' },
			theme: { type: 'string', default: '' },
			accent: { type: 'string', default: '' },
		},
		supports: { html: false },
		example: {},
		edit: function ( props ) {
			var list = properties();
			var property = props.attributes.property || 0;
			var known = nameOf( list, property );

			/*
			 * A freshly inserted block has no property yet, and an id typed
			 * before a property was deleted no longer resolves. Either way,
			 * settle on the first real property rather than rendering a map
			 * that does not exist.
			 */
			useEffect(
				function () {
					if ( list.length === 0 ) {
						return;
					}
					if ( ! property || ! nameOf( list, property ) ) {
						props.setAttributes( { property: list[ 0 ].id } );
					}
				},
				[ property, list.length ]
			);

			var field;
			if ( list.length > 0 ) {
				field = el( wp.components.SelectControl, {
					label: __( 'Property', 'calendarista-marina-lite' ),
					help: __( 'Which marina’s map to show on this page.', 'calendarista-marina-lite' ),
					value: String( property || ( list[ 0 ] && list[ 0 ].id ) || '' ),
					options: list.map( function ( item ) {
						return { label: item.name, value: String( item.id ) };
					} ),
					onChange: function ( value ) {
						props.setAttributes( { property: parseInt( value, 10 ) || 0 } );
					},
				} );
			} else {
				field = el( wp.components.TextControl, {
					label: __( 'Property ID', 'calendarista-marina-lite' ),
					help: __( 'No properties found yet. Create one under Calendarista Marina, then pick it here.', 'calendarista-marina-lite' ),
					type: 'number',
					min: 1,
					value: String( property || 1 ),
					onChange: function ( value ) {
						props.setAttributes( { property: Math.max( 1, parseInt( value, 10 ) || 1 ) } );
					},
				} );
			}

			var instructions;
			if ( known ) {
				instructions = sprintf(
					/* translators: %s: property name */
					__( '%s — your visitors see the live marina map here: availability, pricing and booking.', 'calendarista-marina-lite' ),
					known
				);
			} else if ( list.length === 0 ) {
				instructions = __( 'Create a property under Calendarista Marina, then choose it in the block settings.', 'calendarista-marina-lite' );
			} else {
				instructions = __( 'Choose which marina to show in the block settings.', 'calendarista-marina-lite' );
			}

			var a = props.attributes;
			// The theme's own palette as accent swatches: the quickest way to
			// make the map match the site. useSettings is WP 6.5+, useSetting
			// the older name; either may be absent on very old installs.
			var palette = [];
			if ( wp.blockEditor.useSettings ) {
				palette = wp.blockEditor.useSettings( 'color.palette' )[ 0 ] || [];
			} else if ( wp.blockEditor.useSetting ) {
				palette = wp.blockEditor.useSetting( 'color.palette' ) || [];
			}
			var set = function ( key ) {
				return function ( value ) {
					var next = {};
					next[ key ] = value;
					props.setAttributes( next );
				};
			};

			var layout = el(
				wp.components.PanelBody,
				{ title: __( 'Layout', 'calendarista-marina-lite' ), initialOpen: false },
				el( wp.components.ToggleControl, {
					label: __( 'Show the marina map', 'calendarista-marina-lite' ),
					help: a.showMap
						? __( 'Guests pick a berth on your marina plan, or switch to the list.', 'calendarista-marina-lite' )
						: __( 'List only — for marinas without a plan image. Guests pick from the list.', 'calendarista-marina-lite' ),
					checked: a.showMap,
					onChange: set( 'showMap' ),
				} ),
				a.showMap &&
					el( wp.components.SelectControl, {
						label: __( 'Opens in', 'calendarista-marina-lite' ),
						value: a.startView,
						options: [
							{ label: __( 'Map view', 'calendarista-marina-lite' ), value: 'map' },
							{ label: __( 'List view', 'calendarista-marina-lite' ), value: 'list' },
						],
						onChange: set( 'startView' ),
					} ),
				el( wp.components.ToggleControl, {
					label: __( 'Show filters', 'calendarista-marina-lite' ),
					help: __( 'The berth-type and amenity chips above the map.', 'calendarista-marina-lite' ),
					checked: a.showFilters,
					onChange: set( 'showFilters' ),
				} ),
				el( wp.components.ToggleControl, {
					label: __( 'Ask for the boat’s size', 'calendarista-marina-lite' ),
					help: __( 'Turn off to hide the boat fields. Guests are then not told which berths their boat fits, and berths priced per length show no price.', 'calendarista-marina-lite' ),
					checked: a.showVessel,
					onChange: set( 'showVessel' ),
				} )
			);

			var style = el(
				wp.components.PanelBody,
				{ title: __( 'Style', 'calendarista-marina-lite' ), initialOpen: false },
				el( wp.components.SelectControl, {
					label: __( 'Frame', 'calendarista-marina-lite' ),
					value: a.frame,
					options: [
						{ label: __( 'Card (border and shadow)', 'calendarista-marina-lite' ), value: 'card' },
						{ label: __( 'Flat (blends into the page)', 'calendarista-marina-lite' ), value: 'flat' },
					],
					onChange: set( 'frame' ),
				} ),
				el( wp.components.SelectControl, {
					label: __( 'Corners', 'calendarista-marina-lite' ),
					value: a.corners,
					options: [
						{ label: __( 'Rounded', 'calendarista-marina-lite' ), value: 'rounded' },
						{ label: __( 'Square', 'calendarista-marina-lite' ), value: 'square' },
					],
					onChange: set( 'corners' ),
				} ),
				el( wp.components.SelectControl, {
					label: __( 'Theme', 'calendarista-marina-lite' ),
					value: a.theme,
					options: [
						{ label: __( 'Site default (Settings)', 'calendarista-marina-lite' ), value: '' },
						{ label: __( 'Auto (follows each visitor)', 'calendarista-marina-lite' ), value: 'auto' },
						{ label: __( 'Light', 'calendarista-marina-lite' ), value: 'light' },
						{ label: __( 'Dark', 'calendarista-marina-lite' ), value: 'dark' },
					],
					onChange: set( 'theme' ),
				} ),
				el(
					wp.components.BaseControl,
					{
						id: 'cmr-accent',
						label: __( 'Accent colour', 'calendarista-marina-lite' ),
						help: __( 'Buttons and highlights on this map only. Clear it to use the brand colour from Settings.', 'calendarista-marina-lite' ),
					},
					el( wp.components.ColorPalette, {
						value: a.accent || undefined,
						// Hex swatches only: the server accepts #rgb/#rrggbb.
						colors: palette.filter( function ( entry ) {
							return entry && /^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i.test( entry.color || '' );
						} ),
						clearable: true,
						onChange: function ( value ) {
							props.setAttributes( { accent: value || '' } );
						},
					} )
				)
			);

			return el(
				'div',
				wp.blockEditor.useBlockProps(),
				el(
					wp.blockEditor.InspectorControls,
					{},
					el( wp.components.PanelBody, { title: __( 'Map settings', 'calendarista-marina-lite' ) }, field ),
					layout,
					style
				),
				el( wp.components.Placeholder, {
					icon: tentIcon,
					label: __( 'Calendarista Marina Map', 'calendarista-marina-lite' ),
					instructions: instructions,
				} )
			);
		},
		save: function () {
			return null;
		},
	} );
})( window.wp );
