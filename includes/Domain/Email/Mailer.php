<?php
namespace CalendaristaMarina\Domain\Email;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Domain\Booking\ReservationMeta;
use CalendaristaMarina\Domain\Ical\IcsWriter;
use CalendaristaMarina\Install\Tables;
use CalendaristaMarina\Platform\Access;
use CalendaristaMarina\Support\Length;

/**
 * The email orchestrator. Listens to the booking lifecycle and sends:
 *
 *   guest confirmation     — when a reservation with a guest email becomes
 *                            CONFIRMED (a guest checkout, or an admin
 *                            booking created confirmed),
 *   guest cancellation     — when it is cancelled,
 *   operator notification  — once per web booking, to the front desk.
 *
 * Three rules carried from the sibling products' scar tissue:
 *
 *  - FAIL-SOFT: every send is wrapped; a mail server being down must never
 *    surface into a booking path.
 *  - IDEMPOTENT: several hooks can announce the same milestone (created +
 *    checkout_completed). A sent-flag in the reservation's meta makes every
 *    path converge on one email.
 *  - The .ics attachment and add-to-calendar link ride the confirmation —
 *    the add-to-calendar feature lives in EMAIL, not in booking UIs (the
 *    owner's standing decision from Classic).
 */
final class Mailer {

	public static function register(): void {
		$confirmation = static function ( $reservation_id ): void {
			self::maybe_send( EmailTemplates::GUEST_CONFIRMATION, (int) $reservation_id );
			self::maybe_send( EmailTemplates::OPERATOR_NOTIFICATION, (int) $reservation_id );
		};
		add_action( 'calendarista_marina_reservation_created', $confirmation );
		add_action( 'calendarista_marina_checkout_completed', $confirmation );
		add_action(
			'calendarista_marina_payment_confirmed',
			static function ( $reservation_id ): void {
				self::maybe_send( EmailTemplates::GUEST_CONFIRMATION, (int) $reservation_id );
				self::maybe_send( EmailTemplates::OPERATOR_NOTIFICATION, (int) $reservation_id );
			}
		);
		add_action(
			'calendarista_marina_reservation_cancelled',
			static function ( $reservation_id ): void {
				self::maybe_send( EmailTemplates::GUEST_CANCELLATION, (int) $reservation_id );
			}
		);
	}

	/**
	 * Send one template for one reservation if it applies and has not been
	 * sent yet. Never throws.
	 */
	public static function maybe_send( string $type, int $reservation_id ): bool {
		try {
			return self::send_reservation_email( $type, $reservation_id );
		} catch ( \Throwable $e ) {
			do_action( 'calendarista_marina_email_failed', $type, $reservation_id, $e->getMessage() );
			return false;
		}
	}


	/**
	 * A test send with sample data, for the Emails settings screen.
	 */
	public static function send_test( string $type, string $recipient ): bool {
		$tokens = self::sample_tokens();

		return self::deliver( $type, $recipient, $tokens, null );
	}

	/**
	 * @param bool $again Send even though this template already went out for
	 *                    this reservation (the sent-flag is refreshed).
	 */
	private static function send_reservation_email( string $type, int $reservation_id, bool $again = false ): bool {
		$context = self::load_context( $reservation_id );
		if ( null === $context ) {
			return false;
		}

		// Applicability by type.
		if ( EmailTemplates::GUEST_CONFIRMATION === $type && ( 'confirmed' !== $context['status'] || '' === $context['tokens']['guestEmail'] ) ) {
			return false;
		}
		if ( EmailTemplates::GUEST_CANCELLATION === $type && ( 'cancelled' !== $context['status'] || '' === $context['tokens']['guestEmail'] ) ) {
			return false;
		}
		if ( EmailTemplates::OPERATOR_NOTIFICATION === $type && ( 'web' !== $context['source'] || 'confirmed' !== $context['status'] ) ) {
			return false;
		}

		// Idempotency: several lifecycle hooks announce the same milestone.
		if ( ! $again && isset( $context['meta']['emails'][ $type ] ) ) {
			return false;
		}

		$settings  = Access::get_settings()['emails'];
		$recipient = EmailTemplates::OPERATOR_NOTIFICATION === $type
			? ( '' !== (string) $settings['operatorAddress'] ? (string) $settings['operatorAddress'] : (string) get_option( 'admin_email' ) )
			: $context['tokens']['guestEmail'];

		$ics = null;
		if ( EmailTemplates::GUEST_CONFIRMATION === $type ) {
			$ics = IcsWriter::build(
				array(
					'uid'         => $context['tokens']['ref'] . '@' . (string) wp_parse_url( home_url(), PHP_URL_HOST ),
					'summary'     => $context['tokens']['propertyName'] . ' — ' . $context['tokens']['berthCodes'],
					'description' => sprintf( 'Reservation %s', $context['tokens']['ref'] ),
					'location'    => $context['tokens']['propertyAddress'],
					'arrival'     => $context['arrival'],
					'departure'   => $context['departure'],
					'url'         => home_url( '/' ),
				)
			);
		}

		$sent = self::deliver( $type, $recipient, $context['tokens'], $ics );
		if ( $sent ) {
			self::mark_sent( $reservation_id, $type );
		}
		return $sent;
	}

