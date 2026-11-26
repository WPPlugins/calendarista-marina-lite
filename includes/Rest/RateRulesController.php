<?php
namespace CalendaristaMarina\Rest;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Domain\Quote\QuoteCalculator;
use CalendaristaMarina\Install\Tables;
use CalendaristaMarina\Support\DateRange;

/**
 * Rate rules (per-night seasonal prices) and LOS tiers, nested under their
 * rate plan. Split from RatePlansController along the resource seam so
 * neither file drifts toward the god-class both older products grew.
 *
 * Weekday masks travel the API as ISO weekday number lists (1=Mon…7=Sun) and
 * are packed to bitmasks here, mirroring how BerthsController handles
 * hookups: the SPA never learns the bit layout.
 */
final class RateRulesController extends BaseController {

	public function register_routes(): void {
		register_rest_route(
			Routes::REST_NAMESPACE,
			'/rate-plans/(?P<plan_id>\d+)/rules',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index_rules' ),
					'permission_callback' => array( $this, 'permission_admin' ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_rule' ),
					'permission_callback' => array( $this, 'permission_admin' ),
					'args'                => $this->rule_args(),
				),
			)
		);
		register_rest_route(
			Routes::REST_NAMESPACE,
			'/rate-plans/(?P<plan_id>\d+)/rules/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'update_rule' ),
					'permission_callback' => array( $this, 'permission_admin' ),
					'args'                => $this->rule_args(),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_rule' ),
					'permission_callback' => array( $this, 'permission_admin' ),
				),
			)
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/rate-plans/(?P<plan_id>\d+)/los-tiers',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index_tiers' ),
					'permission_callback' => array( $this, 'permission_admin' ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_tier' ),
					'permission_callback' => array( $this, 'permission_admin' ),
					'args'                => $this->tier_args(),
				),
			)
		);
		register_rest_route(
			Routes::REST_NAMESPACE,
			'/rate-plans/(?P<plan_id>\d+)/los-tiers/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'update_tier' ),
					'permission_callback' => array( $this, 'permission_admin' ),
					'args'                => $this->tier_args(),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_tier' ),
					'permission_callback' => array( $this, 'permission_admin' ),
				),
			)
		);
	}

	// ── Rules ────────────────────────────────────────────────────────────

	public function index_rules( \WP_REST_Request $request ): \WP_REST_Response {
		global $wpdb;

		$table = Tables::rate_rules();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, date_from, date_to, dow_mask, arrival_dow_mask, min_stay, max_stay, price, extra_adult, extra_child, priority, length_from, length_to FROM %i WHERE rate_plan_id = %d ORDER BY priority DESC, date_from ASC', $table, (int) $request['plan_id'] ), ARRAY_A );

		return new \WP_REST_Response(
			array_map(
				static fn( array $row ): array => array(
					'id'             => (int) $row['id'],
					'dateFrom'       => (string) $row['date_from'],
					'dateTo'         => (string) $row['date_to'],
					'days'           => self::mask_to_days( (int) $row['dow_mask'] ),
					'arrivalDays'    => self::mask_to_days( (int) $row['arrival_dow_mask'] ),
					'minStay'        => null === $row['min_stay'] ? null : (int) $row['min_stay'],
					'maxStay'        => null === $row['max_stay'] ? null : (int) $row['max_stay'],
					'price'          => (float) $row['price'],
					'extraAdult'     => (float) $row['extra_adult'],
					'extraChild'     => (float) $row['extra_child'],
					'priority'       => (int) $row['priority'],
					'lengthFrom'     => null === $row['length_from'] ? null : (float) $row['length_from'],
					'lengthTo'       => null === $row['length_to'] ? null : (float) $row['length_to'],
				),
				is_array( $rows ) ? $rows : array()
			),
			200
		);
	}

	public function create_rule( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		$plan_id = $this->plan_id( $request );
		if ( is_wp_error( $plan_id ) ) {
			return $plan_id;
		}
		$data = $this->sanitize_rule( $request );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$data['rate_plan_id'] = $plan_id;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		if ( false === $wpdb->insert( Tables::rate_rules(), $data ) ) {
			return $this->bad_request( __( 'Could not save the rate rule.', 'calendarista-marina-lite' ) );
		}
		return new \WP_REST_Response( array( 'id' => (int) $wpdb->insert_id ), 201 );
	}

	public function update_rule( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		$plan_id = $this->plan_id( $request );
		if ( is_wp_error( $plan_id ) ) {
			return $plan_id;
		}
		$data = $this->sanitize_rule( $request );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( ! self::row_exists( Tables::rate_rules(), (int) $request['id'], 'rate_plan_id', $plan_id ) ) {
			return $this->missing( __( 'That rule does not exist in this rate plan.', 'calendarista-marina-lite' ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		if ( false === $wpdb->update(
			Tables::rate_rules(),
			$data,
			array(
				'id'           => (int) $request['id'],
				'rate_plan_id' => $plan_id,
			)
		) ) {
			return $this->bad_request( __( 'Could not save the rate rule.', 'calendarista-marina-lite' ) );
		}
		return new \WP_REST_Response( array( 'updated' => true ), 200 );
	}

	public function delete_rule( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		if ( ! self::row_exists( Tables::rate_rules(), (int) $request['id'], 'rate_plan_id', (int) $request['plan_id'] ) ) {
			return $this->missing( __( 'That rule does not exist in this rate plan.', 'calendarista-marina-lite' ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->delete(
			Tables::rate_rules(),
			array(
				'id'           => (int) $request['id'],
				'rate_plan_id' => (int) $request['plan_id'],
			),
			array( '%d', '%d' )
		);
		return new \WP_REST_Response( array( 'deleted' => true ), 200 );
	}

	// ── LOS tiers ────────────────────────────────────────────────────────

	public function index_tiers( \WP_REST_Request $request ): \WP_REST_Response {
		global $wpdb;

		$table = Tables::los_tiers();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, min_nights, mode, amount FROM %i WHERE rate_plan_id = %d ORDER BY min_nights ASC', $table, (int) $request['plan_id'] ), ARRAY_A );

		return new \WP_REST_Response(
			array_map(
				static fn( array $row ): array => array(
					'id'        => (int) $row['id'],
					'minNights' => (int) $row['min_nights'],
					'mode'      => (string) $row['mode'],
					'amount'    => (float) $row['amount'],
				),
				is_array( $rows ) ? $rows : array()
			),
			200
		);
	}

	public function create_tier( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		$plan_id = $this->plan_id( $request );
		if ( is_wp_error( $plan_id ) ) {
			return $plan_id;
		}
		$data                 = $this->sanitize_tier( $request );
		$data['rate_plan_id'] = $plan_id;
		$now                  = gmdate( 'Y-m-d H:i:s' );
		$data['created_at']   = $now;
		$data['updated_at']   = $now;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		if ( false === $wpdb->insert( Tables::los_tiers(), $data ) ) {
			return $this->bad_request( __( 'Could not save the tier.', 'calendarista-marina-lite' ) );
		}
		return new \WP_REST_Response( array( 'id' => (int) $wpdb->insert_id ), 201 );
	}

	public function update_tier( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		$plan_id = $this->plan_id( $request );
		if ( is_wp_error( $plan_id ) ) {
			return $plan_id;
		}
		if ( ! self::row_exists( Tables::los_tiers(), (int) $request['id'], 'rate_plan_id', $plan_id ) ) {
			return $this->missing( __( 'That tier does not exist in this rate plan.', 'calendarista-marina-lite' ) );
		}
		$data               = $this->sanitize_tier( $request );
		$data['updated_at'] = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		if ( false === $wpdb->update(
			Tables::los_tiers(),
			$data,
			array(
				'id'           => (int) $request['id'],
				'rate_plan_id' => $plan_id,
			)
		) ) {
			return $this->bad_request( __( 'Could not save the tier.', 'calendarista-marina-lite' ) );
		}
		return new \WP_REST_Response( array( 'updated' => true ), 200 );
	}

	public function delete_tier( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		if ( ! self::row_exists( Tables::los_tiers(), (int) $request['id'], 'rate_plan_id', (int) $request['plan_id'] ) ) {
			return $this->missing( __( 'That tier does not exist in this rate plan.', 'calendarista-marina-lite' ) );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->delete(
			Tables::los_tiers(),
			array(
				'id'           => (int) $request['id'],
				'rate_plan_id' => (int) $request['plan_id'],
			),
			array( '%d', '%d' )
		);
		return new \WP_REST_Response( array( 'deleted' => true ), 200 );
	}

	// ── Shared ───────────────────────────────────────────────────────────

	/**
	 * @return int|\WP_Error
	 */
	private function plan_id( \WP_REST_Request $request ): int|\WP_Error {
		global $wpdb;

		$plan_id = (int) $request['plan_id'];
		$table   = Tables::rate_plans();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		if ( null === $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d', $table, $plan_id ) ) ) {
			return $this->bad_request( __( 'Unknown rate plan.', 'calendarista-marina-lite' ) );
		}
		return $plan_id;
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function rule_args(): array {
		$day_list = array(
			'type'     => 'array',
			'required' => false,
			'items'    => array(
				'type'    => 'integer',
				'minimum' => 1,
				'maximum' => 7,
			),
		);
		return array(
			'dateFrom'    => array(
				'type'     => 'string',
				'required' => true,
			),
			'dateTo'      => array(
				'type'     => 'string',
				'required' => true,
			),
			'days'        => $day_list,
			'arrivalDays' => $day_list,
			'minStay'     => array(
				'type'     => array( 'integer', 'null' ),
				'required' => false,
			),
			'maxStay'     => array(
				'type'     => array( 'integer', 'null' ),
				'required' => false,
			),
			'price'       => array(
				'type'     => 'number',
				'required' => true,
				'minimum'  => 0,
			),
			'extraAdult'  => array(
				'type'     => 'number',
				'required' => false,
				'minimum'  => 0,
			),
			'extraChild'  => array(
				'type'     => 'number',
				'required' => false,
				'minimum'  => 0,
			),
			'priority'    => array(
				'type'     => 'integer',
				'required' => false,
			),
			'lengthFrom'   => array(
				'type'     => array( 'number', 'null' ),
				'required' => false,
			),
			'lengthTo'     => array(
				'type'     => array( 'number', 'null' ),
				'required' => false,
			),
		);
	}

	/**
	 * @return array<string, mixed>|\WP_Error
	 */
	private function sanitize_rule( \WP_REST_Request $request ): array|\WP_Error {
		$from = (string) ( $request['dateFrom'] ?? '' );
		$to   = (string) ( $request['dateTo'] ?? '' );
		if ( ! DateRange::is_valid_date( $from ) || ! DateRange::is_valid_date( $to ) || $from > $to ) {
			return $this->bad_request( __( 'The rule needs a valid date window.', 'calendarista-marina-lite' ) );
		}

		$min = null !== ( $request['minStay'] ?? null ) ? max( 0, (int) $request['minStay'] ) : null;
		$max = null !== ( $request['maxStay'] ?? null ) ? max( 0, (int) $request['maxStay'] ) : null;
		if ( null !== $min && null !== $max && $max > 0 && $min > $max ) {
			return $this->bad_request( __( 'Minimum stay cannot exceed maximum stay.', 'calendarista-marina-lite' ) );
		}

		// A length band, in metres: over lengthFrom, up to and including lengthTo.
		$length_from = (float) ( $request['lengthFrom'] ?? 0 ) > 0 ? round( (float) $request['lengthFrom'], 2 ) : null;
		$length_to   = (float) ( $request['lengthTo'] ?? 0 ) > 0 ? round( (float) $request['lengthTo'], 2 ) : null;
		if ( null !== $length_from && null !== $length_to && $length_from >= $length_to ) {
			return $this->bad_request( __( 'A length band must end above where it starts.', 'calendarista-marina-lite' ) );
		}

		return array(
			'date_from'        => $from,
			'date_to'          => $to,
			'dow_mask'         => self::days_to_mask( $request['days'] ?? null ),
			'arrival_dow_mask' => self::days_to_mask( $request['arrivalDays'] ?? null ),
			'min_stay'         => 0 === $min ? null : $min,
			'max_stay'         => 0 === $max ? null : $max,
			'price'            => round( max( 0.0, (float) ( $request['price'] ?? 0 ) ), 2 ),
			'extra_adult'      => round( max( 0.0, (float) ( $request['extraAdult'] ?? 0 ) ), 2 ),
			'extra_child'      => round( max( 0.0, (float) ( $request['extraChild'] ?? 0 ) ), 2 ),
			'priority'         => (int) ( $request['priority'] ?? 0 ),
			'length_from'      => $length_from,
			'length_to'        => $length_to,
		);
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function tier_args(): array {
		return array(
			'minNights' => array(
				'type'     => 'integer',
				'required' => true,
				'minimum'  => 1,
			),
			'mode'      => array(
				'type'     => 'string',
				'required' => true,
				'enum'     => array( QuoteCalculator::LOS_PERCENT_DISCOUNT, QuoteCalculator::LOS_FLAT_DISCOUNT, QuoteCalculator::LOS_NIGHTLY_OVERRIDE ),
			),
			'amount'    => array(
				'type'     => 'number',
				'required' => true,
				'minimum'  => 0,
			),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function sanitize_tier( \WP_REST_Request $request ): array {
		return array(
			'min_nights' => max( 1, (int) ( $request['minNights'] ?? 1 ) ),
			'mode'       => (string) $request['mode'],
			'amount'     => round( max( 0.0, (float) ( $request['amount'] ?? 0 ) ), 2 ),
		);
	}

	/**
	 * @param mixed $days
	 */
	private static function days_to_mask( $days ): int {
		if ( ! is_array( $days ) || array() === $days ) {
			return 127;
		}
		$mask = 0;
		foreach ( $days as $day ) {
			$day = (int) $day;
			if ( $day >= 1 && $day <= 7 ) {
				$mask |= 1 << ( $day - 1 );
			}
		}
		return 0 === $mask ? 127 : $mask;
	}

	/**
	 * @return array<int, int>
	 */
	private static function mask_to_days( int $mask ): array {
		$days = array();
		for ( $day = 1; $day <= 7; $day++ ) {
			if ( $mask & ( 1 << ( $day - 1 ) ) ) {
				$days[] = $day;
			}
		}
		return $days;
	}
}
