<?php
namespace CalendaristaMarina\Install\Migrations;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Install\SchemaCheck;
use CalendaristaMarina\Install\Tables;

/**
 * Repairs the open balance of front-desk bookings made on the priced path.
 *
 * Before this release the admin's "create reservation" (quoted by default) stored the
 * quote's post-deposit balance: 0 when the rate had no deposit, although the
 * desk had taken no money. Such a booking showed nothing owed and the desk
 * refused to record a payment on it.
 *
 * For a front-desk booking the balance is, by construction, total minus what
 * has been paid (desk payments lower it, refunds raise it, a reschedule
 * that changes the total resets it the same way). So the repair is exact:
 * only rows from the admin whose balance is BELOW that figure are raised to
 * it. Cancelled stays are left as they are. Re-running changes nothing.
 *
 * A correlated subquery rather than UPDATE … JOIN, so it also runs on the
 * SQLite that WordPress Playground uses.
 */
final class Migration021AdminBalances implements Migration {

	public function up( \wpdb $wpdb ): void {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- versioned migration.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET balance = ROUND(total - COALESCE((SELECT SUM(p.amount) FROM %i p WHERE p.reservation_id = %i.id AND p.status IN ('paid','refunded')), 0), 2)
				WHERE source = 'admin' AND status <> 'cancelled'
				AND balance < ROUND(total - COALESCE((SELECT SUM(p.amount) FROM %i p WHERE p.reservation_id = %i.id AND p.status IN ('paid','refunded')), 0), 2) - 0.005",
				Tables::reservations(),
				Tables::payments(),
				Tables::reservations(),
				Tables::payments(),
				Tables::reservations()
			)
		);
		SchemaCheck::ok( $wpdb, '021' );
	}
}
