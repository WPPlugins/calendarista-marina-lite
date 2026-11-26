<?php
namespace CalendaristaMarina\Domain\Setup;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Install\Tables;
use CalendaristaMarina\Support\Transaction;

/**
 * The setup wizard's engine: from nothing to a bookable marina in one call.
 *
 * A new owner otherwise faces a dozen empty screens in a fixed order
 * (property → types → rate plans → rules → berths → map → page) and has
 * to know that order. Here they answer four questions and get a marina that
 * takes a booking: every type priced all year, berths laid out on a
 * starter map so the map view is never blank, a few common extras, and a
 * draft booking page carrying the map block.
 *
 * Everything the wizard creates is ordinary data — the operator edits it on
 * the normal screens afterwards; nothing here is special-cased later.
 * Presets are STARTING values: names are translated into the site language
 * and every number is editable in the wizard before anything is written.
 */
final class SetupService {

	/** Canvas the starter map is drawn on (MarinaMapController's default). */
	private const CANVAS_W = 1000;
	private const CANVAS_H = 700;

	/** Services bitmask, as BerthsController stores it: shore power, water, pump-out. */
	private const ELECTRIC = 1;
	private const WATER    = 2;
	private const SEWER    = 4;

	/**
	 * @return array<string, array<string, mixed>> key => preset
	 */
	public static function type_presets(): array {
		return array(
			'small' => array(
				'name'          => __( 'Berth up to 8 m', 'calendarista-marina-lite' ),
				'description'   => __( 'Finger berths for day boats and small cruisers, at one price a night.', 'calendarista-marina-lite' ),
				'count'         => 20,
				'price'         => 25,
				'pricingBasis'  => 'flat',
				'bookingMode'   => 'berth',
				'baseOccupancy' => 4,
				'maxOccupancy'  => 6,
				'prefix'        => 'A',
				'hookups'       => self::ELECTRIC | self::WATER,
				'amps'          => 16,
				'maxVessel'     => 8,
				'mooring'       => __( 'Finger pontoon', 'calendarista-marina-lite' ),
				'color'         => '#4f9db8',
			),
			'medium' => array(
				'name'          => __( 'Berth up to 12 m', 'calendarista-marina-lite' ),
				'description'   => __( 'The usual visitor berth, priced per metre of boat.', 'calendarista-marina-lite' ),
				'count'         => 20,
				'price'         => 3,
				'pricingBasis'  => 'per_length',
				'bookingMode'   => 'berth',
				'baseOccupancy' => 4,
				'maxOccupancy'  => 8,
				'prefix'        => 'B',
				'hookups'       => self::ELECTRIC | self::WATER,
				'amps'          => 16,
				'maxVessel'     => 12,
				'mooring'       => __( 'Finger pontoon', 'calendarista-marina-lite' ),
				'color'         => '#2f6f9f',
			),
			'large' => array(
				'name'          => __( 'Large yacht berth', 'calendarista-marina-lite' ),
				'description'   => __( 'Berths up to 20 m with 32A shore power and pump-out, priced per metre of boat.', 'calendarista-marina-lite' ),
				'count'         => 6,
				'price'         => 4,
				'pricingBasis'  => 'per_length',
				'bookingMode'   => 'berth',
				'baseOccupancy' => 6,
				'maxOccupancy'  => 12,
				'prefix'        => 'C',
				'hookups'       => self::ELECTRIC | self::WATER | self::SEWER,
				'amps'          => 32,
				'maxVessel'     => 20,
				'mooring'       => __( 'Finger pontoon', 'calendarista-marina-lite' ),
				'color'         => '#173f5f',
			),
			'buoy' => array(
				'name'          => __( 'Mooring buoy', 'calendarista-marina-lite' ),
				'description'   => __( 'Swing moorings. Usually booked by type: you give each boat its buoy on arrival.', 'calendarista-marina-lite' ),
				'count'         => 10,
				'price'         => 15,
				'pricingBasis'  => 'flat',
				'bookingMode'   => 'type',
				'baseOccupancy' => 4,
				'maxOccupancy'  => 6,
				'prefix'        => 'M',
				'hookups'       => 0,
				'amps'          => null,
				'maxVessel'     => 12,
				'mooring'       => __( 'Mooring buoy', 'calendarista-marina-lite' ),
				'color'         => '#d08a2e',
			),
		);
	}

