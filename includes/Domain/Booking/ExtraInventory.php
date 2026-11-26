<?php
namespace CalendaristaMarina\Domain\Booking;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Domain\Availability\AvailabilityService;
use CalendaristaMarina\Install\Tables;
use CalendaristaMarina\Support\DateRange;

/**
 * Real inventory for extras: an extra's `stock` is how many exist AT ONCE
 * (three kayaks, two e-bikes, one sauna slot a day). A booking holds its
 * quantity for every night of its stay; on any night, everything booked
 * across overlapping reservations must fit inside the stock.
 *
 * The same reservations that block a berth hold stock — pending (awaiting
 * payment), confirmed, checked in/out — and cancelling releases it, because
 * a cancelled reservation simply stops matching.
 *
 * Race safety: assert_available() runs INSIDE the booking transaction and
 * takes the extras' row locks (FOR UPDATE) before summing usage, so two
 * guests cannot both take the last kayak. Unlike berths there is no unique
 * key underneath as a backstop, so the lock-then-count order IS the
 * guarantee — see the caller contract on assert_available(), and
 * tests/concurrency/extras_runner.php, which proves it. Every writer locks
 * berths first, then extras in ascending id order — one total order, so no
 * deadlocks. remaining() is the lock-free read for display and quotes.
 */
final class ExtraInventory {

	/**
	 * Throws when any requested extra would exceed its stock on any night.
	 *
	 * CALLER CONTRACT: call this before the transaction's first PLAIN read
	 * (locking reads — FOR UPDATE — are fine before it). Its usage count is
	 * only current if the snapshot is taken after its locks are granted.
	 *
	 * @param array<int, int>      $requested extra_id => quantity (as priced).
	 * @param int                  $exclude_reservation_id A reservation being moved, not added.
	 * @throws BookingConflictException When stock runs out.
	 */
	public static function assert_available( array $requested, DateRange $range, int $exclude_reservation_id = 0 ): void {
		self::assert_trip_available(
			array(
				array(
					'range'  => $range,
					'extras' => $requested,
				),
			),
			$exclude_reservation_id
		);
	}

	/**
	 * The whole trip at once: each berth's extras on that berth's own nights.
	 * One call, because the caller contract allows ONE lock phase — a second
	 * call would lock after the first one's reads fixed the snapshot. Two
	 * berths of one trip taking the same extra also count against each
	 * other on the nights they share.
	 *
	 * Same CALLER CONTRACT as assert_available().
	 *
	 * @param array<int, array{range:DateRange, extras:array<int, int>}> $requests
	 * @throws BookingConflictException When stock runs out.
	 */
	public static function assert_trip_available( array $requests, int $exclude_reservation_id = 0 ): void {
		global $wpdb;

		// extra_id => list of this trip's new bookings of it.
		$wanted = array();
		foreach ( $requests as $request ) {
			foreach ( $request['extras'] as $extra_id => $quantity ) {
				if ( (int) $quantity > 0 ) {
					$wanted[ (int) $extra_id ][] = array(
						'arrival'   => $request['range']->arrival,
						'departure' => $request['range']->departure,
						'quantity'  => (int) $quantity,
					);
				}
			}
		}
		if ( array() === $wanted ) {
			return;
		}
		ksort( $wanted );

		// Phase 1: take EVERY extra's lock before reading anything. Under
		// REPEATABLE READ a transaction's snapshot is fixed by its first plain
		// read; counting usage after that point but before a lock we then
		// wait on would miss the booking that held the lock — the race the
		// extras concurrency runner caught. Locking reads never fix it.
		$table  = Tables::extras();
		$locked = array();
		foreach ( array_keys( $wanted ) as $extra_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$locked[ $extra_id ] = $wpdb->get_row( $wpdb->prepare( 'SELECT id, name, stock FROM %i WHERE id = %d FOR UPDATE', $table, $extra_id ), ARRAY_A );
		}

		// Phase 2: count, now that nobody else can add to these extras.
		foreach ( $wanted as $extra_id => $new ) {
			$extra = $locked[ $extra_id ];
			if ( null === $extra || null === $extra['stock'] ) {
				continue; // Deleted meanwhile, or unlimited.
			}
			$span = DateRange::create( min( array_column( $new, 'arrival' ) ), max( array_column( $new, 'departure' ) ) );
			$left = self::shortfall( self::bookings_of( (int) $extra_id, $span, $exclude_reservation_id ), $new, (int) $extra['stock'] );
			if ( null !== $left ) {
				throw new BookingConflictException(
					esc_html(
						$left <= 0
							? sprintf( '%s is sold out for these dates.', (string) $extra['name'] )
							: sprintf( 'Only %1$d x %2$s left for these dates.', $left, (string) $extra['name'] )
					)
				);
			}
		}
	}

