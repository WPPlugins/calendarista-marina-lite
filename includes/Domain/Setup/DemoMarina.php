<?php
namespace CalendaristaMarina\Domain\Setup;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Domain\Booking\BookingService;
use CalendaristaMarina\Domain\Booking\FrontDeskService;
use CalendaristaMarina\Install\Tables;

/**
 * "Load demo data": Saltmere Marina, a complete sample marina to explore
 * before (or beside) setting up your own — 48 berths on an illustrated
 * harbour plan (three pontoons, a visitors' quay and a mooring field),
 * four types priced two ways (per night and per metre) with a summer
 * season and long-stay discounts, six extras and ~90 bookings, each with
 * its boat (history, boats in today, today's arrivals, upcoming, pending
 * approval, cancellations, two boats on one booking).
 *
 * Unlike the showcase plugin it is ported from, this NEVER touches the
 * owner's data: it ADDS one marina, remembers its id, and removes exactly
 * that marina's rows again. Bookings go through the real BookingService so
 * every total and night is the quote engine's own output. Emails are
 * muted while seeding — nobody is told about bookings that never
 * happened. Guest addresses use the reserved .example domain,
 * so nothing sent later can reach a real inbox.
 */
final class DemoMarina {

	private const OPTION = 'calendarista_marina_demo_marina';
	private const LOCK   = 'calendarista_marina_demo_loading';
	private const DOMAIN = 'saltmere.example';

	/**
	 * The demo marina's id, or 0 when none is loaded. Matched on id AND
	 * creation time: ids are reused after a table reset, and a marina that
	 * merely inherited the number must never be treated — or removed — as
	 * the demo.
	 */
	public static function property_id(): int {
		return self::verified( get_option( self::OPTION, array() ) );
	}

	/** @param mixed $state */
	private static function verified( $state ): int {
		global $wpdb;
		$id = is_array( $state ) ? (int) ( $state['propertyId'] ?? 0 ) : 0;
		if ( $id <= 0 ) {
			return 0;
		}
		$table = Tables::properties();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$created = $wpdb->get_var( $wpdb->prepare( 'SELECT created_at FROM %i WHERE id = %d', $table, $id ) );
		return null !== $created && (string) $created === (string) ( $state['createdAt'] ?? '' ) ? $id : 0;
	}

	/**
	 * Build the demo marina. One at a time, one demo marina per site.
	 *
	 * @return array{propertyId:int, reservations:int}
	 * @throws \RuntimeException When a demo marina exists or is being built.
	 */
	public static function load(): array {
		global $wpdb;
		if ( self::property_id() > 0 ) {
			throw new \RuntimeException( esc_html__( 'The demo marina is already loaded.', 'calendarista-marina-lite' ) );
		}
		// add_option is atomic on the unique option_name: a second click
		// while the first build runs is refused, not doubled. A lock older
		// than ten minutes is a crashed build and is taken over.
		$locked = get_option( self::LOCK );
		if ( false !== $locked && time() - (int) $locked < 600 ) {
			throw new \RuntimeException( esc_html__( 'The demo marina is being built. Try again in a minute.', 'calendarista-marina-lite' ) );
		}
		delete_option( self::LOCK );
		if ( ! add_option( self::LOCK, time(), '', false ) ) {
			throw new \RuntimeException( esc_html__( 'The demo marina is being built. Try again in a minute.', 'calendarista-marina-lite' ) );
		}

		add_filter( 'pre_wp_mail', '__return_false', 999 );
		$property_id = 0;
		$photos      = array();
		try {
			$property_id = self::seed_property();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$created = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT created_at FROM %i WHERE id = %d', Tables::properties(), $property_id ) );
			$state   = array(
				'propertyId' => $property_id,
				'createdAt'  => $created,
			);
			// Remembered at once, so a build that fails halfway can still be removed.
			update_option( self::OPTION, $state, false );
			$photos               = self::seed_photos();
			$state['attachments'] = array_merge( array(), ...array_values( $photos ) );
			update_option( self::OPTION, $state, false );
			$types   = self::seed_types( $property_id, $photos );
			$berths = self::seed_berths( $property_id, $types );
			self::seed_rates( $property_id, $types );
			$extras = self::seed_extras( $property_id );
			$count = self::seed_reservations( $property_id, $berths, $extras );
		} finally {
			remove_filter( 'pre_wp_mail', '__return_false', 999 );
			delete_option( self::LOCK );
		}

		return array(
			'propertyId'   => $property_id,
			'reservations' => $count,
		);
	}

