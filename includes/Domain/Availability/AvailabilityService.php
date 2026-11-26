<?php
namespace CalendaristaMarina\Domain\Availability;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Domain\Vessel\Vessel;
use CalendaristaMarina\Install\Tables;
use CalendaristaMarina\Support\DateRange;

/**
 * Read-side availability queries.
 *
 * The source of truth for "is this berth free?" is the interval-overlap check
 * against cmr_reservation_items (live statuses only) plus unexpired holds.
 * Every predicate is half-open (`arrival < :departure AND departure >
 * :arrival`) on bare, indexed DATE columns. The write-side guarantee lives in
 * BookingService/berth_nights — reads here are advisory and may be stale the
 * instant they return; callers must never treat a read as a reservation.
 *
 * Query budget: the property-wide state map costs FIVE indexed queries
 * regardless of berth count — one for berths, one for overlapping
 * reservation items, one for overlapping holds, one for imported channel
 * blocks, one for the marina's own closures. Never query per berth.
 */
final class AvailabilityService {

	/**
	 * Reservation statuses that block inventory. Cancelled and no-show
	 * release the berth; everything else occupies it.
	 *
	 * @return string[]
	 */
	public static function blocking_statuses(): array {
		return array( 'pending', 'confirmed', 'checked_in', 'checked_out' );
	}

