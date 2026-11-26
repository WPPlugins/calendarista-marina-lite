<?php
namespace CalendaristaMarina\Rest;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Domain\Availability\Closures;

/**
 * The admin's Closed days screen: days a marina, or some of its berths, is
 * not for sale.
 *
 *   GET    /closures?property_id=N   upcoming closures that close something in that marina
 *   POST   /closures                 { propertyId, dateFrom, dateTo, berthIds: [..] | "all", note }
 *   DELETE /closures/{id}
 *
 * A thin layer over Domain\Availability\Closures, which owns the validation,
 * the write and the affected-bookings count — so a closure made here and
 * one made anywhere else are the same thing, checked the same way. "all"
 * here means every berth of THIS marina, including berths added later.
 *
 * Channel blocks (nights another site has sold) are not listed: they are
 * not the operator's to change here, and the Channels screen already shows
 * them per calendar. Same access rule as the other operational screens
 * (Reservations, Channels): the plugin's access capability.
 */
final class ClosuresController extends BaseController {

	public function register_routes(): void {
		register_rest_route(
			Routes::REST_NAMESPACE,
			'/closures',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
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
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'permission_admin' ),
				),
			)
		);
		register_rest_route(
			Routes::REST_NAMESPACE,
			'/closures/(?P<id>\d+)',
			array(
				'methods'             => \WP_REST_Server::DELETABLE,
				'callback'            => array( $this, 'destroy' ),
				'permission_callback' => array( $this, 'permission_admin' ),
			)
		);
	}

	/** Closures still to come or in progress (their last day is today or later). */
	public function index( \WP_REST_Request $request ): \WP_REST_Response {
		$rows = Closures::rows( wp_date( 'Y-m-d' ), '', (int) $request['property_id'] );
		return new \WP_REST_Response( array_map( array( self::class, 'present' ), $rows ), 200 );
	}

	public function create( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$property_id = (int) ( $request['propertyId'] ?? 0 );
		$raw         = $request['berthIds'];

		try {
			if ( 'all' === $raw ) {
				$targets = Closures::whole_marina( $property_id );
			} else {
				$ids = Closures::parse_berth_ids( $raw );
				if ( null === $ids ) {
					return $this->bad_request( __( 'Choose at least one berth, or all of them.', 'calendarista-marina-lite' ) );
				}
				Closures::whole_marina( $property_id ); // The marina must exist.
				$targets = Closures::berths( $ids, $property_id );
			}

			$note    = $request['note'] ?? '';
			$created = Closures::create(
				$targets,
				is_string( $request['dateFrom'] ) ? $request['dateFrom'] : '',
				is_string( $request['dateTo'] ) ? $request['dateTo'] : '',
				is_string( $note ) ? $note : '',
				get_current_user_id()
			);
		} catch ( \InvalidArgumentException $e ) {
			return $this->bad_request( self::message_of( $e ) );
		} catch ( \RuntimeException $e ) {
			return new \WP_Error( 'calendarista_marina_save_failed', __( 'The closure could not be saved. Please try again.', 'calendarista-marina-lite' ), array( 'status' => 500 ) );
		}

		return new \WP_REST_Response(
			array(
				'closures'         => array_map( array( self::class, 'present' ), Closures::rows( '0000-01-01', '', 0, $created['ids'] ) ),
				'affectedBookings' => $created['affected'],
			),
			201
		);
	}

	public function destroy( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$deleted = Closures::delete( (int) $request['id'] );
		} catch ( \RuntimeException $e ) {
			return new \WP_Error( 'calendarista_marina_save_failed', __( 'The closure could not be removed. Please try again.', 'calendarista-marina-lite' ), array( 'status' => 500 ) );
		}
		if ( ! $deleted ) {
			return new \WP_Error( 'calendarista_marina_not_found', __( 'That closure no longer exists.', 'calendarista-marina-lite' ), array( 'status' => 404 ) );
		}
		return new \WP_REST_Response( array( 'deleted' => true ), 200 );
	}

	/**
	 * A stored closure as the screen shows it: whole days, what it covers,
	 * who added it and when (site time).
	 *
	 * @param array<string, mixed> $row From Closures::rows().
	 * @return array<string, mixed>
	 */
	public static function present( array $row ): array {
		list( $date_from, $date_to ) = Closures::days_for_nights( (string) $row['arrival'], (string) $row['departure'] );

		if ( null !== $row['berth_id'] ) {
			$scope = 'berth';
		} elseif ( null !== $row['property_id'] ) {
			$scope = 'marina';
		} else {
			$scope = 'site';
		}

		$user = (int) $row['created_by'] > 0 ? get_userdata( (int) $row['created_by'] ) : false;

		return array(
			'id'           => (int) $row['id'],
			'dateFrom'     => $date_from,
			'dateTo'       => $date_to,
			'scope'        => $scope,
			'berthId'      => null !== $row['berth_id'] ? (int) $row['berth_id'] : null,
			'berthCode'    => (string) ( $row['code'] ?? '' ),
			'propertyName' => (string) ( $row['property_name'] ?? '' ),
			'note'         => (string) $row['note'],
			'createdBy'    => $user ? (string) $user->display_name : '',
			'createdAt'    => '' !== (string) $row['created_at'] ? get_date_from_gmt( (string) $row['created_at'], 'Y-m-d H:i' ) : '',
		);
	}
}
