<?php
namespace CalendaristaMarina\Domain\Booking;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Domain\Vessel\BerthFit;
use CalendaristaMarina\Domain\Vessel\Vessel;
use CalendaristaMarina\Domain\Availability\AvailabilityService;
use CalendaristaMarina\Domain\Quote\QuoteService;
use CalendaristaMarina\Install\Tables;
use CalendaristaMarina\Support\DateRange;
use CalendaristaMarina\Support\Transaction;

/**
 * Reservation writes. This class is the make-or-break of the product.
 *
 * Layered defence against double booking, strongest last:
 *
 *   1. Berth row lock (SELECT … FOR UPDATE) serialises writers per berth.
 *   2. Overlap re-check against reservations and live holds inside the
 *      transaction, after the lock — reads settled state.
 *   3. cmr_berth_nights PRIMARY KEY (berth_id, night): inserting one row per
 *      occupied night makes an overlapping concurrent confirm fail on
 *      duplicate key AT THE STORAGE ENGINE. Layers 1–2 give good errors;
 *      layer 3 holds even if they are bypassed or buggy. MySQL has no range
 *      exclusion constraints, so this is the strongest guarantee available.
 *
 * Neither predecessor product has layer 3 — Classic's confirm path is
 * entirely lock-free and Solo's advisory lock depends on every call site
 * remembering to take it. Here the constraint cannot be forgotten.
 */
final class BookingService {

	private const REF_PREFIX = 'MR-';