	/**
	 * Delete the demo marina and everything that hangs off it — and nothing
	 * else. Rows are found through the marina's own ids, never by name.
	 */
	public static function remove(): bool {
		global $wpdb;

		$state = get_option( self::OPTION, array() );
		$id    = self::verified( $state );
		if ( $id <= 0 ) {
			// The marina is gone (or the id now belongs to another marina):
			// forget it, delete nothing.
			delete_option( self::OPTION );
			return false;
		}

		$ids = static function ( string $table ) use ( $wpdb, $id ): array {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE property_id = %d', $table, $id ) ) );
		};
		// One placeholder per id; an empty list matches nothing (ids start at 1).
		$delete_in = static function ( string $table, string $column, array $list ) use ( $wpdb ): string {
			$list         = array() === $list ? array( 0 ) : array_map( 'intval', $list );
			$placeholders = implode( ', ', array_fill( 0, count( $list ), '%d' ) );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $placeholders is a run of %d placeholders.
			return $wpdb->prepare( "DELETE FROM %i WHERE %i IN ({$placeholders})", array_merge( array( $table, $column ), $list ) );
		};

		$reservations = $ids( Tables::reservations() );
		$berths      = $ids( Tables::berths() );
		$plans        = $ids( Tables::rate_plans() );
		$extras       = $ids( Tables::extras() );

		$statements = array(
			$delete_in( Tables::berth_nights(), 'berth_id', $berths ),
			$delete_in( Tables::reservation_extras(), 'reservation_id', $reservations ),
			$delete_in( Tables::payments(), 'reservation_id', $reservations ),
			$delete_in( Tables::reservation_items(), 'reservation_id', $reservations ),
			$delete_in( Tables::berth_attributes(), 'berth_id', $berths ),
			$delete_in( Tables::rate_rules(), 'rate_plan_id', $plans ),
			$delete_in( Tables::los_tiers(), 'rate_plan_id', $plans ),
			$delete_in( Tables::extra_berth_types(), 'extra_id', $extras ),
		);
		$owned = array( 'holds', 'ical_blocks', 'ical_feeds', 'closures', 'reservations', 'rate_plans', 'extras', 'berths', 'berth_types' );
		foreach ( $owned as $table ) {
			$statements[] = $wpdb->prepare( 'DELETE FROM %i WHERE property_id = %d', Tables::$table(), $id );
		}
		$statements[] = $wpdb->prepare( 'DELETE FROM %i WHERE id = %d', Tables::properties(), $id );

		// One transaction: the marina goes entirely or not at all.
		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		foreach ( $statements as $sql ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared
			if ( false === $wpdb->query( $sql ) ) {
				$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				return false;
			}
		}
		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery

		foreach ( (array) ( $state['attachments'] ?? array() ) as $attachment_id ) {
			wp_delete_attachment( (int) $attachment_id, true );
		}
		$uploads = wp_upload_dir();
		if ( empty( $uploads['error'] ) ) {
			// Only succeeds when empty — the owner's own files are never removed.
			@rmdir( trailingslashit( $uploads['basedir'] ) . 'calendarista-marina-demo' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		}
		ChecklistService::set_hidden( $id, false );
		delete_option( self::OPTION );
		return true;
	}

	/* ------------------------------------------------------------------ */

	private static function seed_property(): int {
		global $wpdb;
		$now      = gmdate( 'Y-m-d H:i:s' );
		$timezone = wp_timezone_string();
		if ( ! in_array( $timezone, timezone_identifiers_list(), true ) ) {
			$timezone = 'UTC';
		}
		// The owner's own currency, so the prices read naturally.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$currency = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT currency FROM %i ORDER BY id LIMIT 1', Tables::properties() ) );

		$wpdb->insert(
			Tables::properties(),
			array(
				'name'        => __( 'Saltmere Marina (demo)', 'calendarista-marina-lite' ),
				'timezone'    => $timezone,
				'currency'    => '' !== $currency ? $currency : 'EUR',
				'berth_label' => '',
				'address'     => "Harbour Road\nSaltmere Bay",
				'tax_config'  => wp_json_encode(
					array(
						'rate' => 10.0,
						'mode' => 'inclusive',
					)
				),
				'map_config'  => wp_json_encode(
					array(
						'width'      => 1000,
						'height'     => 700,
						'background' => plugins_url( 'assets/demo/saltmere-plan.svg', CALENDARISTA_MARINA_PLUGIN_FILE ),
					)
				),
				'created_at'  => $now,
				'updated_at'  => $now,
			)
		);
		$id = (int) $wpdb->insert_id;
		if ( $id <= 0 ) {
			throw new \RuntimeException( esc_html__( 'The demo marina could not be created.', 'calendarista-marina-lite' ) );
		}
		return $id;
	}

	/**
	 * Three generated scenes per type, so the gallery, counter and list
	 * thumbnails have something to show. Written to uploads and removed
	 * again with the marina.
	 *
	 * @return array<string, array<int, int>> Type key to attachment ids.
	 */
	private static function seed_photos(): array {
		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			return array();
		}
		$dir = trailingslashit( $uploads['basedir'] ) . 'calendarista-marina-demo';
		if ( ! wp_mkdir_p( $dir ) ) {
			return array();
		}
		$art    = array(
			'small'  => array( 198, true ),
			'medium' => array( 204, true ),
			'large'  => array( 212, false ),
			'buoy'   => array( 190, true ),
		);
		$photos = array();
		foreach ( $art as $key => $spec ) {
			$photos[ $key ] = array();
			for ( $variant = 0; $variant < 3; $variant++ ) {
				$file = $dir . sprintf( '/saltmere-%s-%d.svg', $key, $variant + 1 );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				if ( false === file_put_contents( $file, self::photo_svg( $spec[0], $spec[1], $variant ) ) ) {
					continue;
				}
				$attachment_id = wp_insert_attachment(
					array(
						'post_mime_type' => 'image/svg+xml',
						/* translators: %d: photo number */
						'post_title'     => sprintf( __( 'Saltmere Marina demo photo %d', 'calendarista-marina-lite' ), $variant + 1 ),
						'post_status'    => 'inherit',
					),
					$file
				);
				if ( ! is_wp_error( $attachment_id ) && $attachment_id > 0 ) {
					$photos[ $key ][] = (int) $attachment_id;
				}
			}
		}
		return $photos;
	}

