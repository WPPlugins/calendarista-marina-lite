<?php
namespace CalendaristaMarina\Domain\Booking;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Domain\Availability\AvailabilityService;
use CalendaristaMarina\Domain\Vessel\BerthFit;
use CalendaristaMarina\Domain\Vessel\Vessel;
use CalendaristaMarina\Install\Tables;
use CalendaristaMarina\Support\DateRange;
use CalendaristaMarina\Support\Transaction;

/**
 * The front-desk operations BookingService deliberately does not do:
 * status transitions (check-in/out), reschedules, and refunds.
 *
 * Reschedules run under the same layered double-booking defence as
 * creation: berth locks in ascending id order, availability re-check
 * EXCLUDING this reservation, then re-claiming berth_nights — where a
 * duplicate key still is the storage-engine verdict. The reservation's
 * own nights are deleted first inside the transaction, so moving a stay
 * one day forward never collides with itself; on any conflict the whole
 * transaction (including that delete) rolls back and the original nights
 * stand untouched.
 *
 * A refund is bookkeeping: a negative payments row (status 'refunded'),
 * so net-paid is a plain SUM.
 */
final class FrontDeskService {

	/** action => [from-status, to-status] */
	private const TRANSITIONS = array(
		'check_in'      => array( 'confirmed', 'checked_in' ),
		'check_out'     => array( 'checked_in', 'checked_out' ),
		'undo_check_in' => array( 'checked_in', 'confirmed' ),
	);

	/**
	 * @return string[] The valid status actions (REST enum source).
	 */
	public static function status_actions(): array {
		return array_keys( self::TRANSITIONS );
	}

