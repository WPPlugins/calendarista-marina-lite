<?php
namespace CalendaristaMarina\Install;

defined( 'ABSPATH' ) || exit;

/**
 * Numbered, run-once schema migrations.
 *
 * Neither older Calendarista product has versioned migrations — Solo re-runs
 * dbDelta on every request and patches columns ad hoc, which works for four
 * tables and would not survive this plugin's ~16. Here every schema change is
 * a numbered class run exactly once, tracked in one option, so any install at
 * any age converges deterministically on the current schema.
 *
 * Migrations use plain CREATE TABLE / ALTER TABLE, not dbDelta: because each
 * migration runs once, dbDelta's diffing (and its brittle formatting rules
 * around composite keys) buys nothing.
 */
final class Migrator {

	public const SCHEMA_OPTION = 'calendarista_marina_schema_version';

	/** The message of a database update that failed, shown to administrators until one succeeds. */
	public const FAILURE_OPTION = 'calendarista_marina_schema_failure';

	/**
	 * Ordered migration registry. Append only — never renumber or edit a
	 * migration that may have shipped; correct mistakes with a new migration.
	 *
	 * @return array<int, class-string<Migrations\Migration>>
	 */
	private static function registry(): array {
		return array(
			1 => Migrations\Migration001CoreSchema::class,
			2 => Migrations\Migration002QuoteSchema::class,
			3 => Migrations\Migration003MapConfig::class,
			6 => Migrations\Migration006Compliance::class,
			9 => Migrations\Migration009BerthTypePhotos::class,
			10 => Migrations\Migration010BerthTypeColor::class,
			11 => Migrations\Migration011IcalChannels::class,
			13 => Migrations\Migration013ExtraBerthTypes::class,
			14 => Migrations\Migration014BookByType::class,
			15 => Migrations\Migration015ExtrasPerItem::class,
			17 => Migrations\Migration017Closures::class,
			19 => Migrations\Migration019VesselDimensions::class,
			20 => Migrations\Migration020LengthPricing::class,
			21 => Migrations\Migration021AdminBalances::class,
			22 => Migrations\Migration022ReservationExtraNames::class,
		);
	}

	public static function current_version(): int {
		return (int) get_option( self::SCHEMA_OPTION, 0 );
	}

	public static function target_version(): int {
		$versions = array_keys( self::registry() );
		return empty( $versions ) ? 0 : max( $versions );
	}

	/**
	 * Cheap per-request check wired to init: runs pending migrations after an
	 * in-place plugin update, where the activation hook never fires.
	 */
	public static function maybe_upgrade(): void {
		if ( self::current_version() < self::target_version() ) {
			self::migrate();
		}
		if ( get_option( \CalendaristaMarina\Plugin::VERSION_OPTION ) !== CALENDARISTA_MARINA_VERSION ) {
			update_option( \CalendaristaMarina\Plugin::VERSION_OPTION, CALENDARISTA_MARINA_VERSION, true );
		}
	}

	/**
	 * Run every migration unconditionally, ignoring the recorded version.
	 *
	 * Exists for the trash/reset restore path: after tables are renamed back
	 * from trash, the restored schema-version option may claim migrations
	 * already ran while a table is genuinely missing. Safe because every
	 * migration statement is idempotent by contract (see Migration).
	 */
	public static function install_schema(): void {
		global $wpdb;

		foreach ( self::registry() as $class ) {
			( new $class() )->up( $wpdb );
		}
		update_option( self::SCHEMA_OPTION, self::target_version(), true );
	}

	public static function migrate(): void {
		global $wpdb;

		$current = self::current_version();

		foreach ( self::registry() as $version => $class ) {
			if ( $version <= $current ) {
				continue;
			}

			/*
			 * MySQL DDL auto-commits, so a migration is not atomic — a failed
			 * statement leaves earlier statements applied. Recording the
			 * version only after every statement succeeded means a re-run
			 * retries the whole migration; individual statements are written
			 * to be safe to repeat (CREATE TABLE IF NOT EXISTS).
			 */
			try {
				( new $class() )->up( $wpdb );
			} catch ( \RuntimeException $e ) {
				// Stop here, before recording the version, so the next load
				// retries this migration; tell the administrator rather than
				// stopping activation or the page with an error screen.
				update_option( self::FAILURE_OPTION, $e->getMessage(), false );
				return;
			}

			update_option( self::SCHEMA_OPTION, $version, true );
			$current = $version;
		}
		delete_option( self::FAILURE_OPTION );
	}

	/** The administrator's notice while a database update is failing. */
	public static function render_failure_notice(): void {
		$message = (string) get_option( self::FAILURE_OPTION, '' );
		if ( '' === $message || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( wp_specialchars_decode( $message, ENT_QUOTES ) ) );
	}
}