	/** A placeholder harbour scene with a sailing or a motor boat. Pure. */
	public static function photo_svg( int $hue, bool $sail, int $variant ): string {
		$sky   = sprintf( 'hsl(%d 46%% 86%%)', $hue + 6 );
		$far   = sprintf( 'hsl(%d 20%% 64%%)', $hue - 14 );
		$sea   = sprintf( 'hsl(%d 44%% 56%%)', $hue );
		$deep  = sprintf( 'hsl(%d 48%% 42%%)', $hue + 4 );
		$sun   = sprintf( 'hsl(%d 70%% 90%%)', $hue - 150 );
		$shift = $variant * 11;
		$x     = 52 + $variant * 14;
		$sunx  = 130 - $variant * 42;

		$hull = '<path d="M' . $x . ' 64 h40 l-7 10 h-27 z" fill="#F4F1EA"/>';
		$top  = $sail
			? '<path d="M' . ( $x + 19 ) . ' 64 v-34" stroke="#5B6770" stroke-width="1.2"/><path d="M' . ( $x + 21 ) . ' 32 l15 30 h-15 z" fill="#FFFFFF"/><path d="M' . ( $x + 17 ) . ' 38 l-11 24 h11 z" fill="#E9EEF0"/>'
			: '<rect x="' . ( $x + 10 ) . '" y="55" width="18" height="9" rx="1.5" fill="#FFFFFF"/><rect x="' . ( $x + 13 ) . '" y="57" width="11" height="3.5" fill="#7FA3B5"/>';

		return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 160 100" preserveAspectRatio="xMidYMid slice">'
			. '<rect width="160" height="100" fill="' . $sky . '"/>'
			. '<circle cx="' . $sunx . '" cy="22" r="9" fill="' . $sun . '" opacity=".85"/>'
			. '<path d="M' . ( -10 - $shift ) . ' 54 Q' . ( 40 - $shift ) . ' 36 ' . ( 96 - $shift ) . ' 54 Z" fill="' . $far . '"/>'
			. '<path d="M' . ( 84 + $shift ) . ' 54 Q' . ( 130 + $shift ) . ' 42 ' . ( 180 + $shift ) . ' 54 Z" fill="' . $far . '" opacity=".8"/>'
			. '<rect y="54" width="160" height="46" fill="' . $sea . '"/>'
			. '<rect y="78" width="160" height="22" fill="' . $deep . '"/>'
			. $hull . $top
			. '<rect y="82" width="160" height="5" fill="#C9B894"/>'
			. '<rect x="' . ( 24 + $shift ) . '" y="78" width="3" height="12" fill="#8A7A5C"/><rect x="' . ( 118 - $shift ) . '" y="78" width="3" height="12" fill="#8A7A5C"/>'
			. '</svg>';
	}

	/**
	 * @param array<string, array<int, int>> $photos
	 * @return array<string, int> Type key to id.
	 */
	private static function seed_types( int $property_id, array $photos ): array {
		global $wpdb;
		$now   = gmdate( 'Y-m-d H:i:s' );
		$types = array(
			'small'  => array( __( 'Berth up to 8 m', 'calendarista-marina-lite' ), 4, 6, '#4f9db8' ),
			'medium' => array( __( 'Berth up to 12 m', 'calendarista-marina-lite' ), 4, 8, '#2f6f9f' ),
			'large'  => array( __( 'Large yacht berth', 'calendarista-marina-lite' ), 6, 12, '#173f5f' ),
			'buoy'   => array( __( 'Mooring buoy', 'calendarista-marina-lite' ), 4, 6, '#d08a2e' ),
		);
		$ids   = array();
		$sort  = 0;
		foreach ( $types as $key => $type ) {
			$wpdb->insert(
				Tables::berth_types(),
				array(
					'property_id'    => $property_id,
					'name'           => $type[0],
					'slug'           => $key,
					'base_occupancy' => $type[1],
					'max_occupancy'  => $type[2],
					'color'          => $type[3],
					'sort_order'     => $sort++,
					'photos'         => empty( $photos[ $key ] ) ? null : wp_json_encode( $photos[ $key ] ),
					'created_at'     => $now,
					'updated_at'     => $now,
				)
			);
			$ids[ $key ] = (int) $wpdb->insert_id;
		}
		return $ids;
	}

