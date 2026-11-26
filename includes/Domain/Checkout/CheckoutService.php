<?php
namespace CalendaristaMarina\Domain\Checkout;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Domain\Vessel\Vessel;
use CalendaristaMarina\Domain\Booking\BookingConflictException;
use CalendaristaMarina\Domain\Booking\BookingService;
use CalendaristaMarina\Domain\Booking\BerthAssigner;
use CalendaristaMarina\Domain\Booking\GuestDetails;
use CalendaristaMarina\Install\Tables;
use CalendaristaMarina\Platform\Access;

/**
 * The public checkout: quote → book, wired so that MONEY IS NEVER TRUSTED
 * FROM OUTSIDE. The client contributes berths, dates and party; every
 * amount is computed by the quote engine inside BookingService.
 *
 * The reservation is CONFIRMED immediately and the full total is due at
 * the till (balance = total), with no payment row.
 */
final class CheckoutService {

	/**
	 * @param array{
	 *   property_id:int, method:string, session_key?:string, return_url?:string,
	 *   items: array<int, array{berth_id:int|string, arrival:string, departure:string}>,
	 *   adults?:int, children?:int,
	 *   extras?: array<int, array{id:int|string, quantity?:int|string, berth_id?:int|string}>,
	 *   guest_name?:string, guest_email?:string,
	 *   guest_details?: array<string, string>, terms_accepted?:bool
	 * } $args
	 * @return array<string, mixed>
	 * @throws \InvalidArgumentException|\CalendaristaMarina\Domain\Booking\BookingConflictException|\CalendaristaMarina\Domain\Quote\QuoteException
	 */
	public static function create( array $args ): array {
		global $wpdb;

		$method  = sanitize_key( (string) ( $args['method'] ?? '' ) );
		$methods = self::enabled_methods();
		if ( ! in_array( $method, $methods, true ) ) {
			throw new \InvalidArgumentException( 'This payment method is not available.' );
		}

		// The operator's checkout form, enforced here — the map hides what
		// is off and marks what is required, but a crafted request must not
		// walk past a required field or store one that is switched off.
		$fields  = Access::get_settings()['general']['checkoutFields'];
		$details = GuestDetails::allowed( $fields, GuestDetails::clean( is_array( $args['guest_details'] ?? null ) ? $args['guest_details'] : array() ) );
		$missing = GuestDetails::missing( $fields, $details, ! empty( $args['terms_accepted'] ) );
		if ( array() !== $missing ) {
			throw new \InvalidArgumentException(
				array( 'terms' ) === $missing
					? esc_html__( 'Please accept the terms and conditions.', 'calendarista-marina-lite' )
					: esc_html__( 'Please fill in all required fields.', 'calendarista-marina-lite' )
			);
		}

		$vessel_raw = is_array( $args['vessel'] ?? null ) ? $args['vessel'] : array();
		$vessel     = array() === $vessel_raw ? null : Vessel::from_array( $vessel_raw );

		$booking = array(
			'property_id' => (int) $args['property_id'],
			// Book-by-type items are marked provisional, and swapped to
			// another free berth of the type if theirs was taken.
			'items'       => BerthAssigner::resolve_items( (int) $args['property_id'], $args['items'], (string) ( $args['session_key'] ?? '' ), $vessel ),
			// Filled below: extras re-pointed at the resolved berths.
			'extras'      => array(),
			'adults'      => (int) ( $args['adults'] ?? 1 ),
			'children'    => (int) ( $args['children'] ?? 0 ),
			'guest_name'  => (string) ( $args['guest_name'] ?? '' ),
			'guest_email' => (string) ( $args['guest_email'] ?? '' ),
			'guest_details'     => $details,
			'vessel'            => $vessel_raw,
			'terms_accepted_at' => GuestDetails::REQUIRED === $fields['terms'] ? gmdate( 'Y-m-d H:i:s' ) : '',
			'quote'       => true,
			'status'      => 'confirmed',
			'source'      => 'web',
			'session_key' => (string) ( $args['session_key'] ?? '' ),
		);
		$booking['extras'] = self::follow_berths( $args['extras'] ?? array(), $args['items'], $booking['items'] );

		// A type booking can lose its berth between resolve and lock (another
		// guest got there first); a fresh resolve gives it the next free one.
		// A fixed berth that is gone is gone — that conflict stands, as does
		// one where the resolve finds nothing new (the type is full).
		for ( $attempt = 1; ; $attempt++ ) {
			try {
				$result = BookingService::create( $booking );
				break;
			} catch ( BookingConflictException $e ) {
				$retry = BerthAssigner::resolve_items( (int) $args['property_id'], $args['items'], (string) ( $args['session_key'] ?? '' ), $vessel );
				if ( $attempt >= 3 || $retry === $booking['items'] || ! in_array( 'auto', array_column( $retry, 'assignment' ), true ) ) {
					throw $e;
				}
				$booking['items']  = $retry;
				$booking['extras'] = self::follow_berths( $args['extras'] ?? array(), $args['items'], $retry );
			}
		}
		$reservation_id = (int) $result['id'];
		$ref            = (string) $result['ref'];

		$reservations = Tables::reservations();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$row      = $wpdb->get_row( $wpdb->prepare( 'SELECT total, balance, currency FROM %i WHERE id = %d', $reservations, $reservation_id ), ARRAY_A );
		$total    = (float) $row['total'];
		$balance  = (float) $row['balance'];
		$currency = (string) $row['currency'];

		if ( $total > 0 ) {
			// Nothing is collected online: the whole total is the balance.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->update( $reservations, array( 'balance' => $total ), array( 'id' => $reservation_id ), array( '%f' ), array( '%d' ) );
			$balance = $total;
		}
		do_action( 'calendarista_marina_checkout_completed', $reservation_id, $ref, $method );
		return array(
			'ref'         => $ref,
			'status'      => 'confirmed',
			'method'      => $method,
			'total'       => $total,
			'balance'     => $balance,
			'currency'    => $currency,
		);
	}

	/**
	 * Extras name the berth they are for (quantities only — BookingService
	 * re-prices them). When a book-by-type berth was swapped for another of
	 * its type, its extras must follow it: item N's extras move from the
	 * berth the guest held to the berth the booking will actually claim.
	 *
	 * @param mixed                            $extras
	 * @param array<int, array<string, mixed>> $requested Items as the guest sent them.
	 * @param array<int, array<string, mixed>> $resolved  The same items after BerthAssigner.
	 * @return array<int, array<string, mixed>>
	 */
	private static function follow_berths( $extras, array $requested, array $resolved ): array {
		$moved = array();
		foreach ( array_values( $requested ) as $index => $item ) {
			$from = (int) ( $item['berth_id'] ?? 0 );
			$to   = (int) ( array_values( $resolved )[ $index ]['berth_id'] ?? $from );
			if ( $from !== $to ) {
				$moved[ $from ] = $to;
			}
		}
		$out = array();
		foreach ( is_array( $extras ) ? $extras : array() as $extra ) {
			if ( is_array( $extra ) && isset( $extra['berth_id'], $moved[ (int) $extra['berth_id'] ] ) ) {
				$extra['berth_id'] = $moved[ (int) $extra['berth_id'] ];
			}
			$out[] = $extra;
		}
		return $out;
	}

	/**
	 * Every method a checkout request may name.
	 *
	 * @return string[]
	 */
	public static function known_methods(): array {
		$methods = array( 'onsite' );
		return $methods;
	}

	/**
	 * @return string[]
	 */
	public static function enabled_methods(): array {
		$methods = array( 'onsite' );
		return $methods;
	}
}
