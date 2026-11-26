<?php
namespace CalendaristaMarina\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * The "Calendarista Marina Map" Gutenberg block — the block-editor face of the
 * [calendarista_marina_map] shortcode.
 *
 * DYNAMIC block: the editor script saves nothing, and render_callback
 * delegates straight to MapShortcode::render, so there is exactly ONE
 * rendering path. A site that mixes the block on one page and the raw
 * shortcode on another can never see the two behave differently.
 */
final class MapBlock {

	private const SCRIPT_HANDLE = 'calendarista-marina-map-block';
	private const SCRIPT_REL    = 'blocks/map-block.js';

	public static function register(): void {
		add_action( 'init', array( self::class, 'register_block' ) );
		// The property list is only meaningful in an editor, so it is not
		// gathered on front-end requests.
		add_action( 'enqueue_block_editor_assets', array( self::class, 'inline_properties' ) );
	}

	/**
	 * Hands the editor the properties to choose between.
	 *
	 * Inlined rather than fetched: the REST properties route needs the
	 * Calendarista capability, which a perfectly ordinary page editor will
	 * not have — they would have been left typing an id from memory, which
	 * is the thing this replaces. A property id and name are not secrets;
	 * the name is printed on the public map.
	 */
	public static function inline_properties(): void {
		global $wpdb;

		if ( ! wp_script_is( self::SCRIPT_HANDLE, 'registered' ) ) {
			return;
		}

		$table = \CalendaristaMarina\Install\Tables::properties();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name FROM %i ORDER BY name ASC, id ASC', $table ), ARRAY_A );

		$properties = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$properties[] = array(
				'id'   => (int) $row['id'],
				'name' => (string) $row['name'],
			);
		}

		wp_add_inline_script(
			self::SCRIPT_HANDLE,
			'window.calendaristaMarinaBlock = ' . wp_json_encode( array( 'properties' => $properties ) ) . ';',
			'before'
		);
	}

	public static function register_block(): void {
		$script_path = CALENDARISTA_MARINA_PLUGIN_DIR . self::SCRIPT_REL;
		if ( ! file_exists( $script_path ) ) {
			return;
		}

		wp_register_script(
			self::SCRIPT_HANDLE,
			plugins_url( self::SCRIPT_REL, CALENDARISTA_MARINA_PLUGIN_FILE ),
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n' ),
			(string) md5_file( $script_path ),
			true
		);

		wp_set_script_translations( self::SCRIPT_HANDLE, 'calendarista-marina-lite' );

		register_block_type(
			'calendarista-marina/map',
			array(
				'api_version'     => '2',
				'editor_script'   => self::SCRIPT_HANDLE,
				'attributes'      => array(
					// 0 = nothing chosen yet; the editor resolves it to a real
					// property rather than assuming the first marina is id 1.
					'property' => array(
						'type'    => 'number',
						'default' => 0,
					),
					// Display options: the shortcode's, one-to-one (see
					// MapShortcode::options, which whitelists every value).
					'startView'   => array(
						'type'    => 'string',
						'default' => 'map',
					),
					'showMap'     => array(
						'type'    => 'boolean',
						'default' => true,
					),
					'showFilters' => array(
						'type'    => 'boolean',
						'default' => true,
					),
					'showVessel'     => array(
						'type'    => 'boolean',
						'default' => true,
					),
					'frame'       => array(
						'type'    => 'string',
						'default' => 'card',
					),
					'corners'     => array(
						'type'    => 'string',
						'default' => 'rounded',
					),
					'theme'       => array(
						'type'    => 'string',
						'default' => '',
					),
					'accent'      => array(
						'type'    => 'string',
						'default' => '',
					),
				),
				'render_callback' => static function ( $attributes ): string {
					$attributes = is_array( $attributes ) ? $attributes : array();
					$property   = (int) ( $attributes['property'] ?? 0 );
					if ( $property <= 0 ) {
						$property = self::first_property_id();
					}
					return MapShortcode::render(
						array(
							'property' => (string) max( 1, $property ),
							'view'     => (string) ( $attributes['startView'] ?? 'map' ),
							'map'      => (bool) ( $attributes['showMap'] ?? true ),
							'filters'  => (bool) ( $attributes['showFilters'] ?? true ),
							'vessel'      => (bool) ( $attributes['showVessel'] ?? true ),
							'frame'    => (string) ( $attributes['frame'] ?? 'card' ),
							'corners'  => (string) ( $attributes['corners'] ?? 'rounded' ),
							'theme'    => (string) ( $attributes['theme'] ?? '' ),
							'accent'   => (string) ( $attributes['accent'] ?? '' ),
						)
					);
				},
			)
		);
	}

	/**
	 * The marina a block or shortcode falls back to when none was chosen — a
	 * page saved before this picker existed, or inserted and never
	 * configured. The Dashboard checklist relies on the same rule.
	 */
	public static function first_property_id(): int {
		global $wpdb;

		$table = \CalendaristaMarina\Install\Tables::properties();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i ORDER BY id ASC LIMIT 1', $table ) );
	}
}