	/**
	 * The 48-berth inventory. Each row: code, type, state, amps, max boat
	 * length, max beam, depth, mooring (finger|stern|buoy), accessible,
	 * x, y, w, h, rot. Pontoon A carries the small berths, B the medium
	 * ones, C and the visitors' quay (Q) the large ones, M is the mooring
	 * field. "occupied" berths get today's stays, "blocked" is maintenance,
	 * "kept" is held back from the seeded bookings. Pure.
	 *
	 * @return array<int, array<int, mixed>>
	 */
	public static function blueprints(): array {
		$rows = array();
		// Finger pontoons run out from the quay; odd numbers lie to port.
		$pontoons = array(
			// prefix, type, berths, walkway x, first y, step, w, h, length, beam, depth
			array( 'A', 'small', 16, 200.0, 190.0, 36.0, 52, 30, 8.0, 3.0, 2.0 ),
			array( 'B', 'medium', 14, 450.0, 195.0, 46.0, 70, 38, 12.0, 4.2, 2.8 ),
			array( 'C', 'large', 8, 700.0, 205.0, 64.0, 96, 52, 18.0, 5.5, 3.5 ),
		);
		foreach ( $pontoons as $pontoon ) {
			list( $prefix, $type, $count, $walkway, $top, $step, $w, $h, $length, $beam, $depth ) = $pontoon;
			for ( $i = 0; $i < $count; $i++ ) {
				$offset = 8.0 + $w / 2;
				$rows[] = array(
					$prefix . ( $i + 1 ),
					$type,
					'available',
					'large' === $type || 0 === $i % 5 ? 32 : 16,
					0 === $i % 3 ? $length - 1.0 : $length,
					$beam,
					$depth,
					'finger',
					$i < 2 ? 1 : 0,
					0 === $i % 2 ? $walkway - $offset : $walkway + $offset,
					$top + intdiv( $i, 2 ) * $step,
					$w,
					$h,
					0.0,
				);
			}
		}
		for ( $i = 0; $i < 4; $i++ ) {
			$rows[] = array( 'Q' . ( $i + 1 ), 'large', 'available', 63, 26.0, 7.5, 4.5, 'stern', 0 === $i ? 1 : 0, 837.0, 490.0 + $i * 50.0, 110, 42, 0.0 );
		}
		$buoys = array( array( 120.0, 560.0 ), array( 210.0, 596.0 ), array( 300.0, 560.0 ), array( 390.0, 600.0 ), array( 480.0, 566.0 ), array( 570.0, 610.0 ) );
		foreach ( $buoys as $i => $at ) {
			$rows[] = array( 'M' . ( $i + 1 ), 'buoy', 'available', 0, 12.0, 0.0, 4.0, 'buoy', 0, $at[0], $at[1], 34, 34, 0.0 );
		}

		$states = array_fill_keys( self::OCCUPIED_NOW, 'occupied' ) + array_fill_keys( array( 'A16', 'B14', 'M6' ), 'blocked' ) + array( self::KEPT_FREE => 'kept' );
		foreach ( $rows as $index => $row ) {
			$rows[ $index ][2] = $states[ $row[0] ] ?? 'available';
		}
		return $rows;
	}

	/** Boats in today, the two berths one booking takes, and a berth kept free of the seeded bookings. */
	private const OCCUPIED_NOW   = array( 'A2', 'A5', 'A9', 'A12', 'B3', 'B6', 'B10', 'C2', 'C5', 'Q1', 'M2' );
	private const TRIP_BERTHS    = array( 'A13', 'A14' );
	private const KEPT_FREE      = 'B7';

	/**
	 * @param array<string, int> $types
	 * @return array<string, array{id:int, type:string, state:string, len:float, beam:float, depth:float, mooring:string}>
	 */
	private static function seed_berths( int $property_id, array $types ): array {
		global $wpdb;
		$now      = gmdate( 'Y-m-d H:i:s' );
		// Shore power 1, water 2, pump-out 4 (BerthsController's bits).
		$services = array(
			'small'  => 3,
			'medium' => 3,
			'large'  => 7,
			'buoy'   => 0,
		);
		$moorings = array(
			'finger' => __( 'Finger pontoon', 'calendarista-marina-lite' ),
			'stern'  => __( 'Stern-to', 'calendarista-marina-lite' ),
			'buoy'   => __( 'Mooring buoy', 'calendarista-marina-lite' ),
		);
		$index    = array();
		foreach ( self::blueprints() as $sort => $row ) {
			list( $code, $type, $state, $amps, $len, $beam, $depth, $mooring, $accessible, $x, $y, $w, $h, $rot ) = $row;
			$wpdb->insert(
				Tables::berths(),
				array(
					'property_id'       => $property_id,
					'berth_type_id'     => $types[ $type ],
					'code'              => $code,
					'status'            => 'blocked' === $state ? 'blocked' : 'active',
					'max_vessel_length' => $len,
					'max_beam'          => $beam > 0 ? $beam : null,
					'depth'             => $depth,
					'amps'              => $amps > 0 ? $amps : null,
					'hookups'           => $services[ $type ],
					'orientation'       => $moorings[ $mooring ],
					'pets_ok'           => 1,
					'is_accessible'     => $accessible,
					'map_shape'         => wp_json_encode( compact( 'x', 'y', 'w', 'h', 'rot' ) ),
					'sort_order'        => $sort,
					'created_at'        => $now,
					'updated_at'        => $now,
				)
			);
			$index[ $code ] = array(
				'id'      => (int) $wpdb->insert_id,
				'type'    => $type,
				'state'   => $state,
				'len'     => (float) $len,
				'beam'    => (float) $beam,
				'depth'   => (float) $depth,
				'mooring' => $mooring,
			);
		}
		return $index;
	}

