<?php
namespace CalendaristaMarina\Rest;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Install\Tables;
use CalendaristaMarina\Support\Transaction;

/**
 * CRUD for physical berths. The hookups bitmask (electric=1, water=2,
 * sewer=4, cable=8, wifi=16) travels the API as a string list and is packed
 * here — the SPA never needs to know the bit values.
 *
 * Delete is refused while the berth owns occupied nights; retiring
 * (status=retired) is the way to take inventory out of service while its
 * history stays intact.
 */
final class BerthsController extends BaseController {

	private const HOOKUP_BITS = array(
		'electric' => 1,
		'water'    => 2,
		'sewer'    => 4,
		'cable'    => 8,
		'wifi'     => 16,
	);

	private const STATUSES = array( 'active', 'blocked', 'retired' );

	public function register_routes(): void {
		register_rest_route(
			Routes::REST_NAMESPACE,
			'/berths',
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
			'/berths/(?P<id>\d+)',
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

		$berths = Tables::berths();
		$types   = Tables::berth_types();

		// 0 = no filter (zero or negative ids never filtered before either).
		$property_id   = max( 0, (int) ( $request['property_id'] ?? 0 ) );
		$berth_type_id = max( 0, (int) ( $request['berth_type_id'] ?? 0 ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT p.id, p.property_id, p.berth_type_id, p.code, p.status, p.max_vessel_length, p.max_beam, p.depth, p.amps, p.hookups, p.orientation, p.pets_ok, p.is_accessible, p.sort_order, t.name AS type_name
				FROM %i p INNER JOIN %i t ON t.id = p.berth_type_id
				WHERE ( %d = 0 OR p.property_id = %d )
				  AND ( %d = 0 OR p.berth_type_id = %d )
				ORDER BY p.sort_order ASC, p.code ASC',
				$berths,
				$types,
				$property_id,
				$property_id,
				$berth_type_id,
				$berth_type_id
			),
			ARRAY_A
		);

		return new \WP_REST_Response( array_map( array( $this, 'present' ), is_array( $rows ) ? $rows : array() ), 200 );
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
		if ( false === $wpdb->insert( Tables::berths(), $data ) ) {
			// The UNIQUE (property_id, code) key is the usual culprit.
			return $this->conflict( __( 'Could not save — is the code already in use at this property?', 'calendarista-marina-lite' ) );
		}
		return new \WP_REST_Response( array( 'id' => (int) $wpdb->insert_id ), 201 );
	}

	/**
	 * Under the berth's row lock — the lock every booking takes first — so a
	 * booking cannot land between the checks below and the write:
	 *  - a berth with bookings (cancelled ones included) stays in its marina;
	 *  - a berth with upcoming bookings keeps its type and cannot be blocked
	 *    or retired, or those guests would hold a berth that is off sale or
	 *    of another kind than they booked.
	 */
	public function update( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		$id   = (int) $request['id'];
		$data = $this->sanitize( $request );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$data['updated_at'] = gmdate( 'Y-m-d H:i:s' );

		try {
			Transaction::run(
				static function () use ( $wpdb, $id, $data ): void {
					$berth = Transaction::lock_berth( $id );

					if ( (int) $berth['property_id'] !== (int) $data['property_id'] && self::has_bookings( $id ) ) {
						throw new \DomainException( esc_html__( 'This berth has bookings at its marina, so it cannot move to another marina. Create a new berth there instead.', 'calendarista-marina-lite' ) );
					}
					$retyped = (int) $berth['berth_type_id'] !== (int) $data['berth_type_id'];
					$closed  = 'active' === (string) $berth['status'] && 'active' !== (string) $data['status'];
					if ( $retyped || $closed ) {
						$upcoming = self::upcoming_bookings( $id );
						if ( $upcoming > 0 ) {
							throw new \DomainException(
								esc_html(
									sprintf(
										/* translators: %d: number of upcoming bookings on the berth */
										_n( 'This berth has %d upcoming booking. Move it to another berth first, then change this one.', 'This berth has %d upcoming bookings. Move them to other berths first, then change this one.', $upcoming, 'calendarista-marina-lite' ),
										$upcoming
									)
								)
							);
						}
					}

					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
					if ( false === $wpdb->update( Tables::berths(), $data, array( 'id' => $id ) ) ) {
						// The UNIQUE (property_id, code) key is the usual culprit.
						throw new \RuntimeException( 'save failed' );
					}
				}
			);
		} catch ( \InvalidArgumentException $e ) {
			return $this->missing( __( 'That berth does not exist.', 'calendarista-marina-lite' ) );
		} catch ( \DomainException $e ) {
			return $this->conflict( self::message_of( $e ) );
		} catch ( \RuntimeException $e ) {
			return $this->conflict( __( 'Could not save — is the code already in use at this property?', 'calendarista-marina-lite' ) );
		}
		return new \WP_REST_Response( array( 'updated' => true ), 200 );
	}

	/**
	 * Check and delete in one transaction, under the berth's row lock: a
	 * booking that takes the lock first is seen and refuses the delete; one
	 * that comes after finds the berth gone. Any booking ever made on the
	 * berth, cancelled ones included, refuses it — their history points at
	 * this row.
	 */
	public function delete( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		$id = (int) $request['id'];
		try {
			Transaction::run(
				static function () use ( $wpdb, $id ): void {
					Transaction::lock_berth( $id );
					if ( self::has_bookings( $id ) ) {
						throw new \DomainException( esc_html__( 'This berth has bookings, past or cancelled ones included. Retire it instead of deleting it, so their history stays intact.', 'calendarista-marina-lite' ) );
					}
					// A guest's checkout cart on a berth that is going away.
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
					$wpdb->delete( Tables::holds(), array( 'berth_id' => $id ), array( '%d' ) );
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
					$wpdb->delete( Tables::berth_attributes(), array( 'berth_id' => $id ), array( '%d' ) );
					// Otherwise the subscriptions would go on polling for a berth that
					// no longer exists, and their blocks would hold nights forever.
					\CalendaristaMarina\Domain\Ical\ChannelService::forget_berth( $id );
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
					$wpdb->delete( Tables::berths(), array( 'id' => $id ), array( '%d' ) );
				}
			);
		} catch ( \InvalidArgumentException $e ) {
			return $this->missing( __( 'That berth does not exist.', 'calendarista-marina-lite' ) );
		} catch ( \DomainException $e ) {
			return $this->conflict( self::message_of( $e ) );
		}
		return new \WP_REST_Response( array( 'deleted' => true ), 200 );
	}

	/** Any reservation item on the berth, whatever its status. */
	private static function has_bookings( int $berth_id ): bool {
		global $wpdb;
		$items = Tables::reservation_items();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE berth_id = %d LIMIT 1', $items, $berth_id ) );
	}

	/** Live bookings holding a night on the berth from today (site time) on. */
	private static function upcoming_bookings( int $berth_id ): int {
		global $wpdb;
		$nights = Tables::berth_nights();
		$items  = Tables::reservation_items();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT ri.reservation_id) FROM %i pn INNER JOIN %i ri ON ri.id = pn.reservation_item_id WHERE pn.berth_id = %d AND pn.night >= %s', $nights, $items, $berth_id, wp_date( 'Y-m-d' ) ) );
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
			'code'          => array(
				'type'     => 'string',
				'required' => true,
			),
			'status'        => array(
				'type'     => 'string',
				'required' => false,
				'enum'     => self::STATUSES,
			),
			'maxVesselLength'  => array(
				'type'     => array( 'number', 'null' ),
				'required' => false,
			),
			'maxBeam'       => array(
				'type'     => array( 'number', 'null' ),
				'required' => false,
			),
			'depth'         => array(
				'type'     => array( 'number', 'null' ),
				'required' => false,
			),
			'amps'          => array(
				'type'     => array( 'integer', 'null' ),
				'required' => false,
			),
			'hookups'       => array(
				'type'     => 'array',
				'required' => false,
				'items'    => array( 'type' => 'string' ),
			),
			'orientation'   => array(
				'type'     => 'string',
				'required' => false,
			),
			'petsOk'        => array(
				'type'     => 'boolean',
				'required' => false,
			),
			'isAccessible'  => array(
				'type'     => 'boolean',
				'required' => false,
			),
			'sortOrder'     => array(
				'type'     => 'integer',
				'required' => false,
			),
		);
	}

	/**
	 * @return array<string, mixed>|\WP_Error
	 */
	private function sanitize( \WP_REST_Request $request ): array|\WP_Error {
		global $wpdb;

		$code = sanitize_text_field( (string) ( $request['code'] ?? '' ) );
		if ( '' === $code ) {
			return $this->bad_request( __( 'A berth needs a code (e.g. A12).', 'calendarista-marina-lite' ) );
		}

		$property_id = (int) $request['property_id'];
		$type_id     = (int) $request['berth_type_id'];
		$types       = Tables::berth_types();
		// The type must belong to the same property — a cross-property type id
		// would corrupt every availability query for both marinas.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		if ( null === $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d AND property_id = %d', $types, $type_id, $property_id ) ) ) {
			return $this->bad_request( __( 'The berth type does not belong to this property.', 'calendarista-marina-lite' ) );
		}

		$status = (string) ( $request['status'] ?? 'active' );
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			$status = 'active';
		}

		$hookups = 0;
		foreach ( is_array( $request['hookups'] ?? null ) ? $request['hookups'] : array() as $key ) {
			$hookups |= self::HOOKUP_BITS[ (string) $key ] ?? 0;
		}

		return array(
			'property_id'    => $property_id,
			'berth_type_id'  => $type_id,
			'code'           => $code,
			'status'         => $status,
			'max_vessel_length' => null !== ( $request['maxVesselLength'] ?? null ) && '' !== (string) $request['maxVesselLength'] ? max( 0.0, (float) $request['maxVesselLength'] ) : null,
			'max_beam'       => null !== ( $request['maxBeam'] ?? null ) && '' !== (string) $request['maxBeam'] ? max( 0.0, (float) $request['maxBeam'] ) : null,
			'depth'          => null !== ( $request['depth'] ?? null ) && '' !== (string) $request['depth'] ? max( 0.0, (float) $request['depth'] ) : null,
			'amps'           => null !== ( $request['amps'] ?? null ) && '' !== (string) $request['amps'] ? max( 0, (int) $request['amps'] ) : null,
			'hookups'        => $hookups,
			'orientation'    => sanitize_text_field( (string) ( $request['orientation'] ?? '' ) ),
			'pets_ok'        => ! empty( $request['petsOk'] ) ? 1 : 0,
			'is_accessible'  => ! empty( $request['isAccessible'] ) ? 1 : 0,
			'sort_order'     => (int) ( $request['sortOrder'] ?? 0 ),
		);
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private function present( array $row ): array {
		$mask    = (int) $row['hookups'];
		$hookups = array();
		foreach ( self::HOOKUP_BITS as $key => $bit ) {
			if ( $mask & $bit ) {
				$hookups[] = $key;
			}
		}
		return array(
			'id'           => (int) $row['id'],
			'propertyId'   => (int) $row['property_id'],
			'berthTypeId'  => (int) $row['berth_type_id'],
			'typeName'     => (string) $row['type_name'],
			'code'         => (string) $row['code'],
			'status'       => (string) $row['status'],
			'maxVesselLength' => null === $row['max_vessel_length'] ? null : (float) $row['max_vessel_length'],
			'maxBeam'      => null === ( $row['max_beam'] ?? null ) ? null : (float) $row['max_beam'],
			'depth'        => null === ( $row['depth'] ?? null ) ? null : (float) $row['depth'],
			'amps'         => null === $row['amps'] ? null : (int) $row['amps'],
			'hookups'      => $hookups,
			'orientation'  => (string) ( $row['orientation'] ?? '' ),
			'petsOk'       => (bool) $row['pets_ok'],
			'isAccessible' => (bool) $row['is_accessible'],
			'sortOrder'    => (int) $row['sort_order'],
		);
	}
}
