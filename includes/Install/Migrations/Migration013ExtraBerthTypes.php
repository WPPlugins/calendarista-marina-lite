<?php
namespace CalendaristaMarina\Install\Migrations;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Install\SchemaCheck;
use CalendaristaMarina\Install\Tables;

/**
 * Which berth types an extra is offered on, and how many one booking may
 * take on each.
 *
 * The case that asked for it: "an extra car is fine on a hardstanding (up
 * to two), one on a grass berth, none on a tent berth". That is a per-type
 * RULE on an extra, so it is a row per (extra, type) — filtered on every
 * quote, which is exactly what the no-JSON-for-filtered-data rule is for.
 *
 * An extra with NO rows keeps today's meaning: offered on every type with
 * no per-type cap. Existing extras therefore behave exactly as before this
 * migration; nothing needs backfilling.
 *
 * max_quantity NULL = no cap beyond the extra's own stock. It applies to
 * the quantity a guest chooses (per-stay / per-night extras); per-person
 * extras take their count from the party, so for them a row only scopes.
 */
final class Migration013ExtraBerthTypes implements Migration {

	public function up( \wpdb $wpdb ): void {
		$charset = $wpdb->get_charset_collate();
		$table   = Tables::extra_berth_types();

		$sql = "CREATE TABLE IF NOT EXISTS {$table} (
			extra_id BIGINT UNSIGNED NOT NULL,
			berth_type_id BIGINT UNSIGNED NOT NULL,
			max_quantity INT UNSIGNED NULL,
			PRIMARY KEY (extra_id, berth_type_id),
			KEY berth_type_id (berth_type_id)
		) ENGINE=InnoDB {$charset}";

		$wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared -- DDL from a trusted, versioned migration.
		SchemaCheck::ok( $wpdb, '013' );
	}
}
