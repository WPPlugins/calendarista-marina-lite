<?php
/**
 * Access and settings helpers.
 *
 * @package CalendaristaMarina
 */

namespace CalendaristaMarina\Platform;

defined( 'ABSPATH' ) || exit;

/**
 * Handles role access and global settings defaults/sanitization.
 */
class Access {
	/**
	 * Option key for global plugin settings.
	 */
	const SETTINGS_OPTION = 'calendarista_marina_settings';

	/**
	 * Capability required to access the Calendarista Marina backend.
	 */
	const CAPABILITY = 'calendarista_marina_access';

	/**
	 * Returns default global settings.
	 *
	 * Deliberately minimal while the product is being scaffolded: new groups are
	 * added here first, then given sanitization below. sanitize_settings() merges
	 * stored values over these defaults, so a key that exists here always exists
	 * for callers — no isset() guards needed at read sites.
	 *
	 * @return array<string,mixed>
	 */
	public static function default_settings() {
		return array(
			'general' => array(
				'accessRoles' => array( 'administrator' ),
				// Per-property display label for a berth — "Site" in the US,
				// "Piazzola" in Italy. Empty string means "use the locale default".
				'berthLabel'  => '',
				// The site-wide brand color driving emails AND the guest map
				// (see Platform\Brand). '' = the shipped default.
				'accentColor' => '',
				// Whether the media library accepts an SVG marina plan. Off by
				// default; see Platform\SvgUploads for why it is gated and
				// sanitized rather than simply allowed.
				'allowSvgUploads' => false,
				// Guest map appearance: 'auto' follows each visitor's own OS
				// preference (prefers-color-scheme), 'light'/'dark' force one
				// look site-wide. FRONT-END ONLY by design — the admin SPA
				// never reads this.
				'mapTheme'    => 'auto',
				// Which extra details the guest checkout asks for (phone,
				// plates, arrival time, requests, terms) — see
				// Domain\Booking\GuestDetails for the modes and defaults.
				'checkoutFields' => \CalendaristaMarina\Domain\Booking\GuestDetails::default_config(),
			),
			/*
			 * Sender identity + per-template overrides for the mailer. Empty
			 * strings mean "use the WordPress/site default"; empty template
			 * overrides fall through to the shipped defaults so plugin updates
			 * can improve them without stomping operator edits.
			 */
			'emails'   => array(
				'fromName'        => '',
				'fromAddress'     => '',
				'operatorAddress' => '',
				'templates'       => array(),
			),
		);
	}

	/**
	 * Returns all available WP roles as key/label objects.
	 *
	 * @return array<int,array{key:string,label:string}>
	 */
	public static function get_available_roles() {
		$wp_roles = wp_roles();
		$items    = array();

		if ( ! $wp_roles || empty( $wp_roles->roles ) || ! is_array( $wp_roles->roles ) ) {
			return $items;
		}

		foreach ( $wp_roles->roles as $key => $role ) {
			$items[] = array(
				'key'   => (string) $key,
				'label' => translate_user_role( isset( $role['name'] ) ? (string) $role['name'] : (string) $key ),
			);
		}

		return $items;
	}