	/**
	 * @return array<string, array{name:string, pricingMode:string, price:float}>
	 */
	public static function extra_presets(): array {
		return array(
			'power'   => array(
				'name'        => __( 'Shore power', 'calendarista-marina-lite' ),
				'pricingMode' => 'per_night',
				'price'       => 6,
			),
			'parking' => array(
				'name'        => __( 'Car parking', 'calendarista-marina-lite' ),
				'pricingMode' => 'per_night',
				'price'       => 5,
			),
			'pumpout' => array(
				'name'        => __( 'Pump-out', 'calendarista-marina-lite' ),
				'pricingMode' => 'per_stay',
				'price'       => 15,
			),
			'late'    => array(
				'name'        => __( 'Late departure', 'calendarista-marina-lite' ),
				'pricingMode' => 'per_stay',
				'price'       => 12,
			),
		);
	}

	/**
	 * Build the marina. Validation first (nothing is written on bad input),
	 * then every row in one transaction, then the booking page — a WordPress
	 * post, which lives outside our tables and our transaction.
	 *
	 * @param array{
	 *   name:string, currency?:string, berthLabel?:string,
	 *   types: array<int, array{preset:string, name?:string, count?:int, price?:float, bookingMode?:string}>,
	 *   extras?: array<int, array{preset:string, name?:string, price?:float}>,
	 *   createPage?:bool
	 * } $input
	 * @return array{propertyId:int, berthCount:int, pageId:int, pageEditUrl:string, pageViewUrl:string}
	 * @throws \InvalidArgumentException On invalid input.
	 */
	public static function create( array $input ): array {
		$name = sanitize_text_field( (string) ( $input['name'] ?? '' ) );
		if ( '' === $name ) {
			throw new \InvalidArgumentException( esc_html__( 'Give your marina a name.', 'calendarista-marina-lite' ) );
		}
		$currency = strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) ( $input['currency'] ?? 'EUR' ) ) );
		$currency = 3 === strlen( $currency ) ? $currency : 'EUR';

		$types = self::clean_types( is_array( $input['types'] ?? null ) ? $input['types'] : array() );
		if ( array() === $types ) {
			throw new \InvalidArgumentException( esc_html__( 'Choose at least one kind of berth you rent.', 'calendarista-marina-lite' ) );
		}
		if ( array_sum( array_column( $types, 'count' ) ) > 500 ) {
			throw new \InvalidArgumentException( esc_html__( 'The wizard creates up to 500 berths; add more later on the Berths screen.', 'calendarista-marina-lite' ) );
		}
		$extras = self::clean_extras( is_array( $input['extras'] ?? null ) ? $input['extras'] : array() );

		$timezone = function_exists( 'wp_timezone_string' ) ? wp_timezone_string() : 'UTC';
		$timezone = in_array( $timezone, timezone_identifiers_list(), true ) ? $timezone : 'UTC';

		$result = Transaction::run(
			static function () use ( $name, $currency, $timezone, $input, $types, $extras ): array {
				global $wpdb;

				$now = gmdate( 'Y-m-d H:i:s' );
				self::insert(
					Tables::properties(),
					array(
						'name'        => $name,
						'timezone'    => $timezone,
						'currency'    => $currency,
						'berth_label' => sanitize_text_field( (string) ( $input['berthLabel'] ?? '' ) ),
						'map_config'  => wp_json_encode(
							array(
								'width'  => self::CANVAS_W,
								'height' => self::CANVAS_H,
							)
						),
						'created_at'  => $now,
						'updated_at'  => $now,
					)
				);
				$property_id = (int) $wpdb->insert_id;

				// Prices run from today for two years; the Rates screen is
				// where seasons come later.
				$from   = gmdate( 'Y-m-d' );
				$to     = gmdate( 'Y-m-d', strtotime( '+2 years' ) );
				$shapes = self::layout( array_column( $types, 'count' ) );
				$count  = 0;
				foreach ( $types as $index => $type ) {
					self::insert(
						Tables::berth_types(),
						array(
							'property_id'    => $property_id,
							'name'           => $type['name'],
							'slug'           => sanitize_title( $type['name'] ) . '-' . ( $index + 1 ),
							'base_occupancy' => $type['baseOccupancy'],
							'max_occupancy'  => $type['maxOccupancy'],
							'sort_order'     => $index,
							'color'          => $type['color'],
							'booking_mode'   => $type['bookingMode'],
							'created_at'     => $now,
							'updated_at'     => $now,
						)
					);
					$type_id = (int) $wpdb->insert_id;

					self::insert(
						Tables::rate_plans(),
						array(
							'property_id'   => $property_id,
							'berth_type_id' => $type_id,
							'name'          => __( 'Standard rate', 'calendarista-marina-lite' ),
							'pricing_basis' => $type['pricingBasis'],
							'created_at'    => $now,
							'updated_at'    => $now,
						)
					);
					self::insert(
						Tables::rate_rules(),
						array(
							'rate_plan_id' => (int) $wpdb->insert_id,
							'date_from'    => $from,
							'date_to'      => $to,
							'price'        => $type['price'],
						)
					);

					for ( $n = 1; $n <= $type['count']; $n++ ) {
						self::insert(
							Tables::berths(),
							array(
								'property_id'    => $property_id,
								'berth_type_id'  => $type_id,
								'code'           => $type['prefix'] . $n,
								'status'         => 'active',
								'max_vessel_length' => $type['maxVessel'],
								'amps'           => $type['amps'],
								'hookups'        => $type['hookups'],
								'orientation'    => $type['mooring'],
								'pets_ok'        => 1,
								'map_shape'      => wp_json_encode( $shapes[ $index ][ $n - 1 ] ),
								'sort_order'     => $n,
								'created_at'     => $now,
								'updated_at'     => $now,
							)
						);
						++$count;
					}
				}

				foreach ( $extras as $index => $extra ) {
					self::insert(
						Tables::extras(),
						array(
							'property_id'  => $property_id,
							'name'         => $extra['name'],
							'pricing_mode' => $extra['pricingMode'],
							'price'        => $extra['price'],
							'sort_order'   => $index,
							'created_at'   => $now,
							'updated_at'   => $now,
						)
					);
				}

				return array(
					'propertyId' => $property_id,
					'berthCount' => $count,
				);
			}
		);

		$page = ! empty( $input['createPage'] ) ? self::draft_page( (int) $result['propertyId'], $name ) : self::NO_PAGE;

		return $result + $page;
	}

	private const NO_PAGE = array(
		'pageId'      => 0,
		'pageEditUrl' => '',
		'pageViewUrl' => '',
	);

	/**
	 * A booking page showing this marina's map, as a DRAFT: putting a page on
	 * someone's public site is their call. Also used by the Dashboard
	 * checklist when the owner has no page yet.
	 *
	 * @return array{pageId:int, pageEditUrl:string, pageViewUrl:string}
	 */
	public static function draft_page( int $property_id, string $marina_name ): array {
		if ( ! current_user_can( 'edit_pages' ) ) {
			return self::NO_PAGE;
		}
		$page_id = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'draft',
				/* translators: %s: marina name */
				'post_title'   => sprintf( __( 'Book your stay at %s', 'calendarista-marina-lite' ), $marina_name ),
				'post_content' => '<!-- wp:calendarista-marina/map {"property":' . $property_id . '} /-->',
			),
			true
		);
		if ( is_wp_error( $page_id ) || $page_id <= 0 ) {
			return self::NO_PAGE;
		}
		return array(
			'pageId'      => (int) $page_id,
			'pageEditUrl' => (string) get_edit_post_link( $page_id, 'raw' ),
			'pageViewUrl' => (string) get_preview_post_link( $page_id ),
		);
	}

	/**
	 * Starter map: one block per type, berths in rows, types stacked top to
	 * bottom and scaled to fit the canvas. Plain but truthful — every berth
	 * is clickable on day one, and the Marina map screen moves them onto the
	 * operator's real plan. Pure — unit-tested.
	 *
	 * @param array<int, int> $counts Berths per type, in type order.
	 * @return array<int, array<int, array{x:float, y:float, w:float, h:float, rot:int}>>
	 */
	public static function layout( array $counts ): array {
		$margin = 40.0;
		$gap    = 10.0;
		$cols   = 12;
		$rows   = array_map( static fn( int $n ): int => max( 1, (int) ceil( $n / $cols ) ), $counts );
		$total  = array_sum( $rows ) + ( count( $counts ) - 1 ) * 0.8; // a gap row between types
		$cell_w = ( self::CANVAS_W - 2 * $margin ) / $cols;
		$cell_h = min( 60.0, ( self::CANVAS_H - 2 * $margin ) / max( 1.0, $total ) );

		$out = array();
		$y   = $margin;
		foreach ( $counts as $type_index => $count ) {
			for ( $i = 0; $i < $count; $i++ ) {
				$out[ $type_index ][] = array(
					'x'   => round( $margin + ( $i % $cols + 0.5 ) * $cell_w, 1 ),
					'y'   => round( $y + ( intdiv( $i, $cols ) + 0.5 ) * $cell_h, 1 ),
					'w'   => round( $cell_w - $gap, 1 ),
					'h'   => round( $cell_h - $gap, 1 ),
					'rot' => 0,
				);
			}
			$y += ( $rows[ $type_index ] + 0.8 ) * $cell_h;
		}
		return $out;
	}

	/**
	 * @param array<int, mixed> $raw
	 * @return array<int, array<string, mixed>>
	 */
	private static function clean_types( array $raw ): array {
		$presets = self::type_presets();
		$out     = array();
		foreach ( $raw as $item ) {
			$key = is_array( $item ) ? (string) ( $item['preset'] ?? '' ) : '';
			// Each preset once: its code prefix (A1, B1…) must stay unique.
			if ( ! isset( $presets[ $key ] ) || isset( $out[ $key ] ) ) {
				continue;
			}
			$type                = $presets[ $key ];
			$custom              = sanitize_text_field( (string) ( $item['name'] ?? '' ) );
			$type['name']        = '' !== $custom ? $custom : $type['name'];
			$type['count']       = max( 1, min( 300, (int) ( $item['count'] ?? $type['count'] ) ) );
			$type['price']       = round( max( 0.0, (float) ( $item['price'] ?? $type['price'] ) ), 2 );
			$type['bookingMode'] = 'type' === ( $item['bookingMode'] ?? $type['bookingMode'] ) ? 'type' : 'berth';
			$out[ $key ]         = $type;
		}
		return array_values( $out );
	}

	/**
	 * @param array<int, mixed> $raw
	 * @return array<int, array{name:string, pricingMode:string, price:float}>
	 */
	private static function clean_extras( array $raw ): array {
		$presets = self::extra_presets();
		$out     = array();
		foreach ( $raw as $item ) {
			$key = is_array( $item ) ? (string) ( $item['preset'] ?? '' ) : '';
			if ( ! isset( $presets[ $key ] ) ) {
				continue;
			}
			$extra          = $presets[ $key ];
			$custom         = sanitize_text_field( (string) ( $item['name'] ?? '' ) );
			$extra['name']  = '' !== $custom ? $custom : $extra['name'];
			$extra['price'] = round( max( 0.0, (float) ( $item['price'] ?? $extra['price'] ) ), 2 );
			$out[]          = $extra;
		}
		return $out;
	}

	/**
	 * @param array<string, mixed> $row
	 * @throws \RuntimeException When the insert fails (rolls the whole setup back).
	 */
	private static function insert( string $table, array $row ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		if ( false === $wpdb->insert( $table, $row ) ) {
			throw new \RuntimeException( esc_html( 'Setup failed: ' . $wpdb->last_error ) );
		}
	}
}