	/**
	 * Create a reservation for a single berth and confirm it atomically.
	 *
	 * Accepts one berth (berth_id/arrival/departure) or a multi-berth trip
	 * (items: [{berth_id, arrival, departure}, ...]) — every item books in
	 * THE SAME transaction: berths lock in ascending berth_id order (the
	 * classic deadlock-avoidance total order), and any conflict on any item
	 * rolls back the whole trip. A trip is all-or-nothing by design:half a
	 * family's berths is worse than none.
	 *
	 * Pricing takes one of two paths:
	 * - QUOTED (rate_plan_id set, or quote:true to use the berth type's
	 *   default plan): total/balance/currency are computed server-side by
	 *   QuoteService — stay rules enforced, prices re-read from the DB, the
	 *   caller's total ignored. Extras are re-priced and persisted. This is
	 *   the only path public checkout may use.
	 * - MANUAL (no plan): the caller supplies the total. Front-desk
	 *   territory, deliberately free of stay rules, admin capability only.
	 *
	 * The quote is computed OUTSIDE the transaction (pure reads; prices do
	 * not race with bookings), so the concurrency shape is unchanged.
	 *
	 * @param array{
	 *   property_id:int, berth_id?:int, arrival?:string, departure?:string,
	 *   items?: array<int, array{berth_id:int|string, arrival:string, departure:string, assignment?:string}>,
	 *   guest_name?:string, guest_email?:string, adults?:int, children?:int,
	 *   pets?:int, vessel?:array<string, mixed>, vessel_length?:float|null, allow_misfit?:bool,
	 *   source?:string, currency?:string,
	 *   total?:float, balance?:float, status?:string, session_key?:string,
	 *   rate_plan_id?:int, quote?:bool, unpaid?:bool,
	 *   extras?: array<int, array{id:int|string, quantity?:int|string, berth_id?:int|string}>,
	 *   guest_details?: array<string, string>, terms_accepted_at?:string
	 * } $args
	 * @throws BookingConflictException  When the berth/range is taken.
	 * @throws \CalendaristaMarina\Domain\Quote\QuoteException On the quoted path, when pricing rules forbid the stay.
	 * @throws \InvalidArgumentException On invalid input.
	 * @return array{id:int, ref:string}
	 */
	public static function create( array $args ): array {
		global $wpdb;

		$property_id = (int) ( $args['property_id'] ?? 0 );
		$status      = (string) ( $args['status'] ?? 'confirmed' );
		$session_key = (string) ( $args['session_key'] ?? '' );

		// Normalise the two calling shapes to a sorted item list. Ascending
		// berth_id is the lock order — every writer takes row locks in the
		// same total order, so concurrent multi-berth trips cannot deadlock.
		$raw_items = isset( $args['items'] ) && is_array( $args['items'] ) && array() !== $args['items']
			? $args['items']
			: array(
				array(
					'berth_id'  => (int) ( $args['berth_id'] ?? 0 ),
					'arrival'   => (string) ( $args['arrival'] ?? '' ),
					'departure' => (string) ( $args['departure'] ?? '' ),
				),
			);
		$items = array();
		foreach ( $raw_items as $raw ) {
			$item_berth = (int) ( $raw['berth_id'] ?? 0 );
			if ( $item_berth <= 0 ) {
				throw new \InvalidArgumentException( 'Every item needs a berth_id.' );
			}
			if ( isset( $items[ $item_berth ] ) ) {
				throw new \InvalidArgumentException( 'The same berth appears twice in one trip.' );
			}
			$items[ $item_berth ] = array(
				'berth_id'   => $item_berth,
				'range'      => DateRange::create( (string) ( $raw['arrival'] ?? '' ), (string) ( $raw['departure'] ?? '' ) ),
				// 'auto' = a provisional berth assigned to a type booking
				// (BerthAssigner) that staff may move; 'fixed' = chosen.
				'assignment' => 'auto' === ( $raw['assignment'] ?? '' ) ? 'auto' : 'fixed',
			);
		}
		ksort( $items );
		$items = array_values( $items );

		if ( $property_id <= 0 ) {
			throw new \InvalidArgumentException( 'property_id is required.' );
		}
		if ( ! in_array( $status, array( 'pending', 'confirmed' ), true ) ) {
			throw new \InvalidArgumentException( 'New reservations must be pending or confirmed.' );
		}

		$extras_by_berth = self::extras_by_berth( $args['extras'] ?? array(), $items );
		$vessel          = self::vessel_of( $args );

		$quoted = (int) ( $args['rate_plan_id'] ?? 0 ) > 0 || ! empty( $args['quote'] );
		if ( $quoted ) {
			// One quote per item; the declared party prices EACH berth (a
			// family per berth is the marina norm), and each berth is
			// quoted with ITS extras — priced for its nights, checked against
			// its type's limits.
			$total    = 0.0;
			$balance  = 0.0;
			$currency = '';
			foreach ( $items as $index => $item ) {
				$item_quote = QuoteService::quote(
					array(
						'property_id'   => $property_id,
						'arrival'       => $item['range']->arrival,
						'departure'     => $item['range']->departure,
						'rate_plan_id'  => 1 === count( $items ) ? (int) ( $args['rate_plan_id'] ?? 0 ) : 0,
						'berth_type_id' => self::berth_type_of( $item['berth_id'] ),
						'adults'        => (int) ( $args['adults'] ?? 1 ),
						'children'      => (int) ( $args['children'] ?? 0 ),
						'extras'        => $extras_by_berth[ $item['berth_id'] ] ?? array(),
						'vessel'        => $vessel,
						'berth_id'      => $item['berth_id'],
					)
				);
				$items[ $index ]['quote'] = $item_quote;
				$total                   += (float) $item_quote['total'];
				$balance                 += (float) $item_quote['balance'];
				$currency                 = (string) $item_quote['currency'];
			}
			// The caller's numbers are overwritten wholesale — on this path
			// the database, never the request, is the pricing authority.
			$args['total'] = round( $total, 2 );
			/*
			 * The quote's balance is what is left AFTER the deposit, which is
			 * right when a payment for the deposit follows (checkout, the demo
			 * marina). A front-desk booking takes no money as it is made: it owes
			 * its whole total until money is recorded, or the desk refuses a
			 * payment on a booking nobody has paid ('unpaid', the admin route).
			 */
			$args['balance']  = ! empty( $args['unpaid'] ) ? round( $total, 2 ) : round( $balance, 2 );
			$args['currency'] = $currency;
		}
		// A manual booking names no currency: it is in the marina's, not a default.
		if ( '' === (string) ( $args['currency'] ?? '' ) ) {
			$args['currency'] = self::property_currency( $property_id );
		}

		// The reservation-level range spans the whole trip.
		$arrivals   = array_map( static fn( array $item ): string => $item['range']->arrival, $items );
		$departures = array_map( static fn( array $item ): string => $item['range']->departure, $items );
		$range      = DateRange::create( min( $arrivals ), max( $departures ) );

		$result = Transaction::run(
			static function () use ( $wpdb, $args, $property_id, $items, $range, $status, $session_key, $quoted, $vessel ) {
				// Every lock BEFORE the first plain read: berths, then extras.
				// The extras' stock count is only current if this
				// transaction's snapshot is taken after their locks are
				// granted (see ExtraInventory) — so no availability read may
				// move above this block.
				$locked = array();
				foreach ( $items as $item ) {
					$berth = Transaction::lock_berth( $item['berth_id'] );

					if ( (int) $berth['property_id'] !== $property_id ) {
						throw new \InvalidArgumentException( 'Berth does not belong to the given property.' );
					}
					if ( 'active' !== $berth['status'] ) {
						throw new BookingConflictException( esc_html( 'Berth ' . $berth['code'] . ' is not open for booking.' ) );
					}
					// Judged on the locked row, so a berth whose limits are being
					// edited right now is read after that edit, not before it.
					$misfit = empty( $args['allow_misfit'] ) ? $vessel->misfit( $berth ) : null;
					if ( null !== $misfit ) {
						throw new BookingConflictException( esc_html( BerthFit::message( $misfit, (string) $berth['code'] ) ) );
					}
					$locked[ $item['berth_id'] ] = $berth;
				}
				// ONE stock check for the whole trip: a second call would take
				// its locks after the first one's reads (see ExtraInventory).
				$requests = array();
				foreach ( $items as $item ) {
					$wanted = array();
					foreach ( $item['quote']['extras'] ?? array() as $line ) {
						$wanted[ (int) $line['id'] ] = ( $wanted[ (int) $line['id'] ] ?? 0 ) + (int) $line['quantity'];
					}
					$requests[] = array(
						'range'  => $item['range'],
						'extras' => $wanted,
					);
				}
				ExtraInventory::assert_trip_available( $requests );

				foreach ( $items as $item ) {
					$berth = $locked[ $item['berth_id'] ];
					if ( ! AvailabilityService::berth_free_of_reservations( $item['berth_id'], $item['range'] ) ) {
						throw new BookingConflictException( esc_html( 'Berth ' . $berth['code'] . ' is already reserved for part of this range.' ) );
					}
					// A session may convert its own hold; anyone else's live hold blocks.
					if ( ! AvailabilityService::berth_free_of_holds( $item['berth_id'], $item['range'], $session_key ) ) {
						throw new BookingConflictException( esc_html( 'Berth ' . $berth['code'] . ' is currently held by another guest.' ) );
					}
					// A night another channel has already sold. The berth is
					// gone whether the booking lives in this database or not.
					if ( ! AvailabilityService::berth_free_of_external_blocks( $item['berth_id'], $item['range'] ) ) {
						throw new BookingConflictException( esc_html( 'Berth ' . $berth['code'] . ' is booked on another channel for part of this range.' ) );
					}
					// A night the marina has closed itself.
					if ( ! AvailabilityService::berth_free_of_closures( $item['berth_id'], $item['range'] ) ) {
						/* translators: %s: berth code. */
						throw new BookingConflictException( esc_html( sprintf( __( 'Berth %s is closed for part of these dates.', 'calendarista-marina-lite' ), $berth['code'] ) ) );
					}
				}

				$now = gmdate( 'Y-m-d H:i:s' );
				$ref = self::generate_ref();

				$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
					Tables::reservations(),
					array(
						'property_id' => $property_id,
						'ref'         => $ref,
						'guest_id'    => null,
						'status'      => $status,
						'arrival'     => $range->arrival,
						'departure'   => $range->departure,
						'adults'      => max( 1, (int) ( $args['adults'] ?? 1 ) ),
						'children'    => max( 0, (int) ( $args['children'] ?? 0 ) ),
						'pets'        => max( 0, (int) ( $args['pets'] ?? 0 ) ),
						'vessel_length'       => $vessel->length,
						'vessel_beam'         => $vessel->beam,
						'vessel_draft'        => $vessel->draft,
						'vessel_type'         => $vessel->type,
						'vessel_name'         => $vessel->name,
						'vessel_registration' => $vessel->registration,
						'source'      => sanitize_key( (string) ( $args['source'] ?? 'direct' ) ),
						'currency'    => strtoupper( substr( (string) ( $args['currency'] ?? 'USD' ), 0, 3 ) ),
						'total'       => (float) ( $args['total'] ?? 0 ),
						// Unpaid until money is recorded: a manual front-desk
						// booking OWES its total by default (callers with a
						// real figure — checkout, the quoted path — pass one).
						'balance'     => (float) ( $args['balance'] ?? $args['total'] ?? 0 ),
						'meta'        => wp_json_encode(
							array_merge(
								array(
									'guest_name'  => sanitize_text_field( (string) ( $args['guest_name'] ?? '' ) ),
									'guest_email' => sanitize_email( (string) ( $args['guest_email'] ?? '' ) ),
								),
								GuestDetails::clean( is_array( $args['guest_details'] ?? null ) ? $args['guest_details'] : array() ),
								'' !== (string) ( $args['terms_accepted_at'] ?? '' ) ? array( GuestDetails::TERMS_META => (string) $args['terms_accepted_at'] ) : array(),
							)
						),
						'created_at'  => $now,
						'updated_at'  => $now,
					)
				);
				if ( false === $inserted ) {
					throw new \RuntimeException( esc_html( 'Failed to insert reservation: ' . $wpdb->last_error ) );
				}
				$reservation_id = (int) $wpdb->insert_id;

				foreach ( $items as $item ) {
					$quote = $item['quote'] ?? null;
					$row   = array(
						'reservation_id' => $reservation_id,
						'property_id'    => $property_id,
						'berth_id'       => $item['berth_id'],
						'berth_type_id'  => (int) $locked[ $item['berth_id'] ]['berth_type_id'],
						'arrival'        => $item['range']->arrival,
						'departure'      => $item['range']->departure,
						'subtotal'       => (float) ( $args['total'] ?? 0 ),
						'assignment'     => $item['assignment'],
					);
					$item_formats = array( '%d', '%d', '%d', '%d', '%s', '%s', '%f', '%s' );
					if ( null !== $quote ) {
						$row['rate_plan_id'] = (int) $quote['rate_plan_id'];
						$row['subtotal']     = (float) $quote['lodging_total'];
						// The per-night audit trail: prices as they were when the
						// guest booked, immune to later rate edits.
						$row['nightly_breakdown'] = wp_json_encode(
							array(
								'nightly'          => $quote['nightly'],
								'lodging_subtotal' => $quote['lodging_subtotal'],
								'los'              => $quote['los'],
								'lodging_total'    => $quote['lodging_total'],
								'tax'              => $quote['tax'],
								'touristTax'       => $quote['touristTax'],
							)
						);
						$item_formats[] = '%d';
						$item_formats[] = '%s';
					}
					$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
						Tables::reservation_items(),
						$row,
						$item_formats
					);
					if ( false === $inserted ) {
						throw new \RuntimeException( esc_html( 'Failed to insert reservation item: ' . $wpdb->last_error ) );
					}
					$item_id = (int) $wpdb->insert_id;

					if ( null !== $quote ) {
						foreach ( $quote['extras'] as $line ) {
							$inserted = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
								Tables::reservation_extras(),
								array(
									'reservation_id'      => $reservation_id,
									'reservation_item_id' => $item_id,
									'extra_id'            => (int) $line['id'],
									// The name as booked: the history still says what it was
									// if the extra is renamed or deleted later (migration 022).
									'name'                => mb_substr( (string) ( $line['name'] ?? '' ), 0, 190 ),
									'quantity'            => (int) $line['quantity'],
									'unit_price'          => (float) $line['unit_price'],
									'total'               => (float) $line['total'],
								),
								array( '%d', '%d', '%d', '%s', '%d', '%f', '%f' )
							);
							if ( false === $inserted ) {
								throw new \RuntimeException( esc_html( 'Failed to insert reservation extra: ' . $wpdb->last_error ) );
							}
						}
					}

					self::claim_nights( $item['berth_id'], $item_id, $item['range'] );
				}
				unset( $quoted );

