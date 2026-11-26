<?php
namespace CalendaristaMarina\Platform;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Install\Tables;

/**
 * GDPR through WordPress's own privacy framework — no parallel machinery.
 *
 * Tools → Export Personal Data / Erase Personal Data drive everything: this
 * class registers one exporter and one eraser on the core filters, and
 * suggests privacy-policy text. The identifier is the guest's email, exactly
 * as core's request flow expects.
 *
 * What the plugin holds about a guest, and what erasure does to it:
 *  - Reservations (meta guest_name/email plus the GuestDetails fields —
 *    phone, vehicle plates, arrival time, requests): PII is SCRUBBED in place —
 *    the reservation row itself stays, because occupancy and revenue history
 *    are the operator's records, not the guest's identity. Upcoming stays
 *    are RETAINED with a message: erasing the contact for someone about to
 *    arrive breaks the contract being performed (GDPR art. 6(1)(b)).
 *  - Anti-spam stores hashes only — nothing to export/erase by design.
 */
final class Privacy {

	private const GROUP_PREFIX = 'calendarista-marina';

	public static function register(): void {
		add_filter(
			'wp_privacy_personal_data_exporters',
			static function ( array $exporters ): array {
				$exporters[ self::GROUP_PREFIX ] = array(
					'exporter_friendly_name' => __( 'Marina bookings', 'calendarista-marina-lite' ),
					'callback'               => array( self::class, 'export' ),
				);
				return $exporters;
			}
		);
		add_filter(
			'wp_privacy_personal_data_erasers',
			static function ( array $erasers ): array {
				$erasers[ self::GROUP_PREFIX ] = array(
					'eraser_friendly_name' => __( 'Marina bookings', 'calendarista-marina-lite' ),
					'callback'             => array( self::class, 'erase' ),
				);
				return $erasers;
			}
		);
		add_action( 'admin_init', array( self::class, 'suggest_policy_text' ) );
	}

	public static function suggest_policy_text(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$policy = '<p>' . __( 'When you book a stay we collect your name and email address and, where the marina asks for them, your phone number, vehicle registration, expected arrival time and any requests you add, together with your boat’s name, registration, type and size, to manage your reservation and send booking emails.', 'calendarista-marina-lite' ) . '</p>'
			. '<p>' . __( 'Reservation contact details can be exported or erased on request through this site; erasure anonymizes past stays.', 'calendarista-marina-lite' ) . '</p>'
			. '<p>' . __( 'Anti-abuse rate limiting stores only a salted hash of your network address, never the address itself.', 'calendarista-marina-lite' ) . '</p>';
		wp_add_privacy_policy_content(
			__( 'Calendarista Marina', 'calendarista-marina-lite' ),
			wp_kses_post( $policy )
		);
	}

	// ── exporter ─────────────────────────────────────────────────────────

