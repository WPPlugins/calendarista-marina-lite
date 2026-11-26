<?php
namespace CalendaristaMarina\Domain\Booking;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Domain\Vessel\Vessel;
use CalendaristaMarina\Domain\Availability\AvailabilityService;
use CalendaristaMarina\Install\Tables;
use CalendaristaMarina\Support\DateRange;
use CalendaristaMarina\Support\Transaction;

/**
 * Checkout holds with TTL.
 *
 * A hold is a soft claim taken when a guest enters checkout so the berth
 * doesn't vanish under them mid-payment. Doctrine (brief §7.5.4):
 *
 * - Holds participate in every availability read.
 * - Holds expire by TTL, purged by cron AND opportunistically on the read
 *   path — WP-Cron alone is never trusted.
 * - Holds are advisory only. The hard no-double-booking guarantee is the
 *   berth_nights primary key at confirmation; a stale hold can only cause a
 *   temporary false "unavailable", never a double booking.
 */
final class HoldService {

	public const TTL_MINUTES = 15;

	/**
	 * Opportunistic purges are throttled through this transient so a burst of
	 * availability reads doesn't hammer DELETE on every request.
	 */
	private const PURGE_THROTTLE_TRANSIENT = 'calendarista_marina_holds_purged';

	/**
	 * Acquire a hold on a berth for a date range.
	 *
	 * Serialised against concurrent holds/confirms on the same berth via the
	 * berth row lock, then re-validated against reservations and other
	 * sessions' live holds inside the same transaction.
	 *
	 * @throws BookingConflictException When the range is already taken.
	 * @return array{id:int, session_key:string, expires_at:string}
	 */
	public static function acquire( int $property_id, int $berth_id, DateRange $range, string $session_key = '' ): array {
		global $wpdb;

		self::maybe_purge_expired();

		if ( '' === $session_key ) {
			$session_key = self::generate_session_key();
		}

		return Transaction::run(
			static function () use ( $wpdb, $property_id, $berth_id, $range, $session_key ) {
				$berth = Transaction::lock_berth( $berth_id );

				if ( (int) $berth['property_id'] !== $property_id ) {
					throw new \InvalidArgumentException( 'Berth does not belong to the given property.' );
				}
				if ( 'active' !== $berth['status'] ) {
					throw new BookingConflictException( 'Berth is not open for booking.' );
				}
				if ( ! AvailabilityService::berth_free_of_reservations( $berth_id, $range ) ) {
					throw new BookingConflictException( 'Berth is already reserved for part of this range.' );
				}
				if ( ! AvailabilityService::berth_free_of_holds( $berth_id, $range, $session_key ) ) {
					throw new BookingConflictException( 'Berth is currently held by another guest.' );
				}
				// Refuse the hold too, not just the booking: letting a guest
				// hold a night another channel has sold only moves the
				// disappointment to the payment step.
				if ( ! AvailabilityService::berth_free_of_external_blocks( $berth_id, $range ) ) {
					throw new BookingConflictException( 'Berth is booked on another channel for part of this range.' );
				}
				if ( ! AvailabilityService::berth_free_of_closures( $berth_id, $range ) ) {
					throw new BookingConflictException( esc_html__( 'This berth is closed for part of these dates.', 'calendarista-marina-lite' ) );
				}

				$now        = gmdate( 'Y-m-d H:i:s' );
				$expires_at = gmdate( 'Y-m-d H:i:s', time() + self::TTL_MINUTES * MINUTE_IN_SECONDS );

				$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
					Tables::holds(),
					array(
						'session_key' => $session_key,
						'property_id' => $property_id,
						'berth_id'    => $berth_id,
						'arrival'     => $range->arrival,
						'departure'   => $range->departure,
						'expires_at'  => $expires_at,
						'created_at'  => $now,
					),
					array( '%s', '%d', '%d', '%s', '%s', '%s', '%s' )
				);
				if ( false === $inserted ) {
					throw new \RuntimeException( esc_html( 'Failed to create hold: ' . $wpdb->last_error ) );
				}

				return array(
					'id'          => (int) $wpdb->insert_id,
					'session_key' => $session_key,
					'expires_at'  => $expires_at,
				);
			}
		);
	}

	/**
	 * Hold ANY free berth of a type (book-by-type). Tries the guest's
	 * preferred berth first, then BerthAssigner's best fit, each through the
	 * normal per-berth acquire() — so a type hold is locked and validated
	 * exactly like a berth hold. Berths this session already holds for the
	 * same dates are skipped: adding "a Mooring Buoy" twice means two berths.
	 *
	 * @throws BookingConflictException When no berth of the type is free.
	 * @return array{id:int, session_key:string, expires_at:string, berth_id:int}
	 */
	public static function acquire_for_type( int $property_id, int $berth_type_id, DateRange $range, string $session_key = '', int $preferred = 0, ?Vessel $vessel = null ): array {
		if ( '' === $session_key ) {
			$session_key = self::generate_session_key();
		}
		$mine = array();
		foreach ( self::session_holds( $session_key, $property_id ) as $hold ) {
			if ( $hold['arrival'] === $range->arrival && $hold['departure'] === $range->departure ) {
				$mine[] = $hold['berth_id'];
			}
		}
		$candidates = array_values( array_diff( BerthAssigner::candidates( $property_id, $berth_type_id, $range, $session_key, $preferred, $vessel ), $mine ) );

		// A candidate can be taken between the read and its lock; the next
		// one is tried. A handful is plenty — past that the type is full.
		foreach ( array_slice( $candidates, 0, 5 ) as $berth_id ) {
			try {
				return self::acquire( $property_id, $berth_id, $range, $session_key ) + array( 'berth_id' => $berth_id );
			} catch ( BookingConflictException $e ) {
				continue;
			}
		}
		throw new BookingConflictException( 'No berth of this type is free for these dates.' );
	}

	/**
	 * Release every hold owned by a checkout session (after confirm/abandon).
	 */
	public static function release_session( string $session_key ): void {
		global $wpdb;
		$wpdb->delete( Tables::holds(), array( 'session_key' => $session_key ), array( '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
	}

	/**
	 * The unexpired holds a checkout session owns, oldest first.
	 *
	 * A trip lives in the browser's memory, so a reload loses it while the
	 * holds themselves live on server-side for their full TTL. This is what
	 * lets the map put the trip back rather than stranding the guest with
	 * berths that are held for them but invisible to them.
	 *
	 * @return array<int, array{berth_id:int, arrival:string, departure:string, expires_at:string}>
	 */
	public static function session_holds( string $session_key, int $property_id = 0 ): array {
		global $wpdb;

		if ( '' === $session_key ) {
			return array();
		}

		$table = Tables::holds();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT berth_id, arrival, departure, expires_at FROM %i WHERE session_key = %s AND expires_at > %s AND ( %d <= 0 OR property_id = %d ) ORDER BY id ASC', $table, $session_key, gmdate( 'Y-m-d H:i:s' ), $property_id, $property_id ), ARRAY_A );

		return array_map(
			static fn( array $row ): array => array(
				'berth_id'   => (int) $row['berth_id'],
				'arrival'    => (string) $row['arrival'],
				'departure'  => (string) $row['departure'],
				'expires_at' => (string) $row['expires_at'],
			),
			is_array( $rows ) ? $rows : array()
		);
	}

	/**
	 * Cron entry point: hard purge of expired holds.
	 */
	public static function purge_expired(): void {
		global $wpdb;
		$table = Tables::holds();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE expires_at <= %s', $table, gmdate( 'Y-m-d H:i:s' ) ) );
	}

	/**
	 * Read-path purge, throttled to once per 30 seconds. Availability
	 * queries already exclude expired holds by predicate, so this is purely
	 * hygiene — it keeps the holds table small when WP-Cron is dead.
	 */
	public static function maybe_purge_expired(): void {
		if ( false !== get_transient( self::PURGE_THROTTLE_TRANSIENT ) ) {
			return;
		}
		set_transient( self::PURGE_THROTTLE_TRANSIENT, 1, 30 );
		self::purge_expired();
	}

	public static function generate_session_key(): string {
		return bin2hex( random_bytes( 20 ) );
	}
}