	/**
	 * Returns sanitized settings merged with defaults.
	 *
	 * @param mixed $raw Raw settings value.
	 *
	 * @return array<string,mixed>
	 */
	public static function sanitize_settings( $raw ) {
		$defaults = self::default_settings();
		$raw      = is_array( $raw ) ? $raw : array();

		$settings = array_replace_recursive( $defaults, $raw );

		$valid_roles = array();
		$wp_roles    = wp_roles();
		if ( $wp_roles && is_array( $wp_roles->roles ) ) {
			$valid_roles = array_keys( $wp_roles->roles );
		}

		$roles = isset( $settings['general']['accessRoles'] ) && is_array( $settings['general']['accessRoles'] )
			? $settings['general']['accessRoles']
			: array();
		$roles = array_values(
			array_unique(
				array_filter(
					array_map( 'sanitize_key', $roles ),
					function ( $role ) use ( $valid_roles ) {
						return in_array( $role, $valid_roles, true );
					}
				)
			)
		);

		// Never lock out administrators.
		if ( ! in_array( 'administrator', $roles, true ) ) {
			$roles[] = 'administrator';
		}
		$settings['general']['accessRoles'] = $roles;

		// Plain text label; empty means locale default, so no fallback is forced here.
		$settings['general']['berthLabel'] = trim(
			sanitize_text_field( (string) ( $settings['general']['berthLabel'] ?? '' ) )
		);

		// Hex only ('' = the shipped default) — this string lands inside style
		// attributes in outgoing email and inline CSS on the guest map.
		$accent                             = strtolower( trim( (string) ( $settings['general']['accentColor'] ?? '' ) ) );
		$settings['general']['accentColor'] = Brand::is_hex( $accent ) ? $accent : '';

		$settings['general']['allowSvgUploads'] = ! empty( $settings['general']['allowSvgUploads'] );

		// Whitelist; anything else falls back to following the visitor's device.
		$map_theme                       = strtolower( trim( (string) ( $settings['general']['mapTheme'] ?? 'auto' ) ) );
		$settings['general']['mapTheme'] = in_array( $map_theme, array( 'auto', 'light', 'dark' ), true ) ? $map_theme : 'auto';

		$settings['general']['checkoutFields'] = \CalendaristaMarina\Domain\Booking\GuestDetails::sanitize_config( $settings['general']['checkoutFields'] ?? null );


		$emails                = is_array( $settings['emails'] ?? null ) ? $settings['emails'] : array();
		$sanitized_templates   = array();
		$valid_template_types  = array( 'guest_confirmation', 'guest_cancellation', 'operator_notification' );
		foreach ( is_array( $emails['templates'] ?? null ) ? $emails['templates'] : array() as $type => $template ) {
			if ( ! in_array( (string) $type, $valid_template_types, true ) || ! is_array( $template ) ) {
				continue;
			}
			$sanitized_templates[ (string) $type ] = array(
				'subject' => sanitize_text_field( (string) ( $template['subject'] ?? '' ) ),
				'body'    => wp_kses_post( (string) ( $template['body'] ?? '' ) ),
				'enabled' => ! isset( $template['enabled'] ) || ! empty( $template['enabled'] ),
			);
		}
		$settings['emails'] = array(
			'fromName'        => sanitize_text_field( (string) ( $emails['fromName'] ?? '' ) ),
			'fromAddress'     => sanitize_email( (string) ( $emails['fromAddress'] ?? '' ) ),
			'operatorAddress' => sanitize_email( (string) ( $emails['operatorAddress'] ?? '' ) ),
			'templates'       => $sanitized_templates,
		);


		return $settings;
	}

	/**
	 * Returns settings from storage with defaults/sanitization.
	 *
	 * @return array<string,mixed>
	 */
	public static function get_settings() {
		$raw = get_option( self::SETTINGS_OPTION, array() );
		return self::sanitize_settings( $raw );
	}

	/**
	 * Syncs the backend access capability on all WP roles.
	 *
	 * @param array<int,string> $allowed_roles Roles that should have access.
	 *
	 * @return void
	 */
	public static function sync_role_capabilities( array $allowed_roles ) {
		$wp_roles = wp_roles();

		if ( ! $wp_roles || empty( $wp_roles->roles ) || ! is_array( $wp_roles->roles ) ) {
			return;
		}

		$allowed = array_values( array_unique( array_map( 'sanitize_key', $allowed_roles ) ) );

		if ( ! in_array( 'administrator', $allowed, true ) ) {
			$allowed[] = 'administrator';
		}

		foreach ( array_keys( $wp_roles->roles ) as $role_key ) {
			$role = get_role( $role_key );
			if ( ! $role ) {
				continue;
			}

			if ( in_array( $role_key, $allowed, true ) ) {
				$role->add_cap( self::CAPABILITY );
			} else {
				$role->remove_cap( self::CAPABILITY );
			}
		}
	}

	/**
	 * Ensures role capability state matches stored settings.
	 *
	 * @return void
	 */
	public static function ensure_default_capabilities() {
		$settings = self::get_settings();
		$roles    = isset( $settings['general']['accessRoles'] ) && is_array( $settings['general']['accessRoles'] )
			? $settings['general']['accessRoles']
			: array( 'administrator' );

		self::sync_role_capabilities( $roles );
	}

	/**
	 * Checks if current user has Calendarista Marina backend access.
	 *
	 * @return bool
	 */
	public static function current_user_has_access() {
		return current_user_can( self::CAPABILITY );
	}

	/**
	 * Checks if current user is the primary administrator for destructive actions.
	 *
	 * On multisite this requires super admin privileges. On single-site installs
	 * this requires administrator-level management capabilities.
	 *
	 * @return bool
	 */
	public static function current_user_is_main_admin() {
		if ( is_multisite() ) {
			return is_super_admin();
		}

		return current_user_can( 'manage_options' );
	}

	/**
	 * Checks whether the destructive delete/reset feature is offered on this install.
	 *
	 * Companion plugins that own the install's data — a demo showcase seeder, for
	 * example — turn this off so the state they manage cannot be wiped from the admin
	 * UI or the REST API. This is a feature switch, not a capability check: it stacks
	 * on top of the main-admin requirement rather than replacing it, and a filter may
	 * answer differently per user. Call it in a request context where the current
	 * user is established.
	 *
	 * @return bool
	 */
	public static function reset_is_available() {
		/**
		 * Filters whether the Delete & Reset screen and its REST endpoint are available.
		 *
		 * @param bool $available Whether plugin reset is offered. Default true.
		 */
		return (bool) apply_filters( 'calendarista_marina_reset_available', true );
	}
}
