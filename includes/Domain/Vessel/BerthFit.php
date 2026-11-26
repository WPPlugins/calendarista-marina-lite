<?php
namespace CalendaristaMarina\Domain\Vessel;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Domain\Booking\BookingConflictException;
use CalendaristaMarina\Install\Tables;

/**
 * Refusing a boat a berth cannot take, in words the skipper can act on.
 *
 * The map greys such berths out, but a hold or a checkout can still arrive
 * for one: a link shared by someone with a smaller boat, a stale tab, a
 * crafted request. The refusal therefore lives server-side, and says which
 * dimension is the problem so the next berth tried is the right kind.
 */
final class BerthFit {

	/**
	 * @param 'length'|'beam'|'draft' $dimension
	 */
	public static function message( string $dimension, string $code ): string {
		switch ( $dimension ) {
			case 'beam':
				/* translators: %s: berth code. */
				return sprintf( __( 'Berth %s is too narrow for this boat.', 'calendarista-marina-lite' ), $code );
			case 'draft':
				/* translators: %s: berth code. */
				return sprintf( __( 'Berth %s is too shallow for this boat.', 'calendarista-marina-lite' ), $code );
			default:
				/* translators: %s: berth code. */
				return sprintf( __( 'Berth %s is too short for this boat.', 'calendarista-marina-lite' ), $code );
		}
	}

	/**
	 * A plain read, for the paths that only place a hold. The booking
	 * transaction repeats the check on the locked row; this one exists so a
	 * skipper is told at "add to trip", not after typing their card number.
	 *
	 * @throws BookingConflictException When the boat does not fit.
	 */
	public static function assert( int $berth_id, ?Vessel $vessel ): void {
		global $wpdb;

		if ( null === $vessel ) {
			return;
		}
		$berths = Tables::berths();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$berth = $wpdb->get_row( $wpdb->prepare( 'SELECT code, max_vessel_length, max_beam, depth FROM %i WHERE id = %d', $berths, $berth_id ), ARRAY_A );
		if ( ! is_array( $berth ) ) {
			return;
		}
		$misfit = $vessel->misfit( $berth );
		if ( null !== $misfit ) {
			throw new BookingConflictException( esc_html( self::message( $misfit, (string) $berth['code'] ) ) );
		}
	}
}
