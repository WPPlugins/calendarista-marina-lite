<?php
namespace CalendaristaMarina\Rest;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Domain\Quote\LengthPricing;
use CalendaristaMarina\Install\Tables;

/**
 * CRUD for rate plans. Rules and LOS tiers live in RateRulesController.
 */
final class RatePlansController extends BaseController {

	public function register_routes(): void {
		register_rest_route(
			Routes::REST_NAMESPACE,
			'/rate-plans',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'permission_admin' ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create' ),
					'permission_callback' => array( $this, 'permission_admin' ),
					'args'                => $this->write_args(),
				),
			)
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/rate-plans/(?P<id>\d+)',
			array(
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'permission_admin' ),
					'args'                => $this->write_args(),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete' ),
					'permission_callback' => array( $this, 'permission_admin' ),
				),
			)
		);
	}

	public function index( \WP_REST_Request $request ): \WP_REST_Response {
		global $wpdb;

		$plans = Tables::rate_plans();
		$types = Tables::berth_types();
		$rules = Tables::rate_rules();
		$tiers = Tables::los_tiers();

		// 0 = no filter (zero or negative ids never filtered before either).
		$property_id = max( 0, (int) ( $request['property_id'] ?? 0 ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT rp.id, rp.property_id, rp.berth_type_id, rp.name, rp.policy, rp.pricing_basis, rp.charge_berth_length, rp.min_length, rp.multihull_pct, t.name AS type_name,
				(SELECT COUNT(*) FROM %i r WHERE r.rate_plan_id = rp.id) AS rule_count,
				(SELECT COUNT(*) FROM %i lt WHERE lt.rate_plan_id = rp.id) AS tier_count
				FROM %i rp INNER JOIN %i t ON t.id = rp.berth_type_id
				WHERE ( %d = 0 OR rp.property_id = %d )
				ORDER BY t.name ASC, rp.name ASC',
				$rules,
				$tiers,
				$plans,
				$types,
				$property_id,
				$property_id
			),
			ARRAY_A
		);

		return new \WP_REST_Response(
			array_map(
				static function ( array $row ): array {
					return array(
						'id'          => (int) $row['id'],
						'propertyId'  => (int) $row['property_id'],
						'berthTypeId' => (int) $row['berth_type_id'],
						'typeName'    => (string) $row['type_name'],
						'name'        => (string) $row['name'],
						'pricingBasis'      => LengthPricing::BASIS_PER_LENGTH === $row['pricing_basis'] ? LengthPricing::BASIS_PER_LENGTH : LengthPricing::BASIS_FLAT,
						'chargeBerthLength' => (bool) $row['charge_berth_length'],
						'minLength'         => null === $row['min_length'] ? null : (float) $row['min_length'],
						'multihullPct'      => null === $row['multihull_pct'] ? null : (float) $row['multihull_pct'],
						'ruleCount'   => (int) $row['rule_count'],
						'tierCount'   => (int) $row['tier_count'],
					);
				},
				is_array( $rows ) ? $rows : array()
			),
			200
		);
	}

	public function create( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		$data = $this->sanitize( $request );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$now                = gmdate( 'Y-m-d H:i:s' );
		$data['created_at'] = $now;
		$data['updated_at'] = $now;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		if ( false === $wpdb->insert( Tables::rate_plans(), $data ) ) {
			return $this->bad_request( __( 'Could not save the rate plan.', 'calendarista-marina-lite' ) );
		}
		return new \WP_REST_Response( array( 'id' => (int) $wpdb->insert_id ), 201 );
	}

	public function update( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		$id   = (int) $request['id'];
		$data = $this->sanitize( $request );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( ! self::row_exists( Tables::rate_plans(), $id ) ) {
			return $this->missing( __( 'That rate plan does not exist.', 'calendarista-marina-lite' ) );
		}
		$data['updated_at'] = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		if ( false === $wpdb->update( Tables::rate_plans(), $data, array( 'id' => $id ) ) ) {
			return $this->bad_request( __( 'Could not save the rate plan.', 'calendarista-marina-lite' ) );
		}
		return new \WP_REST_Response( array( 'updated' => true ), 200 );
	}

	public function delete( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		$id = (int) $request['id'];
		if ( ! self::row_exists( Tables::rate_plans(), $id ) ) {
			return $this->missing( __( 'That rate plan does not exist.', 'calendarista-marina-lite' ) );
		}

		// Existing reservations keep their persisted nightly_breakdown; the
		// rate_plan_id on old items becomes a dangling reference, which the
		// presenter tolerates. Rules and tiers go with the plan.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->delete( Tables::rate_rules(), array( 'rate_plan_id' => $id ), array( '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->delete( Tables::los_tiers(), array( 'rate_plan_id' => $id ), array( '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->delete( Tables::rate_plans(), array( 'id' => $id ), array( '%d' ) );
		return new \WP_REST_Response( array( 'deleted' => true ), 200 );
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function write_args(): array {
		return array(
			'property_id'   => array(
				'type'     => 'integer',
				'required' => true,
				'minimum'  => 1,
			),
			'berth_type_id' => array(
				'type'     => 'integer',
				'required' => true,
				'minimum'  => 1,
			),
			'name'          => array(
				'type'     => 'string',
				'required' => true,
			),
			'pricingBasis'  => array(
				'type'     => 'string',
				'required' => false,
				'enum'     => array( LengthPricing::BASIS_FLAT, LengthPricing::BASIS_PER_LENGTH ),
			),
			'chargeBerthLength' => array(
				'type'     => 'boolean',
				'required' => false,
			),
			'minLength'     => array(
				'type'     => array( 'number', 'null' ),
				'required' => false,
			),
			'multihullPct'  => array(
				'type'     => array( 'number', 'null' ),
				'required' => false,
			),
		);
	}

	/**
	 * @return array<string, mixed>|\WP_Error
	 */
	private function sanitize( \WP_REST_Request $request ): array|\WP_Error {
		global $wpdb;

		$name = sanitize_text_field( (string) ( $request['name'] ?? '' ) );
		if ( '' === $name ) {
			return $this->bad_request( __( 'A rate plan needs a name.', 'calendarista-marina-lite' ) );
		}

		$property_id = (int) $request['property_id'];
		$type_id     = (int) $request['berth_type_id'];
		$types       = Tables::berth_types();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		if ( null === $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d AND property_id = %d', $types, $type_id, $property_id ) ) ) {
			return $this->bad_request( __( 'The berth type does not belong to this property.', 'calendarista-marina-lite' ) );
		}


		return array(
			'property_id'   => $property_id,
			'berth_type_id' => $type_id,
			'name'          => $name,
			'pricing_basis'       => LengthPricing::BASIS_PER_LENGTH === ( $request['pricingBasis'] ?? '' ) ? LengthPricing::BASIS_PER_LENGTH : LengthPricing::BASIS_FLAT,
			'charge_berth_length' => ! empty( $request['chargeBerthLength'] ) ? 1 : 0,
			'min_length'          => (float) ( $request['minLength'] ?? 0 ) > 0 ? round( (float) $request['minLength'], 2 ) : null,
			'multihull_pct'       => (float) ( $request['multihullPct'] ?? 0 ) > 0 ? round( min( 500.0, (float) $request['multihullPct'] ), 2 ) : null,
		);
	}
}
