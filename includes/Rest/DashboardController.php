<?php
namespace CalendaristaMarina\Rest;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Install\Tables;

/**
 * GET /dashboard — everything the dashboard screen shows, in ONE request.
 *
 * An aggregate per-screen endpoint, not per-widget calls: the Classic perf
 * audit measured ~600ms of WP bootstrap per REST request, so a screen that
 * issues five requests spends three seconds booting PHP. One endpoint, a
 * handful of indexed queries.
 */
final class DashboardController extends BaseController {

	public function register_routes(): void {
		register_rest_route(
			Routes::REST_NAMESPACE,
			'/dashboard',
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
				),
			)
		);
	}

	public function index( \WP_REST_Request $request ): \WP_REST_Response {
		global $wpdb;

		$property_id  = (int) ( $request['property_id'] ?? 0 );
		$reservations = Tables::reservations();
		$items        = Tables::reservation_items();
		$berths      = Tables::berths();
		$holds        = Tables::holds();

		// "Today" in the site's calendar, not UTC — arrivals boards are read
		// by humans standing in the timezone the site is configured for.
		$today = current_datetime()->format( 'Y-m-d' );

		// Non-positive ids mean "all properties": clamp so the
		// ( %d = 0 OR … ) filters below match the old "> 0" check.
		$property_id = max( 0, $property_id );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
		$counts = array(
			'berthsActive' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = 'active' AND ( %d = 0 OR property_id = %d )", $berths, $property_id, $property_id ) ),
			'berthsTotal'  => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE 1=1 AND ( %d = 0 OR property_id = %d )', $berths, $property_id, $property_id ) ),
			'arrivals'      => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i r WHERE r.status IN ('pending','confirmed','checked_in','checked_out') AND r.arrival = %s AND ( %d = 0 OR r.property_id = %d )", $reservations, $today, $property_id, $property_id ) ),
			'departures'    => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i r WHERE r.status IN ('pending','confirmed','checked_in','checked_out') AND r.departure = %s AND ( %d = 0 OR r.property_id = %d )", $reservations, $today, $property_id, $property_id ) ),
			'inHouse'       => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i r WHERE r.status IN ('pending','confirmed','checked_in','checked_out') AND r.arrival <= %s AND r.departure > %s AND ( %d = 0 OR r.property_id = %d )", $reservations, $today, $today, $property_id, $property_id ) ),
			'liveHolds'     => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE expires_at > %s AND ( %d = 0 OR property_id = %d )', $holds, gmdate( 'Y-m-d H:i:s' ), $property_id, $property_id ) ),
		);

		// Occupancy tonight: occupied active berths / active berths.
		$occupied = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT ri.berth_id) FROM %i ri INNER JOIN %i r ON r.id = ri.reservation_id WHERE r.status IN ('pending','confirmed','checked_in','checked_out') AND ri.berth_id IS NOT NULL AND ri.arrival <= %s AND ri.departure > %s AND ( %d = 0 OR r.property_id = %d )",
				$items,
				$reservations,
				$today,
				$today,
				$property_id,
				$property_id
			)
		);

		// Today's movement boards, capped: a dashboard is a glance, not a report.
		$arrivals = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.id, r.ref, r.status, r.arrival, r.departure, r.adults, r.children, r.total, r.meta,
			(SELECT GROUP_CONCAT(p.code) FROM %i ri INNER JOIN %i p ON p.id = ri.berth_id WHERE ri.reservation_id = r.id) AS berth_codes
			FROM %i r WHERE r.status IN ('pending','confirmed','checked_in','checked_out') AND r.arrival = %s AND ( %d = 0 OR r.property_id = %d ) ORDER BY r.ref ASC LIMIT 20",
				$items,
				$berths,
				$reservations,
				$today,
				$property_id,
				$property_id
			),
			ARRAY_A
		);
		$departures = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT r.id, r.ref, r.status, r.arrival, r.departure, r.adults, r.children, r.total, r.meta,
			(SELECT GROUP_CONCAT(p.code) FROM %i ri INNER JOIN %i p ON p.id = ri.berth_id WHERE ri.reservation_id = r.id) AS berth_codes
			FROM %i r WHERE r.status IN ('pending','confirmed','checked_in','checked_out') AND r.departure = %s AND ( %d = 0 OR r.property_id = %d ) ORDER BY r.ref ASC LIMIT 20",
				$items,
				$berths,
				$reservations,
				$today,
				$property_id,
				$property_id
			),
			ARRAY_A
		);

		// Occupied berths per night, next 30 days — straight off the
		// berth_nights ledger (the storage-engine truth), gaps filled with 0.
		$berth_nights = Tables::berth_nights();
		$horizon      = gmdate( 'Y-m-d', strtotime( $today . ' +30 days' ) );
		$night_rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT pn.night, COUNT(*) AS occupied FROM %i pn INNER JOIN %i p ON p.id = pn.berth_id WHERE pn.night >= %s AND pn.night < %s AND ( %d = 0 OR p.property_id = %d ) GROUP BY pn.night', $berth_nights, $berths, $today, $horizon, $property_id, $property_id ), ARRAY_A );
		$by_night     = array_column( is_array( $night_rows ) ? $night_rows : array(), 'occupied', 'night' );
		$occupancy    = array();
		for ( $night = $today; $night < $horizon; $night = gmdate( 'Y-m-d', strtotime( $night . ' +1 day' ) ) ) {
			$occupancy[] = array(
				'date'     => $night,
				'occupied' => (int) ( $by_night[ $night ] ?? 0 ),
			);
		}

		// Booked revenue by arrival month, last 6 months including this one.
		$since        = gmdate( 'Y-m-01', strtotime( $today . ' -5 months' ) );
		$revenue_rows = $wpdb->get_results( $wpdb->prepare( "SELECT DATE_FORMAT(r.arrival, '%%Y-%%m') AS month, SUM(r.total) AS total FROM %i r WHERE r.status IN ('confirmed','checked_in','checked_out') AND r.arrival >= %s AND r.arrival <= %s AND ( %d = 0 OR r.property_id = %d ) GROUP BY month ORDER BY month ASC", $reservations, $since, $today, $property_id, $property_id ), ARRAY_A );
		$by_month     = array_column( is_array( $revenue_rows ) ? $revenue_rows : array(), 'total', 'month' );
		$revenue      = array();
		for ( $i = 5; $i >= 0; $i-- ) {
			$month     = gmdate( 'Y-m', strtotime( $today . " -{$i} months" ) );
			$revenue[] = array(
				'month' => $month,
				'total' => round( (float) ( $by_month[ $month ] ?? 0 ), 2 ),
			);
		}
		// phpcs:enable

		return new \WP_REST_Response(
			array(
				'today'          => $today,
				'counts'         => $counts,
				'occupiedTonight' => $occupied,
				'occupancySeries' => $occupancy,
				'revenueSeries'  => $revenue,
				'arrivalsToday'  => array_map( array( $this, 'present_row' ), is_array( $arrivals ) ? $arrivals : array() ),
				'departuresToday' => array_map( array( $this, 'present_row' ), is_array( $departures ) ? $departures : array() ),
			),
			200
		);
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private function present_row( array $row ): array {
		$meta = json_decode( (string) ( $row['meta'] ?? '' ), true );
		return array(
			'id'         => (int) $row['id'],
			'ref'        => (string) $row['ref'],
			'status'     => (string) $row['status'],
			'arrival'    => (string) $row['arrival'],
			'departure'  => (string) $row['departure'],
			'guestName'  => is_array( $meta ) ? (string) ( $meta['guest_name'] ?? '' ) : '',
			'party'      => (int) $row['adults'] + (int) $row['children'],
			'berthCodes' => self::berth_codes( $row['berth_codes'] ?? '' ),
			'total'      => (float) $row['total'],
		);
	}
}
