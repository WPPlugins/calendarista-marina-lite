<?php
namespace CalendaristaMarina\Domain\Booking;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Install\Tables;
use CalendaristaMarina\Support\Transaction;

/**
 * The safe way to change a reservation's meta from code that read the
 * reservation some time ago.
 *
 * Meta is one JSON document, rewritten whole. A writer that decodes it, does
 * something slow (sends an email, calls a payment provider) and then writes
 * its own copy back erases whatever anyone else stored in the meantime: the
 * sent-flag of another email, a refund record, a cancellation reason. So the
 * write is a second, LOCKED read — take the row lock, decode the meta as it
 * is now, change only the keys this writer owns, write, commit. The lock
 * lives for those few statements and is never held across the slow part.
 *
 * Never call this inside another transaction: MySQL does not nest them, and
 * the START TRANSACTION here would commit the outer one half-way.
 */
final class ReservationMeta {

	/**
	 * Re-read one reservation under its row lock and write what $change
	 * returns.
	 *
	 * @param callable(array<string, mixed>, array<string, mixed>): array<string, mixed> $change
	 *        Receives the meta as stored now and the locked row; returns the
	 *        columns to write. A `meta` entry is the meta ARRAY to store.
	 * @return bool False when the reservation no longer exists or the write failed.
	 */
	public static function update( int $reservation_id, callable $change ): bool {
		global $wpdb;

		return (bool) Transaction::run(
			static function () use ( $wpdb, $reservation_id, $change ): bool {
				$reservations = Tables::reservations();
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', $reservations, $reservation_id ), ARRAY_A );
				if ( ! is_array( $row ) ) {
					return false;
				}

				$meta    = json_decode( (string) ( $row['meta'] ?? '' ), true );
				$columns = $change( is_array( $meta ) ? $meta : array(), $row );
				if ( array() === $columns ) {
					return false;
				}
				if ( array_key_exists( 'meta', $columns ) ) {
					// A failed encode must never reach the column: it would
					// replace the whole document, guest contact included.
					$encoded = wp_json_encode( $columns['meta'] );
					if ( false === $encoded ) {
						return false;
					}
					$columns['meta'] = $encoded;
				}

				$formats = array_map(
					static fn( $value ): string => is_float( $value ) ? '%f' : ( is_int( $value ) ? '%d' : '%s' ),
					array_values( $columns )
				);
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				return false !== $wpdb->update( $reservations, $columns, array( 'id' => $reservation_id ), $formats, array( '%d' ) );
			}
		);
	}

	private function __construct() {
	}
}