	/**
	 * A standard plan per type: an all-year price well past the seeded
	 * dates (an uncovered night is a quote ERROR, never free), a summer
	 * season, 7- and 28-night discounts. The small berths and the buoys
	 * cost one price a night; the medium and large berths are priced per
	 * metre, the large ones on the berth's length when the boat is shorter,
	 * and a multihull pays half as much again.
	 *
	 * @param array<string, int> $types
	 */
	private static function seed_rates( int $property_id, array $types ): void {
		global $wpdb;
		$now    = gmdate( 'Y-m-d H:i:s' );
		$today  = self::today();
		// base, summer, basis, bill the berth's length, minimum length, multihull %.
		$prices = array(
			'small'  => array( 26.0, 34.0, 'flat', 0, null, 0.0 ),
			'medium' => array( 2.8, 3.6, 'per_length', 0, 9.0, 50.0 ),
			'large'  => array( 3.4, 4.4, 'per_length', 1, null, 50.0 ),
			'buoy'   => array( 16.0, 22.0, 'flat', 0, null, 0.0 ),
		);
		foreach ( $prices as $key => $price ) {
			list( $base, $summer, $basis, $bill_berth, $min_length, $multihull ) = $price;
			$extra_adult = 0.0;
			$extra_child = 0.0;
			$wpdb->insert(
				Tables::rate_plans(),
				array(
					'property_id'   => $property_id,
					'berth_type_id' => $types[ $key ],
					'name'          => __( 'Standard rate', 'calendarista-marina-lite' ),
					'pricing_basis'       => $basis,
					'charge_berth_length' => $bill_berth,
					'min_length'          => $min_length,
					'multihull_pct'       => $multihull,
					'created_at'    => $now,
					'updated_at'    => $now,
				)
			);
			$plan_id = (int) $wpdb->insert_id;
			$rule    = static function ( string $from, string $to, float $amount, ?int $min_stay, int $priority ) use ( $wpdb, $plan_id, $extra_adult, $extra_child ): void {
				$wpdb->insert(
					Tables::rate_rules(),
					array(
						'rate_plan_id'     => $plan_id,
						'date_from'        => $from,
						'date_to'          => $to,
						'dow_mask'         => 127,
						'arrival_dow_mask' => 127,
						'min_stay'         => $min_stay,
						'max_stay'         => null,
						'price'            => $amount,
						'extra_adult'      => $extra_adult,
						'extra_child'      => $extra_child,
						'priority'         => $priority,
					)
				);
			};
			$rule( $today->modify( '-420 days' )->format( 'Y-m-d' ), $today->modify( '+2 years' )->format( 'Y-m-d' ), $base, null, 0 );
			$year = (int) $today->format( 'Y' );
			foreach ( array( $year - 1, $year, $year + 1, $year + 2 ) as $season ) {
				$rule( sprintf( '%d-06-01', $season ), sprintf( '%d-08-31', $season ), $summer, null, 10 );
			}
			foreach ( array( array( 7, 10.0 ), array( 28, 15.0 ) ) as $tier ) {
				$wpdb->insert(
					Tables::los_tiers(),
					array(
						'rate_plan_id' => $plan_id,
						'min_nights'   => $tier[0],
						'mode'         => 'percent_discount',
						'amount'       => $tier[1],
						'created_at'   => $now,
						'updated_at'   => $now,
					)
				);
			}
		}
	}

	/**
	 * All four pricing modes.
	 *
	 * @return array<string, int> Key to extra id.
	 */
	private static function seed_extras( int $property_id ): array {
		global $wpdb;
		$now    = gmdate( 'Y-m-d H:i:s' );
		$extras = array(
			'power'     => array( __( 'Shore power', 'calendarista-marina-lite' ), 'per_night', 6.0, null ),
			'parking'   => array( __( 'Car parking', 'calendarista-marina-lite' ), 'per_night', 5.0, 20 ),
			'pumpout'   => array( __( 'Pump-out', 'calendarista-marina-lite' ), 'per_stay', 15.0, null ),
			'late'      => array( __( 'Late departure (4 pm)', 'calendarista-marina-lite' ), 'per_stay', 12.0, null ),
			'bike'      => array( __( 'Bike hire', 'calendarista-marina-lite' ), 'per_person', 9.0, 12 ),
			'breakfast' => array( __( 'Breakfast basket', 'calendarista-marina-lite' ), 'per_person_night', 6.5, null ),
		);
		$ids    = array();
		$sort   = 0;
		foreach ( $extras as $key => $extra ) {
			$wpdb->insert(
				Tables::extras(),
				array(
					'property_id'  => $property_id,
					'name'         => $extra[0],
					'pricing_mode' => $extra[1],
					'price'        => $extra[2],
					'stock'        => $extra[3],
					'sort_order'   => $sort++,
					'created_at'   => $now,
					'updated_at'   => $now,
				)
			);
			$ids[ $key ] = (int) $wpdb->insert_id;
		}
		return $ids;
	}


