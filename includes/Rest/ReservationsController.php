<?php
namespace CalendaristaMarina\Rest;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Domain\Booking\BookingConflictException;
use CalendaristaMarina\Domain\Booking\BookingService;
use CalendaristaMarina\Domain\Booking\FrontDeskService;
use CalendaristaMarina\Domain\Booking\GuestDetails;
use CalendaristaMarina\Domain\Quote\QuoteException;
use CalendaristaMarina\Domain\Vessel\Vessel;
use CalendaristaMarina\Install\Tables;

/**
 * GET  /reservations           — paged list
 * POST /reservations           — create + confirm (admin)
 * GET  /reservations/{id}      — detail: items + payment summary (the edit modal's food)
 * PUT  /reservations/{id}      — front-desk reschedule / party / guest / total
 * POST /reservations/{id}/status — check_in / check_out / undo_check_in
 * POST /reservations/{id}/refund — bookkeeping refund
 * DELETE /reservations/{id}    — cancel.
 *
 * The public checkout flow (hold → payment → confirm) reuses the same
 * BookingService entry point in the transact phase; only the permission
 * model and the payment step differ.
 */
final class ReservationsController extends BaseController {

	public function register_routes(): void {
		register_rest_route(
			Routes::REST_NAMESPACE,
			'/reservations',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'index' ),
				'permission_callback' => array( $this, 'permission_admin' ),
				'args'                => array(
					'property_id' => array(
						'type'     => 'integer',
						'required' => false,
						'minimum'  => 1,
					),
					'status'      => array(
						'type'     => 'string',
						'required' => false,
					),
					'search'      => array(
						'type'     => 'string',
						'required' => false,
					),
					'from'        => array(
						'type'     => 'string',
						'required' => false,
					),
					'to'          => array(
						'type'     => 'string',
						'required' => false,
					),
					'page'        => array(
						'type'     => 'integer',
						'required' => false,
						'minimum'  => 1,
						'default'  => 1,
					),
					'per_page'    => array(
						'type'     => 'integer',
						'required' => false,
						'minimum'  => 1,
						'maximum'  => 100,
						'default'  => 25,
					),
				),
			)
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/reservations',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create' ),
				'permission_callback' => array( $this, 'permission_admin' ),
				'args'                => array_merge(
					$this->range_args(),
					array(
						'property_id' => array(
							'type'     => 'integer',
							'required' => true,
							'minimum'  => 1,
						),
						'berth_id'    => array(
							'type'     => 'integer',
							'required' => true,
							'minimum'  => 1,
						),
						'guest_name'  => array(
							'type'     => 'string',
							'required' => false,
						),
						'guest_email' => array(
							'type'     => 'string',
							'required' => false,
							'format'   => 'email',
						),
						'guest_phone'  => array( 'type' => 'string' ),
						'vehicle_reg'  => array( 'type' => 'string' ),
						'arrival_time' => array( 'type' => 'string' ),
						'guest_notes'  => array( 'type' => 'string' ),
						'adults'      => array(
							'type'     => 'integer',
							'required' => false,
							'minimum'  => 1,
						),
						'children'    => array(
							'type'     => 'integer',
							'required' => false,
							'minimum'  => 0,
						),
						'vessel_length'  => array(
							'type'     => 'number',
							'required' => false,
							'minimum'  => 0,
						),
						'total'       => array(
							'type'     => 'number',
							'required' => false,
							'minimum'  => 0,
						),
						'rate_plan_id' => array(
							'type'     => 'integer',
							'required' => false,
							'minimum'  => 1,
						),
						'quote'       => array(
							'type'     => 'boolean',
							'required' => false,
							'default'  => false,
						),
						'extras'      => array(
							'type'     => 'array',
							'required' => false,
							'items'    => array(
								'type'       => 'object',
								'properties' => array(
									'id'       => array(
										'type'    => 'integer',
										'minimum' => 1,
									),
									'quantity' => array(
										'type'    => 'integer',
										'minimum' => 1,
									),
								),
							),
						),
						'session_key' => array(
							'type'     => 'string',
							'required' => false,
						),
					)
				),
			)
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/reservations/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'detail' ),
					'permission_callback' => array( $this, 'permission_admin' ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'permission_admin' ),
					'args'                => array(
						'items'       => array(
							'type' => 'array',
						),
						'arrival'     => array(
							'type'   => 'string',
							'format' => 'date',
						),
						'departure'   => array(
							'type'   => 'string',
							'format' => 'date',
						),
						'adults'      => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'children'    => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
						'guest_name'  => array(
							'type' => 'string',
						),
						'guest_email' => array(
							'type' => 'string',
						),
						'guest_phone'  => array( 'type' => 'string' ),
						'vehicle_reg'  => array( 'type' => 'string' ),
						'arrival_time' => array( 'type' => 'string' ),
						'guest_notes'  => array( 'type' => 'string' ),
						'total'       => array(
							'type'    => 'number',
							'minimum' => 0,
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'cancel' ),
					'permission_callback' => array( $this, 'permission_admin' ),
					'args'                => array(
						'reason' => array(
							'type'     => 'string',
							'required' => false,
						),
					),
				),
			)
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/reservations/(?P<id>\d+)/status',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'set_status' ),
				'permission_callback' => array( $this, 'permission_admin' ),
				'args'                => array(
					'action' => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => FrontDeskService::status_actions(),
					),
				),
			)
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/reservations/(?P<id>\d+)/payment',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'record_payment' ),
				'permission_callback' => array( $this, 'permission_admin' ),
				'args'                => array(
					'amount' => array(
						'type'             => 'number',
						'required'         => true,
						'exclusiveMinimum' => 0,
					),
					'method' => array(
						'type'    => 'string',
						'default' => 'onsite',
					),
				),
			)
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/reservations/(?P<id>\d+)/refund',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'refund' ),
				'permission_callback' => array( $this, 'permission_admin' ),
				'args'                => array(
					'amount' => array(
						'type'             => 'number',
						'required'         => true,
						'exclusiveMinimum' => 0,
					),
					'note'   => array(
						'type' => 'string',
					),
				),
			)
		);
	}

	/**
	 * Paged reservation list for the SPA. One query for the page plus one
	 * COUNT — berth codes ride along via a correlated GROUP_CONCAT rather
	 * than a per-row request.
	 */
	public function index( \WP_REST_Request $request ): \WP_REST_Response {
		global $wpdb;

		$reservations = Tables::reservations();
		$items        = Tables::reservation_items();
		$berths      = Tables::berths();

		// Every filter is always in the SQL; an unused one is switched off by
		// its own argument (0 / empty string), so the SQL stays literal.
		$property_id = max( 0, (int) ( $request['property_id'] ?? 0 ) );
		$status      = sanitize_key( (string) ( $request['status'] ?? '' ) );
		// 'provisional' is the book-by-type worklist: live stays whose berth
		// nobody has confirmed yet. Not a status — a filter over the live ones.
		$provisional = 'provisional' === $status ? 1 : 0;
		$status_eq   = 1 === $provisional ? '' : $status;
		$search      = sanitize_text_field( (string) ( $request['search'] ?? '' ) );
		$like        = '' !== $search ? '%' . $wpdb->esc_like( $search ) . '%' : '';
		$from        = (string) ( $request['from'] ?? '' );
		// An unused date bound is an open one: MySQL refuses to compare a DATE
		// with '', even on the dead side of an OR.
		$from        = \CalendaristaMarina\Support\DateRange::is_valid_date( $from ) ? $from : '1000-01-01';
		$to          = (string) ( $request['to'] ?? '' );
		$to          = \CalendaristaMarina\Support\DateRange::is_valid_date( $to ) ? $to : '9999-12-31';
		$where_args  = array( $property_id, $property_id, $provisional, $items, $status_eq, $status_eq, $search, $like, $like, $from, $to );

		$per_page = (int) ( $request['per_page'] ?? 25 );
		$page     = (int) ( $request['page'] ?? 1 );
		$offset   = ( $page - 1 ) * $per_page;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i r
				WHERE ( %d = 0 OR r.property_id = %d )
				  AND ( %d = 0 OR ( r.status IN ('pending', 'confirmed') AND EXISTS (SELECT 1 FROM %i ria WHERE ria.reservation_id = r.id AND ria.assignment = 'auto') ) )
				  AND ( %s = '' OR r.status = %s )
				  AND ( %s = '' OR r.ref LIKE %s OR r.meta LIKE %s )
				  AND r.departure > %s
				  AND r.arrival <= %s",
				array_merge( array( $reservations ), $where_args )
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.id, r.ref, r.status, r.arrival, r.departure, r.adults, r.children, r.pets, r.source, r.currency, r.total, r.balance, r.meta, r.created_at, r.vessel_length, r.vessel_beam, r.vessel_draft, r.vessel_type, r.vessel_name, r.vessel_registration,
				(SELECT GROUP_CONCAT(p.code) FROM %i ri INNER JOIN %i p ON p.id = ri.berth_id WHERE ri.reservation_id = r.id) AS berth_codes,
				(SELECT COUNT(*) FROM %i ri WHERE ri.reservation_id = r.id AND ri.assignment = 'auto') AS auto_items
				FROM %i r
				WHERE ( %d = 0 OR r.property_id = %d )
				  AND ( %d = 0 OR ( r.status IN ('pending', 'confirmed') AND EXISTS (SELECT 1 FROM %i ria WHERE ria.reservation_id = r.id AND ria.assignment = 'auto') ) )
				  AND ( %s = '' OR r.status = %s )
				  AND ( %s = '' OR r.ref LIKE %s OR r.meta LIKE %s )
				  AND r.departure > %s
				  AND r.arrival <= %s
				ORDER BY r.arrival DESC, r.id DESC LIMIT %d OFFSET %d",
				array_merge( array( $items, $berths, $items, $reservations ), $where_args, array( $per_page, $offset ) )
			),
			ARRAY_A
		);

		$present = static function ( array $row ): array {
			$meta = json_decode( (string) ( $row['meta'] ?? '' ), true );
			$meta = is_array( $meta ) ? $meta : array();
			return array(
				'id'         => (int) $row['id'],
				'ref'        => (string) $row['ref'],
				'status'     => (string) $row['status'],
				'arrival'    => (string) $row['arrival'],
				'departure'  => (string) $row['departure'],
				'adults'     => (int) $row['adults'],
				'children'   => (int) $row['children'],
				'pets'       => (int) $row['pets'],
				'source'     => (string) $row['source'],
				'currency'   => (string) $row['currency'],
				'total'      => (float) $row['total'],
				'balance'    => (float) $row['balance'],
				'guestName'  => (string) ( $meta['guest_name'] ?? '' ),
				'guestEmail' => (string) ( $meta['guest_email'] ?? '' ),
				'berthCodes' => self::berth_codes( $row['berth_codes'] ?? '' ),
				// Book-by-type stays whose berth staff have not confirmed yet.
				'provisional' => (int) ( $row['auto_items'] ?? 0 ) > 0,
				'createdAt'  => (string) $row['created_at'],
				'vessel'     => Vessel::from_row( $row )->present(),
			) + GuestDetails::present( $meta );
		};

		return new \WP_REST_Response(
			array(
				'items' => array_map( $present, is_array( $rows ) ? $rows : array() ),
				'total' => $total,
				'page'  => $page,
			),
			200
		);
	}

	public function create( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$result = BookingService::create(
				array(
					'property_id' => (int) $request['property_id'],
					'berth_id'    => (int) $request['berth_id'],
					'arrival'     => (string) $request['arrival'],
					'departure'   => (string) $request['departure'],
					'guest_name'  => (string) ( $request['guest_name'] ?? '' ),
					'guest_email' => (string) ( $request['guest_email'] ?? '' ),
					'adults'      => (int) ( $request['adults'] ?? 1 ),
					'children'    => (int) ( $request['children'] ?? 0 ),
					'vessel'      => self::vessel_from( $request ) ?? array(),
					// The harbour office may put a boat on a berth it overhangs.
					'allow_misfit' => (bool) ( $request['allow_misfit'] ?? false ),
					'total'       => (float) ( $request['total'] ?? 0 ),
					'source'      => 'admin',
					'session_key' => sanitize_text_field( (string) ( $request['session_key'] ?? '' ) ),
					'rate_plan_id' => (int) ( $request['rate_plan_id'] ?? 0 ),
					'quote'       => (bool) ( $request['quote'] ?? false ),
					// No money changes hands as the desk books: the whole total is owed.
					'unpaid'      => true,
					'extras'      => is_array( $request['extras'] ?? null ) ? $request['extras'] : array(),
					// The front desk records whatever it has, whatever the
					// public form requires.
					'guest_details' => self::details_from( $request ),
				)
			);
		} catch ( BookingConflictException $e ) {
			return $this->conflict( self::message_of( $e ) );
		} catch ( QuoteException $e ) {
			return new \WP_Error(
				'calendarista_marina_unquotable',
				self::message_of( $e ),
				array(
					'status' => 422,
					'reason' => $e->error_code,
				)
			);
		} catch ( \InvalidArgumentException $e ) {
			return $this->bad_request( self::message_of( $e ) );
		}

		return new \WP_REST_Response( $result, 201 );
	}

	/**
	 * Detail for the edit/refund modals: items with their berth, and the
	 * net-paid figure (paid rows minus refund rows).
	 */
	public function detail( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		$reservation_id = (int) $request['id'];
		$reservations   = Tables::reservations();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $reservations, $reservation_id ), ARRAY_A );
		if ( null === $row ) {
			return $this->bad_request( __( 'Unknown reservation.', 'calendarista-marina-lite' ) );
		}

		$items   = Tables::reservation_items();
		$berths = Tables::berths();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$item_rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ri.id, ri.berth_id, ri.arrival, ri.departure, ri.assignment, p.code FROM %i ri LEFT JOIN %i p ON p.id = ri.berth_id WHERE ri.reservation_id = %d ORDER BY ri.id ASC', $items, $berths, $reservation_id ), ARRAY_A );

		$payments = Tables::payments();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$net_paid = round( (float) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount), 0) FROM %i WHERE reservation_id = %d AND status IN ('paid','refunded')", $payments, $reservation_id ) ), 2 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$gateway = (string) $wpdb->get_var( $wpdb->prepare( "SELECT gateway FROM %i WHERE reservation_id = %d AND status = 'paid' ORDER BY id DESC LIMIT 1", $payments, $reservation_id ) );

		$meta = json_decode( (string) ( $row['meta'] ?? '' ), true );
		$meta = is_array( $meta ) ? $meta : array();

		return new \WP_REST_Response(
			array(
				'id'         => (int) $row['id'],
				'ref'        => (string) $row['ref'],
				'status'     => (string) $row['status'],
				'arrival'    => (string) $row['arrival'],
				'departure'  => (string) $row['departure'],
				'adults'     => (int) $row['adults'],
				'children'   => (int) $row['children'],
				'currency'   => (string) $row['currency'],
				'total'      => (float) $row['total'],
				'balance'    => (float) $row['balance'],
				'guestName'  => (string) ( $meta['guest_name'] ?? '' ),
				'guestEmail' => (string) ( $meta['guest_email'] ?? '' ),
				'vessel'     => Vessel::from_row( $row )->present(),
			) + GuestDetails::present( $meta ) + array(
				'netPaid'    => $net_paid,
				'gateway'    => '' !== $gateway ? $gateway : 'onsite',
				'items'      => array_map(
					static fn( array $item ): array => array(
						'id'        => (int) $item['id'],
						'berthId'   => (int) $item['berth_id'],
						'code'      => (string) ( $item['code'] ?? '' ),
						'arrival'   => (string) $item['arrival'],
						'departure' => (string) $item['departure'],
						'provisional' => 'auto' === (string) ( $item['assignment'] ?? '' ),
					),
					is_array( $item_rows ) ? $item_rows : array()
				),
			),
			200
		);
	}

	/**
	 * The boat fields of a staff request, or null when it sent none (so an
	 * edit that does not mention the boat leaves it alone).
	 *
	 * @return array<string, mixed>|null
	 */
	private static function vessel_from( \WP_REST_Request $request ): ?array {
		$vessel = array();
		foreach ( array( 'length', 'beam', 'draft', 'type', 'name', 'registration' ) as $field ) {
			if ( null !== $request[ 'vessel_' . $field ] ) {
				$vessel[ $field ] = $request[ 'vessel_' . $field ];
			}
		}
		return array() === $vessel ? null : $vessel;
	}

	public function update( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$args = array();
		foreach ( array( 'arrival', 'departure', 'guest_name', 'guest_email' ) as $field ) {
			if ( null !== $request[ $field ] ) {
				$args[ $field ] = (string) $request[ $field ];
			}
		}
		foreach ( array( 'adults', 'children' ) as $field ) {
			if ( null !== $request[ $field ] ) {
				$args[ $field ] = (int) $request[ $field ];
			}
		}
		if ( null !== $request['total'] ) {
			$args['total'] = (float) $request['total'];
		}
		if ( is_array( $request['items'] ) ) {
			$args['items'] = $request['items'];
		}
		$details = self::details_from( $request );
		if ( array() !== $details ) {
			$args['guest_details'] = $details;
		}
		$vessel = self::vessel_from( $request );
		if ( null !== $vessel ) {
			$args['vessel'] = $vessel;
		}
		$args['allow_misfit'] = (bool) ( $request['allow_misfit'] ?? false );

		try {
			FrontDeskService::reschedule( (int) $request['id'], $args );
		} catch ( BookingConflictException $e ) {
			return $this->conflict( self::message_of( $e ) );
		} catch ( \InvalidArgumentException $e ) {
			return $this->bad_request( self::message_of( $e ) );
		}

		return $this->detail( $request );
	}

	public function set_status( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$status = FrontDeskService::set_status( (int) $request['id'], (string) $request['action'] );
		} catch ( \InvalidArgumentException $e ) {
			return $this->bad_request( self::message_of( $e ) );
		}
		return new \WP_REST_Response( array( 'status' => $status ), 200 );
	}

	public function record_payment( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$result = FrontDeskService::record_payment( (int) $request['id'], (float) $request['amount'], (string) ( $request['method'] ?? 'onsite' ) );
		} catch ( \InvalidArgumentException $e ) {
			return $this->bad_request( self::message_of( $e ) );
		}
		return new \WP_REST_Response( $result, 200 );
	}

	public function refund( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$result = FrontDeskService::refund( (int) $request['id'], (float) $request['amount'], (string) ( $request['note'] ?? '' ) );
		} catch ( \InvalidArgumentException $e ) {
			return $this->bad_request( self::message_of( $e ) );
		} catch ( \RuntimeException $e ) {
			return new \WP_Error( 'calendarista_marina_refund_failed', self::message_of( $e ), array( 'status' => 502 ) );
		}
		return new \WP_REST_Response( $result, 200 );
	}

	public function cancel( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			BookingService::cancel( (int) $request['id'], (string) ( $request['reason'] ?? '' ) );
		} catch ( \InvalidArgumentException $e ) {
			return $this->bad_request( self::message_of( $e ) );
		}
		return new \WP_REST_Response( array( 'cancelled' => true ), 200 );
	}

	/**
	 * The guest-detail fields present on a request, keyed by meta key.
	 *
	 * @return array<string, string>
	 */
	private static function details_from( \WP_REST_Request $request ): array {
		$details = array();
		foreach ( GuestDetails::FIELDS as $meta_key ) {
			if ( null !== $request[ $meta_key ] ) {
				$details[ $meta_key ] = (string) $request[ $meta_key ];
			}
		}
		return $details;
	}
}
