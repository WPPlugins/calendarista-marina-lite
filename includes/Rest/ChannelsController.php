<?php
namespace CalendaristaMarina\Rest;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Domain\Ical\ChannelService;
use CalendaristaMarina\Install\Tables;

/**
 * iCal channels: the admin surface for subscriptions and published URLs, and
 * the one public route that serves a feed.
 *
 * The public route is the odd one out in this namespace, in two ways. It
 * authenticates with a token in the query string rather than a nonce or a
 * bearer, because the client is an OTA's crawler that will never hold a
 * WordPress session. And it returns text/calendar rather than JSON, which
 * the REST server does not do on its own — see serve_raw().
 */
final class ChannelsController extends BaseController {

	public function register_routes(): void {
		register_rest_route(
			Routes::REST_NAMESPACE,
			'/channels',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'index' ),
				'permission_callback' => array( $this, 'permission_admin' ),
				'args'                => array(
					'property_id' => array(
						'type'     => 'integer',
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/channels/feeds',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create' ),
				'permission_callback' => array( $this, 'permission_admin' ),
			)
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/channels/feeds/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'permission_admin' ),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'destroy' ),
					'permission_callback' => array( $this, 'permission_admin' ),
				),
			)
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/channels/feeds/(?P<id>\d+)/sync',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'sync_one' ),
				'permission_callback' => array( $this, 'permission_admin' ),
			)
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/channels/sync',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'sync_all' ),
				'permission_callback' => array( $this, 'permission_admin' ),
			)
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/channels/rotate',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'rotate' ),
				'permission_callback' => array( $this, 'permission_admin' ),
			)
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/ical/(?P<berth>\d+)\.ics',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'feed' ),
				'permission_callback' => array( $this, 'permission_public' ),
			)
		);
	}

	/**
	 * Everything the Channels screen needs: the berths with their published
	 * URLs, and the subscriptions. One request, because the screen is a table
	 * of berths and a table of feeds and it should not have to assemble that
	 * from two round trips.
	 */
	public function index( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		$property_id = (int) $request['property_id'];
		$berths     = Tables::berths();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT id, code, status FROM %i WHERE property_id = %d ORDER BY code ASC', $berths, $property_id ),
			ARRAY_A
		);

		$exports = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$exports[] = array(
				'berthId'   => (int) $row['id'],
				'berthCode' => (string) $row['code'],
				'status'    => (string) $row['status'],
				'url'       => ChannelService::export_url( (int) $row['id'] ),
			);
		}

		return new \WP_REST_Response(
			array(
				'exports' => $exports,
				'feeds'   => ChannelService::feeds( $property_id ),
			)
		);
	}

	public function create( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$result = ChannelService::create_feed( (array) $request->get_json_params() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return new \WP_REST_Response( $result, 201 );
	}

	public function update( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$result = ChannelService::update_feed( (int) $request['id'], (array) $request->get_json_params() );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return new \WP_REST_Response( $result );
	}

	public function destroy( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		ChannelService::delete_feed( (int) $request['id'] );
		return new \WP_REST_Response( array( 'deleted' => true ) );
	}

	public function sync_one( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id = (int) $request['id'];
		ChannelService::sync_feed( $id );

		$feed = ChannelService::feed( $id );
		if ( null === $feed ) {
			return new \WP_Error( 'calendarista_marina_not_found', __( 'That subscription no longer exists.', 'calendarista-marina-lite' ), array( 'status' => 404 ) );
		}
		// The feed row carries its own outcome, so a failed poll comes back
		// as a 200 with lastStatus 'error' rather than an HTTP error: the
		// request to US succeeded, it is the remote calendar that did not.
		return new \WP_REST_Response( $feed );
	}

	public function sync_all( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$property_id = (int) ( $request->get_json_params()['propertyId'] ?? 0 );
		if ( $property_id < 1 ) {
			return $this->bad_request( __( 'A property is required.', 'calendarista-marina-lite' ) );
		}

		$result          = ChannelService::sync_property( $property_id );
		$result['feeds'] = ChannelService::feeds( $property_id );
		return new \WP_REST_Response( $result );
	}

	/**
	 * Mint a new secret, invalidating every URL already published.
	 *
	 * The refreshed list comes back in the same response, because the very
	 * next thing the operator must do is copy the new URLs into every OTA
	 * back-office — every subscription they hold is broken until they do.
	 */
	public function rotate( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$property_id = (int) ( $request->get_json_params()['propertyId'] ?? 0 );
		ChannelService::rotate_secret();

		if ( $property_id < 1 ) {
			return new \WP_REST_Response( array( 'rotated' => true ) );
		}

		$refreshed = new \WP_REST_Request( 'GET' );
		$refreshed->set_param( 'property_id', $property_id );
		return $this->index( $refreshed );
	}

	/**
	 * The published feed for one berth.
	 *
	 * A wrong or missing token is a flat 404, not a 403: an enumeration
	 * attempt should not learn which berth ids exist.
	 */
	public function feed( \WP_REST_Request $request ) {
		$berth_id = (int) $request['berth'];
		$token    = (string) $request->get_param( 'token' );

		if ( ! ChannelService::token_is_valid( $berth_id, $token ) ) {
			return new \WP_Error( 'calendarista_marina_not_found', __( 'Not found.', 'calendarista-marina-lite' ), array( 'status' => 404 ) );
		}

		return self::serve_raw(
			ChannelService::build_feed( $berth_id ),
			'berth-' . $berth_id . '.ics'
		);
	}

	/**
	 * Send a body the REST server would otherwise JSON-encode.
	 *
	 * rest_pre_serve_request is the documented way to take over serving:
	 * returning true tells the server the response has already been written.
	 * The alternative — echo and exit inside the callback — skips the
	 * server's shutdown entirely and is much harder to reason about.
	 */
	private static function serve_raw( string $body, string $filename ): \WP_REST_Response {
		add_filter(
			'rest_pre_serve_request',
			static function ( $served ) use ( $body, $filename ) {
				if ( ! headers_sent() ) {
					header( 'Content-Type: text/calendar; charset=utf-8' );
					header( 'Content-Disposition: inline; filename="' . $filename . '"' );
					header( 'Content-Length: ' . strlen( $body ) );
					// A subscriber polls hourly; a cached feed is a stale
					// feed, and a stale feed is a double booking.
					header( 'Cache-Control: no-store, max-age=0' );
					header( 'X-Robots-Tag: noindex, nofollow' );
				}
				echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- text/calendar, not HTML.
				return true;
			},
			10,
			1
		);

		return new \WP_REST_Response( null, 200 );
	}
}
