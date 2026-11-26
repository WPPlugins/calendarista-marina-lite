<?php
namespace CalendaristaMarina\Rest;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Domain\Setup\ChecklistService;
use CalendaristaMarina\Domain\Setup\DemoMarina;
use CalendaristaMarina\Domain\Setup\SetupService;
use CalendaristaMarina\Install\Tables;

/**
 * GET  /setup/presets — the wizard's starting values (translated names,
 *                       counts, prices) so the SPA never duplicates them.
 * POST /setup         — build a marina from the wizard's answers.
 * GET  /setup/checklist — the Dashboard's "Get your marina ready" steps.
 * POST /setup/checklist — hide or show that card for one marina.
 * POST /setup/page      — draft booking page for a marina that has none.
 * GET|POST|DELETE /setup/demo — the Saltmere demo marina: is it loaded,
 *                       load it, remove it (DemoMarina).
 *
 * Same permission as creating a property on the Properties screen.
 */
final class SetupController extends BaseController {

	public function register_routes(): void {
		register_rest_route(
			Routes::REST_NAMESPACE,
			'/setup/presets',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'presets' ),
				'permission_callback' => array( $this, 'permission_admin' ),
			)
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/setup',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create' ),
				'permission_callback' => array( $this, 'permission_admin' ),
				'args'                => array(
					'name'       => array(
						'type'     => 'string',
						'required' => true,
					),
					'currency'   => array(
						'type'     => 'string',
						'required' => false,
					),
					'berthLabel' => array(
						'type'     => 'string',
						'required' => false,
					),
					'types'      => array(
						'type'     => 'array',
						'required' => true,
					),
					'extras'     => array(
						'type'     => 'array',
						'required' => false,
					),
					'createPage' => array(
						'type'     => 'boolean',
						'required' => false,
						'default'  => true,
					),
				),
			)
		);

		$property_arg = array(
			'property_id' => array(
				'type'     => 'integer',
				'required' => true,
				'minimum'  => 1,
			),
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/setup/checklist',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'checklist' ),
					'permission_callback' => array( $this, 'permission_admin' ),
					'args'                => $property_arg,
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'hide_checklist' ),
					'permission_callback' => array( $this, 'permission_admin' ),
					'args'                => $property_arg + array(
						'hidden' => array(
							'type'     => 'boolean',
							'required' => true,
						),
					),
				),
			)
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/setup/demo',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'demo' ),
					'permission_callback' => array( $this, 'permission_admin' ),
				),
				array(
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'load_demo' ),
					'permission_callback' => array( $this, 'permission_admin' ),
				),
				array(
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'remove_demo' ),
					'permission_callback' => array( $this, 'permission_admin' ),
				),
			)
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/setup/page',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'page' ),
				'permission_callback' => array( $this, 'permission_admin' ),
				'args'                => $property_arg,
			)
		);
	}

	public function presets(): \WP_REST_Response {
		$types = array();
		foreach ( SetupService::type_presets() as $key => $preset ) {
			$types[] = array(
				'key'         => $key,
				'name'        => $preset['name'],
				'description' => $preset['description'],
				'count'       => $preset['count'],
				'price'       => $preset['price'],
				'pricingBasis' => $preset['pricingBasis'],
				'bookingMode' => $preset['bookingMode'],
			);
		}
		$extras = array();
		foreach ( SetupService::extra_presets() as $key => $preset ) {
			$extras[] = array( 'key' => $key ) + $preset;
		}
		return new \WP_REST_Response(
			array(
				'types'  => $types,
				'extras' => $extras,
			),
			200
		);
	}

	public function create( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$result = SetupService::create(
				array(
					'name'       => (string) $request['name'],
					'currency'   => (string) ( $request['currency'] ?? '' ),
					'berthLabel' => (string) ( $request['berthLabel'] ?? '' ),
					'types'      => is_array( $request['types'] ) ? $request['types'] : array(),
					'extras'     => is_array( $request['extras'] ?? null ) ? $request['extras'] : array(),
					'createPage' => (bool) $request['createPage'],
				)
			);
		} catch ( \InvalidArgumentException $e ) {
			return $this->bad_request( self::message_of( $e ) );
		}
		return new \WP_REST_Response( $result, 201 );
	}

	public function checklist( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$property_id = (int) $request['property_id'];
		if ( null === $this->marina_name( $property_id ) ) {
			return $this->bad_request( __( 'Unknown marina.', 'calendarista-marina-lite' ) );
		}
		return new \WP_REST_Response( ChecklistService::for_property( $property_id ), 200 );
	}

	public function hide_checklist( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$property_id = (int) $request['property_id'];
		if ( null === $this->marina_name( $property_id ) ) {
			return $this->bad_request( __( 'Unknown marina.', 'calendarista-marina-lite' ) );
		}
		ChecklistService::set_hidden( $property_id, (bool) $request['hidden'] );
		return new \WP_REST_Response( ChecklistService::for_property( $property_id ), 200 );
	}

	public function page( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$property_id = (int) $request['property_id'];
		$name        = $this->marina_name( $property_id );
		if ( null === $name ) {
			return $this->bad_request( __( 'Unknown marina.', 'calendarista-marina-lite' ) );
		}
		// One page is enough: a second click edits the page that exists.
		if ( ChecklistService::booking_page( $property_id )['id'] <= 0 ) {
			if ( SetupService::draft_page( $property_id, $name )['pageId'] <= 0 ) {
				return $this->bad_request( __( 'The page could not be created. Add the Marina map block to a page yourself.', 'calendarista-marina-lite' ) );
			}
		}
		return new \WP_REST_Response( ChecklistService::for_property( $property_id ), 201 );
	}

	private function marina_name( int $property_id ): ?string {
		global $wpdb;
		$properties = Tables::properties();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$name = $wpdb->get_var( $wpdb->prepare( 'SELECT name FROM %i WHERE id = %d', $properties, $property_id ) );
		return null === $name ? null : (string) $name;
	}

	public function demo(): \WP_REST_Response {
		return new \WP_REST_Response( array( 'propertyId' => DemoMarina::property_id() ), 200 );
	}

	public function load_demo(): \WP_REST_Response|\WP_Error {
		// ~90 bookings through the real booking path: give it time.
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		try {
			$result = DemoMarina::load();
		} catch ( \RuntimeException $e ) {
			return $this->conflict( self::message_of( $e ) );
		}
		return new \WP_REST_Response( $result, 201 );
	}

	public function remove_demo(): \WP_REST_Response|\WP_Error {
		if ( ! DemoMarina::remove() ) {
			return $this->bad_request( __( 'The demo marina could not be removed.', 'calendarista-marina-lite' ) );
		}
		return new \WP_REST_Response( array( 'removed' => true ), 200 );
	}
}
