<?php
namespace CalendaristaMarina\Rest;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Install\Tables;
use CalendaristaMarina\Support\DateRange;

/**
 * Tourist tax (admin surface):
 *
 *   GET/PUT /compliance/config                — per-property tourist tax rules
 *   GET     /compliance/tourist-tax-report    — comune-ready monthly report
 *
 * Everything here is PII-adjacent: admin capability end to end, and the
 * report endpoints return data, never write it.
 */
final class ComplianceController extends BaseController {

	public function register_routes(): void {
		register_rest_route(
			Routes::REST_NAMESPACE,
			'/compliance/config',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'config' ),
					'permission_callback' => array( $this, 'permission_admin' ),
					'args'                => array(
						'property_id' => array(
							'type'     => 'integer',
							'required' => true,
							'minimum'  => 1,
						),
					),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'save_config' ),
					'permission_callback' => array( $this, 'permission_admin' ),
					'args'                => array(
						'property_id' => array(
							'type'     => 'integer',
							'required' => true,
							'minimum'  => 1,
						),
						'touristTax'  => array(
							'type'     => 'object',
							'required' => true,
						),
					),
				),
			)
		);


		register_rest_route(
			Routes::REST_NAMESPACE,
			'/compliance/tourist-tax-report',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'tourist_tax_report' ),
				'permission_callback' => array( $this, 'permission_admin' ),
				'args'                => array(
					'property_id' => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
					'month'       => array(
						'type'     => 'string',
						'required' => true,
						'pattern'  => '^\d{4}-\d{2}$',
					),
				),
			)
		);
	}

	// ── config ───────────────────────────────────────────────────────────

	public function config( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$config = self::load_config( (int) $request['property_id'] );
		if ( null === $config ) {
			return $this->bad_request( __( 'Unknown property.', 'calendarista-marina-lite' ) );
		}
		return new \WP_REST_Response( $config, 200 );
	}

	public function save_config( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		$property_id = (int) $request['property_id'];
		$existing    = self::load_config( $property_id );
		if ( null === $existing ) {
			return $this->bad_request( __( 'Unknown property.', 'calendarista-marina-lite' ) );
		}


		$incoming = is_array( $request['touristTax'] ) ? $request['touristTax'] : array();

		// Merge OVER the raw stored JSON: keys this endpoint does not own must
		// survive a save untouched.
		$config = array_merge(
			self::raw_config( $property_id ),
			array(
				'touristTax' => array(
					'enabled'        => ! empty( $incoming['enabled'] ),
					'perPersonNight' => round( max( 0.0, (float) ( $incoming['perPersonNight'] ?? 0 ) ), 2 ),
					'childrenExempt' => ! empty( $incoming['childrenExempt'] ),
					'maxNights'      => max( 0, (int) ( $incoming['maxNights'] ?? 0 ) ),
					'online'         => ! empty( $incoming['online'] ),
					'label'          => sanitize_text_field( (string) ( $incoming['label'] ?? '' ) ),
				),
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->update(
			Tables::properties(),
			array(
				'compliance_config' => wp_json_encode( $config ),
				'updated_at'        => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $property_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		return new \WP_REST_Response( self::load_config( $property_id ) ?? array(), 200 );
	}

	// ── tourist tax report ───────────────────────────────────────────────

	/**
	 * The comune-ready monthly report, by ARRIVAL month (the convention
	 * small operators file under; documented on screen). Amounts come from
	 * the PERSISTED per-stay breakdown when the booking priced one — an
	 * operator changing the rate mid-season must not rewrite history — and
	 * fall back to the current rules for staff-entered bookings without one.
	 */
	public function tourist_tax_report( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		$property_id = (int) $request['property_id'];
		$config      = self::load_config( $property_id );
		if ( null === $config ) {
			return $this->bad_request( __( 'Unknown property.', 'calendarista-marina-lite' ) );
		}
		$rules = $config['touristTax'];

		$month_start = (string) $request['month'] . '-01';
		if ( ! DateRange::is_valid_date( $month_start ) ) {
			return $this->bad_request( __( 'Invalid month.', 'calendarista-marina-lite' ) );
		}
		$month_end = ( new \DateTimeImmutable( $month_start ) )->modify( 'first day of next month' )->format( 'Y-m-d' );

		$reservations = Tables::reservations();
		$items        = Tables::reservation_items();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT r.id, r.ref, r.status, r.arrival, r.departure, r.adults, r.children, r.currency, r.meta, (SELECT ri.nightly_breakdown FROM %i ri WHERE ri.reservation_id = r.id ORDER BY ri.id ASC LIMIT 1) AS breakdown FROM %i r WHERE r.property_id = %d AND r.status IN ('confirmed','checked_in','checked_out') AND r.arrival >= %s AND r.arrival < %s ORDER BY r.arrival ASC", $items, $reservations, $property_id, $month_start, $month_end ), ARRAY_A );

		$lines        = array();
		$total_amount = 0.0;
		$total_nights = 0;
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$nights = (int) ( ( strtotime( (string) $row['departure'] ) - strtotime( (string) $row['arrival'] ) ) / DAY_IN_SECONDS );

			$breakdown = json_decode( (string) ( $row['breakdown'] ?? '' ), true );
			$persisted = is_array( $breakdown['touristTax'] ?? null ) ? $breakdown['touristTax'] : null;

			if ( null !== $persisted ) {
				$amount          = (float) $persisted['amount'];
				$taxed_nights    = (int) $persisted['taxedNights'];
				$taxable_persons = (int) $persisted['taxablePersons'];
				$exempt          = (int) ( $persisted['exemptChildren'] ?? 0 );
			} else {
				$taxable_persons = (int) $row['adults'] + ( ! empty( $rules['childrenExempt'] ) ? 0 : (int) $row['children'] );
				$exempt          = ! empty( $rules['childrenExempt'] ) ? (int) $row['children'] : 0;
				$taxed_nights    = $rules['maxNights'] > 0 ? min( $nights, (int) $rules['maxNights'] ) : $nights;
				$amount          = round( $taxable_persons * $taxed_nights * (float) $rules['perPersonNight'], 2 );
			}

			$meta          = json_decode( (string) ( $row['meta'] ?? '' ), true );
			$lines[]       = array(
				'ref'            => (string) $row['ref'],
				'guestName'      => is_array( $meta ) ? (string) ( $meta['guest_name'] ?? '' ) : '',
				'arrival'        => (string) $row['arrival'],
				'departure'      => (string) $row['departure'],
				'nights'         => $nights,
				'taxedNights'    => $taxed_nights,
				'taxablePersons' => $taxable_persons,
				'exemptChildren' => $exempt,
				'amount'         => $amount,
				'currency'       => (string) $row['currency'],
			);
			$total_amount += $amount;
			$total_nights += $taxed_nights * $taxable_persons;
		}

		return new \WP_REST_Response(
			array(
				'month'             => (string) $request['month'],
				'lines'             => $lines,
				'totalAmount'       => round( $total_amount, 2 ),
				'totalPersonNights' => $total_nights,
				'rules'             => $rules,
			),
			200
		);
	}


	// ── internals ────────────────────────────────────────────────────────

	/**
	 * @return array{
	 *     touristTax: array<string, mixed>
	 * }|null
	 */
	private static function load_config( int $property_id ): ?array {
		global $wpdb;

		$table = Tables::properties();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, compliance_config FROM %i WHERE id = %d', $table, $property_id ), ARRAY_A );
		if ( null === $row ) {
			return null;
		}
		$config = json_decode( (string) ( $row['compliance_config'] ?? '' ), true );
		$tax    = is_array( $config['touristTax'] ?? null ) ? $config['touristTax'] : array();

		// An explicit allow-list, never the raw JSON: the stored config may
		// hold keys this endpoint must not echo.
		return array(
			'touristTax' => array(
				'enabled'        => ! empty( $tax['enabled'] ),
				'perPersonNight' => (float) ( $tax['perPersonNight'] ?? 0 ),
				'childrenExempt' => ! empty( $tax['childrenExempt'] ),
				'maxNights'      => (int) ( $tax['maxNights'] ?? 0 ),
				'online'         => ! empty( $tax['online'] ),
				'label'          => (string) ( $tax['label'] ?? '' ),
			),
		);
	}

	/**
	 * The stored compliance_config JSON as-is, for read-modify-write saves.
	 * INTERNAL ONLY — REST returns load_config()'s allow-list, never this.
	 *
	 * @return array<string, mixed>
	 */
	private static function raw_config( int $property_id ): array {
		global $wpdb;

		$table = Tables::properties();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$json   = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT compliance_config FROM %i WHERE id = %d', $table, $property_id ) );
		$config = json_decode( $json, true );

		return is_array( $config ) ? $config : array();
	}
}
