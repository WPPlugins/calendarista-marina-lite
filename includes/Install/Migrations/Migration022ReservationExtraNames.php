<?php
namespace CalendaristaMarina\Install\Migrations;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Install\SchemaCheck;
use CalendaristaMarina\Install\Tables;

/**
 * Booked extras keep their name.
 *
 * cmr_reservation_extras stored only the extra's id, and every reader joined
 * cmr_extras for the name. Deleting an extra therefore blanked it out of
 * every past booking: a re-sent confirmation email showed a nameless line.
 * The name is now stored with the booked line; readers prefer the live name
 * and fall back to the stored one. Existing rows are filled from the extras
 * that still exist.
 *
 * Guarded ALTER; the backfill only touches empty names, so a re-run changes
 * nothing.
 */
final class Migration022ReservationExtraNames implements Migration {

	public function up( \wpdb $wpdb ): void {
		$table = Tables::reservation_extras();
		if ( ! SchemaCheck::has_column( $wpdb, $table, 'name' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- versioned migration.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN name VARCHAR(190) NOT NULL DEFAULT \'\'', $table ) );
			SchemaCheck::ok( $wpdb, '022' );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- versioned migration.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET name = COALESCE((SELECT e.name FROM %i e WHERE e.id = %i.extra_id), '') WHERE name = ''", $table, Tables::extras(), $table ) );
		SchemaCheck::ok( $wpdb, '022' );
	}
}
