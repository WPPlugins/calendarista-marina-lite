<?php
namespace CalendaristaMarina\Rest;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Domain\Booking\BookingConflictException;
use CalendaristaMarina\Domain\Checkout\CheckoutService;
use CalendaristaMarina\Domain\Quote\QuoteException;
use CalendaristaMarina\Platform\AntiSpam;

/**
 * The public checkout surface:
 *   POST /checkout                — book (anti-spam gated)
 */
final class CheckoutController extends BaseController {

	public function register_routes(): void {
		register_rest_route(
			Routes::REST_NAMESPACE,
			'/checkout',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create' ),
				'permission_callback' => array( $this, 'permission_public' ),
				'args'                => array(
					'property_id' => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
					'method'      => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => CheckoutService::known_methods(),
					),
					'items'       => array(
						'type'     => 'array',
						'required' => true,
						'minItems' => 1,
						'maxItems' => 8,
						'items'    => array(
							'type'       => 'object',
							'properties' => array(
								'berth_id'  => array(
									'type'    => 'integer',
									'minimum' => 1,
								),
								'arrival'   => array( 'type' => 'string' ),
								'departure' => array( 'type' => 'string' ),
							),
						),
					),
					'adults'      => array(
						'type'     => 'integer',
						'required' => false,
						'minimum'  => 1,
						'default'  => 2,
					),
					'children'    => array(
						'type'     => 'integer',
						'required' => false,
						'minimum'  => 0,
						'default'  => 0,
					),
					'extras'      => array(
						'type'     => 'array',
						'required' => false,
						'maxItems' => 50,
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
									'maximum' => 99,
								),
								// Which berth of the trip it is for; optional
								// on a one-berth trip.
								'berth_id' => array(
									'type'    => 'integer',
									'minimum' => 1,
								),
							),
						),
					),
					'guest_name'  => array(
						'type'     => 'string',
						'required' => true,
					),
					'guest_email' => array(
						'type'     => 'string',
						'required' => true,
						'format'   => 'email',
					),
					'guest_phone'    => array(
						'type'     => 'string',
						'required' => false,
					),
					'vehicle_reg'    => array(
						'type'     => 'string',
						'required' => false,
					),
					'arrival_time'   => array(
						'type'     => 'string',
						'required' => false,
					),
					'guest_notes'    => array(
						'type'     => 'string',
						'required' => false,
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
					'vessel_type' => array(
						'type'     => 'string',
						'required' => false,
					),
					'vessel_name' => array(
						'type'     => 'string',
						'required' => false,
					),
					'vessel_registration' => array(
						'type'     => 'string',
						'required' => false,
					),
					'terms_accepted' => array(
						'type'     => 'boolean',
						'required' => false,
						'default'  => false,
					),
					'session_key' => array(
						'type'     => 'string',
						'required' => false,
					),
					'formToken'   => array(
						'type'     => 'string',
						'required' => false,
					),
					'website'     => array(
						'type'     => 'string',
						'required' => false,
					),
				),
			)
		);

	}

	public function create( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$gate = AntiSpam::gate( $request );
		if ( true !== $gate ) {
			return $gate;
		}

		try {
			$result = CheckoutService::create(
				array(
					'property_id' => (int) $request['property_id'],
					'method'      => (string) $request['method'],
					'items'       => is_array( $request['items'] ) ? $request['items'] : array(),
					'adults'      => (int) $request['adults'],
					'children'    => (int) $request['children'],
					'extras'      => is_array( $request['extras'] ?? null ) ? $request['extras'] : array(),
					'guest_name'  => sanitize_text_field( (string) $request['guest_name'] ),
					'guest_email' => sanitize_email( (string) $request['guest_email'] ),
					'guest_details'  => array(
						'guest_phone'  => (string) ( $request['guest_phone'] ?? '' ),
						'vehicle_reg'  => (string) ( $request['vehicle_reg'] ?? '' ),
						'arrival_time' => (string) ( $request['arrival_time'] ?? '' ),
						'guest_notes'  => (string) ( $request['guest_notes'] ?? '' ),
					),
					'vessel'         => array(
						'length'       => $request['vessel_length'] ?? null,
						'beam'         => $request['vessel_beam'] ?? null,
						'draft'        => $request['vessel_draft'] ?? null,
						'type'         => (string) ( $request['vessel_type'] ?? '' ),
						'name'         => (string) ( $request['vessel_name'] ?? '' ),
						'registration' => (string) ( $request['vessel_registration'] ?? '' ),
					),
					'terms_accepted' => (bool) $request['terms_accepted'],
					'session_key' => sanitize_text_field( (string) ( $request['session_key'] ?? '' ) ),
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
}
