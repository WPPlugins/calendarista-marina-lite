<?php
namespace CalendaristaMarina\Install;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Platform\Access;
use CalendaristaMarina\Plugin;

/**
 * Activation / deactivation lifecycle.
 *
 * Activation refuses to proceed without InnoDB: the double-booking guarantee
 * is the UNIQUE(berth_id, night) constraint applied inside an explicit
 * transaction, and MyISAM has neither transactions nor row locks. Running on
 * MyISAM would not be a degraded mode — it would be silently broken in
 * exactly the peak-season concurrency scenario the product exists to handle.
 */
final class Activator {

	public static function activate(): void {
		global $wpdb;

		if ( version_compare( PHP_VERSION, '8.1', '<' ) ) {
			self::abort(
				sprintf(
					/* translators: %s: current PHP version */
					__( 'Calendarista Marina requires PHP 8.1 or newer. This server runs PHP %s.', 'calendarista-marina-lite' ),
					PHP_VERSION
				)
			);
		}

		if ( ! \CalendaristaMarina\Support\Database::is_sqlite() && ! self::innodb_available() ) {
			self::abort(
				__( 'Calendarista Marina requires the InnoDB storage engine, which this MySQL/MariaDB server does not provide. InnoDB transactions are what make double-bookings impossible, so the plugin will not run without it.', 'calendarista-marina-lite' )
			);
		}

		Migrator::migrate();
		Access::sync_role_capabilities( Access::get_settings()['general']['accessRoles'] );

		if ( ! wp_next_scheduled( Plugin::CRON_HOLD_EXPIRY ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, Plugin::CRON_INTERVAL, Plugin::CRON_HOLD_EXPIRY );
		}
	}

	public static function deactivate(): void {
		Plugin::clear_cron_schedules();
	}

	/**
	 * True when InnoDB is reported as a usable engine.
	 *
	 * SHOW ENGINES is preferred over checking default_storage_engine: the
	 * default may be something else while InnoDB is still available, and our
	 * CREATE TABLE statements request ENGINE=InnoDB explicitly.
	 */
	private static function innodb_available(): bool {
		global $wpdb;

		$engines = $wpdb->get_results( 'SHOW ENGINES', ARRAY_A );
		if ( ! is_array( $engines ) ) {
			return false;
		}
		foreach ( $engines as $engine ) {
			$name    = isset( $engine['Engine'] ) ? strtolower( (string) $engine['Engine'] ) : '';
			$support = isset( $engine['Support'] ) ? strtoupper( (string) $engine['Support'] ) : '';
			if ( 'innodb' === $name && in_array( $support, array( 'YES', 'DEFAULT' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	private static function abort( string $message ): void {
		deactivate_plugins( plugin_basename( CALENDARISTA_MARINA_PLUGIN_FILE ) );
		wp_die(
			esc_html( $message ),
			esc_html__( 'Plugin activation failed', 'calendarista-marina-lite' ),
			array( 'back_link' => true )
		);
	}
}
