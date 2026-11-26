<?php
namespace CalendaristaMarina\Rest;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Platform\Access;

/**
 * Plugin settings for the SPA's Settings screen.
 *
 * Writes require the MAIN ADMIN, not merely the access capability: the
 * capability is a grantable tier, and access-role changes are owner
 * decisions. The sibling products learned this the hard way — a
 * tier-guarded owner secret was once effectively public.
 */
final class SettingsController extends BaseController {

	public function register_routes(): void {
		register_rest_route(
			Routes::REST_NAMESPACE,
			'/settings',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'permission_admin' ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'permission_main_admin' ),
					'args'                => array(
						'general' => array(
							'type'     => 'object',
							'required' => true,
						),
					),
				),
			)
		);
	}

	public function permission_main_admin(): bool {
		return Access::current_user_is_main_admin();
	}


	public function index(): \WP_REST_Response {
		$settings = Access::get_settings();

		return new \WP_REST_Response(
			array(
				'general'        => $settings['general'],
				'availableRoles' => Access::get_available_roles(),
				'canEdit'        => Access::current_user_is_main_admin(),
			),
			200
		);
	}

	public function update( \WP_REST_Request $request ): \WP_REST_Response {
		$current = Access::get_settings();
		$general = is_array( $request['general'] ) ? $request['general'] : array();

		// Merge the payload over CURRENT settings, not over defaults —
		// sections this endpoint does not manage must survive a save
		// untouched.
		$merged             = $current;
		$merged['general']  = array_replace( $current['general'], $general );
		$sanitized          = Access::sanitize_settings( $merged );

		update_option( Access::SETTINGS_OPTION, $sanitized );
		Access::sync_role_capabilities( $sanitized['general']['accessRoles'] );

		return new \WP_REST_Response(
			array(
				'general'        => $sanitized['general'],
				'availableRoles' => Access::get_available_roles(),
				'canEdit'        => true,
			),
			200
		);
	}
}
