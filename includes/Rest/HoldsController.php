<?php
namespace CalendaristaMarina\Rest;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Domain\Vessel\BerthFit;
use CalendaristaMarina\Domain\Booking\BookingConflictException;
use CalendaristaMarina\Domain\Booking\HoldService;
use CalendaristaMarina\Domain\Booking\BerthAssigner;
use CalendaristaMarina\Support\DateRange;

/**
 * POST /holds — take a TTL'd checkout hold on a berth, or (berth_type_id)
 *              on any free berth of a book-by-type type; the response
 *              then says which berth was provisionally assigned.
 * GET /holds/session — what a checkout session still holds (trip recovery).
 * DELETE /holds/session — release everything a checkout session holds.
 */
final class HoldsController extends BaseController {

	public function register_routes(): void {
		register_rest_route(
			Routes::REST_NAMESPACE,
			'/holds',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create' ),
				'permission_callback' => array( $this, 'permission_public' ),
				'args'                => array_merge(
					$this->range_args(),
					array(
						'property_id' => array(
							'type'     => 'integer',
							'required' => true,
							'minimum'  => 1,
						),
						// One of the two: a berth, or a berth type (book-by-type,
						// where berth_id — if also sent — is the guest's preference).
						'berth_id'      => array(
							'type'     => 'integer',
							'required' => false,
							'minimum'  => 1,
						),
						'berth_type_id' => array(
							'type'     => 'integer',
							'required' => false,
							'minimum'  => 1,
						),
						'vessel_length' => array(
							'type'     => 'number',
							'required' => false,
							'minimum'  => 0,
						),
						'vessel_beam' => array(
							'type'     => 'number',
							'required' => false,
							'minimum'  => 0,
						),
						'vessel_draft' => array(
							'type'     => 'number',
							'required' => false,
							'minimum'  => 0,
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
			'/holds/session',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'read_session' ),
					'permission_callback' => array( $this, 'permission_public' ),
					'args'                => array(
						'session_key' => array(
							'type'     => 'string',
							'required' => true,
						),
						'property_id' => array(
							'type'     => 'integer',
							'required' => false,
							'minimum'  => 1,
						),
					),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'release_session' ),
					'permission_callback' => array( $this, 'permission_public' ),
					'args'                => array(
						'session_key' => array(
							'type'     => 'string',
							'required' => true,
						),
					),
				),
			)
		);
	}

	public function create( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$range   = DateRange::create( (string) $request['arrival'], (string) $request['departure'] );
			$session = sanitize_text_field( (string) ( $request['session_key'] ?? '' ) );
			$type_id = (int) ( $request['berth_type_id'] ?? 0 );
			$vessel  = self::vessel_of( $request );
			if ( $type_id > 0 ) {
				if ( BerthAssigner::MODE_TYPE !== BerthAssigner::type_mode( $type_id ) ) {
					return $this->bad_request( __( 'Guests book a specific berth of this type.', 'calendarista-marina-lite' ) );
				}
				$hold = HoldService::acquire_for_type( (int) $request['property_id'], $type_id, $range, $session, (int) ( $request['berth_id'] ?? 0 ), $vessel );
			} elseif ( (int) ( $request['berth_id'] ?? 0 ) > 0 ) {
				BerthFit::assert( (int) $request['berth_id'], $vessel );
				$hold = HoldService::acquire( (int) $request['property_id'], (int) $request['berth_id'], $range, $session );
			} else {
				return $this->bad_request( __( 'Choose a berth or a berth type.', 'calendarista-marina-lite' ) );
			}
		} catch ( BookingConflictException $e ) {
			return $this->conflict( self::message_of( $e ) );
		} catch ( \InvalidArgumentException $e ) {
			return $this->bad_request( self::message_of( $e ) );
		}

		return new \WP_REST_Response( $hold, 201 );
	}

	/**
	 * Trip recovery. The session key is an unguessable per-browser secret,
	 * and the answer is only ever berth ids and dates the caller already
	 * chose — no guest, no reservation, nothing another visitor could learn
	 * that the map does not already show them.
	 */
	public function read_session( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'holds' => HoldService::session_holds(
					sanitize_text_field( (string) $request['session_key'] ),
					(int) ( $request['property_id'] ?? 0 )
				),
			),
			200
		);
	}

	public function release_session( \WP_REST_Request $request ): \WP_REST_Response {
		HoldService::release_session( sanitize_text_field( (string) $request['session_key'] ) );
		return new \WP_REST_Response( array( 'released' => true ), 200 );
	}
}
