<?php
namespace CalendaristaMarina\Install;

defined( 'ABSPATH' ) || exit;

/**
 * Schema questions a migration asks, in the two forms dbDelta() itself uses
 * (DESCRIBE and SHOW INDEX FROM), because those are the ones every database
 * WordPress runs on answers: MySQL, MariaDB and the SQLite translator that
 * WordPress Playground uses. information_schema is MySQL-only.
 *
 * A failed statement throws instead of stopping the request: Migrator records
 * the error, stops at that migration and tells the administrator, so neither
 * activation nor any page load dies half-way.
 */
final class SchemaCheck {

	public static function has_column( \wpdb $wpdb, string $table, string $column ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema probe during a migration.
		$columns = $wpdb->get_col( $wpdb->prepare( 'DESCRIBE %i', $table ), 0 );
		return in_array( $column, array_map( 'strval', (array) $columns ), true );
	}

	public static function has_index( \wpdb $wpdb, string $table, string $index ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- schema probe during a migration.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ), ARRAY_A );
		foreach ( (array) $rows as $row ) {
			if ( isset( $row['Key_name'] ) && $index === (string) $row['Key_name'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Throws when the last statement failed.
	 *
	 * @throws \RuntimeException With the migration number and the database's message.
	 */
	public static function ok( \wpdb $wpdb, string $migration ): void {
		$error = (string) $wpdb->last_error;
		if ( '' !== $error ) {
			/* translators: 1: migration number, 2: the database error */
			throw new \RuntimeException( esc_html( sprintf( __( 'Calendarista Marina could not update its database (step %1$s): %2$s', 'calendarista-marina-lite' ), $migration, $error ) ) );
		}
	}

	private function __construct() {
	}
}