				return array(
					'id'  => $reservation_id,
					'ref' => $ref,
				);
			}
		);

		if ( '' !== $session_key ) {
			HoldService::release_session( $session_key );
		}

		/*
		 * Fired outside the transaction so listeners (emails, sync and others)
		 * only ever observe committed state, and a slow listener cannot hold
		 * row locks open.
		 */
		do_action( 'calendarista_marina_reservation_created', $result['id'], $result['ref'] );

		return $result;
	}

	/**
	 * Cancel a reservation and release its nights.
	 */
	public static function cancel( int $reservation_id, string $reason = '' ): void {
		global $wpdb;

		Transaction::run(
			static function () use ( $wpdb, $reservation_id, $reason ) {
				$reservations = Tables::reservations();
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, status, meta FROM %i WHERE id = %d FOR UPDATE', $reservations, $reservation_id ), ARRAY_A );
				if ( null === $row ) {
					throw new \InvalidArgumentException( esc_html( 'Unknown reservation: ' . $reservation_id ) );
				}
				if ( 'cancelled' === $row['status'] ) {
					return;
				}

				$meta           = json_decode( (string) $row['meta'], true );
				$meta           = is_array( $meta ) ? $meta : array();
				$meta['cancel'] = array( 'reason' => sanitize_text_field( $reason ) );

				$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
					$reservations,
					array(
						'status'       => 'cancelled',
						'cancelled_at' => gmdate( 'Y-m-d H:i:s' ),
						'updated_at'   => gmdate( 'Y-m-d H:i:s' ),
						'meta'         => wp_json_encode( $meta ),
					),
					array( 'id' => $reservation_id ),
					array( '%s', '%s', '%s', '%s' ),
					array( '%d' )
				);

				$items  = Tables::reservation_items();
				$nights = Tables::berth_nights();
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$wpdb->query( $wpdb->prepare( 'DELETE pn FROM %i pn INNER JOIN %i ri ON ri.id = pn.reservation_item_id WHERE ri.reservation_id = %d', $nights, $items, $reservation_id ) );
			}
		);

		do_action( 'calendarista_marina_reservation_cancelled', $reservation_id );
	}

	/**
	 * Insert one berth_nights row per occupied night — the hard guarantee.
	 *
	 * A duplicate-key failure here means a concurrent writer confirmed an
	 * overlapping stay between our checks and now (or a check was bypassed);
	 * the transaction rolls back and the caller reports a conflict.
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
		if ( false === $wpdb->query( $wpdb->prepare( "INSERT INTO %i (berth_id, night, reservation_item_id) VALUES $tuples", $args ) ) ) {
			if ( false !== stripos( (string) $wpdb->last_error, 'duplicate' ) ) {
				throw new BookingConflictException( 'Another booking claimed one of these nights first.' );
			}
			throw new \RuntimeException( esc_html( 'Failed to claim nights: ' . $wpdb->last_error ) );
		}
	}

	/**
	 * Unlocked pre-read for the quote path — the quote itself does not need
	 * the lock (pricing does not race with bookings), and the transaction
	 * re-reads the berth under FOR UPDATE anyway.
	 */
	/**
	 * Which berth of the trip each extra is for. On a one-berth trip an
	 * extra may omit berth_id (it can only mean that berth — and it is the
	 * shape every caller used before multi-berth extras); on a larger trip
	 * it must name one of the trip's berths, because guessing would charge
	 * the wrong berth's nights.
	 *
	 * @param mixed                            $extras
	 * @param array<int, array<string, mixed>> $items
	 * @return array<int, array<int, array{id:int|string, quantity?:int|string}>> berth_id => extras
	 * @throws \InvalidArgumentException When an extra's berth is missing or not in the trip.
	 */
	private static function extras_by_berth( $extras, array $items ): array {
		$berth_ids = array_map( static fn( array $item ): int => (int) $item['berth_id'], $items );
		$by_berth  = array();
		foreach ( is_array( $extras ) ? $extras : array() as $extra ) {
			if ( ! is_array( $extra ) ) {
				continue;
			}
			$berth_id = (int) ( $extra['berth_id'] ?? 0 );
			if ( $berth_id <= 0 ) {
				if ( 1 !== count( $berth_ids ) ) {
					throw new \InvalidArgumentException( 'Each extra on a multi-berth trip must say which berth it is for.' );
				}
				$berth_id = $berth_ids[0];
			}
			if ( ! in_array( $berth_id, $berth_ids, true ) ) {
				throw new \InvalidArgumentException( 'An extra names a berth that is not in this trip.' );
			}
			$by_berth[ $berth_id ][] = $extra;
		}
		return $by_berth;
	}

	private static function berth_type_of( int $berth_id ): int {
		global $wpdb;

		$table = Tables::berths();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$type_id = $wpdb->get_var( $wpdb->prepare( 'SELECT berth_type_id FROM %i WHERE id = %d', $table, $berth_id ) );
		if ( null === $type_id ) {
			throw new \InvalidArgumentException( esc_html( 'Unknown berth: ' . $berth_id ) );
		}
		return (int) $type_id;
	}

	/** The marina's currency; USD only when the marina row has none (the column's own default). */
	private static function property_currency( int $property_id ): string {
		global $wpdb;

		$table = Tables::properties();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$currency = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT currency FROM %i WHERE id = %d', $table, $property_id ) );
		return 3 === strlen( $currency ) ? strtoupper( $currency ) : 'USD';
	}

	/**
	 * The boat a booking is for. `vessel` carries the whole record; a bare
	 * `vessel_length` is still accepted so a caller that only knows the
	 * length (the phone app, an import) keeps working.
	 *
	 * @param array<string, mixed> $args
	 */
	private static function vessel_of( array $args ): Vessel {
		$raw = is_array( $args['vessel'] ?? null ) ? $args['vessel'] : array();
		if ( ! isset( $raw['length'] ) && isset( $args['vessel_length'] ) ) {
			$raw['length'] = $args['vessel_length'];
		}
		return Vessel::from_array( $raw );
	}

	/**
	 * Human-facing unique reference, with collision retries (Solo's pattern:
	 * the UNIQUE index is the real guard; retries just keep the happy path
	 * clean).
	 */
	private static function generate_ref(): string {
		global $wpdb;

		$table = Tables::reservations();
		for ( $attempt = 0; $attempt < 10; $attempt++ ) {
			$ref = self::REF_PREFIX . strtoupper( bin2hex( random_bytes( 4 ) ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			if ( null === $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE ref = %s', $table, $ref ) ) ) {
				return $ref;
			}
		}
		throw new \RuntimeException( 'Could not generate a unique reservation reference.' );
	}
}