	/**
	 * Six months of history (the revenue chart), boats in today, today's
	 * arrivals and a departure, upcoming bookings (some pending approval),
	 * cancellations (one refunded) and two boats on one booking.
	 *
	 * @param array<string, array<string, mixed>> $berths
	 * @param array<string, int>                                               $extras
	 */
	private static function seed_reservations( int $property_id, array $berths, array $extras ): int {
		$today        = self::today();
		$occupied_now = self::OCCUPIED_NOW;
		$trip_codes   = self::TRIP_BERTHS;
		$history      = array();
		$upcoming     = array();
		foreach ( $berths as $code => $berth ) {
			if ( in_array( $berth['state'], array( 'blocked', 'kept' ), true ) ) {
				continue;
			}
			$history[] = $code;
			if ( ! in_array( $code, $occupied_now, true ) && ! in_array( $code, $trip_codes, true ) ) {
				$upcoming[] = $code;
			}
		}

		$count = 0;
		$make  = static function ( $berth, array $spec ) use ( $property_id, $extras, &$count ): int {
			$id = self::seed_reservation( $property_id, $berth, $spec, $extras );
			$count += $id > 0 ? 1 : 0;
			return $id;
		};

		for ( $i = 0; $i < 48; $i++ ) {
			$month = $today->modify( 'first day of this month' )->modify( sprintf( '-%d months', 6 - intdiv( $i, 8 ) ) );
			$make(
				$berths[ $history[ $i % count( $history ) ] ],
				array(
					'arrival'   => $month->modify( sprintf( '+%d days', 1 + ( $i % 8 ) * 3 ) ),
					'nights'    => 2 + ( $i % 5 ),
					'lifecycle' => 'checked_out',
					'source'    => 0 === $i % 4 ? 'admin' : 'web',
					'index'     => $i,
				)
			);
		}
		foreach ( $occupied_now as $i => $code ) {
			$make(
				$berths[ $code ],
				array(
					'arrival'   => $today->modify( sprintf( '-%d days', 1 + ( $i % 3 ) ) ),
					'nights'    => 2 + ( $i % 3 ) + ( $i % 4 ),
					'lifecycle' => 'checked_in',
					'source'    => 'web',
					'index'     => 100 + $i,
				)
			);
		}
		foreach ( array( 0, 1 ) as $a ) {
			$make(
				$berths[ $upcoming[ ( $a * 9 + 1 ) % count( $upcoming ) ] ],
				array(
					'arrival'   => $today,
					'nights'    => 3 + $a,
					'lifecycle' => 'upcoming',
					'source'    => 'web',
					'index'     => 150 + $a,
				)
			);
		}
		$make(
			$berths[ $upcoming[ 20 % count( $upcoming ) ] ],
			array(
				'arrival'   => $today->modify( '-3 days' ),
				'nights'    => 3,
				'lifecycle' => 'checked_in',
				'source'    => 'web',
				'index'     => 160,
			)
		);
		for ( $j = 0; $j < 22; $j++ ) {
			$status = 5 === $j % 6 ? 'pending' : 'confirmed';
			// Pendings are desk bookings: the checkout cron cancels unpaid
			// WEB pendings after 45 minutes, which would erase them.
			$make(
				$berths[ $upcoming[ ( $j * 2 + 5 ) % count( $upcoming ) ] ],
				array(
					'arrival'   => $today->modify( sprintf( '+%d days', 2 + $j * 2 ) ),
					'nights'    => 2 + ( $j % 4 ),
					'lifecycle' => 'upcoming',
					'status'    => $status,
					'source'    => 'pending' === $status || 0 === $j % 5 ? 'admin' : 'web',
					'index'     => 200 + $j,
				)
			);
		}
		for ( $c = 0; $c < 5; $c++ ) {
			$make(
				$berths[ $upcoming[ ( $c * 7 + 3 ) % count( $upcoming ) ] ],
				array(
					'arrival'   => $today->modify( sprintf( '+%d days', 48 + $c * 4 ) ),
					'nights'    => 3,
					'lifecycle' => 'cancelled',
					'source'    => 'web',
					'refund'    => 0 === $c,
					'index'     => 300 + $c,
				)
			);
		}
		$make(
			array( 'multi' => array( $berths[ self::TRIP_BERTHS[0] ], $berths[ self::TRIP_BERTHS[1] ] ) ),
			array(
				'arrival'   => $today->modify( '+21 days' ),
				'nights'    => 3,
				'lifecycle' => 'upcoming',
				'source'    => 'web',
				'index'     => 400,
			)
		);
		return $count;
	}