	/**
	 * Apply one front-desk status transition.
	 *
	 * @return string The new status.
	 * @throws \InvalidArgumentException On unknown reservation or an illegal transition.
	 */
	public static function set_status( int $reservation_id, string $action ): string {
		global $wpdb;

		if ( ! isset( self::TRANSITIONS[ $action ] ) ) {
			throw new \InvalidArgumentException( 'Unknown status action.' );
		}
		list( $from, $to ) = self::TRANSITIONS[ $action ];

		Transaction::run(
			static function () use ( $wpdb, $reservation_id, $from, $to ) {
				$reservations = Tables::reservations();
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, status FROM %i WHERE id = %d FOR UPDATE', $reservations, $reservation_id ), ARRAY_A );
				if ( null === $row ) {
					throw new \InvalidArgumentException( esc_html( 'Unknown reservation: ' . $reservation_id ) );
				}
				if ( (string) $row['status'] !== $from ) {
					throw new \InvalidArgumentException(
						esc_html(
							sprintf(
								/* translators: 1: required status, 2: actual status. */
								__( 'This action needs a %1$s reservation; this one is %2$s.', 'calendarista-marina-lite' ),
								$from,
								(string) $row['status']
							)
						)
					);
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$wpdb->update(
					$reservations,
					array(
						'status'     => $to,
						'updated_at' => gmdate( 'Y-m-d H:i:s' ),
					),
					array( 'id' => $reservation_id ),
					array( '%s', '%s' ),
					array( '%d' )
				);
			}
		);

		do_action( 'calendarista_marina_reservation_updated', $reservation_id, $action );

		return $to;
	}

	/**
	 * Modify a live reservation: per-item dates and/or berth, party size,
	 * guest contact, and (manual path) the total.
	 *
	 * The persisted nightly_breakdown is the PRICE HISTORY of the original
	 * booking and is deliberately left untouched — a reschedule does not
	 * re-price; the operator adjusts the total explicitly when money should
	 * change (matching how front desks actually negotiate changes).
	 *
	 * @param array{
	 *   items?: array<int, array{id:int|string, berth_id?:int|string, arrival:string, departure:string, assignment?:string}>,
	 *   arrival?:string, departure?:string,
	 *   adults?:int, children?:int, guest_name?:string, guest_email?:string,
	 *   guest_details?: array<string, string>, total?:float|null,
	 *   vessel?: array<string, mixed>, allow_misfit?: bool
	 * } $args
	 * @throws BookingConflictException When the new range is taken.
	 * @throws \InvalidArgumentException On invalid input.
	 */
	public static function reschedule( int $reservation_id, array $args ): void {
		global $wpdb;

		Transaction::run(
			static function () use ( $wpdb, $reservation_id, $args ) {
				$reservations = Tables::reservations();
				$items_table  = Tables::reservation_items();
				$nights       = Tables::berth_nights();

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$reservation = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', $reservations, $reservation_id ), ARRAY_A );
				if ( null === $reservation ) {
					throw new \InvalidArgumentException( esc_html( 'Unknown reservation: ' . $reservation_id ) );
				}
				if ( ! in_array( (string) $reservation['status'], array( 'pending', 'confirmed', 'checked_in' ), true ) ) {
					throw new \InvalidArgumentException( esc_html__( 'Only pending, confirmed or in-house reservations can be modified.', 'calendarista-marina-lite' ) );
				}

				// Locking read, deliberately: no PLAIN read may run before the
				// extras' stock check below takes its locks (ExtraInventory's
				// caller contract). reservation_id is indexed, so this locks
				// only this reservation's own rows.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$existing_items = $wpdb->get_results( $wpdb->prepare( 'SELECT id, berth_id, arrival, departure FROM %i WHERE reservation_id = %d ORDER BY id ASC FOR UPDATE', $items_table, $reservation_id ), ARRAY_A );
				$existing_items = is_array( $existing_items ) ? $existing_items : array();
				$by_id          = array_column( $existing_items, null, 'id' );

				// The boat this edit leaves on the booking, and whether the edit
				// changed its size. A boat is only judged against a berth when
				// the edit touched one of the two: an overhang the office already
				// accepted must not block a later change of phone number.
				$old_boat     = Vessel::from_row( $reservation );
				$boat         = isset( $args['vessel'] ) && is_array( $args['vessel'] ) ? Vessel::from_array( $args['vessel'] ) : $old_boat;
				$cm           = static fn( ?float $metres ): int => null === $metres ? 0 : (int) round( $metres * 100 );
				$boat_resized = $cm( $boat->length ) !== $cm( $old_boat->length ) || $cm( $boat->beam ) !== $cm( $old_boat->beam ) || $cm( $boat->draft ) !== $cm( $old_boat->draft );
				$judge        = static function ( array $berth ) use ( $boat, $args ): void {
					$misfit = empty( $args['allow_misfit'] ) ? $boat->misfit( $berth ) : null;
					if ( null !== $misfit ) {
						throw new BookingConflictException( esc_html( BerthFit::message( $misfit, (string) $berth['code'] ) ) );
					}
				};

				// Normalise the two calling shapes: explicit per-item changes,
				// or one arrival/departure applied to every item.
				$changes = array();
				if ( isset( $args['items'] ) && is_array( $args['items'] ) && array() !== $args['items'] ) {
					foreach ( $args['items'] as $change ) {
						$item_id = (int) ( $change['id'] ?? 0 );
						if ( ! isset( $by_id[ $item_id ] ) ) {
							throw new \InvalidArgumentException( esc_html( 'Unknown reservation item: ' . $item_id ) );
						}
						$changes[ $item_id ] = array(
							'berth_id' => (int) ( $change['berth_id'] ?? 0 ) > 0 ? (int) $change['berth_id'] : (int) $by_id[ $item_id ]['berth_id'],
							'range'    => DateRange::create( (string) ( $change['arrival'] ?? '' ), (string) ( $change['departure'] ?? '' ) ),
							// "Keep this berth": confirm a provisional assignment as is.
							'fix'      => 'fixed' === ( $change['assignment'] ?? '' ),
						);
					}
				} elseif ( isset( $args['arrival'], $args['departure'] ) ) {
					$range = DateRange::create( (string) $args['arrival'], (string) $args['departure'] );
					foreach ( $existing_items as $item ) {
						$changes[ (int) $item['id'] ] = array(
							'berth_id' => (int) $item['berth_id'],
							'range'    => $range,
						);
					}
				}

				if ( array() !== $changes ) {
					// Same total lock order as creation: ascending berth id.
					$target_berths = array_unique( array_column( $changes, 'berth_id' ) );
					sort( $target_berths );
					$locked = array();
					foreach ( $target_berths as $berth_id ) {
						$berth = Transaction::lock_berth( (int) $berth_id );
						if ( (int) $berth['property_id'] !== (int) $reservation['property_id'] ) {
							throw new \InvalidArgumentException( 'Berth does not belong to this property.' );
						}
						if ( 'active' !== $berth['status'] ) {
							throw new BookingConflictException( esc_html( 'Berth ' . $berth['code'] . ' is not open for booking.' ) );
						}
						$locked[ (int) $berth_id ] = $berth;
					}
					foreach ( $changes as $item_id => $change ) {
						if ( $boat_resized || (int) $change['berth_id'] !== (int) $by_id[ $item_id ]['berth_id'] ) {
							$judge( $locked[ $change['berth_id'] ] );
						}
					}

					// The booking's extras move with it: re-check their stock
					// for the new dates, not counting this reservation itself.
					$reservation_extras = Tables::reservation_extras();
					// Locking read for the same reason as $existing_items above.
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
					$own_extras = $wpdb->get_results( $wpdb->prepare( 'SELECT extra_id, quantity, reservation_item_id FROM %i WHERE reservation_id = %d FOR UPDATE', $reservation_extras, $reservation_id ), ARRAY_A );
					if ( is_array( $own_extras ) && array() !== $own_extras ) {
						// Each berth's extras move with THAT berth's new dates;
						// a row tied to no berth (pre-015) follows the whole trip.
						$new_ranges = array();
						foreach ( $existing_items as $item ) {
							$new_ranges[ (int) $item['id'] ] = isset( $changes[ (int) $item['id'] ] )
								? $changes[ (int) $item['id'] ]['range']
								: DateRange::create( (string) $item['arrival'], (string) $item['departure'] );
						}
						$whole    = DateRange::create( min( array_map( static fn( DateRange $r ): string => $r->arrival, $new_ranges ) ), max( array_map( static fn( DateRange $r ): string => $r->departure, $new_ranges ) ) );
						$requests = array();
						foreach ( $own_extras as $own ) {
							$item_id = (int) ( $own['reservation_item_id'] ?? 0 );
							$range   = $new_ranges[ $item_id ] ?? $whole;
							$key     = $range->arrival . '|' . $range->departure;
							$requests[ $key ]['range']                            = $range;
							$requests[ $key ]['extras'][ (int) $own['extra_id'] ] = ( $requests[ $key ]['extras'][ (int) $own['extra_id'] ] ?? 0 ) + (int) $own['quantity'];
						}
						ExtraInventory::assert_trip_available( array_values( $requests ), $reservation_id );
					}

					// Release our own nights first so a same-berth date shift
					// cannot collide with itself; a rollback restores them.
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
					$wpdb->query( $wpdb->prepare( 'DELETE pn FROM %i pn INNER JOIN %i ri ON ri.id = pn.reservation_item_id WHERE ri.reservation_id = %d', $nights, $items_table, $reservation_id ) );

					foreach ( $changes as $item_id => $change ) {
						if ( ! AvailabilityService::berth_free_of_reservations( $change['berth_id'], $change['range'], $reservation_id ) ) {
							throw new BookingConflictException( esc_html( 'Berth ' . $locked[ $change['berth_id'] ]['code'] . ' is already reserved for part of this range.' ) );
						}
						if ( ! AvailabilityService::berth_free_of_holds( $change['berth_id'], $change['range'] ) ) {
							throw new BookingConflictException( esc_html( 'Berth ' . $locked[ $change['berth_id'] ]['code'] . ' is currently held by a guest mid-checkout.' ) );
						}
						if ( ! AvailabilityService::berth_free_of_external_blocks( $change['berth_id'], $change['range'] ) ) {
							throw new BookingConflictException( esc_html( 'Berth ' . $locked[ $change['berth_id'] ]['code'] . ' is booked on another channel for part of this range.' ) );
						}
						if ( ! AvailabilityService::berth_free_of_closures( $change['berth_id'], $change['range'] ) ) {
							/* translators: %s: berth code. */
							throw new BookingConflictException( esc_html( sprintf( __( 'Berth %s is closed for part of these dates.', 'calendarista-marina-lite' ), $locked[ $change['berth_id'] ]['code'] ) ) );
						}
						$fields  = array(
							'berth_id'      => $change['berth_id'],
							'berth_type_id' => (int) $locked[ $change['berth_id'] ]['berth_type_id'],
							'arrival'       => $change['range']->arrival,
							'departure'     => $change['range']->departure,
						);
						$formats = array( '%d', '%d', '%s', '%s' );
						// Staff putting a stay on a berth IS the assignment: a
						// provisional (book-by-type) item becomes fixed. A pure
						// date change leaves the flag alone.
						if ( ! empty( $change['fix'] ) || (int) $change['berth_id'] !== (int) $by_id[ $item_id ]['berth_id'] ) {
							$fields['assignment'] = 'fixed';
							$formats[]            = '%s';
						}
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
						$wpdb->update( $items_table, $fields, array( 'id' => (int) $item_id ), $formats, array( '%d' ) );
						self::claim_nights( $change['berth_id'], (int) $item_id, $change['range'] );
					}
				}

				if ( array() === $changes && $boat_resized ) {
					// No berth moved, so none is locked; nothing below reads stock,
					// so a plain read is safe here.
					$berths_table = Tables::berths();
					foreach ( $existing_items as $item ) {
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
						$berth = $wpdb->get_row( $wpdb->prepare( 'SELECT code, max_vessel_length, max_beam, depth FROM %i WHERE id = %d', $berths_table, (int) $item['berth_id'] ), ARRAY_A );
						if ( is_array( $berth ) ) {
							$judge( $berth );
						}
					}
				}

				// Reservation-level fields.
				$meta = json_decode( (string) $reservation['meta'], true );
				$meta = is_array( $meta ) ? $meta : array();
				if ( isset( $args['guest_name'] ) ) {
					$meta['guest_name'] = sanitize_text_field( (string) $args['guest_name'] );
				}
				if ( isset( $args['guest_email'] ) ) {
					$meta['guest_email'] = sanitize_email( (string) $args['guest_email'] );
				}
				// A sent field is set, or cleared when sent empty; an unsent
				// field is left as it was.
				if ( isset( $args['guest_details'] ) && is_array( $args['guest_details'] ) ) {
					$cleaned = GuestDetails::clean( $args['guest_details'] );
					foreach ( array_keys( $args['guest_details'] ) as $meta_key ) {
						if ( ! in_array( $meta_key, GuestDetails::FIELDS, true ) ) {
							continue;
						}
						if ( isset( $cleaned[ $meta_key ] ) ) {
							$meta[ $meta_key ] = $cleaned[ $meta_key ];
						} else {
							unset( $meta[ $meta_key ] );
						}
					}
				}
				$meta['reschedules'][] = array(
					'at'   => gmdate( 'Y-m-d H:i:s' ),
					'from' => array( (string) $reservation['arrival'], (string) $reservation['departure'] ),
				);

				$update = array(
					'meta'       => wp_json_encode( $meta ),
					'updated_at' => gmdate( 'Y-m-d H:i:s' ),
				);
				if ( array() !== $changes ) {
					$arrivals            = array_map( static fn( array $c ): string => $c['range']->arrival, $changes );
					$departures          = array_map( static fn( array $c ): string => $c['range']->departure, $changes );
					$update['arrival']   = min( $arrivals );
					$update['departure'] = max( $departures );
				}
				// The harbour office corrects the boat on file (judged against the
				// berth above, unless they overrode it).
				if ( isset( $args['vessel'] ) && is_array( $args['vessel'] ) ) {
					$update = array_merge( $update, $boat->columns() );
				}
				if ( isset( $args['adults'] ) ) {
					$update['adults'] = max( 1, (int) $args['adults'] );
				}
				if ( isset( $args['children'] ) ) {
					$update['children'] = max( 0, (int) $args['children'] );
				}
				if ( isset( $args['total'] ) ) {
					// Manual repricing: what was already paid stays paid; the
					// balance is what remains of the NEW total.
					$paid              = round( (float) $reservation['total'] - (float) $reservation['balance'], 2 );
					$update['total']   = round( max( 0.0, (float) $args['total'] ), 2 );
					$update['balance'] = round( max( 0.0, $update['total'] - $paid ), 2 );
				}

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$wpdb->update( $reservations, $update, array( 'id' => $reservation_id ) );
			}
		);

		do_action( 'calendarista_marina_reservation_updated', $reservation_id, 'reschedule' );
	}

	/**
	 * Record money received at the desk (cash, card terminal, transfer).
	 * Bookkeeping only: a 'paid' payments row and the
	 * balance shrinks. Capped at the open balance so a typo cannot drive
	 * the balance negative.
	 *
	 * @return array{received:float, balance:float}
	 * @throws \InvalidArgumentException On bad input.
	 */
	public static function record_payment( int $reservation_id, float $amount, string $method = 'onsite' ): array {
		global $wpdb;

		$amount = round( $amount, 2 );
		if ( $amount <= 0 ) {
			throw new \InvalidArgumentException( esc_html__( 'The payment amount must be positive.', 'calendarista-marina-lite' ) );
		}

		$reservations = Tables::reservations();
		$payments     = Tables::payments();

		$balance = Transaction::run(
			static function () use ( $wpdb, $reservations, $payments, $reservation_id, $amount, $method ): float {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, currency, balance, status FROM %i WHERE id = %d FOR UPDATE', $reservations, $reservation_id ), ARRAY_A );
				if ( null === $row ) {
					throw new \InvalidArgumentException( esc_html( 'Unknown reservation: ' . $reservation_id ) );
				}
				if ( 'cancelled' === (string) $row['status'] ) {
					throw new \InvalidArgumentException( esc_html__( 'A cancelled reservation cannot take payments.', 'calendarista-marina-lite' ) );
				}
				if ( $amount > (float) $row['balance'] ) {
					throw new \InvalidArgumentException(
						esc_html(
							sprintf(
								/* translators: %s: open balance. */
								__( 'The open balance is only %s.', 'calendarista-marina-lite' ),
								number_format( (float) $row['balance'], 2 ) . ' ' . (string) $row['currency']
							)
						)
					);
				}

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$wpdb->insert(
					$payments,
					array(
						'reservation_id'  => $reservation_id,
						'gateway'         => 'onsite',
						'intent_id'       => sanitize_key( $method ),
						'amount'          => $amount,
						'currency'        => (string) $row['currency'],
						'status'          => 'paid',
						'idempotency_key' => 'desk:' . $reservation_id . ':' . strtolower( bin2hex( random_bytes( 6 ) ) ),
						'created_at'      => gmdate( 'Y-m-d H:i:s' ),
						'updated_at'      => gmdate( 'Y-m-d H:i:s' ),
					)
				);

				$new_balance = round( (float) $row['balance'] - $amount, 2 );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$wpdb->update(
					$reservations,
					array(
						'balance'    => $new_balance,
						'updated_at' => gmdate( 'Y-m-d H:i:s' ),
					),
					array( 'id' => $reservation_id ),
					array( '%f', '%s' ),
					array( '%d' )
				);
				return $new_balance;
			}
		);

		do_action( 'calendarista_marina_reservation_updated', $reservation_id, 'payment' );

		return array(
			'received' => $amount,
			'balance'  => $balance,
		);
	}

	/**
	 * Record money handed back on a reservation. Every refund is a negative
	 * payments row, capped at what was actually paid net of earlier refunds.
	 *
	 * @return array<string, float|string>
	 * @throws \InvalidArgumentException On bad input.
	 */
	public static function refund( int $reservation_id, float $amount, string $note = '' ): array {
		global $wpdb;

		$amount = round( $amount, 2 );
		if ( $amount <= 0 ) {
			throw new \InvalidArgumentException( esc_html__( 'The refund amount must be positive.', 'calendarista-marina-lite' ) );
		}

		$reservations = Tables::reservations();
		$payments     = Tables::payments();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$reservation = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $reservations, $reservation_id ), ARRAY_A );
		if ( null === $reservation ) {
			throw new \InvalidArgumentException( esc_html( 'Unknown reservation: ' . $reservation_id ) );
		}

