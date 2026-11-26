<?php
namespace CalendaristaMarina\Rest;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Domain\Availability\AvailabilityService;
use CalendaristaMarina\Domain\Booking\HoldService;
use CalendaristaMarina\Support\DateRange;

/**
 * GET /availability — the marina-map payload.
 *
 * One request per filter change returning {berth_id: state}; the client
 * colours shapes. Never one request per berth (brief, Appendix B).
 */
final class AvailabilityController extends BaseController {

	public function register_routes(): void {
		register_rest_route(
			Routes::REST_NAMESPACE,
			'/availability',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_state_map' ),
				'permission_callback' => array( $this, 'permission_public' ),
				'args'                => array_merge(
					$this->range_args(),
					array(
						'property_id' => array(
							'type'     => 'integer',
							'required' => true,
							'minimum'  => 1,
						),
						'vessel_length'  => array(
							'type'     => 'number',
							'required' => false,
							'minimum'  => 0,
						),
						'vessel_beam'    => array(
							'type'     => 'number',
							'required' => false,
							'minimum'  => 0,
						),
						'vessel_draft'   => array(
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
	}

	public function get_state_map( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$range = DateRange::create( (string) $request['arrival'], (string) $request['departure'] );
		} catch ( \InvalidArgumentException $e ) {
			return $this->bad_request( self::message_of( $e ) );
		}

		// Expired holds are excluded by predicate regardless; this keeps the
		// table small even when WP-Cron is dead.
		HoldService::maybe_purge_expired();

		$vessel      = self::vessel_of( $request );
		$session_key = sanitize_text_field( (string) ( $request['session_key'] ?? '' ) );

		$map = AvailabilityService::state_map( (int) $request['property_id'], $range, $vessel, $session_key );

		return new \WP_REST_Response(
			array(
				'arrival'   => $range->arrival,
				'departure' => $range->departure,
				'nights'    => $range->nights(),
				'berths'   => empty( $map ) ? new \stdClass() : $map,
			),
			200
		);
	}
}