	/**
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public static function export( string $email, int $page = 1 ): array {
		$data = array();

		foreach ( self::reservations_for( $email ) as $reservation ) {
			$meta   = $reservation['_meta'];
			$fields = array(
				array( 'name' => __( 'Reference', 'calendarista-marina-lite' ), 'value' => $reservation['ref'] ),
				array( 'name' => __( 'Status', 'calendarista-marina-lite' ), 'value' => $reservation['status'] ),
				array( 'name' => __( 'Arrival', 'calendarista-marina-lite' ), 'value' => $reservation['arrival'] ),
				array( 'name' => __( 'Departure', 'calendarista-marina-lite' ), 'value' => $reservation['departure'] ),
				array( 'name' => __( 'Party', 'calendarista-marina-lite' ), 'value' => $reservation['adults'] . ' + ' . $reservation['children'] ),
				array( 'name' => __( 'Total', 'calendarista-marina-lite' ), 'value' => $reservation['total'] . ' ' . $reservation['currency'] ),
				array( 'name' => __( 'Name', 'calendarista-marina-lite' ), 'value' => (string) ( $meta['guest_name'] ?? '' ) ),
				array( 'name' => __( 'Email', 'calendarista-marina-lite' ), 'value' => (string) ( $meta['guest_email'] ?? '' ) ),
			);
			$labels = array(
				'guest_phone'  => __( 'Phone', 'calendarista-marina-lite' ),
				'vehicle_reg'  => __( 'Vehicle registration', 'calendarista-marina-lite' ),
				'arrival_time' => __( 'Expected arrival time', 'calendarista-marina-lite' ),
				'guest_notes'  => __( 'Special requests', 'calendarista-marina-lite' ),
			);
			foreach ( $labels as $meta_key => $label ) {
				if ( '' !== (string) ( $meta[ $meta_key ] ?? '' ) ) {
					$fields[] = array( 'name' => $label, 'value' => (string) $meta[ $meta_key ] );
				}
			}
			// The boat: its name and registration identify the owner.
			foreach ( \CalendaristaMarina\Domain\Email\Mailer::boat_lines( $reservation ) as $label => $value ) {
				$fields[] = array( 'name' => $label, 'value' => (string) $value );
			}
			$data[] = array(
				'group_id'    => self::GROUP_PREFIX . '-reservations',
				'group_label' => __( 'Marina reservations', 'calendarista-marina-lite' ),
				'item_id'     => 'reservation-' . $reservation['id'],
				'data'        => $fields,
			);

		}

		return array(
			'data' => $data,
			'done' => true,
		);
	}

	// ── eraser ───────────────────────────────────────────────────────────

	/**
	 * @return array{items_removed: bool, items_retained: bool, messages: array<int, string>, done: bool}
	 */
	public static function erase( string $email, int $page = 1 ): array {
		global $wpdb;

		$removed  = false;
		$retained = false;
		$messages = array();
		$today    = gmdate( 'Y-m-d' );

		foreach ( self::reservations_for( $email ) as $reservation ) {
			$upcoming = $reservation['departure'] > $today
				&& in_array( (string) $reservation['status'], array( 'pending', 'confirmed', 'checked_in' ), true );
			if ( $upcoming ) {
				$retained   = true;
				$messages[] = sprintf(
					/* translators: %s: reservation reference. */
					__( 'Reservation %s is upcoming or in progress; its contact details are needed to perform the booking and were retained.', 'calendarista-marina-lite' ),
					(string) $reservation['ref']
				);
				continue;
			}

			// The scrub runs on the meta as it is now, under the row lock: only
			// the guest's keys are removed, so nothing stored since the lookup
			// above is written over with that older copy.
			\CalendaristaMarina\Domain\Booking\ReservationMeta::update(
				(int) $reservation['id'],
				static function ( array $meta ): array {
					unset( $meta['guest_name'], $meta['guest_email'] );
					foreach ( \CalendaristaMarina\Domain\Booking\GuestDetails::FIELDS as $meta_key ) {
						unset( $meta[ $meta_key ] );
					}
					$meta['gdpr_erased'] = gmdate( 'Y-m-d H:i:s' );
					return array( 'meta' => $meta );
				}
			);
			// The boat's name and registration identify its owner; its size
			// and type do not, and the occupancy record keeps them.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				Tables::reservations(),
				array(
					'vessel_name'         => '',
					'vessel_registration' => '',
				),
				array( 'id' => (int) $reservation['id'] )
			);
			$removed = true;
		}

		return array(
			'items_removed'  => $removed,
			'items_retained' => $retained,
			'messages'       => $messages,
			'done'           => true,
		);
	}

	// ── lookups ──────────────────────────────────────────────────────────

	/**
	 * Reservations whose meta carries this guest email. The LIKE narrows the
	 * scan; the decoded JSON is the authority (a substring can false-match).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function reservations_for( string $email ): array {
		global $wpdb;

		$email = strtolower( trim( $email ) );
		if ( '' === $email ) {
			return array();
		}
		$reservations = Tables::reservations();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE meta LIKE %s', $reservations, '%' . $wpdb->esc_like( $email ) . '%' ), ARRAY_A );

		$matched = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$meta = json_decode( (string) ( $row['meta'] ?? '' ), true );
			$meta = is_array( $meta ) ? $meta : array();
			if ( strtolower( (string) ( $meta['guest_email'] ?? '' ) ) === $email ) {
				$row['_meta'] = $meta;
				$matched[]    = $row;
			}
		}
		return $matched;
	}


	private function __construct() {
	}
}