	/**
	 * Does a trip's new use of one extra fit its stock? Null when it fits;
	 * otherwise how many were free (before the trip) on the first night it
	 * does not. Only nights the trip actually uses matter. Pure — unit-tested.
	 *
	 * @param array<int, array{arrival:string, departure:string, quantity:int|string}> $existing
	 * @param array<int, array{arrival:string, departure:string, quantity:int|string}> $new
	 */
	public static function shortfall( array $existing, array $new, int $stock ): ?int {
		$nights = array();
		foreach ( $new as $booking ) {
			foreach ( DateRange::create( $booking['arrival'], $booking['departure'] )->night_list() as $night ) {
				$nights[ $night ] = true;
			}
		}
		ksort( $nights );
		foreach ( array_keys( $nights ) as $night ) {
			$used = self::used_on( $existing, $night );
			if ( $used + self::used_on( $new, $night ) > $stock ) {
				return max( 0, $stock - $used );
			}
		}
		return null;
	}

	/**
	 * @param array<int, array{arrival:string, departure:string, quantity:int|string}> $bookings
	 */
	private static function used_on( array $bookings, string $night ): int {
		$used = 0;
		foreach ( $bookings as $booking ) {
			// Half-open: a guest leaving today frees tonight.
			if ( $booking['arrival'] <= $night && $night < $booking['departure'] ) {
				$used += (int) $booking['quantity'];
			}
		}
		return $used;
	}

	/**
	 * How many of each stocked extra are still free on EVERY night of the
	 * range. Unlimited extras map to null. Lock-free: for display and for
	 * the quote's early warning — the booking transaction has the last word.
	 *
	 * @param array<int, int|null> $stocks extra_id => stock (null = unlimited).
	 * @return array<int, int|null>
	 */
	public static function remaining( array $stocks, DateRange $range, int $exclude_reservation_id = 0 ): array {
		$out = array();
		foreach ( $stocks as $extra_id => $stock ) {
			$out[ $extra_id ] = null === $stock
				? null
				: max( 0, (int) $stock - self::peak( self::bookings_of( (int) $extra_id, $range, $exclude_reservation_id ), $range ) );
		}
		return $out;
	}

	/**
	 * The busiest night's total: sum of every booking covering that night,
	 * maximised over the nights of the range. Pure — unit-tested.
	 *
	 * @param array<int, array{arrival:string, departure:string, quantity:int|string}> $bookings
	 */
	public static function peak( array $bookings, DateRange $range ): int {
		$peak = 0;
		foreach ( $range->night_list() as $night ) {
			$used = 0;
			foreach ( $bookings as $booking ) {
				// Half-open: a guest leaving today frees tonight.
				if ( $booking['arrival'] <= $night && $night < $booking['departure'] ) {
					$used += (int) $booking['quantity'];
				}
			}
			$peak = max( $peak, $used );
		}
		return $peak;
	}

	/**
	 * @return array<int, array{arrival:string, departure:string, quantity:int}>
	 */
	private static function bookings_of( int $extra_id, DateRange $range, int $exclude_reservation_id ): array {
		global $wpdb;

		$reservation_extras = Tables::reservation_extras();
		$reservations       = Tables::reservations();
		$items              = Tables::reservation_items();

		// An extra is used for its own berth's nights (migration 015); rows
		// without a berth belong to the whole reservation. The overlap filter
		// stays on the reservation's bare, indexed dates (a trip spans all its
		// berths) — the per-night count does the exact item overlap.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the status list is AvailabilityService::blocking_statuses(), written out (tests/phpunit/BlockingStatusesSqlTest.php).
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT COALESCE(ri.arrival, r.arrival) AS arrival, COALESCE(ri.departure, r.departure) AS departure, re.quantity
				FROM %i re
				INNER JOIN %i r ON r.id = re.reservation_id
				LEFT JOIN %i ri ON ri.id = re.reservation_item_id
				WHERE re.extra_id = %d
				  AND r.arrival < %s
				  AND r.departure > %s
				  AND r.id <> %d
				  AND r.status IN ('pending', 'confirmed', 'checked_in', 'checked_out')",
				array( $reservation_extras, $reservations, $items, $extra_id, $range->departure, $range->arrival, $exclude_reservation_id )
			),
			ARRAY_A
		);

		return array_map(
			static fn( array $row ): array => array(
				'arrival'   => (string) $row['arrival'],
				'departure' => (string) $row['departure'],
				'quantity'  => (int) $row['quantity'],
			),
			is_array( $rows ) ? $rows : array()
		);
	}
}
