<?php
namespace CalendaristaMarina\Install\Migrations;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Install\SchemaCheck;
use CalendaristaMarina\Install\Tables;

/**
 * Book-by-type with late assignment.
 *
 * berth_types.booking_mode: 'berth' (default — the guest books THAT berth,
 * guaranteed) or 'type' (the guest books the type; the marina assigns the
 * berth). Existing types keep 'berth', so nothing changes until an operator
 * opts a type in.
 *
 * reservation_items.assignment: 'fixed' (default — a berth someone chose)
 * or 'auto' (a provisional berth the system picked for a type booking,
 * which staff may move before arrival). The column the original schema
 * reserved for this — a NULL berth_id — is deliberately NOT used: a
 * berth-less item would sit outside cmr_berth_nights, the one hard
 * double-booking guarantee. A type booking always holds a real berth.
 *
 * Each ALTER is guarded so a retried migration is a no-op.
 */
final class Migration014BookByType implements Migration {

	public function up( \wpdb $wpdb ): void {
		$types = Tables::berth_types();
		$items = Tables::reservation_items();
		if ( ! SchemaCheck::has_column( $wpdb, $types, 'booking_mode' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- versioned migration.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN booking_mode VARCHAR(10) NOT NULL DEFAULT \'berth\'', $types ) );
			SchemaCheck::ok( $wpdb, '014' );
		}
		if ( ! SchemaCheck::has_column( $wpdb, $items, 'assignment' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- versioned migration.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN assignment VARCHAR(10) NOT NULL DEFAULT \'fixed\'', $items ) );
			SchemaCheck::ok( $wpdb, '014' );
		}
	}
}
