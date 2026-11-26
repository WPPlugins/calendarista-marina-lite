<?php
namespace CalendaristaMarina\Rest;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Domain\Availability\CalendarService;
use CalendaristaMarina\Install\Tables;

/**
 * GET /marina-map/calendar — per-night availability for the guest date picker.
 *
 * Two modes. Without `berth_id` it answers at MARINA level (counts per berth
 * type) and its answers are hints. With `berth_id` it answers for ONE berth,
 * where free/taken is definitive — the panel strip is built on that.
 *
 * Its own controller rather than another method on MarinaMapController, which
 * is already near the ~500-line ceiling this repo enforces to avoid the
 * sibling products' REST god-classes.
 *
 * Public and PII-free by construction: counts and rate-rule flags only, never
 * a guest, a reservation or a berth code. The payload is ADVISORY — see
 * CalendarCalculator on why night counts cannot promise a range — so nothing
 * here weakens the booking path, which re-checks everything.
 */
final class CalendarController extends BaseController {

	/** How far ahead or behind a caller may look. */
	private const WINDOW_LIMIT_MONTHS = 18;

	public function register_routes(): void {
		register_rest_route(
			Routes::REST_NAMESPACE,
			'/marina-map/calendar',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'index' ),
				'permission_callback' => array( $this, 'permission_public' ),
				'args'                => array(
					'property_id' => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
					'from'        => array(
						'type'     => 'string',
						'required' => true,
					),
					'months'      => array(
						'type'     => 'integer',
						'required' => false,
						'minimum'  => 1,
						'maximum'  => CalendarService::MAX_MONTHS,
						'default'  => 2,
					),
					'berth_id'    => array(
						'type'     => 'integer',
						'required' => false,
						'minimum'  => 1,
					),
					'session_key' => array(
						'type'     => 'string',
						'required' => false,
					),
				),
			)
		);
	}

	public function index( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		$property_id = (int) $request['property_id'];
		$properties  = Tables::properties();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		if ( null === $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d', $properties, $property_id ) ) ) {
			return $this->bad_request( __( 'Unknown property.', 'calendarista-marina-lite' ) );
		}

		$from = $this->clamp_from( (string) $request['from'] );
		if ( null === $from ) {
			return $this->bad_request( __( 'Invalid month. Expected Y-m-d.', 'calendarista-marina-lite' ) );
		}

		$window = CalendarService::window(
			$property_id,
			$from,
			(int) $request['months'],
			sanitize_text_field( (string) ( $request['session_key'] ?? '' ) ),
			(int) ( $request['berth_id'] ?? 0 )
		);

		return new \WP_REST_Response(
			array(
				'from'    => $window['from'],
				'months'  => $window['months'],
				// Echoed so the client knows whether it holds marina-level hints
				// or one berth's definitive nights.
				'berthId' => (int) ( $request['berth_id'] ?? 0 ),
				'types'   => $window['types'],
				'nights'  => self::as_objects( $window['nights'] ),
			),
			200
		);
	}

	/**
	 * Parses the requested month and pins it inside a sane horizon, so a
	 * crafted `from` cannot walk the calendar across centuries of empty
	 * months one request at a time.
	 */
	private function clamp_from( string $from ): ?string {
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $from ) ) {
			return null;
		}
		try {
			$month = ( new \DateTimeImmutable( $from ) )->modify( 'first day of this month' );
		} catch ( \Exception $e ) {
			return null;
		}

		$today   = new \DateTimeImmutable( 'today' );
		$floor   = $today->modify( '-' . self::WINDOW_LIMIT_MONTHS . ' months' )->modify( 'first day of this month' );
		$ceiling = $today->modify( '+' . self::WINDOW_LIMIT_MONTHS . ' months' )->modify( 'first day of this month' );

		if ( $month < $floor ) {
			$month = $floor;
		}
		if ( $month > $ceiling ) {
			$month = $ceiling;
		}

		return $month->format( 'Y-m-d' );
	}

	/**
	 * Flag maps are keyed by berth-type id. PHP would encode a map whose keys
	 * happen to run 0,1,2… as a JSON ARRAY, so each one is cast to an object
	 * and the client can index it by id unconditionally.
	 *
	 * @param array<string, array<string, array<int, int|bool>>> $nights
	 * @return array<string, object>
	 */
	private static function as_objects( array $nights ): array {
		$out = array();
		foreach ( $nights as $night => $flags ) {
			$entry = array();
			foreach ( $flags as $key => $map ) {
				$entry[ $key ] = (object) $map;
			}
			$out[ $night ] = (object) $entry;
		}
		return $out;
	}
}