	/**
	 * @param array<string, string> $tokens
	 */
	private static function deliver( string $type, string $recipient, array $tokens, ?string $ics ): bool {
		$recipient = sanitize_email( $recipient );
		if ( '' === $recipient ) {
			return false;
		}
		$template = EmailTemplates::resolve( $type );
		if ( ! $template['enabled'] ) {
			return false;
		}

		$subject = wp_strip_all_tags( html_entity_decode( TokenEngine::render( $template['subject'], $tokens ), ENT_QUOTES, 'UTF-8' ) );
		$body    = EmailTemplates::layout(
			TokenEngine::render( $template['body'], $tokens ),
			$tokens['propertyName'] ?? (string) get_bloginfo( 'name' ),
			home_url( '/' )
		);

		$settings  = Access::get_settings()['emails'];
		$from_name = static fn(): string => '' !== (string) $settings['fromName'] ? (string) $settings['fromName'] : (string) get_bloginfo( 'name' );
		$from_addr = static fn( string $default ): string => '' !== (string) $settings['fromAddress'] ? (string) $settings['fromAddress'] : $default;

		$attachments = array();
		$ics_path    = '';
		if ( null !== $ics ) {
			$ics_path = trailingslashit( get_temp_dir() ) . 'cmr-' . strtolower( (string) preg_replace( '/[^A-Za-z0-9-]/', '', $tokens['ref'] ?? 'booking' ) ) . '.ics';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			if ( false !== file_put_contents( $ics_path, $ics ) ) {
				$attachments[] = $ics_path;
			}
		}

		add_filter( 'wp_mail_from_name', $from_name );
		add_filter( 'wp_mail_from', $from_addr );
		try {
			$sent = wp_mail(
				$recipient,
				$subject,
				$body,
				array( 'Content-Type: text/html; charset=UTF-8' ),
				$attachments
			);
		} finally {
			remove_filter( 'wp_mail_from_name', $from_name );
			remove_filter( 'wp_mail_from', $from_addr );
			if ( '' !== $ics_path && file_exists( $ics_path ) ) {
				wp_delete_file( $ics_path );
			}
		}
		return (bool) $sent;
	}

