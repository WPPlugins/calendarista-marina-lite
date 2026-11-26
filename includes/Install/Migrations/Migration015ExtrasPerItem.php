<?php
namespace CalendaristaMarina\Install\Migrations;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Install\SchemaCheck;
use CalendaristaMarina\Install\Tables;

/**
 * Extras on multi-berth trips: a booked extra now belongs to one berth of
 * the trip (reservation_extras.reservation_item_id), so a group of three
 * berths can take a car on each and a dog on one, each priced and counted
 * for that berth's own nights.
 *
 * NULL = a row from before this migration (or an admin path that books one
 * berth): it belongs to the reservation as a whole, which for the
 * single-berth trips extras were limited to is the same thing.
 *
 * Guarded ALTER — a retried migration is a no-op.
 */
final class Migration015ExtrasPerItem implements Migration {

	public function up( \wpdb $wpdb ): void {
		$table = Tables::reservation_extras();
		if ( ! SchemaCheck::has_column( $wpdb, $table, 'reservation_item_id' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- versioned migration.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN reservation_item_id BIGINT UNSIGNED NULL', $table ) );
			SchemaCheck::ok( $wpdb, '015' );
		}
	}
}
