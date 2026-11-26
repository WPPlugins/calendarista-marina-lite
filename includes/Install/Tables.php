<?php
namespace CalendaristaMarina\Install;

defined( 'ABSPATH' ) || exit;

/**
 * Central registry of the plugin's table names.
 *
 * Every query site gets its table name from here, never by concatenating
 * strings locally — so a rename, and tooling like the trash/reset system,
 * has exactly one source of truth to read.
 *
 * Naming: the `cmr_` prefix keeps these visually distinct from the
 * calendarista_* tables of Solo/Classic, which may share the same database.
 * Note the deliberate vocabulary: a bookable spot is a "berth" everywhere in
 * code — never "site", which collides with both the WordPress multisite
 * `site_id` concept and the everyday meaning of a WordPress install.
 */
final class Tables {

	/**
	 * Business-table suffixes, without the WordPress prefix.
	 *
	 * Order matters for creation (referenced-before-referencing reads better
	 * in the schema dump) but not for correctness — no SQL-level foreign keys
	 * are declared, matching WordPress convention.
	 *
	 * @return string[]
	 */
	public static function suffixes(): array {
		return array(
			'cmr_properties',
			'cmr_berth_types',
			'cmr_berths',
			'cmr_berth_attributes',
			'cmr_guests',
			'cmr_reservations',
			'cmr_reservation_items',
			'cmr_berth_nights',
			'cmr_holds',
			'cmr_rate_plans',
			'cmr_rate_rules',
			'cmr_los_tiers',
			'cmr_extras',
			'cmr_extra_berth_types',
			'cmr_reservation_extras',
			'cmr_payments',
			'cmr_audit',
			'cmr_ical_feeds',
			'cmr_ical_blocks',
			'cmr_closures',
		);
	}

	public static function properties(): string {
		return self::full( 'cmr_properties' );
	}

	public static function berth_types(): string {
		return self::full( 'cmr_berth_types' );
	}

	public static function berths(): string {
		return self::full( 'cmr_berths' );
	}

	public static function berth_attributes(): string {
		return self::full( 'cmr_berth_attributes' );
	}

	public static function guests(): string {
		return self::full( 'cmr_guests' );
	}

	public static function reservations(): string {
		return self::full( 'cmr_reservations' );
	}

	public static function reservation_items(): string {
		return self::full( 'cmr_reservation_items' );
	}

	public static function berth_nights(): string {
		return self::full( 'cmr_berth_nights' );
	}

	public static function holds(): string {
		return self::full( 'cmr_holds' );
	}

	public static function rate_plans(): string {
		return self::full( 'cmr_rate_plans' );
	}

	public static function rate_rules(): string {
		return self::full( 'cmr_rate_rules' );
	}

	public static function los_tiers(): string {
		return self::full( 'cmr_los_tiers' );
	}

	public static function extras(): string {
		return self::full( 'cmr_extras' );
	}

	public static function extra_berth_types(): string {
		return self::full( 'cmr_extra_berth_types' );
	}

	public static function reservation_extras(): string {
		return self::full( 'cmr_reservation_extras' );
	}

	public static function payments(): string {
		return self::full( 'cmr_payments' );
	}


	public static function audit(): string {
		return self::full( 'cmr_audit' );
	}

	public static function ical_feeds(): string {
		return self::full( 'cmr_ical_feeds' );
	}

	public static function ical_blocks(): string {
		return self::full( 'cmr_ical_blocks' );
	}

	public static function closures(): string {
		return self::full( 'cmr_closures' );
	}


	private static function full( string $suffix ): string {
		global $wpdb;
		return $wpdb->prefix . $suffix;
	}
}
