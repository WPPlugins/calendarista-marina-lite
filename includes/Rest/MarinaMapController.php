<?php
namespace CalendaristaMarina\Rest;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Domain\Availability\AvailabilityService;
use CalendaristaMarina\Domain\Quote\QuoteException;
use CalendaristaMarina\Domain\Quote\QuoteService;
use CalendaristaMarina\Install\Tables;
use CalendaristaMarina\Platform\Brand;
use CalendaristaMarina\Support\DateRange;

/**
 * The marina map, front and back.
 *
 * GET /marina-map is the public aggregate the frontend renders from: map
 * config, every displayable berth with its geometry and attributes, the
 * {berth_id: state} availability map for the requested dates, and a price
 * summary per berth type. ONE request per dates/party change — attribute
 * and type filters recolour client-side (the prototype's non-negotiable #3).
 * Without a date range it degrades to config + berths, which is exactly
 * what the admin editor needs.
 *
 * PUT /marina-map/config and /marina-map/shapes are the editor's save surface;
 * shapes save as one batch because an editing session touches many berths
 * and per-shape requests would be the REST waterfall the perf audits keep
 * finding.
 *
 * Leaks no PII by construction: berth geometry, attributes and prices only.
 */
final class MarinaMapController extends BaseController {

	private const CANVAS_WIDTH  = 1000;
	private const CANVAS_HEIGHT = 700;

