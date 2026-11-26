<?php
namespace CalendaristaMarina\Domain\Booking;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Domain\Vessel\Vessel;
use CalendaristaMarina\Domain\Availability\AvailabilityService;
use CalendaristaMarina\Install\Tables;
use CalendaristaMarina\Support\DateRange;

/**
 * Book-by-type: which real berth a "any Mooring Buoy" booking gets.
 *
 * A type booking is assigned a concrete, free berth at once and marked
 * provisional (reservation_items.assignment = 'auto'); staff can move it
 * before arrival. Holding a REAL berth keeps every type booking inside
 * cmr_berth_nights — the storage-engine double-booking guarantee — so this
 * class only ever chooses; the existing hold and booking paths claim.
 *
 * Choice order: the guest's preferred berth if it is free, then best fit —
 * berths whose neighbouring nights are already booked first (the stay
 * closes a gap instead of opening one), then the operator's sort order.
 * That is the cheap, greedy half of the plan's gap optimiser; moving
 * existing stays around is the operator's (or a later optimiser's) job.
 */
final class BerthAssigner {

	public const MODE_BERTH = 'berth';
	public const MODE_TYPE  = 'type';

	/** @var array<int, string> berth_type_id => booking_mode, per request */
	private static array $modes = array();

	public static function type_mode( int $berth_type_id ): string {
		global $wpdb;

		if ( ! isset( self::$modes[ $berth_type_id ] ) ) {
			$table = Tables::berth_types();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$mode                           = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT booking_mode FROM %i WHERE id = %d', $table, $berth_type_id ) );
			self::$modes[ $berth_type_id ] = self::MODE_TYPE === $mode ? self::MODE_TYPE : self::MODE_BERTH;
		}
		return self::$modes[ $berth_type_id ];
	}

	public static function forget_modes(): void {
		self::$modes = array();
	}

	/**
	 * Free berths of a type for the range, best first. The caller's own
	 * holds do not count against it (state_map excludes the session).
	 *
	 * @return array<int, int> Berth ids.
	 */
	public static function candidates( int $property_id, int $berth_type_id, DateRange $range, string $session_key = '', int $preferred = 0, ?Vessel $vessel = null ): array {
		global $wpdb;

		$berths = Tables::berths();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, sort_order FROM %i WHERE property_id = %d AND berth_type_id = %d AND status = 'active'", $berths, $property_id, $berth_type_id ), ARRAY_A );
		if ( ! is_array( $rows ) || array() === $rows ) {
			return array();
		}

		// With the boat known, a berth it cannot take reads `wont_fit` and
		// drops out here: a type booking must never be handed one.
		$states = AvailabilityService::state_map( $property_id, $range, $vessel, $session_key );
		$free   = array();
		foreach ( $rows as $row ) {
			if ( 'available' === ( $states[ (int) $row['id'] ] ?? '' ) ) {
				$free[ (int) $row['id'] ] = array(
					'id'     => (int) $row['id'],
					'sort'   => (int) $row['sort_order'],
					'before' => false,
					'after'  => false,
				);
			}
		}
		if ( array() === $free ) {
			return array();
		}

		// Which free berths are booked the night before arrival or the
		// night of departure — i.e. where this stay would close a gap.
		$nights       = Tables::berth_nights();
		$before       = ( new \DateTimeImmutable( $range->arrival ) )->modify( '-1 day' )->format( 'Y-m-d' );
		$placeholders = implode( ',', array_fill( 0, count( $free ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$abut = $wpdb->get_results( $wpdb->prepare( "SELECT berth_id, night FROM %i WHERE berth_id IN ($placeholders) AND night IN (%s, %s)", array_merge( array( $nights ), array_keys( $free ), array( $before, $range->departure ) ) ), ARRAY_A );
		foreach ( is_array( $abut ) ? $abut : array() as $row ) {
			$key                   = (string) $row['night'] === $before ? 'before' : 'after';
			$free[ (int) $row['berth_id'] ][ $key ] = true;
		}

		$ranked = self::rank( array_values( $free ) );
		if ( $preferred > 0 && in_array( $preferred, $ranked, true ) ) {
			$ranked = array_values( array_merge( array( $preferred ), array_diff( $ranked, array( $preferred ) ) ) );
		}
		return $ranked;
	}

	/**
	 * Prepare a public checkout's items: an item on a book-by-type berth is
	 * marked 'auto' (provisional), and if its berth is no longer free for
	 * this session — the guest's 15-minute hold ran out and someone took it
	 * — another free berth of the same type is swapped in. The guest booked
	 * the TYPE, so this is keeping the promise, not changing it. Items on
	 * 'berth'-mode types pass through untouched: that promise was the berth.
	 *
	 * The booking transaction still re-validates everything; this only
	 * avoids a needless failure.
	 *
	 * @param array<int, array<string, mixed>> $items {berth_id, arrival, departure}
	 * @return array<int, array<string, mixed>>
	 */
	public static function resolve_items( int $property_id, array $items, string $session_key, ?Vessel $vessel = null ): array {
		global $wpdb;

		$berths = Tables::berths();
		$used    = array_map( static fn( array $item ): int => (int) ( $item['berth_id'] ?? 0 ), $items );
		foreach ( $items as $index => $item ) {
			$berth_id = (int) ( $item['berth_id'] ?? 0 );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$type_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT berth_type_id FROM %i WHERE id = %d AND property_id = %d', $berths, $berth_id, $property_id ) );
			if ( $type_id <= 0 || self::MODE_TYPE !== self::type_mode( $type_id ) ) {
				continue;
			}
			$items[ $index ]['assignment'] = 'auto';

			$range = DateRange::create( (string) ( $item['arrival'] ?? '' ), (string) ( $item['departure'] ?? '' ) );
			$free  = AvailabilityService::berth_free_of_reservations( $berth_id, $range )
				&& AvailabilityService::berth_free_of_holds( $berth_id, $range, $session_key )
				&& AvailabilityService::berth_free_of_external_blocks( $berth_id, $range )
				&& AvailabilityService::berth_free_of_closures( $berth_id, $range );
			if ( $free ) {
				continue;
			}
			$others = array_values( array_diff( $used, array( $berth_id ) ) );
			foreach ( self::candidates( $property_id, $type_id, $range, $session_key, 0, $vessel ) as $candidate ) {
				if ( ! in_array( $candidate, $others, true ) ) {
					$items[ $index ]['berth_id'] = $candidate;
					$used[ $index ]              = $candidate;
					break;
				}
			}
		}
		return $items;
	}

	/**
	 * Best fit first: most neighbouring booked nights (0–2), then the
	 * operator's sort order, then id. Pure — unit-tested.
	 *
	 * @param array<int, array{id:int, sort:int, before:bool, after:bool}> $berths
	 * @return array<int, int>
	 */
	public static function rank( array $berths ): array {
		usort(
			$berths,
			static function ( array $a, array $b ): int {
				$fit_a = (int) $a['before'] + (int) $a['after'];
				$fit_b = (int) $b['before'] + (int) $b['after'];
				return array( $fit_b, $a['sort'], $a['id'] ) <=> array( $fit_a, $b['sort'], $b['id'] );
			}
		);
		return array_map( static fn( array $berth ): int => (int) $berth['id'], $berths );
	}
}
