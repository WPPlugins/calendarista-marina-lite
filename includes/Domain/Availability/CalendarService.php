<?php
namespace CalendaristaMarina\Domain\Availability;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Install\Tables;

/**
 * The database half of the availability calendar: gathers a whole window's
 * facts in a fixed number of indexed queries and hands them to the pure
 * CalendarCalculator.
 *
 * Query budget: EIGHT statements for the whole window regardless of its length
 * or the marina's size — never one per night, never one per berth. Every date
 * predicate is a bare comparison on an indexed DATE column (`night >= :from
 * AND night < :to`, holds half-open), so nothing here can degrade into the
 * function-wrapped scan that Classic's calendar became.
 */
final class CalendarService {

	/** Widest window a caller may request, in whole months. */
	public const MAX_MONTHS = 3;

	/**
	 * @return array{from:string, months:int, types:array<int, array{id:int, slug:string}>, nights:array<string, array<string, array<int, int|bool>>>}
	 */
	public static function window( int $property_id, string $from, int $months, string $exclude_session_key = '', int $berth_id = 0 ): array {
		global $wpdb;

		$months = max( 1, min( self::MAX_MONTHS, $months ) );
		$nights = CalendarCalculator::window_nights( $from, $months );
		$start  = $nights[0];
		// Exclusive upper bound: the morning after the window's last night.
		$end = ( new \DateTimeImmutable( (string) end( $nights ) ) )->modify( '+1 day' )->format( 'Y-m-d' );

		$types_table   = Tables::berth_types();
		$berths_table = Tables::berths();

		/*
		 * 1. The types on offer, with their bookable berth counts. A type with
		 * no active berths still appears — the calendar then says "sold out",
		 * which is the truth, rather than hiding the type entirely.
		 */
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$type_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT t.id, t.slug,
					(SELECT COUNT(*) FROM %i p WHERE p.berth_type_id = t.id AND p.status = 'active') AS berth_count
				FROM %i t WHERE t.property_id = %d ORDER BY t.sort_order ASC, t.name ASC",
				$berths_table,
				$types_table,
				$property_id
			),
			ARRAY_A
		);
		$type_rows = is_array( $type_rows ) ? $type_rows : array();

		$types        = array();
		$type_ids     = array();
		$berth_counts = array();
		foreach ( $type_rows as $row ) {
			$id                  = (int) $row['id'];
			$type_ids[]          = $id;
			$types[]             = array(
				'id'   => $id,
				'slug' => (string) $row['slug'],
			);
			$berth_counts[ $id ] = (int) $row['berth_count'];
		}

		if ( $berth_id > 0 ) {
			$restricted = self::restrict_to_berth( $property_id, $berth_id, $types, $berth_counts );
			if ( null === $restricted ) {
				return array(
					'from'   => $start,
					'months' => $months,
					'types'  => array(),
					'nights' => array(),
				);
			}
			$types        = $restricted['types'];
			$type_ids     = $restricted['type_ids'];
			$berth_counts = $restricted['berth_counts'];
		}

		if ( array() === $type_ids ) {
			return array(
				'from'   => $start,
				'months' => $months,
				'types'  => array(),
				'nights' => array(),
			);
		}

		$unavailable = self::claimed_per_night( $property_id, $start, $end, $berth_id );
		self::add_range_occupancy( $unavailable, $property_id, $start, $end, $exclude_session_key, $berth_id );

		return array(
			'from'   => $start,
			'months' => $months,
			'types'  => $types,
			'nights' => CalendarCalculator::build( $nights, $type_ids, $berth_counts, $unavailable, self::rules_by_type( $property_id, $start, $end ) ),
		);
	}

	/**
	 * Booked nights per (night, type), straight off the berth_nights ledger —
	 * the same rows the storage engine uses to refuse a double booking.
	 *
	 * Counts only ACTIVE berths so the arithmetic matches the bookable
	 * totals; a blocked berth is absent from both sides.
	 *
	 * @return array<string, array<int, int>>
	 */
	private static function claimed_per_night( int $property_id, string $start, string $end, int $berth_id = 0 ): array {
		global $wpdb;

		$nights_table  = Tables::berth_nights();
		$berths_table = Tables::berths();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pn.night, p.berth_type_id, COUNT(*) AS taken
				FROM %i pn
				INNER JOIN %i p ON p.id = pn.berth_id
				WHERE p.property_id = %d AND p.status = 'active'
				  AND pn.night >= %s AND pn.night < %s
				  AND ( %d = 0 OR pn.berth_id = %d )
				GROUP BY pn.night, p.berth_type_id",
				$nights_table,
				$berths_table,
				$property_id,
				$start,
				$end,
				$berth_id,
				$berth_id
			),
			ARRAY_A
		);

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (string) $row['night'] ][ (int) $row['berth_type_id'] ] = (int) $row['taken'];
		}
		return $out;
	}

	/**
	 * Folds occupancy that is NOT in the berth_nights ledger into the taken
	 * counts: unexpired holds, nights another channel has sold, and nights
	 * the marina has closed itself (Closures).
	 *
	 * Both are ranges rather than night rows, so they are expanded in PHP.
	 * The volume is small by construction — holds live fifteen minutes, and
	 * channel blocks are one row per remote booking.
	 *
	 * ONE SHARED COUNTED SET, and that is the whole reason these two sources
	 * share a loop. Two holds cannot cover the same berth-night, so counting
	 * holds alone could never double-count. A hold and a channel block CAN,
	 * and so can two subscriptions that both know about the same booking —
	 * counting each of them would report a type as more heavily booked than
	 * it is and hide berths that are genuinely for sale. The set is seeded
	 * from the ledger for the same reason, then marked as the loop runs.
	 *
	 * @param array<string, array<int, int>> $unavailable Modified in place.
	 */
	private static function add_range_occupancy( array &$unavailable, int $property_id, string $start, string $end, string $exclude_session_key, int $berth_id = 0 ): void {
		$ranges = array_merge(
			self::hold_ranges( $property_id, $start, $end, $exclude_session_key, $berth_id ),
			self::channel_block_ranges( $property_id, $start, $end, $berth_id ),
			Closures::ranges( $property_id, $start, $end, $berth_id )
		);
		if ( array() === $ranges ) {
			return;
		}

		$berth_ids = array_values( array_unique( array_map( static fn( array $range ): int => (int) $range['berth_id'], $ranges ) ) );
		$counted   = self::claimed_berth_nights( $berth_ids, $start, $end );

		foreach ( $ranges as $range ) {
			$berth   = (int) $range['berth_id'];
			$type_id = (int) $range['berth_type_id'];
			$night   = new \DateTimeImmutable( max( (string) $range['arrival'], $start ) );
			$stop    = new \DateTimeImmutable( min( (string) $range['departure'], $end ) );

			for ( ; $night < $stop; $night = $night->modify( '+1 day' ) ) {
				$key = $night->format( 'Y-m-d' );
				if ( isset( $counted[ $berth ][ $key ] ) ) {
					continue;
				}
				$counted[ $berth ][ $key ]       = true;
				$unavailable[ $key ][ $type_id ] = (int) ( $unavailable[ $key ][ $type_id ] ?? 0 ) + 1;
			}
		}
	}

	/**
	 * Unexpired holds overlapping the window, as ranges.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function hold_ranges( int $property_id, string $start, string $end, string $exclude_session_key, int $berth_id = 0 ): array {
		global $wpdb;

		$holds_table   = Tables::holds();
		$berths_table = Tables::berths();

		// Non-positive berth = every berth. A visitor's own trip (their
		// session key, when given) must never look unavailable to them.
		$berth_id = max( 0, $berth_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT h.berth_id, h.arrival, h.departure, p.berth_type_id
			FROM %i h
			INNER JOIN %i p ON p.id = h.berth_id
			WHERE h.property_id = %d
			  AND h.arrival < %s
			  AND h.departure > %s
			  AND h.expires_at > %s
			  AND p.status = 'active'
			  AND ( %d = 0 OR h.berth_id = %d )
			  AND ( %s = '' OR h.session_key != %s )",
				$holds_table,
				$berths_table,
				$property_id,
				$end,
				$start,
				gmdate( 'Y-m-d H:i:s' ),
				$berth_id,
				$berth_id,
				$exclude_session_key,
				$exclude_session_key
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Nights another channel has sold, as ranges.
	 *
	 * There is no session exclusion here and there should not be: a channel
	 * block belongs to a booking made somewhere else entirely, so no visitor
	 * of this site can ever have a claim to it.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function channel_block_ranges( int $property_id, string $start, string $end, int $berth_id = 0 ): array {
		global $wpdb;

		$blocks_table  = Tables::ical_blocks();
		$berths_table = Tables::berths();

		// Non-positive berth = every berth.
		$berth_id = max( 0, $berth_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT b.berth_id, b.arrival, b.departure, p.berth_type_id
			FROM %i b
			INNER JOIN %i p ON p.id = b.berth_id
			WHERE b.property_id = %d
			  AND b.arrival < %s
			  AND b.departure > %s
			  AND p.status = 'active'
			  AND ( %d = 0 OR b.berth_id = %d )",
				$blocks_table,
				$berths_table,
				$property_id,
				$end,
				$start,
				$berth_id,
				$berth_id
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * @param int[] $berth_ids
	 * @return array<int, array<string, true>>
	 */
	private static function claimed_berth_nights( array $berth_ids, string $start, string $end ): array {
		global $wpdb;

		if ( array() === $berth_ids ) {
			return array();
		}

		$nights_table = Tables::berth_nights();
		$placeholders = implode( ',', array_fill( 0, count( $berth_ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT berth_id, night FROM %i WHERE berth_id IN ($placeholders) AND night >= %s AND night < %s",
				array_merge( array( $nights_table ), $berth_ids, array( $start, $end ) )
			),
			ARRAY_A
		);

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (int) $row['berth_id'] ][ (string) $row['night'] ] = true;
		}
		return $out;
	}

	/**
	 * Rate rules of each type's DEFAULT plan (lowest id — the same resolution
	 * the quoted booking path uses), narrowed to the window. A type with no
	 * plan gets an empty list, which the calculator reads as unsellable.
	 *
	 * @return array<int, array<int, array<string, mixed>>>
	 */
	private static function rules_by_type( int $property_id, string $start, string $end ): array {
		global $wpdb;

		$plans_table = Tables::rate_plans();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$plan_rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT id, berth_type_id FROM %i WHERE property_id = %d ORDER BY id ASC', $plans_table, $property_id ),
			ARRAY_A
		);

		$plan_of_type = array();
		foreach ( is_array( $plan_rows ) ? $plan_rows : array() as $row ) {
			$type_id = (int) $row['berth_type_id'];
			if ( ! isset( $plan_of_type[ $type_id ] ) ) {
				$plan_of_type[ $type_id ] = (int) $row['id'];
			}
		}
		if ( array() === $plan_of_type ) {
			return array();
		}

		$plan_ids     = array_values( $plan_of_type );
		$placeholders = implode( ',', array_fill( 0, count( $plan_ids ), '%d' ) );
		$rules_table  = Tables::rate_rules();
		// The window's last night is one day before the exclusive end.
		$last_night = ( new \DateTimeImmutable( $end ) )->modify( '-1 day' )->format( 'Y-m-d' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rule_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, rate_plan_id, date_from, date_to, dow_mask, arrival_dow_mask, min_stay, priority
				FROM %i
				WHERE rate_plan_id IN ($placeholders) AND date_from <= %s AND date_to >= %s",
				array_merge( array( $rules_table ), $plan_ids, array( $last_night, $start ) )
			),
			ARRAY_A
		);

		$by_plan = array();
		foreach ( is_array( $rule_rows ) ? $rule_rows : array() as $row ) {
			$by_plan[ (int) $row['rate_plan_id'] ][] = $row;
		}

		$out = array();
		foreach ( $plan_of_type as $type_id => $plan_id ) {
			$out[ $type_id ] = $by_plan[ $plan_id ] ?? array();
		}
		return $out;
	}
	/**
	 * Narrows a window to ONE berth: its type only, with a count of one.
	 *
	 * This is the mode that can actually promise. Marina-level counts cannot
	 * prove a range is bookable (see CalendarCalculator), but one berth's own
	 * nights are definitive — free means this exact berth is yours to take.
	 *
	 * A berth that is blocked or retired keeps its type but reports a count of
	 * zero, so every night reads as taken rather than the berth vanishing.
	 *
	 * @param array<int, array{id:int, slug:string}> $types
	 * @param array<int, int>                        $berth_counts
	 * @return array{types:array<int, array{id:int, slug:string}>, type_ids:int[], berth_counts:array<int, int>}|null
	 */
	private static function restrict_to_berth( int $property_id, int $berth_id, array $types, array $berth_counts ): ?array {
		global $wpdb;

		$berths = Tables::berths();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT berth_type_id, status FROM %i WHERE id = %d AND property_id = %d', $berths, $berth_id, $property_id ), ARRAY_A );
		if ( null === $row ) {
			return null;
		}

		$type_id = (int) $row['berth_type_id'];
		$kept    = array();
		foreach ( $types as $type ) {
			if ( $type['id'] === $type_id ) {
				$kept[] = $type;
			}
		}
		if ( array() === $kept ) {
			return null;
		}

		return array(
			'types'        => $kept,
			'type_ids'     => array( $type_id ),
			'berth_counts' => array( $type_id => 'active' === (string) $row['status'] ? 1 : 0 ),
		);
	}
}
