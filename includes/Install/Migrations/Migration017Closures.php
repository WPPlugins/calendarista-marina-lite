<?php
namespace CalendaristaMarina\Install\Migrations;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Install\SchemaCheck;
use CalendaristaMarina\Install\Tables;

/**
 * Closures: nights the marina itself takes off sale — a flooded berth, a
 * maintenance week, the whole marina shut for a private event.
 *
 * Stored like every other occupancy in this plugin, as HALF-OPEN NIGHT
 * RANGES [arrival, departure), so the overlap predicate and the index shape
 * are the ones reservations, holds and channel blocks already use. The
 * whole-day form the operator thinks in (closed 24 to 26 November) is a
 * mapping done in Domain\Availability\Closures, not a second shape here.
 *
 * berth_id NULL means the closure is not tied to one berth: with a
 * property_id it covers that marina, with neither it covers every marina.
 * A per-berth row also records its berth's property_id, so the marina map's
 * per-property query needs no join.
 *
 * Shared by both editions on purpose: the availability checks read this
 * table on every path that takes inventory, and a site that moves between
 * the editions keeps its database, so an edition that ignored it would sell
 * nights the operator closed.
 */
final class Migration017Closures implements Migration {

	public function up( \wpdb $wpdb ): void {
		$charset  = $wpdb->get_charset_collate();
		$closures = Tables::closures();

		$sql = "CREATE TABLE IF NOT EXISTS {$closures} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			property_id BIGINT UNSIGNED NULL,
			berth_id BIGINT UNSIGNED NULL,
			arrival DATE NOT NULL,
			departure DATE NOT NULL,
			note VARCHAR(190) NOT NULL DEFAULT '',
			created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			KEY berth_range (berth_id, arrival, departure),
			KEY property_range (property_id, arrival, departure)
		) ENGINE=InnoDB {$charset}";

		$wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared -- DDL from a trusted, versioned migration.
		SchemaCheck::ok( $wpdb, '017' );
	}
}
