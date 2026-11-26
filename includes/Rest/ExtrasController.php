<?php
namespace CalendaristaMarina\Rest;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Domain\Quote\ExtraScopes;
use CalendaristaMarina\Domain\Quote\QuoteCalculator;
use CalendaristaMarina\Install\Tables;

/**
 * CRUD for bookable extras (shore power, car parking, pump-out…).
 * Pricing modes are QuoteCalculator's; the enum lives there so the write
 * path and the pricing engine cannot drift apart.
 */
final class ExtrasController extends BaseController {

	public function register_routes(): void {
		register_rest_route(
			Routes::REST_NAMESPACE,
			'/extras',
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
			'/extras/(?P<id>\d+)',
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

		$table       = Tables::extras();
		$property_id = (int) ( $request['property_id'] ?? 0 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT id, property_id, name, pricing_mode, price, stock, sort_order FROM %i WHERE ( %d <= 0 OR property_id = %d ) ORDER BY sort_order ASC, name ASC', $table, $property_id, $property_id ), ARRAY_A );
		$rows   = is_array( $rows ) ? $rows : array();
		$scopes = ExtraScopes::for_extras( array_map( static fn( array $row ): int => (int) $row['id'], $rows ) );

		return new \WP_REST_Response(
			array_map(
				static fn( array $row ): array => array(
					'id'          => (int) $row['id'],
					'propertyId'  => (int) $row['property_id'],
					'name'        => (string) $row['name'],
					'pricingMode' => (string) $row['pricing_mode'],
					'price'       => (float) $row['price'],
					'stock'       => null === $row['stock'] ? null : (int) $row['stock'],
					'sortOrder'   => (int) $row['sort_order'],
					// null = offered on every berth type.
					'berthTypes'  => ExtraScopes::present( $scopes[ (int) $row['id'] ] ?? null ),
				),
				$rows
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
		if ( false === $wpdb->insert( Tables::extras(), $data ) ) {
			return $this->bad_request( __( 'Could not save the extra.', 'calendarista-marina-lite' ) );
		}
		$id = (int) $wpdb->insert_id;
		ExtraScopes::save( $id, (int) $data['property_id'], $this->scope_rows( $request ) );
		return new \WP_REST_Response( array( 'id' => $id ), 201 );
	}

	public function update( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		$data = $this->sanitize( $request );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		if ( ! self::row_exists( Tables::extras(), (int) $request['id'] ) ) {
			return $this->missing( __( 'That extra does not exist.', 'calendarista-marina-lite' ) );
		}
		$data['updated_at'] = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		if ( false === $wpdb->update( Tables::extras(), $data, array( 'id' => (int) $request['id'] ) ) ) {
			return $this->bad_request( __( 'Could not save the extra.', 'calendarista-marina-lite' ) );
		}
		// Only a request that SENDS berthTypes changes the scope; null sent
		// explicitly means "every type".
		if ( $request->has_param( 'berthTypes' ) ) {
			ExtraScopes::save( (int) $request['id'], (int) $data['property_id'], $this->scope_rows( $request ) );
		}
		return new \WP_REST_Response( array( 'updated' => true ), 200 );
	}

	public function delete( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		if ( ! self::row_exists( Tables::extras(), (int) $request['id'] ) ) {
			return $this->missing( __( 'That extra does not exist.', 'calendarista-marina-lite' ) );
		}
		// Past reservations keep their priced cmr_reservation_extras rows, and
		// since migration 022 the extra's name with them, so their emails and
		// details still say what was booked once the extra itself is gone.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->delete( Tables::extras(), array( 'id' => (int) $request['id'] ), array( '%d' ) );
		ExtraScopes::delete_for_extra( (int) $request['id'] );
		return new \WP_REST_Response( array( 'deleted' => true ), 200 );
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function write_args(): array {
		return array(
			'property_id' => array(
				'type'     => 'integer',
				'required' => true,
				'minimum'  => 1,
			),
			'name'        => array(
				'type'     => 'string',
				'required' => true,
			),
			'pricingMode' => array(
				'type'     => 'string',
				'required' => true,
				'enum'     => array(
					QuoteCalculator::EXTRA_PER_STAY,
					QuoteCalculator::EXTRA_PER_NIGHT,
					QuoteCalculator::EXTRA_PER_PERSON,
					QuoteCalculator::EXTRA_PER_PERSON_NIGHT,
				),
			),
			'price'       => array(
				'type'     => 'number',
				'required' => true,
			),
			'stock'       => array(
				'type'     => array( 'integer', 'null' ),
				'required' => false,
			),
			'sortOrder'   => array(
				'type'     => 'integer',
				'required' => false,
			),
			// null or omitted = every berth type; a list = only those types.
			'berthTypes'  => array(
				'type'     => array( 'array', 'null' ),
				'required' => false,
				'items'    => array(
					'type'       => 'object',
					'properties' => array(
						'berthTypeId' => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'maxQuantity' => array(
							'type'    => array( 'integer', 'null' ),
							'minimum' => 1,
						),
					),
				),
			),
		);
	}

	/**
	 * @return array<int, array{berthTypeId:int|string, maxQuantity?:int|string|null}>
	 */
	private function scope_rows( \WP_REST_Request $request ): array {
		return is_array( $request['berthTypes'] ?? null ) ? $request['berthTypes'] : array();
	}

	/**
	 * @return array<string, mixed>|\WP_Error
	 */
	private function sanitize( \WP_REST_Request $request ): array|\WP_Error {
		$name = sanitize_text_field( (string) ( $request['name'] ?? '' ) );
		if ( '' === $name ) {
			return $this->bad_request( __( 'An extra needs a name.', 'calendarista-marina-lite' ) );
		}
		// An explicit empty list would mean "no type" — which ExtraScopes
		// stores as no rows, i.e. EVERY type. Refuse the contradiction.
		if ( is_array( $request['berthTypes'] ?? null ) && array() === $request['berthTypes'] ) {
			return $this->bad_request( __( 'Choose at least one berth type, or offer the extra on every type.', 'calendarista-marina-lite' ) );
		}
		return array(
			'property_id'  => (int) $request['property_id'],
			'name'         => $name,
			'pricing_mode' => (string) $request['pricingMode'],
			// Negative prices are legal — a discount line (Classic's negative optionals).
			'price'        => round( (float) ( $request['price'] ?? 0 ), 2 ),
			'stock'        => null !== ( $request['stock'] ?? null ) && '' !== (string) $request['stock'] ? max( 0, (int) $request['stock'] ) : null,
			'sort_order'   => (int) ( $request['sortOrder'] ?? 0 ),
		);
	}
}
