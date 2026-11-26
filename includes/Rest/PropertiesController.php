<?php
namespace CalendaristaMarina\Rest;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Domain\Quote\ExtraScopes;
use CalendaristaMarina\Install\Tables;
use CalendaristaMarina\Support\Transaction;

/**
 * CRUD for properties (marinas). Admin surface of the SPA.
 *
 * Delete is refused while the property still owns berths or reservations —
 * inventory removal must be explicit, never a cascade triggered from a list
 * row. (The trash/reset system is the tool for wholesale teardown.)
 */
final class PropertiesController extends BaseController {

	public function register_routes(): void {
		register_rest_route(
			Routes::REST_NAMESPACE,
			'/properties',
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
			'/properties/(?P<id>\d+)',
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

	public function index(): \WP_REST_Response {
		global $wpdb;

		$properties = Tables::properties();
		$berths    = Tables::berths();
		// Berth count rides along so the list screen needs no second request.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT p.id, p.name, p.timezone, p.currency, p.berth_label, p.length_unit, p.address, p.tax_config, (SELECT COUNT(*) FROM %i pi WHERE pi.property_id = p.id) AS berth_count FROM %i p ORDER BY p.name ASC', $berths, $properties ), ARRAY_A );

		return new \WP_REST_Response( array_map( array( $this, 'present' ), is_array( $rows ) ? $rows : array() ), 200 );
	}

	public function create( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		$data = $this->sanitize( $request );
		if ( '' === $data['name'] ) {
			return $this->bad_request( __( 'A property needs a name.', 'calendarista-marina-lite' ) );
		}
		$now                = gmdate( 'Y-m-d H:i:s' );
		$data['created_at'] = $now;
		$data['updated_at'] = $now;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		if ( false === $wpdb->insert( Tables::properties(), $data ) ) {
			return $this->bad_request( __( 'Could not save the property.', 'calendarista-marina-lite' ) );
		}
		return new \WP_REST_Response( array( 'id' => (int) $wpdb->insert_id ), 201 );
	}

	public function update( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		$id   = (int) $request['id'];
		$data = $this->sanitize( $request );
		if ( '' === $data['name'] ) {
			return $this->bad_request( __( 'A property needs a name.', 'calendarista-marina-lite' ) );
		}
		if ( ! self::row_exists( Tables::properties(), $id ) ) {
			return $this->missing( __( 'That property does not exist.', 'calendarista-marina-lite' ) );
		}
		$data['updated_at'] = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$updated = $wpdb->update( Tables::properties(), $data, array( 'id' => $id ) );
		if ( false === $updated ) {
			return $this->bad_request( __( 'Could not save the property.', 'calendarista-marina-lite' ) );
		}
		return new \WP_REST_Response( array( 'updated' => true ), 200 );
	}

	/**
	 * Check and delete in one transaction, with locking reads, so a berth or
	 * reservation added at the same moment waits and is seen. A marina with no
	 * berths and no reservations takes its own setup with it — berth types
	 * with their prices, extras, marina-wide closures — instead of leaving
	 * those rows pointing at a marina that no longer exists.
	 */
	public function delete( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id = (int) $request['id'];
		try {
			Transaction::run(
				static function () use ( $id ): void {
					global $wpdb;
					$properties   = Tables::properties();
					$berths      = Tables::berths();
					$reservations = Tables::reservations();

					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
					if ( null === $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', $properties, $id ) ) ) {
						throw new \OutOfBoundsException();
					}
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
					if ( null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE property_id = %d LIMIT 1 FOR UPDATE', $berths, $id ) ) ) {
						throw new \DomainException( esc_html__( 'Delete or move this property\'s berths first.', 'calendarista-marina-lite' ) );
					}
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
					if ( null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE property_id = %d LIMIT 1 FOR UPDATE', $reservations, $id ) ) ) {
						throw new \DomainException( esc_html__( 'This property still has reservations.', 'calendarista-marina-lite' ) );
					}

					$types = Tables::berth_types();
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
					foreach ( array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE property_id = %d', $types, $id ) ) ) as $type_id ) {
						BerthTypesController::delete_type_rows( $type_id );
					}
					$extras = Tables::extras();
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
					foreach ( array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE property_id = %d', $extras, $id ) ) ) as $extra_id ) {
						ExtraScopes::delete_for_extra( $extra_id );
					}
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
					$wpdb->delete( $extras, array( 'property_id' => $id ), array( '%d' ) );
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
					$wpdb->delete( Tables::closures(), array( 'property_id' => $id ), array( '%d' ) );
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
					$wpdb->delete( $properties, array( 'id' => $id ), array( '%d' ) );
				}
			);
		} catch ( \OutOfBoundsException $e ) {
			return $this->missing( __( 'That property does not exist.', 'calendarista-marina-lite' ) );
		} catch ( \DomainException $e ) {
			return $this->conflict( self::message_of( $e ) );
		}
		return new \WP_REST_Response( array( 'deleted' => true ), 200 );
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function write_args(): array {
		return array(
			'name'      => array(
				'type'     => 'string',
				'required' => true,
			),
			'timezone'  => array(
				'type'     => 'string',
				'required' => false,
			),
			'currency'  => array(
				'type'     => 'string',
				'required' => false,
			),
			'berthLabel' => array(
				'type'     => 'string',
				'required' => false,
			),
			'lengthUnit' => array(
				'type'     => 'string',
				'required' => false,
				'enum'     => array( 'm', 'ft' ),
			),
			'address'   => array(
				'type'     => 'string',
				'required' => false,
			),
			'tax'       => array(
				'type'     => 'object',
				'required' => false,
			),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function sanitize( \WP_REST_Request $request ): array {
		$timezone = sanitize_text_field( (string) ( $request['timezone'] ?? 'UTC' ) );
		if ( ! in_array( $timezone, timezone_identifiers_list(), true ) ) {
			$timezone = 'UTC';
		}

		$tax        = is_array( $request['tax'] ?? null ) ? $request['tax'] : array();
		$tax_rate   = max( 0.0, (float) ( $tax['rate'] ?? 0 ) );
		$tax_mode   = in_array( (string) ( $tax['mode'] ?? '' ), array( 'exclusive', 'inclusive' ), true ) ? (string) $tax['mode'] : 'exclusive';
		$tax_config = $tax_rate > 0 ? wp_json_encode(
			array(
				'rate' => $tax_rate,
				'mode' => $tax_mode,
			)
		) : null;

		return array(
			'name'        => sanitize_text_field( (string) ( $request['name'] ?? '' ) ),
			'timezone'    => $timezone,
			'currency'    => strtoupper( substr( sanitize_text_field( (string) ( $request['currency'] ?? 'USD' ) ), 0, 3 ) ),
			'berth_label' => sanitize_text_field( (string) ( $request['berthLabel'] ?? '' ) ),
			'length_unit' => \CalendaristaMarina\Support\Length::unit( $request['lengthUnit'] ?? 'm' ),
			'address'     => sanitize_textarea_field( (string) ( $request['address'] ?? '' ) ),
			'tax_config'  => $tax_config,
		);
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private function present( array $row ): array {
		$tax = json_decode( (string) ( $row['tax_config'] ?? '' ), true );
		return array(
			'id'         => (int) $row['id'],
			'name'       => (string) $row['name'],
			'timezone'   => (string) $row['timezone'],
			'currency'   => (string) $row['currency'],
			'berthLabel' => (string) $row['berth_label'],
			'lengthUnit' => \CalendaristaMarina\Support\Length::unit( $row['length_unit'] ?? 'm' ),
			'address'    => (string) ( $row['address'] ?? '' ),
			'tax'        => is_array( $tax ) ? $tax : null,
			'berthCount' => (int) $row['berth_count'],
		);
	}
}