	/**
	 * @param array<string, mixed> $berth
	 * @param array<string, mixed> $spec
	 * @param array<string, int>   $extras
	 */
	private static function seed_reservation( int $property_id, array $berth, array $spec, array $extras ): int {
		global $wpdb;
		$index     = (int) $spec['index'];
		$arrival   = $spec['arrival'];
		$departure = $arrival->modify( sprintf( '+%d days', max( 2, (int) $spec['nights'] ) ) );
		$guest     = self::guest( $index );
		$args      = array(
			'property_id' => $property_id,
			'arrival'     => $arrival->format( 'Y-m-d' ),
			'departure'   => $departure->format( 'Y-m-d' ),
			'guest_name'  => $guest['name'],
			'guest_email' => $guest['email'],
			'source'      => (string) $spec['source'],
			'status'      => (string) ( $spec['status'] ?? 'confirmed' ),
			'quote'       => true,
		);
		if ( isset( $berth['multi'] ) ) {
			$args['items'] = array();
			foreach ( $berth['multi'] as $trip_berth ) {
				$args['items'][] = array(
					'berth_id'  => $trip_berth['id'],
					'arrival'   => $args['arrival'],
					'departure' => $args['departure'],
				);
			}
			$args['adults']   = 4;
			$args['children'] = 2;
			$args['vessel']   = array(
				'length' => 6.8,
				'beam'   => 2.6,
				'draft'  => 1.2,
				'type'   => 'motor',
				'name'   => 'Kittiwake',
			);
		} else {
			$party            = self::party( (string) $berth['type'], $index );
			$args['berth_id'] = (int) $berth['id'];
			$args['adults']   = $party['adults'];
			$args['children'] = $party['children'];
			$args['vessel']   = self::boat( $berth, $index );
			$chosen           = array();
			if ( 'buoy' !== $berth['type'] && 0 === $index % 3 ) {
				$chosen[] = array( 'id' => $extras['power'], 'quantity' => 1 );
			}
			if ( 0 === $index % 4 ) {
				$chosen[] = array( 'id' => $extras['parking'], 'quantity' => 1 );
			}
			if ( 'large' === $berth['type'] && 0 === $index % 2 ) {
				$chosen[] = array( 'id' => $extras['pumpout'], 'quantity' => 1 );
			}
			if ( 1 === $index % 5 ) {
				$chosen[] = array( 'id' => $extras['bike'], 'quantity' => 1 );
			}
			if ( 3 === $index % 7 ) {
				$chosen[] = array( 'id' => $extras['breakfast'], 'quantity' => 1 );
			}
			if ( array() !== $chosen ) {
				$args['extras'] = $chosen;
			}
		}

		try {
			$result = BookingService::create( $args );
		} catch ( \Throwable $e ) {
			return 0; // A skipped row beats an aborted demo.
		}

		$reservation_id = (int) $result['id'];
		$reservations   = Tables::reservations();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT total, balance, currency FROM %i WHERE id = %d', $reservations, $reservation_id ) );
		if ( null === $row ) {
			return 0;
		}

		// Back-date the booking so lists and charts read like real history.
		$booked_at = $arrival->modify( sprintf( '-%d days', 4 + ( $index % 18 ) ) )->setTime( 8 + ( $index % 10 ), ( $index * 7 ) % 60 );
		$now_local = new \DateTimeImmutable( 'now', wp_timezone() );
		if ( $booked_at > $now_local ) {
			$booked_at = $now_local->modify( sprintf( '-%d hours', 1 + ( $index % 46 ) ) );
		}
		$booked_sql = self::utc( $booked_at );
		$wpdb->update(
			$reservations,
			array(
				'created_at' => $booked_sql,
				'updated_at' => $booked_sql,
			),
			array( 'id' => $reservation_id )
		);

		$prepaid = round( (float) $row->total - (float) $row->balance, 2 );
		if ( 'pending' !== $args['status'] && $prepaid > 0 ) {
			$wpdb->insert(
				Tables::payments(),
				array(
					'reservation_id'  => $reservation_id,
					'gateway'         => 'onsite',
					'intent_id'       => 'card',
					'amount'          => $prepaid,
					'currency'        => (string) $row->currency,
					'status'          => 'paid',
					'idempotency_key' => sprintf( 'demo:%d:payment', $reservation_id ),
					'created_at'      => $booked_sql,
					'updated_at'      => $booked_sql,
				)
			);
		}

		try {
			switch ( (string) $spec['lifecycle'] ) {
				case 'checked_in':
					FrontDeskService::set_status( $reservation_id, 'check_in' );
					self::settle( $reservation_id, $arrival );
					break;
				case 'checked_out':
					FrontDeskService::set_status( $reservation_id, 'check_in' );
					self::settle( $reservation_id, $arrival );
					FrontDeskService::set_status( $reservation_id, 'check_out' );
					break;
				case 'cancelled':
					BookingService::cancel( $reservation_id, __( 'Guest plans changed and the stay was released.', 'calendarista-marina-lite' ) );
					if ( ! empty( $spec['refund'] ) && $prepaid > 0 ) {
						$note = __( 'Refunded as a goodwill gesture.', 'calendarista-marina-lite' );
						FrontDeskService::refund( $reservation_id, $prepaid, $note );
					}
					break;
			}
		} catch ( \Throwable $e ) {
			return $reservation_id; // A partial lifecycle still leaves a valid booking.
		}
		return $reservation_id;
	}

