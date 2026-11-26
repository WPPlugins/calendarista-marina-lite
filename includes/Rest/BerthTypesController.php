<?php
namespace CalendaristaMarina\Rest;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Domain\Quote\ExtraScopes;
use CalendaristaMarina\Install\Tables;
use CalendaristaMarina\Platform\Brand;
use CalendaristaMarina\Support\Transaction;

/**
 * CRUD for berth types ("Berth up to 12 m", "Large yacht berth", "Mooring buoy"…).
 * Delete is refused while berths of the type exist.
 */
final class BerthTypesController extends BaseController {

	public function register_routes(): void {
		register_rest_route(
			Routes::REST_NAMESPACE,
			'/berth-types',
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
			'/berth-types/(?P<id>\d+)',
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

		$types   = Tables::berth_types();
		$berths = Tables::berths();
		$plans   = Tables::rate_plans();

		// Non-positive = every property.
		$property_id = max( 0, (int) ( $request['property_id'] ?? 0 ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT t.id, t.property_id, t.name, t.slug, t.base_occupancy, t.max_occupancy, t.sort_order, t.photos, t.color, t.booking_mode,
			(SELECT COUNT(*) FROM %i pi WHERE pi.berth_type_id = t.id) AS berth_count,
			(SELECT COUNT(*) FROM %i rp WHERE rp.berth_type_id = t.id) AS plan_count
			FROM %i t WHERE ( %d = 0 OR t.property_id = %d ) ORDER BY t.sort_order ASC, t.name ASC',
				$berths,
				$plans,
				$types,
				$property_id,
				$property_id
			),
			ARRAY_A
		);

		$rows = is_array( $rows ) ? $rows : array();

		return new \WP_REST_Response(
			array_map(
				static fn( int $index, array $row ): array => array(
					'id'            => (int) $row['id'],
					'propertyId'    => (int) $row['property_id'],
					'name'          => (string) $row['name'],
					'slug'          => (string) $row['slug'],
					'baseOccupancy' => (int) $row['base_occupancy'],
					'maxOccupancy'  => (int) $row['max_occupancy'],
					'sortOrder'     => (int) $row['sort_order'],
					'berthCount'    => (int) $row['berth_count'],
					'planCount'     => (int) $row['plan_count'],
					// The operator's own colour ('' = automatic), plus the
					// automatic one so the screen can show what '' resolves to.
					'color'         => (string) ( $row['color'] ?? '' ),
					'defaultColor'  => Brand::type_color( $index ),
					// 'berth' = guests book a specific berth; 'type' = guests
					// book the type and the marina assigns (BerthAssigner).
					'bookingMode'   => 'type' === (string) ( $row['booking_mode'] ?? '' ) ? 'type' : 'berth',
					'photos'        => array_values(
						array_filter(
							array_map(
								static function ( int $id ): ?array {
									$url = wp_get_attachment_image_url( $id, 'thumbnail' );
									$url = false !== $url ? $url : wp_get_attachment_url( $id );
									return false === $url || '' === (string) $url ? null : array(
										'id'  => $id,
										'url' => (string) $url,
									);
								},
								self::decode_photo_ids( $row['photos'] ?? null )
							)
						)
					),
				),
				array_keys( $rows ),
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
		$data['slug']       = $this->unique_slug( $data['name'], $data['property_id'] );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		if ( false === $wpdb->insert( Tables::berth_types(), $data ) ) {
			return $this->bad_request( __( 'Could not save the berth type.', 'calendarista-marina-lite' ) );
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
		$types = Tables::berth_types();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$current = $wpdb->get_var( $wpdb->prepare( 'SELECT property_id FROM %i WHERE id = %d', $types, $id ) );
		if ( null === $current ) {
			return $this->missing( __( 'That berth type does not exist.', 'calendarista-marina-lite' ) );
		}
		// Its berths and rate plans live in its marina; moving the type alone would
		// leave them pointing across two marinas.
		if ( (int) $current !== (int) $data['property_id'] && self::in_use( $id ) ) {
			return $this->conflict( __( 'This berth type has berths or prices at its marina, so it cannot move to another marina. Create it there instead.', 'calendarista-marina-lite' ) );
		}
		$data['updated_at'] = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		if ( false === $wpdb->update( Tables::berth_types(), $data, array( 'id' => $id ) ) ) {
			return $this->bad_request( __( 'Could not save the berth type.', 'calendarista-marina-lite' ) );
		}
		return new \WP_REST_Response( array( 'updated' => true ), 200 );
	}

	/**
	 * Check and delete in one transaction. The type's row is locked and the
	 * berth check is a locking read on the berth_type_id index, so a berth
	 * being added to this type at the same moment waits and then fails on the
	 * missing type — never the other way round, a type deleted under a berth.
	 */
	public function delete( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$id = (int) $request['id'];
		try {
			Transaction::run(
				static function () use ( $id ): void {
					global $wpdb;
					$types   = Tables::berth_types();
					$berths = Tables::berths();
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
					if ( null === $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', $types, $id ) ) ) {
						throw new \OutOfBoundsException();
					}
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
					if ( null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE berth_type_id = %d LIMIT 1 FOR UPDATE', $berths, $id ) ) ) {
						throw new \DomainException( esc_html__( 'Delete or reassign this type\'s berths first.', 'calendarista-marina-lite' ) );
					}

					// An extra offered ONLY on this type would, once its last scope row
					// went, fall back to "every type" — widening silently. Refuse instead.
					$only_here = ExtraScopes::extras_only_on( $id );
					if ( array() !== $only_here ) {
						throw new \DomainException(
							esc_html(
								sprintf(
									/* translators: %s: comma-separated extra names */
									__( 'These extras are offered only on this type: %s. Change where they are offered first.', 'calendarista-marina-lite' ),
									implode( ', ', $only_here )
								)
							)
						);
					}
					self::delete_type_rows( $id );
				}
			);
		} catch ( \OutOfBoundsException $e ) {
			return $this->missing( __( 'That berth type does not exist.', 'calendarista-marina-lite' ) );
		} catch ( \DomainException $e ) {
			return $this->conflict( self::message_of( $e ) );
		}
		return new \WP_REST_Response( array( 'deleted' => true ), 200 );
	}

	/**
	 * A type and everything that only exists for it: its extra scopes, its
	 * rate plans, their rules and tiers. Callers have checked it has no
	 * berths; the marina's own delete uses it too.
	 */
	public static function delete_type_rows( int $id ): void {
		global $wpdb;

		ExtraScopes::delete_for_type( $id );

		// Rate plans of the type go with it — they are meaningless without it,
		// and their rules/tiers are meaningless without the plan.
		$plans = Tables::rate_plans();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$plan_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE berth_type_id = %d', $plans, $id ) );
		foreach ( array_map( 'intval', is_array( $plan_ids ) ? $plan_ids : array() ) as $plan_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->delete( Tables::rate_rules(), array( 'rate_plan_id' => $plan_id ), array( '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->delete( Tables::los_tiers(), array( 'rate_plan_id' => $plan_id ), array( '%d' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->delete( Tables::rate_plans(), array( 'id' => $plan_id ), array( '%d' ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->delete( Tables::berth_types(), array( 'id' => $id ), array( '%d' ) );
	}

	/** Whether any berth or rate plan hangs off the type. */
	private static function in_use( int $id ): bool {
		global $wpdb;
		$berths = Tables::berths();
		$plans   = Tables::rate_plans();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE berth_type_id = %d UNION SELECT 1 FROM %i WHERE berth_type_id = %d LIMIT 1', $berths, $id, $plans, $id ) );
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
			'name'          => array(
				'type'     => 'string',
				'required' => true,
			),
			'baseOccupancy' => array(
				'type'     => 'integer',
				'required' => false,
				'minimum'  => 0,
			),
			'maxOccupancy'  => array(
				'type'     => 'integer',
				'required' => false,
				'minimum'  => 0,
			),
			'sortOrder'     => array(
				'type'     => 'integer',
				'required' => false,
			),
			'photos'        => array(
				'type'     => 'array',
				'required' => false,
				'items'    => array( 'type' => 'integer' ),
			),
			'color'         => array(
				'type'     => 'string',
				'required' => false,
			),
			'bookingMode'   => array(
				'type'     => 'string',
				'required' => false,
				'enum'     => array( 'berth', 'type' ),
			),
		);
	}

	/**
	 * Decodes a stored photos JSON cell into attachment ids.
	 *
	 * @return int[]
	 */
	public static function decode_photo_ids( ?string $json ): array {
		$ids = json_decode( (string) $json, true );
		if ( ! is_array( $ids ) ) {
			return array();
		}
		return array_values( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) );
	}

	/**
	 * Validates incoming photo attachment ids: each must be an existing
	 * image attachment (mime image/*, which admits SVG placeholders that
	 * wp_attachment_is_image() rejects). Capped at 8, order preserved —
	 * the order IS the gallery order.
	 *
	 * @param mixed $raw
	 * @return string|null JSON to store, or null when the list is empty.
	 */
	private static function sanitize_photos( $raw ): ?string {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$ids = array();
		foreach ( $raw as $id ) {
			$id = (int) $id;
			if ( $id <= 0 || in_array( $id, $ids, true ) ) {
				continue;
			}
			if ( 'attachment' !== get_post_type( $id ) || 0 !== strpos( (string) get_post_mime_type( $id ), 'image/' ) ) {
				continue;
			}
			$ids[] = $id;
			if ( count( $ids ) >= 8 ) {
				break;
			}
		}
		return array() === $ids ? null : wp_json_encode( $ids );
	}

	/**
	 * @return array<string, mixed>|\WP_Error
	 */
	private function sanitize( \WP_REST_Request $request ): array|\WP_Error {
		$name = sanitize_text_field( (string) ( $request['name'] ?? '' ) );
		if ( '' === $name ) {
			return $this->bad_request( __( 'A berth type needs a name.', 'calendarista-marina-lite' ) );
		}
		$base = max( 0, (int) ( $request['baseOccupancy'] ?? 2 ) );
		$max  = max( 0, (int) ( $request['maxOccupancy'] ?? 6 ) );
		if ( $max > 0 && $base > $max ) {
			return $this->bad_request( __( 'Included guests cannot exceed maximum occupancy.', 'calendarista-marina-lite' ) );
		}
		$data = array(
			'property_id'    => (int) $request['property_id'],
			'name'           => $name,
			'base_occupancy' => $base,
			'max_occupancy'  => $max,
			'sort_order'     => (int) ( $request['sortOrder'] ?? 0 ),
			'photos'         => self::sanitize_photos( $request['photos'] ?? null ),
			// Empty means "use the automatic colour", which is also where an
			// unparseable value lands rather than being rejected outright.
			'color'          => Brand::normalize_hex( (string) ( $request['color'] ?? '' ) ),
		);
		// Only a request that sends it changes how the type is booked.
		if ( $request->has_param( 'bookingMode' ) ) {
			$data['booking_mode'] = 'type' === (string) $request['bookingMode'] ? 'type' : 'berth';
		}
		return $data;
	}

	private function unique_slug( string $name, int $property_id ): string {
		global $wpdb;

		$base  = sanitize_title( $name );
		$base  = '' === $base ? 'berth-type' : $base;
		$table = Tables::berth_types();
		$slug  = $base;
		for ( $i = 2; $i < 100; $i++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			if ( null === $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE property_id = %d AND slug = %s', $table, $property_id, $slug ) ) ) {
				return $slug;
			}
			$slug = $base . '-' . $i;
		}
		return $base . '-' . strtolower( bin2hex( random_bytes( 3 ) ) );
	}
}