	public function register_routes(): void {
		register_rest_route(
			Routes::REST_NAMESPACE,
			'/marina-map',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'index' ),
				'permission_callback' => array( $this, 'permission_public' ),
				'args'                => array(
					'property_id' => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
					'arrival'     => array(
						'type'     => 'string',
						'required' => false,
					),
					'departure'   => array(
						'type'     => 'string',
						'required' => false,
					),
					'adults'      => array(
						'type'     => 'integer',
						'required' => false,
						'minimum'  => 1,
						'default'  => 2,
					),
					'children'    => array(
						'type'     => 'integer',
						'required' => false,
						'minimum'  => 0,
						'default'  => 0,
					),
					'vessel_length'  => array(
						'type'     => 'number',
						'required' => false,
						'minimum'  => 0,
					),
					'vessel_beam'    => array(
						'type'     => 'number',
						'required' => false,
						'minimum'  => 0,
					),
					'vessel_draft'   => array(
						'type'     => 'number',
						'required' => false,
						'minimum'  => 0,
					),
					'vessel_type'    => array(
						'type'     => 'string',
						'required' => false,
					),
					'session_key' => array(
						'type'     => 'string',
						'required' => false,
					),
				),
			)
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/marina-map/config',
			array(
				'methods'             => 'PUT',
				'callback'            => array( $this, 'save_config' ),
				'permission_callback' => array( $this, 'permission_admin' ),
				'args'                => array(
					'property_id' => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
					'width'       => array(
						'type'     => 'integer',
						'required' => false,
						'minimum'  => 200,
						'maximum'  => 4000,
					),
					'height'      => array(
						'type'     => 'integer',
						'required' => false,
						'minimum'  => 200,
						'maximum'  => 4000,
					),
					'background'  => array(
						'type'     => array( 'string', 'null' ),
						'required' => false,
					),
				),
			)
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/marina-map/shapes',
			array(
				'methods'             => 'PUT',
				'callback'            => array( $this, 'save_shapes' ),
				'permission_callback' => array( $this, 'permission_admin' ),
				'args'                => array(
					'property_id' => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
					'shapes'      => array(
						'type'     => 'object',
						'required' => true,
					),
				),
			)
		);
	}

	public function index( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		$property_id = (int) $request['property_id'];
		$properties  = Tables::properties();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$property = $wpdb->get_row( $wpdb->prepare( 'SELECT id, name, currency, berth_label, length_unit, map_config FROM %i WHERE id = %d', $properties, $property_id ), ARRAY_A );
		if ( null === $property ) {
			return $this->bad_request( __( 'Unknown property.', 'calendarista-marina-lite' ) );
		}

		$berths_table = Tables::berths();
		$types_table   = Tables::berth_types();
		// Retired inventory never renders publicly; blocked renders hatched.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$berths = $wpdb->get_results( $wpdb->prepare( "SELECT p.id, p.berth_type_id, p.code, p.status, p.max_vessel_length, p.max_beam, p.depth, p.amps, p.hookups, p.orientation, p.pets_ok, p.is_accessible, p.map_shape, t.name AS type_name, t.slug AS type_slug, t.max_occupancy FROM %i p INNER JOIN %i t ON t.id = p.berth_type_id WHERE p.property_id = %d AND p.status != 'retired' ORDER BY p.sort_order ASC, p.code ASC", $berths_table, $types_table, $property_id ), ARRAY_A );
		$berths = is_array( $berths ) ? $berths : array();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$types = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name, slug, base_occupancy, max_occupancy, photos, color, booking_mode FROM %i WHERE property_id = %d ORDER BY sort_order ASC, name ASC', $types_table, $property_id ), ARRAY_A );
		$types = is_array( $types ) ? $types : array();

		$states        = null;
		$pricing       = null;
		$berth_pricing = array();
		$range   = null;
		$arrival = (string) ( $request['arrival'] ?? '' );
		if ( '' !== $arrival ) {
			try {
				$range = DateRange::create( $arrival, (string) ( $request['departure'] ?? '' ) );
			} catch ( \InvalidArgumentException $e ) {
				return $this->bad_request( self::message_of( $e ) );
			}
			$vessel = self::vessel_of( $request );
			$states = AvailabilityService::state_map( $property_id, $range, $vessel, sanitize_text_field( (string) ( $request['session_key'] ?? '' ) ) );

			// One quote per berth type (a handful of calculator runs) so the
			// panel and list rows can show a real, rule-priced total without
			// a request per berth.
			$price = function ( int $type_id, int $berth_id = 0 ) use ( $property_id, $range, $request, $vessel ): array {
				try {
					$quote = QuoteService::quote(
						array(
							'property_id'   => $property_id,
							'berth_type_id' => $type_id,
							'berth_id'      => $berth_id,
							'vessel'        => $vessel,
							'arrival'       => $range->arrival,
							'departure'     => $range->departure,
							'adults'        => (int) $request['adults'],
							'children'      => (int) $request['children'],
						)
					);

					return array(
						'total'      => $quote['total'],
						'perNight'   => $quote['nights'] > 0 ? round( $quote['total'] / $quote['nights'], 2 ) : $quote['total'],
						'nights'     => $quote['nights'],
						'currency'   => $quote['currency'],
						'tax'        => $quote['tax'],
						'touristTax' => $quote['touristTax'],
						'nightly'    => $quote['nightly'],
						'length'     => $quote['length'],
						'los'        => $quote['los'],
					);
				} catch ( QuoteException $e ) {
					// A type without rates (or violating a stay rule) is shown,
					// not hidden: the guest deserves the reason.
					return array(
						'unavailable' => $e->error_code,
						'message'     => self::message_of( $e ),
					);
				} catch ( \InvalidArgumentException $e ) {
					return array(
						'unavailable' => 'invalid',
						'message'     => self::message_of( $e ),
					);
				}
			};

			$pricing = array();
			foreach ( $types as $type ) {
				$pricing[ (int) $type['id'] ] = $price( (int) $type['id'] );
			}

			// A plan that bills the berth's own length prices each berth by
			// its length, so the type's one figure would be wrong for most of
			// them. One quote per distinct length, not per berth.
			$plans = Tables::rate_plans();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$by_berth_length = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT rp.berth_type_id FROM %i rp WHERE rp.property_id = %d AND rp.charge_berth_length = 1 AND rp.id = (SELECT MIN(first.id) FROM %i first WHERE first.berth_type_id = rp.berth_type_id AND first.property_id = rp.property_id)', $plans, $property_id, $plans ) ) );
			$seen            = array();
			foreach ( $berths as $berth ) {
				$type_id = (int) $berth['berth_type_id'];
				if ( ! in_array( $type_id, $by_berth_length, true ) || (float) $berth['max_vessel_length'] <= 0 ) {
					continue;
				}
				$key = $type_id . ':' . $berth['max_vessel_length'];
				if ( ! isset( $seen[ $key ] ) ) {
					$seen[ $key ] = $price( $type_id, (int) $berth['id'] );
				}
				$berth_pricing[ (int) $berth['id'] ] = $seen[ $key ];
			}
		}

		$checkout = array(
			'methods'   => \CalendaristaMarina\Domain\Checkout\CheckoutService::enabled_methods(),
			// Render-time anti-spam token; generous max-age tolerates page caches.
			'formToken' => \CalendaristaMarina\Platform\AntiSpam::create_form_token(),
			// Which guest details the form asks for; CheckoutService enforces
			// the same config server-side.
			'fields'    => \CalendaristaMarina\Platform\Access::get_settings()['general']['checkoutFields'],
		);

		$map_config = json_decode( (string) ( $property['map_config'] ?? '' ), true );
		$map_config = is_array( $map_config ) ? $map_config : array();

		$name      = (string) $property['name'];
		$own_label = (string) $property['berth_label'];

		return new \WP_REST_Response(
			array(
				'property'   => array(
					'id'         => (int) $property['id'],
					'name'       => $name,
					'currency'   => (string) $property['currency'],
					// Lengths in this payload are metres; this is what to SHOW them in.
					'lengthUnit' => \CalendaristaMarina\Support\Length::unit( $property['length_unit'] ?? 'm' ),
					// The marina's own word, else the site-wide one from Settings,
					// else the translated default — never a bare English "Berth"
					// inside an Italian or German sentence.
					'berthLabel' => self::berth_label( $own_label ),
				),
				'config'     => array(
					'width'      => (int) ( $map_config['width'] ?? self::CANVAS_WIDTH ),
					'height'     => (int) ( $map_config['height'] ?? self::CANVAS_HEIGHT ),
					'background' => isset( $map_config['background'] ) && '' !== (string) $map_config['background'] ? esc_url_raw( (string) $map_config['background'] ) : null,
				),
				'berthTypes' => self::present_types( $types ),
				'berths'    => array_map( array( $this, 'present_berth' ), $berths ),
				'states'     => $states,
				'pricing'    => $pricing,
				// Only the berths whose price differs from their type's.
				'berthPricing' => (object) $berth_pricing,
				'checkout'   => $checkout,
				'extras'     => self::present_extras( $property_id, $range ),
			),
			200
		);
	}

	public function save_config( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		$property_id = (int) $request['property_id'];
		$properties  = Tables::properties();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		if ( null === $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d', $properties, $property_id ) ) ) {
			return $this->bad_request( __( 'Unknown property.', 'calendarista-marina-lite' ) );
		}

		$background = null;
		if ( null !== ( $request['background'] ?? null ) && '' !== (string) $request['background'] ) {
			$background = esc_url_raw( (string) $request['background'] );
			if ( '' === $background ) {
				return $this->bad_request( __( 'The background must be a valid image URL.', 'calendarista-marina-lite' ) );
			}
		}

		$config = array(
			'width'      => max( 200, min( 4000, (int) ( $request['width'] ?? self::CANVAS_WIDTH ) ) ),
			'height'     => max( 200, min( 4000, (int) ( $request['height'] ?? self::CANVAS_HEIGHT ) ) ),
			'background' => $background,
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->update(
			$properties,
			array(
				'map_config' => wp_json_encode( $config ),
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $property_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		return new \WP_REST_Response( array( 'config' => $config ), 200 );
	}

	/**
	 * Batch shape save: {berth_id: {x,y,w,h,rot}} places or moves, an
	 * explicit null unplaces. Berths of other properties are silently
	 * skipped — a stale editor tab cannot scribble on another marina.
	 */
	public function save_shapes( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		$property_id = (int) $request['property_id'];
		$shapes      = $request['shapes'];
		if ( ! is_array( $shapes ) ) {
			return $this->bad_request( __( 'Shapes must be an object of berth_id => shape.', 'calendarista-marina-lite' ) );
		}

		$berths = Tables::berths();
		$saved   = 0;
		foreach ( $shapes as $berth_id => $shape ) {
			$berth_id = (int) $berth_id;
			if ( $berth_id <= 0 ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			if ( null === $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d AND property_id = %d', $berths, $berth_id, $property_id ) ) ) {
				continue;
			}

			$encoded = null;
			if ( is_array( $shape ) ) {
				$normalized = self::sanitize_shape( $shape );
				if ( null === $normalized ) {
					continue;
				}
				$encoded = wp_json_encode( $normalized );
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->update(
				$berths,
				array(
					'map_shape'  => $encoded,
					'updated_at' => gmdate( 'Y-m-d H:i:s' ),
				),
				array( 'id' => $berth_id ),
				array( '%s', '%s' ),
				array( '%d' )
			);
			$saved++;
		}

		return new \WP_REST_Response( array( 'saved' => $saved ), 200 );
	}

	/**
	 * @param array<int, array<string, mixed>> $types Ordered as the guest sees them.
	 * @return array<int, array<string, mixed>>
	 */
	private static function present_types( array $types ): array {
		$out = array();
		foreach ( array_values( $types ) as $index => $type ) {
			$name = (string) $type['name'];
			$out[] = array(
				'id'     => (int) $type['id'],
				'name'   => $name,
				'slug'   => (string) $type['slug'],
				'sleeps' => (int) $type['max_occupancy'],
				'color'  => '' !== (string) ( $type['color'] ?? '' ) ? (string) $type['color'] : Brand::type_color( $index ),
				'photos' => self::present_photos( $type['photos'] ?? null ),
				// 'type': guests book the type and the marina assigns the berth.
				'bookingMode' => 'type' === (string) ( $type['booking_mode'] ?? '' ) ? 'type' : 'berth',
			);
		}
		return $out;
	}

	/**
	 * The property's extras as the guest's checkout offers them. Prices are
	 * shown for the guest's benefit only — checkout sends ids and quantities,
	 * and the server re-reads every price, as it does for lodging.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function present_extras( int $property_id, ?DateRange $range ): array {
		global $wpdb;

		$table = Tables::extras();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, name, pricing_mode, price, stock FROM %i WHERE property_id = %d ORDER BY sort_order ASC, name ASC', $table, $property_id ), ARRAY_A );

		$rows   = is_array( $rows ) ? $rows : array();
		$scopes = \CalendaristaMarina\Domain\Quote\ExtraScopes::for_extras( array_map( static fn( array $row ): int => (int) $row['id'], $rows ) );
		$stocks = array();
		foreach ( $rows as $row ) {
			$stocks[ (int) $row['id'] ] = null === $row['stock'] ? null : (int) $row['stock'];
		}
		// Stock is shared across bookings: what matters to this guest is
		// what is left on every night of THEIR dates.
		$left = null === $range ? $stocks : \CalendaristaMarina\Domain\Booking\ExtraInventory::remaining( $stocks, $range );

		$out = array();
		foreach ( $rows as $row ) {
			$scope = $scopes[ (int) $row['id'] ] ?? null;
			$name  = (string) $row['name'];
			$out[] = array(
				'id'          => (int) $row['id'],
				'name'        => $name,
				'pricingMode' => (string) $row['pricing_mode'],
				'price'       => (float) $row['price'],
				'stock'       => null === $row['stock'] ? null : (int) $row['stock'],
				// Free on every night of the requested dates (null = unlimited).
				'left'        => $left[ (int) $row['id'] ] ?? null,
				// {berthTypeId: maxQuantity|null}, or null = every type. An
				// object, not a list, so the map can look a type up directly.
				'berthTypes'  => null === $scope ? null : (object) $scope,
			);
		}
		return $out;
	}

	/**
	 * Resolves a type's stored photo ids into guest-facing URLs.
	 *
	 * URLs are derived at read time so a deleted attachment silently drops
	 * out. 'large' keeps the payload honest for a ~700px panel; SVGs (which
	 * have no intermediate sizes) fall back to their file URL.
	 *
	 * @return array<int, array{url:string, alt:string}>
	 */
	private static function present_photos( ?string $json ): array {
		$photos = array();
		foreach ( BerthTypesController::decode_photo_ids( $json ) as $id ) {
			$url = wp_get_attachment_image_url( $id, 'large' );
			$url = false !== $url ? $url : wp_get_attachment_url( $id );
			if ( false === $url || '' === (string) $url ) {
				continue;
			}
			$photos[] = array(
				'url' => (string) $url,
				'alt' => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
			);
		}
		return $photos;
	}

	/**
	 * @param array<string, mixed> $shape
	 * @return array{x:float, y:float, w:float, h:float, rot:float}|null
	 */
	private static function sanitize_shape( array $shape ): ?array {
		if ( ! isset( $shape['x'], $shape['y'] ) ) {
			return null;
		}
		return array(
			'x'   => round( (float) $shape['x'], 1 ),
			'y'   => round( (float) $shape['y'], 1 ),
			'w'   => round( max( 4.0, min( 500.0, (float) ( $shape['w'] ?? 50 ) ) ), 1 ),
			'h'   => round( max( 4.0, min( 500.0, (float) ( $shape['h'] ?? 34 ) ) ), 1 ),
			'rot' => round( fmod( (float) ( $shape['rot'] ?? 0 ), 360 ), 1 ),
		);
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private function present_berth( array $row ): array {
		$mask    = (int) $row['hookups'];
		$hookups = array();
		foreach ( array(
			'electric' => 1,
			'water'    => 2,
			'sewer'    => 4,
			'cable'    => 8,
			'wifi'     => 16,
		) as $key => $bit ) {
			if ( $mask & $bit ) {
				$hookups[] = $key;
			}
		}
		$shape     = json_decode( (string) ( $row['map_shape'] ?? '' ), true );
		$type_name = (string) $row['type_name'];

		return array(
			'id'           => (int) $row['id'],
			'code'         => (string) $row['code'],
			'berthTypeId'  => (int) $row['berth_type_id'],
			'typeName'     => $type_name,
			'typeSlug'     => (string) $row['type_slug'],
			'status'       => (string) $row['status'],
			'sleeps'       => (int) $row['max_occupancy'],
			'maxVesselLength' => null === $row['max_vessel_length'] ? null : (float) $row['max_vessel_length'],
			'maxBeam'      => null === ( $row['max_beam'] ?? null ) ? null : (float) $row['max_beam'],
			'depth'        => null === ( $row['depth'] ?? null ) ? null : (float) $row['depth'],
			'amps'         => null === $row['amps'] ? null : (int) $row['amps'],
			'hookups'      => $hookups,
			'orientation'  => (string) ( $row['orientation'] ?? '' ),
			'petsOk'       => (bool) $row['pets_ok'],
			'isAccessible' => (bool) $row['is_accessible'],
			'shape'        => is_array( $shape ) ? $shape : null,
		);
	}

	private static function berth_label( string $own ): string {
		if ( '' !== trim( $own ) ) {
			return $own;
		}
		$site = trim( (string) ( \CalendaristaMarina\Platform\Access::get_settings()['general']['berthLabel'] ?? '' ) );
		return '' !== $site ? $site : __( 'Berth', 'calendarista-marina-lite' );
	}
}