	/** Pay the open balance at the desk, dated on arrival day. */
	private static function settle( int $reservation_id, \DateTimeImmutable $arrival ): void {
		global $wpdb;
		$reservations = Tables::reservations();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$balance = (float) $wpdb->get_var( $wpdb->prepare( 'SELECT balance FROM %i WHERE id = %d', $reservations, $reservation_id ) );
		if ( $balance <= 0 ) {
			return;
		}
		FrontDeskService::record_payment( $reservation_id, $balance, 'card' );
		$payments = Tables::payments();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$payment_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(id) FROM %i WHERE reservation_id = %d', $payments, $reservation_id ) );
		if ( $payment_id > 0 ) {
			$paid_at = self::utc( $arrival->setTime( 12, 0 ) );
			$wpdb->update(
				$payments,
				array(
					'created_at' => $paid_at,
					'updated_at' => $paid_at,
				),
				array( 'id' => $payment_id )
			);
		}
	}

	/**
	 * A crew that fits the type. Pure.
	 *
	 * @return array{adults:int, children:int}
	 */
	public static function party( string $type, int $index ): array {
		$cap      = array(
			'small'  => 4,
			'medium' => 6,
			'large'  => 8,
			'buoy'   => 4,
		)[ $type ] ?? 4;
		$adults   = min( 2 + ( $index % 2 ), $cap );
		$children = min( $index % 3, max( 0, $cap - $adults ) );
		return array(
			'adults'   => $adults,
			'children' => $children,
		);
	}

	/**
	 * A boat that fits the berth it is booked on: a little shorter,
	 * narrower and shallower than the berth's limits. Multihulls only lie
	 * where there is room for one — stern-to on the quay, or on a buoy. Pure.
	 *
	 * @param array<string, mixed> $berth One entry of seed_berths()'s index.
	 * @return array{length:float, beam:float, draft:float, type:string, name:string, registration:string}
	 */
	public static function boat( array $berth, int $index ): array {
		$names  = array( 'Wind Dancer', 'Sea Lark', 'Marlin', 'Second Wind', 'Petrel', 'Blue Heron', 'Calypso', 'Halcyon', 'Kittiwake', 'Nimbus', 'Odyssey', 'Tern' );
		$length = round( max( 5.0, (float) $berth['len'] - 0.4 - ( $index % 3 ) * 0.5 ), 1 );
		$wide   = in_array( (string) $berth['mooring'], array( 'stern', 'buoy' ), true ) && 0 === $index % 2;
		$beam   = (float) $berth['beam'] > 0
			? round( (float) $berth['beam'] - 0.3 - ( $index % 2 ) * 0.2, 1 )
			: round( $length * ( $wide ? 0.5 : 0.33 ), 1 );
		return array(
			'length'       => $length,
			'beam'         => $beam,
			'draft'        => round( min( (float) $berth['depth'] - 0.5, 1.1 + ( $index % 4 ) * 0.2 ), 1 ),
			'type'         => $wide ? 'multihull' : ( 1 === $index % 3 ? 'motor' : 'sail' ),
			'name'         => $names[ $index % count( $names ) ],
			'registration' => sprintf( 'SM %05d', 10400 + $index * 37 ),
		);
	}

	/**
	 * A fictional guest on the reserved .example domain — mail to it can
	 * never reach a real person. Pure.
	 *
	 * @return array{name:string, email:string}
	 */
	public static function guest( int $index ): array {
		$female = array( 'Aelira', 'Maren', 'Sylvie', 'Nerida', 'Elowen', 'Isolde', 'Wrenna', 'Liora' );
		$male   = array( 'Torvald', 'Caelan', 'Bram', 'Alaric', 'Fenwick', 'Orin', 'Hadley', 'Rowan' );
		$last   = array( 'Thornfield', 'Ashdown', 'Riverley', 'Mosswood', 'Fernsby', 'Larkspur', 'Windmere', 'Oakhurst' );
		$first  = 0 === $index % 2 ? $female[ $index % 8 ] : $male[ $index % 8 ];
		$family = $last[ ( $index + 3 ) % 8 ];
		return array(
			'name'  => $first . ' ' . $family,
			'email' => strtolower( $first . '.' . $family ) . '@' . self::DOMAIN,
		);
	}

	private static function today(): \DateTimeImmutable {
		return new \DateTimeImmutable( 'today', wp_timezone() );
	}

	private static function utc( \DateTimeImmutable $local ): string {
		return $local->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}
}
