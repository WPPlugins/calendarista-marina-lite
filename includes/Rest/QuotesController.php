<?php
namespace CalendaristaMarina\Rest;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Domain\Quote\QuoteException;
use CalendaristaMarina\Domain\Quote\QuoteService;

/**
 * POST /quotes — price a prospective stay.
 *
 * Public and side-effect free: the booking wizard calls this on every
 * dates/party/extras change to render the live cost summary, so it must not
 * require auth and must not write. POST rather than GET only because the
 * extras payload is structured; idempotent by construction.
 *
 * A QuoteException surfaces as 422 with its stable machine code in
 * `data.reason` (min_stay, arrival_day, no_rate, over_occupancy,
 * extra_stock, no_rate_plan…) so the SPA can show a translated, specific
 * message instead of parsing operator-facing English.
 */
final class QuotesController extends BaseController {

	public function register_routes(): void {
		register_rest_route(
			Routes::REST_NAMESPACE,
			'/quotes',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create' ),
				'permission_callback' => array( $this, 'permission_public' ),
				'args'                => array_merge(
					$this->range_args(),
					array(
						'property_id'   => array(
							'type'     => 'integer',
							'required' => true,
							'minimum'  => 1,
						),
						'berth_type_id' => array(
							'type'     => 'integer',
							'required' => false,
							'minimum'  => 1,
						),
						'rate_plan_id'  => array(
							'type'     => 'integer',
							'required' => false,
							'minimum'  => 1,
						),
						'berth_id'      => array(
							'type'     => 'integer',
							'required' => false,
							'minimum'  => 1,
						),
						'vessel_length' => array(
							'type'     => 'number',
							'required' => false,
							'minimum'  => 0,
						),
						'vessel_type'   => array(
							'type'     => 'string',
							'required' => false,
						),
						'adults'        => array(
							'type'     => 'integer',
							'required' => false,
							'minimum'  => 1,
							'default'  => 1,
						),
						'children'      => array(
							'type'     => 'integer',
							'required' => false,
							'minimum'  => 0,
							'default'  => 0,
						),
						'extras'        => array(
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
					)
				),
			)
		);
	}

	public function create( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$quote = QuoteService::quote(
				array(
					'property_id'   => (int) $request['property_id'],
					'arrival'       => (string) $request['arrival'],
					'departure'     => (string) $request['departure'],
					'rate_plan_id'  => (int) ( $request['rate_plan_id'] ?? 0 ),
					'berth_type_id' => (int) ( $request['berth_type_id'] ?? 0 ),
					'adults'        => (int) ( $request['adults'] ?? 1 ),
					'children'      => (int) ( $request['children'] ?? 0 ),
					'extras'        => is_array( $request['extras'] ?? null ) ? $request['extras'] : array(),
					'vessel'        => self::vessel_of( $request ),
					'berth_id'      => (int) ( $request['berth_id'] ?? 0 ),
				)
			);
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

		return new \WP_REST_Response( $quote, 200 );
	}
}