		// Net paid = paid rows minus refund rows (refunds are negative).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$net_paid = round( (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount), 0) FROM %i WHERE reservation_id = %d AND status IN ('paid','refunded')", $payments, $reservation_id ) ), 2 );
		if ( $amount > $net_paid ) {
			throw new \InvalidArgumentException(
				esc_html(
					sprintf(
						/* translators: %s: refundable amount. */
						__( 'Only %s is refundable on this reservation.', 'calendarista-marina-lite' ),
						number_format( $net_paid, 2 ) . ' ' . (string) $reservation['currency']
					)
				)
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$paid_row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE reservation_id = %d AND status = 'paid' ORDER BY id DESC LIMIT 1", $payments, $reservation_id ), ARRAY_A );
		$gateway  = is_array( $paid_row ) ? (string) $paid_row['gateway'] : 'onsite';
		$currency = (string) $reservation['currency'];


		$refund_row = array(
			'reservation_id'  => $reservation_id,
			'gateway'         => $gateway,
			'amount'          => -$amount,
			'currency'        => $currency,
			'status'          => 'refunded',
			'idempotency_key' => 'refund:' . $reservation_id . ':' . strtolower( bin2hex( random_bytes( 6 ) ) ),
			'created_at'      => gmdate( 'Y-m-d H:i:s' ),
			'updated_at'      => gmdate( 'Y-m-d H:i:s' ),
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert( $payments, $refund_row );

		// The guest has now effectively paid less: the open balance grows.
		// The reservation was read before the money moved, so the refund is
		// merged into the row as it is now, under its lock: the balance grows
		// from today's figure and the record joins today's meta, instead of
		// writing that earlier copy back over anything stored since.
		ReservationMeta::update(
			$reservation_id,
			static function ( array $meta, array $row ) use ( $amount, $note ): array {
				$meta['refunds'][] = array(
					'at'     => gmdate( 'Y-m-d H:i:s' ),
					'amount' => $amount,
					'note'   => sanitize_text_field( $note ),
				);
				return array(
					'balance'    => round( (float) $row['balance'] + $amount, 2 ),
					'meta'       => $meta,
					'updated_at' => gmdate( 'Y-m-d H:i:s' ),
				);
			}
		);

		do_action( 'calendarista_marina_reservation_refunded', $reservation_id, $amount );

		return array(
			'refunded'        => $amount,
			'gateway'         => $gateway,
		);
	}

	/**
	 * Same insert-per-night guarantee as BookingService; duplicated here
	 * only because the parent method is private by design.
	 */
	private static function claim_nights( int $berth_id, int $reservation_item_id, DateRange $range ): void {
		global $wpdb;

		// One row per night, one prepared statement: a (%d, %s, %d) tuple per night.
		$nights = $range->night_list();
		$args   = array( Tables::berth_nights() );
		foreach ( $nights as $night ) {
			array_push( $args, $berth_id, $night, $reservation_item_id );
		}
		$tuples = implode( ', ', array_fill( 0, count( $nights ), '(%d, %s, %d)' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $tuples is a run of placeholders.
		if ( false === $wpdb->query( $wpdb->prepare( "INSERT INTO %i (berth_id, night, reservation_item_id) VALUES {$tuples}", $args ) ) ) {
			if ( false !== stripos( (string) $wpdb->last_error, 'duplicate' ) ) {
				throw new BookingConflictException( 'Another booking claimed one of these nights first.' );
			}
			throw new \RuntimeException( esc_html( 'Failed to claim nights: ' . $wpdb->last_error ) );
		}
	}

	private function __construct() {
	}
}