	/**
	 * Everything a template can reference, from one reservation.
	 *
	 * @return array{status:string, source:string, arrival:string, departure:string, meta:array<string,mixed>, tokens:array<string,string>}|null
	 */
	private static function load_context( int $reservation_id ): ?array {
		global $wpdb;

		$reservations = Tables::reservations();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$reservation = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $reservations, $reservation_id ), ARRAY_A );
		if ( null === $reservation ) {
			return null;
		}
		$properties = Tables::properties();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$property = $wpdb->get_row( $wpdb->prepare( 'SELECT name, address, currency, length_unit FROM %i WHERE id = %d', $properties, (int) $reservation['property_id'] ), ARRAY_A );

		$items_table = Tables::reservation_items();
		$berths     = Tables::berths();
		$types       = Tables::berth_types();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$items = $wpdb->get_results( $wpdb->prepare( 'SELECT ri.arrival, ri.departure, ri.subtotal, ri.nightly_breakdown, ri.assignment, ri.berth_type_id, p.code, t.name AS type_name FROM %i ri LEFT JOIN %i p ON p.id = ri.berth_id LEFT JOIN %i t ON t.id = ri.berth_type_id WHERE ri.reservation_id = %d ORDER BY ri.arrival ASC', $items_table, $berths, $types, $reservation_id ), ARRAY_A );
		$items = is_array( $items ) ? $items : array();


		$meta = json_decode( (string) ( $reservation['meta'] ?? '' ), true );
		$meta = is_array( $meta ) ? $meta : array();

		$currency = (string) $reservation['currency'];
		$money    = static fn( float $amount ): string => number_format( $amount, 2 ) . ' ' . $currency;
		$total    = (float) $reservation['total'];
		$balance  = (float) $reservation['balance'];

		$rows        = '';
		$codes       = array();
		$nights      = 0;
		$tax_amount  = 0.0;
		$tax_rate    = 0.0;
		$tourist_tax = 0.0;
		$tourist_lbl = '';
		foreach ( $items as $item ) {
			// Item subtotals and extras are pre-tax; the booked breakdown
			// holds the tax each quote added, so the table can sum to the
			// total printed beneath it.
			$breakdown = json_decode( (string) ( $item['nightly_breakdown'] ?? '' ), true );
			if ( is_array( $breakdown ) ) {
				$tax = $breakdown['tax'] ?? null;
				if ( is_array( $tax ) && 'exclusive' === ( $tax['mode'] ?? '' ) ) {
					$tax_amount += (float) ( $tax['amount'] ?? 0 );
					$tax_rate    = (float) ( $tax['rate'] ?? 0 );
				}
				$tt = $breakdown['touristTax'] ?? null;
				if ( is_array( $tt ) && ! empty( $tt['includedInTotal'] ) ) {
					$tourist_tax += (float) ( $tt['amount'] ?? 0 );
					$tourist_lbl  = (string) ( $tt['label'] ?? '' );
				}
			}

			$code    = (string) ( $item['code'] ?? '' );
			$codes[] = '' !== $code ? $code : '—';
			$span    = (int) ( ( strtotime( (string) $item['departure'] ) - strtotime( (string) $item['arrival'] ) ) / DAY_IN_SECONDS );
			$nights += $span;
			$rows   .= '<tr>'
				. '<td style="padding:7px 0;border-bottom:1px solid #e8ede7;"><strong>' . htmlspecialchars( $code, ENT_QUOTES, 'UTF-8' ) . '</strong> · ' . htmlspecialchars( (string) ( $item['type_name'] ?? '' ), ENT_QUOTES, 'UTF-8' )
				// Booked by type: the guest was promised the type, not this berth.
				. ( 'auto' === (string) ( $item['assignment'] ?? '' ) ? ' <em style="color:#5c6b64;">(' . esc_html__( 'berth may change', 'calendarista-marina-lite' ) . ')</em>' : '' )
				. '</td>'
				. '<td style="padding:7px 0;border-bottom:1px solid #e8ede7;">' . htmlspecialchars( (string) $item['arrival'] . ' → ' . (string) $item['departure'], ENT_QUOTES, 'UTF-8' ) . '</td>'
				. '<td style="padding:7px 0;border-bottom:1px solid #e8ede7;text-align:right;">' . htmlspecialchars( $money( (float) $item['subtotal'] ), ENT_QUOTES, 'UTF-8' ) . '</td>'
				. '</tr>';
		}

		// Extras are priced apart from lodging (item subtotals exclude them),
		// so they get their own rows — the operator must see the extra car.
		$reservation_extras = Tables::reservation_extras();
		$extras_table       = Tables::extras();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$extras = $wpdb->get_results( $wpdb->prepare( 'SELECT re.quantity, re.total, re.extra_id, COALESCE(e.name, re.name) AS name, p.code FROM %i re LEFT JOIN %i e ON e.id = re.extra_id LEFT JOIN %i ri ON ri.id = re.reservation_item_id LEFT JOIN %i p ON p.id = ri.berth_id WHERE re.reservation_id = %d ORDER BY re.id ASC', $reservation_extras, $extras_table, $items_table, $berths, $reservation_id ), ARRAY_A );
		foreach ( is_array( $extras ) ? $extras : array() as $extra ) {
			// On a multi-berth trip, say whose extra it is.
			$for   = count( $items ) > 1 && '' !== (string) ( $extra['code'] ?? '' ) ? ' (' . (string) $extra['code'] . ')' : '';
			$rows .= '<tr>'
				. '<td style="padding:7px 0;border-bottom:1px solid #e8ede7;">' . htmlspecialchars( (string) ( $extra['name'] ?? '' ) . $for, ENT_QUOTES, 'UTF-8' ) . '</td>'
				. '<td style="padding:7px 0;border-bottom:1px solid #e8ede7;">× ' . (int) $extra['quantity'] . '</td>'
				. '<td style="padding:7px 0;border-bottom:1px solid #e8ede7;text-align:right;">' . htmlspecialchars( $money( (float) $extra['total'] ), ENT_QUOTES, 'UTF-8' ) . '</td>'
				. '</tr>';
		}

		$summary = array();
		if ( $tax_amount > 0 ) {
			/* translators: %s: the tax rate in percent. */
			$summary[] = array( str_replace( '%s', rtrim( rtrim( number_format( $tax_rate, 2, '.', '' ), '0' ), '.' ), __( 'Tax (%s%)', 'calendarista-marina-lite' ) ), $tax_amount );
		}
		if ( $tourist_tax > 0 ) {
			$summary[] = array( '' !== $tourist_lbl ? $tourist_lbl : __( 'Tourist tax', 'calendarista-marina-lite' ), $tourist_tax );
		}
		foreach ( $summary as $line ) {
			$rows .= '<tr>'
				. '<td style="padding:7px 0;border-bottom:1px solid #e8ede7;">' . htmlspecialchars( $line[0], ENT_QUOTES, 'UTF-8' ) . '</td>'
				. '<td style="padding:7px 0;border-bottom:1px solid #e8ede7;"></td>'
				. '<td style="padding:7px 0;border-bottom:1px solid #e8ede7;text-align:right;">' . htmlspecialchars( $money( round( $line[1], 2 ) ), ENT_QUOTES, 'UTF-8' ) . '</td>'
				. '</tr>';
		}
		$items_html ='' === $rows ? '' : '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px;margin:10px 0;">' . $rows . '</table>';

		$method = 'web' === (string) $reservation['source'] ? __( 'Pay on arrival', 'calendarista-marina-lite' ) : __( 'Recorded by staff', 'calendarista-marina-lite' );

		$google = IcsWriter::google_link(
			(string) ( $property['name'] ?? get_bloginfo( 'name' ) ) . ' — ' . implode( ', ', $codes ),
			(string) $reservation['arrival'],
			(string) $reservation['departure'],
			sprintf( 'Reservation %s', (string) $reservation['ref'] ),
			(string) ( $property['address'] ?? '' )
		);

		$unit = Length::unit( $property['length_unit'] ?? 'm' );

		$tokens = array(
			'ref'              => (string) $reservation['ref'],
			'guestName'        => (string) ( $meta['guest_name'] ?? '' ),
			'guestEmail'       => (string) ( $meta['guest_email'] ?? '' ),
			'propertyName'     => (string) ( $property['name'] ?? get_bloginfo( 'name' ) ),
			'propertyAddress'  => (string) ( $property['address'] ?? '' ),
			'arrival'          => (string) $reservation['arrival'],
			'departure'        => (string) $reservation['departure'],
			'nights'           => (string) $nights,
			'adults'           => (string) (int) $reservation['adults'],
			'children'         => (string) (int) $reservation['children'],
			'guestPhone'       => (string) ( $meta['guest_phone'] ?? '' ),
			'vehicleReg'       => (string) ( $meta['vehicle_reg'] ?? '' ),
			'arrivalTime'      => (string) ( $meta['arrival_time'] ?? '' ),
			'guestNotes'       => (string) ( $meta['guest_notes'] ?? '' ),
			'guestDetails'     => self::guest_details_html( $meta, $reservation, $unit ),
			'vesselName'       => (string) ( $reservation['vessel_name'] ?? '' ),
			'vesselRegistration' => (string) ( $reservation['vessel_registration'] ?? '' ),
			// With their unit ("12.5 m", "41 ft"), in the one this marina works in.
			'vesselLength'     => null !== ( $reservation['vessel_length'] ?? null ) ? Length::label( (float) $reservation['vessel_length'], $unit ) : '',
			'vesselBeam'       => null !== ( $reservation['vessel_beam'] ?? null ) ? Length::label( (float) $reservation['vessel_beam'], $unit ) : '',
			'vesselDraft'      => null !== ( $reservation['vessel_draft'] ?? null ) ? Length::label( (float) $reservation['vessel_draft'], $unit ) : '',
			'berthCodes'       => implode( ', ', $codes ),
			'totalFormatted'   => $money( $total ),
			'paidFormatted'    => $money( round( $total - $balance, 2 ) ),
			'balanceFormatted' => $money( $balance ),
			'paymentMethod'    => $method,
			'siteName'         => (string) get_bloginfo( 'name' ),
			'siteUrl'          => home_url( '/' ),
			'itemsTable'       => $items_html,
			'addToCalendar'    => '<a href="' . htmlspecialchars( $google, ENT_QUOTES, 'UTF-8' ) . '" style="color:' . EmailTemplates::accent_color() . ';font-weight:600;">' . esc_html__( 'Add to Google Calendar', 'calendarista-marina-lite' ) . '</a> ' . esc_html__( '(an .ics file for Apple/Outlook is attached)', 'calendarista-marina-lite' ),
			'adminLink'        => '<a href="' . esc_url( admin_url( 'admin.php?page=calendarista-marina#/reservations' ) ) . '">' . esc_html__( 'Open in the Marina admin', 'calendarista-marina-lite' ) . '</a>',
		);

		return array(
			'status'    => (string) $reservation['status'],
			'source'    => (string) $reservation['source'],
			'arrival'   => (string) $reservation['arrival'],
			'departure' => (string) $reservation['departure'],
			'meta'      => $meta,
			'tokens'    => $tokens,
		);
	}

	/**
	 * Record that this email went out. The meta read for the tokens is as old
	 * as the send took, so the flag is merged into the meta as it is now,
	 * under the row lock, rather than written back with that older copy.
	 */
	private static function mark_sent( int $reservation_id, string $type ): void {
		ReservationMeta::update(
			$reservation_id,
			static function ( array $meta ) use ( $type ): array {
				$meta['emails'][ $type ] = gmdate( 'Y-m-d H:i:s' );
				return array( 'meta' => $meta );
			}
		);
	}

	/**
	 * Sample data for test sends and the settings screen's live preview —
	 * one source, so the preview can never show tokens a real send lacks.
	 *
	 * @return array<string, string>
	 */
	public static function sample_tokens(): array {
		$google = IcsWriter::google_link( 'Saltmere Marina — B12', gmdate( 'Y-m-d', time() + 30 * DAY_IN_SECONDS ), gmdate( 'Y-m-d', time() + 33 * DAY_IN_SECONDS ) );
		$method = __( 'Pay on arrival', 'calendarista-marina-lite' );
		return array(
			'ref'              => 'MR-TEST0001',
			'guestName'        => 'Sample Guest',
			'guestEmail'       => 'guest@example.com',
			'propertyName'     => __( 'Sample Marina', 'calendarista-marina-lite' ),
			'propertyAddress'  => '1 Harbour Road',
			'arrival'          => gmdate( 'Y-m-d', time() + 30 * DAY_IN_SECONDS ),
			'departure'        => gmdate( 'Y-m-d', time() + 33 * DAY_IN_SECONDS ),
			'nights'           => '3',
			'adults'           => '2',
			'children'         => '1',
			'guestPhone'       => '+44 7700 900123',
			'vehicleReg'       => 'AB12 CDE, XY34 ZZZ',
			'arrivalTime'      => '17:30',
			'guestNotes'       => __( 'Arriving on the evening tide. A berth near the showers if you can.', 'calendarista-marina-lite' ),
			'vesselName'       => 'Sea Wren',
			'vesselRegistration' => 'SSR 104422',
			'vesselLength'     => '11.2 m',
			'vesselBeam'       => '3.7 m',
			'vesselDraft'      => '1.9 m',
			'guestDetails'     => self::guest_details_html(
				array(
					'guest_phone'  => '+44 7700 900123',
					'vehicle_reg'  => 'AB12 CDE, XY34 ZZZ',
					'arrival_time' => '17:30',
					'guest_notes'  => __( 'Arriving on the evening tide. A berth near the showers if you can.', 'calendarista-marina-lite' ),
				),
				array(
					'vessel_name'         => 'Sea Wren',
					'vessel_registration' => 'SSR 104422',
					'vessel_type'         => 'sail',
					'vessel_length'       => 11.2,
					'vessel_beam'         => 3.7,
					'vessel_draft'        => 1.9,
				)
			),
			'berthCodes'       => 'A12',
			'totalFormatted'   => '99.00 EUR',
			'paidFormatted'    => '24.75 EUR',
			'balanceFormatted' => '74.25 EUR',
			'paymentMethod'    => $method,
			'siteName'         => (string) get_bloginfo( 'name' ),
			'siteUrl'          => home_url( '/' ),
			'itemsTable'       => '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px;margin:10px 0;"><tr><td style="padding:7px 0;border-bottom:1px solid #e8ede7;"><strong>A12</strong> · Full-hookup RV</td><td style="padding:7px 0;border-bottom:1px solid #e8ede7;">…</td><td style="padding:7px 0;border-bottom:1px solid #e8ede7;text-align:right;">99.00 EUR</td></tr></table>',
			'addToCalendar'    => '<a href="' . htmlspecialchars( $google, ENT_QUOTES, 'UTF-8' ) . '" style="color:' . EmailTemplates::accent_color() . ';font-weight:600;">' . esc_html__( 'Add to Google Calendar', 'calendarista-marina-lite' ) . '</a>',
			'adminLink'        => '<a href="' . esc_url( admin_url( 'admin.php?page=calendarista-marina#/reservations' ) ) . '">' . esc_html__( 'Open in the Marina admin', 'calendarista-marina-lite' ) . '</a>',
		);
	}

	/**
	 * The guest's extra checkout details as one labelled block, listing only
	 * what was filled in — so a template can drop {{{guestDetails}}} in once
	 * instead of four tokens that print empty labels.
	 *
	 * @param array<string, mixed> $meta Reservation meta.
	 */
	/**
	 * The boat on a reservation as label => value, only what was recorded.
	 *
	 * @param array<string, mixed> $reservation Row with the vessel_* columns.
	 * @return array<string, string>
	 */
	public static function boat_lines( array $reservation, string $unit = 'm' ): array {
		$boat  = \CalendaristaMarina\Domain\Vessel\Vessel::from_row( $reservation );
		$types = array(
			'sail'      => __( 'Sailing boat', 'calendarista-marina-lite' ),
			'motor'     => __( 'Motor boat', 'calendarista-marina-lite' ),
			'multihull' => __( 'Multihull', 'calendarista-marina-lite' ),
		);
		$size = array();
		if ( null !== $boat->length ) {
			/* translators: %s: a boat's overall length with its unit, e.g. "12.5 m". */
			$size[] = sprintf( __( '%s long', 'calendarista-marina-lite' ), Length::label( $boat->length, $unit ) );
		}
		if ( null !== $boat->beam ) {
			/* translators: %s: a boat's beam with its unit, e.g. "4.1 m". */
			$size[] = sprintf( __( '%s beam', 'calendarista-marina-lite' ), Length::label( $boat->beam, $unit ) );
		}
		if ( null !== $boat->draft ) {
			/* translators: %s: a boat's draft with its unit, e.g. "2.1 m". */
			$size[] = sprintf( __( '%s draft', 'calendarista-marina-lite' ), Length::label( $boat->draft, $unit ) );
		}
		return array_filter(
			array(
				__( 'Boat', 'calendarista-marina-lite' )              => $boat->name,
				__( 'Boat registration', 'calendarista-marina-lite' ) => $boat->registration,
				__( 'Boat type', 'calendarista-marina-lite' )         => $types[ $boat->type ] ?? '',
				__( 'Boat size', 'calendarista-marina-lite' )         => implode( ', ', $size ),
			),
			static fn( string $value ): bool => '' !== $value
		);
	}

	/**
	 * @param array<string, mixed> $meta
	 * @param array<string, mixed> $reservation Row with the vessel_* columns; the boat is listed first.
	 */
	public static function guest_details_html( array $meta, array $reservation = array(), string $unit = 'm' ): string {
		$labels = array(
			'guest_phone'  => __( 'Phone', 'calendarista-marina-lite' ),
			'vehicle_reg'  => __( 'Vehicle registration', 'calendarista-marina-lite' ),
			'arrival_time' => __( 'Expected arrival time', 'calendarista-marina-lite' ),
			'guest_notes'  => __( 'Special requests', 'calendarista-marina-lite' ),
		);
		$lines  = array();
		foreach ( self::boat_lines( $reservation, $unit ) as $label => $value ) {
			$lines[] = '<strong>' . htmlspecialchars( $label, ENT_QUOTES, 'UTF-8' ) . ':</strong> ' . htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' );
		}
		foreach ( $labels as $key => $label ) {
			$value = trim( (string) ( $meta[ $key ] ?? '' ) );
			if ( '' !== $value ) {
				$lines[] = '<strong>' . htmlspecialchars( $label, ENT_QUOTES, 'UTF-8' ) . ':</strong> ' . nl2br( htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' ) );
			}
		}
		return array() === $lines ? '' : '<p>' . implode( '<br>', $lines ) . '</p>';
	}
}