	/**
	 * True when the berth has no blocking reservation item overlapping the range.
	 */
	public static function berth_free_of_reservations( int $berth_id, DateRange $range, ?int $exclude_reservation_id = null ): bool {
		global $wpdb;

		$items        = Tables::reservation_items();
		$reservations = Tables::reservations();

		// No exclusion is passed as 0: reservation ids start at 1, so
		// `r.id != 0` would exclude nothing either way.
		$exclude = null === $exclude_reservation_id ? 0 : $exclude_reservation_id;
		$args    = array( $items, $reservations, $berth_id, $range->departure, $range->arrival, $exclude, $exclude );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the status list is AvailabilityService::blocking_statuses(), written out (tests/phpunit/BlockingStatusesSqlTest.php).
		return null === $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ri.id
				FROM %i ri
				INNER JOIN %i r ON r.id = ri.reservation_id
				WHERE ri.berth_id = %d
				  AND ri.arrival < %s
				  AND ri.departure > %s
				  AND r.status IN ('pending', 'confirmed', 'checked_in', 'checked_out')
				  AND ( %d = 0 OR r.id != %d )
				LIMIT 1",
				$args
			)
		);
	}

	/**
	 * True when no live hold from another session overlaps the range.
	 */
	public static function berth_free_of_holds( int $berth_id, DateRange $range, string $exclude_session_key = '' ): bool {
		global $wpdb;

		$holds = Tables::holds();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		return null === $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i
				WHERE berth_id = %d
				  AND arrival < %s
				  AND departure > %s
				  AND expires_at > %s
				  AND ( %s = \'\' OR session_key != %s )
				LIMIT 1',
				$holds,
				$berth_id,
				$range->departure,
				$range->arrival,
				gmdate( 'Y-m-d H:i:s' ),
				$exclude_session_key,
				$exclude_session_key
			)
		);
	}

	/**
	 * True when no imported channel block overlaps the range.
	 *
	 * A block is somebody else's booking — a night Airbnb or Booking.com has
	 * already sold — so it occupies the berth exactly as one of ours does.
	 * It is checked on every path that takes inventory, because a guard that
	 * only runs on the guest-facing path leaves the front desk free to book
	 * over an OTA reservation without a word of warning.
	 */
	public static function berth_free_of_external_blocks( int $berth_id, DateRange $range ): bool {
		global $wpdb;

		$blocks = Tables::ical_blocks();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		return null === $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE berth_id = %d AND arrival < %s AND departure > %s LIMIT 1',
				$blocks,
				$berth_id,
				$range->departure,
				$range->arrival
			)
		);
	}

	/**
	 * True when the marina has not closed any night of the range on this berth
	 * (Closures: a closure on the berth, on its marina, or on every marina).
	 *
	 * Checked on the same paths as the channel blocks above, for the same
	 * reason: a closure only the guest map respected would let the front
	 * desk book straight into it.
	 */
	public static function berth_free_of_closures( int $berth_id, DateRange $range ): bool {
		return Closures::berth_free( $berth_id, $range );
	}

	/**
	 * The marina-map payload: {berth_id: state} for every berth of a property
	 * over a date range, in five indexed queries total.
	 *
	 * States: available | occupied | held | blocked. The derived won't-fit
	 * treatment is computed here as well when the boat's dimensions are supplied,
	 * because fit is a property of berth data the server already holds —
	 * the client should render states, not derive them.
	 *
	 * @return array<int, string>
	 */
	public static function state_map( int $property_id, DateRange $range, ?Vessel $vessel = null, string $exclude_session_key = '' ): array {
		global $wpdb;

		$berths_table = Tables::berths();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$berths = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, status, max_vessel_length, max_beam, depth FROM %i WHERE property_id = %d',
				$berths_table,
				$property_id
			),
			ARRAY_A
		);
		if ( empty( $berths ) ) {
			return array();
		}

		$items        = Tables::reservation_items();
		$reservations = Tables::reservations();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the status list is AvailabilityService::blocking_statuses(), written out (tests/phpunit/BlockingStatusesSqlTest.php).
		$occupied_rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT ri.berth_id
				FROM %i ri
				INNER JOIN %i r ON r.id = ri.reservation_id
				WHERE ri.property_id = %d
				  AND ri.berth_id IS NOT NULL
				  AND ri.arrival < %s
				  AND ri.departure > %s
				  AND r.status IN ('pending', 'confirmed', 'checked_in', 'checked_out')",
				array( $items, $reservations, $property_id, $range->departure, $range->arrival )
			)
		);

		$holds_table = Tables::holds();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$held_rows = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT berth_id FROM %i
				WHERE property_id = %d
				  AND arrival < %s
				  AND departure > %s
				  AND expires_at > %s
				  AND ( %s = \'\' OR session_key != %s )',
				$holds_table,
				$property_id,
				$range->departure,
				$range->arrival,
				gmdate( 'Y-m-d H:i:s' ),
				$exclude_session_key,
				$exclude_session_key
			)
		);

		$blocks_table = Tables::ical_blocks();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$external_rows = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT berth_id FROM %i
				WHERE property_id = %d AND arrival < %s AND departure > %s',
				$blocks_table,
				$property_id,
				$range->departure,
				$range->arrival
			)
		);

		$occupied = array_fill_keys( array_map( 'intval', (array) $occupied_rows ), true );
		$held     = array_fill_keys( array_map( 'intval', (array) $held_rows ), true );
		// An imported block reads as `occupied`, not as a state of its own:
		// to a guest the berth is taken, and which platform took it is
		// nobody's business but the operator's.
		$occupied += array_fill_keys( array_map( 'intval', (array) $external_rows ), true );

		// A berth the marina has closed for any of these nights reads as
		// `blocked`, the state a berth out of service already has: closed is
		// closed, whatever the reason.
		$closed = Closures::closed_berths( $property_id, $range );

		$map = array();
		foreach ( $berths as $berth ) {
			$id = (int) $berth['id'];
			if ( 'active' !== $berth['status'] || true === $closed || isset( $closed[ $id ] ) ) {
				$map[ $id ] = 'blocked';
			} elseif ( isset( $occupied[ $id ] ) ) {
				$map[ $id ] = 'occupied';
			} elseif ( isset( $held[ $id ] ) ) {
				$map[ $id ] = 'held';
			} elseif ( null !== $vessel && null !== $vessel->misfit( $berth ) ) {
				$map[ $id ] = 'wont_fit';
			} else {
				$map[ $id ] = 'available';
			}
		}
		return $map;
	}
}
