<?php
namespace CalendaristaMarina\Domain\Availability;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Domain\Quote\RuleMatcher;

/**
 * Per-night, per-type calendar flags — the pure half of the availability
 * calendar (CalendarService does the SQL).
 *
 * WHAT THIS CAN AND CANNOT SAY. The unit here is one night at MARINA level:
 * "N berths of type T have this night unclaimed". Night counts can never
 * prove that ONE berth is free across a whole range — berth A free Monday
 * and berth B free Tuesday sums to "free" on both nights with no berth
 * spanning both. So:
 *
 *   - free == 0 is DEFINITE: no range may span that night.
 *   - free > 0 is a HINT: the range may still be unbookable.
 *
 * The client is written to that asymmetry (hard-block only the definite
 * case), and BookingService remains the only authority. Vessel length and
 * per-berth attributes are deliberately absent — they are berth facts, and
 * the map itself stays the precise instrument.
 *
 * Pure: no WordPress, no database, no clock.
 */
final class CalendarCalculator {

	/**
	 * @param string[]                                     $nights        Y-m-d, the window's nights in order.
	 * @param int[]                                        $type_ids      Berth-type ids to report on.
	 * @param array<int, int>                              $berth_counts  type_id => bookable berth count.
	 * @param array<string, array<int, int>>               $unavailable   night => type_id => berths already taken.
	 * @param array<int, array<int, array<string, mixed>>> $rules_by_type type_id => rate rules (empty = unsellable).
	 *
	 * @return array<string, array<string, array<int, int|bool>>> night => flag maps, sparse.
	 */
	public static function build( array $nights, array $type_ids, array $berth_counts, array $unavailable, array $rules_by_type ): array {
		$out = array();

		foreach ( $nights as $night ) {
			$free      = array();
			$closed    = array();
			$no_arrive = array();
			$min_stay  = array();

			foreach ( $type_ids as $type_id ) {
				$type_id = (int) $type_id;
				$taken   = (int) ( $unavailable[ $night ][ $type_id ] ?? 0 );
				$total   = (int) ( $berth_counts[ $type_id ] ?? 0 );

				$free[ $type_id ] = max( 0, $total - $taken );

				$rule = RuleMatcher::match( $night, $rules_by_type[ $type_id ] ?? array() );

				if ( null === $rule ) {
					// No rule covers the night, so it cannot be priced — the
					// quote engine's `no_rate` is a hard error, never free.
					$closed[ $type_id ] = true;
					continue;
				}

				if ( ! RuleMatcher::allows_arrival( $night, $rule ) ) {
					$no_arrive[ $type_id ] = true;
				}

				// Only a real constraint is worth transmitting; 0 and 1 both
				// mean "any length" to the quote engine.
				$min = (int) ( $rule['min_stay'] ?? 0 );
				if ( $min > 1 ) {
					$min_stay[ $type_id ] = $min;
				}
			}

			$entry = array( 'free' => $free );
			if ( array() !== $closed ) {
				$entry['closed'] = $closed;
			}
			if ( array() !== $no_arrive ) {
				$entry['noArrive'] = $no_arrive;
			}
			if ( array() !== $min_stay ) {
				$entry['minStay'] = $min_stay;
			}

			$out[ $night ] = $entry;
		}

		return $out;
	}

	/**
	 * The nights of a window: `$months` whole calendar months from the first
	 * of `$from`'s month. Half-open per the plugin's convention — the night
	 * a guest departs is not one of theirs.
	 *
	 * @return string[]
	 */
	public static function window_nights( string $from, int $months ): array {
		$start  = ( new \DateTimeImmutable( $from ) )->modify( 'first day of this month' );
		$end    = $start->modify( '+' . max( 1, $months ) . ' months' );
		$nights = array();

		for ( $day = $start; $day < $end; $day = $day->modify( '+1 day' ) ) {
			$nights[] = $day->format( 'Y-m-d' );
		}

		return $nights;
	}
}
