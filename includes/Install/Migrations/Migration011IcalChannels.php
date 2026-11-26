<?php
namespace CalendaristaMarina\Install\Migrations;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Install\SchemaCheck;
use CalendaristaMarina\Install\Tables;

/**
 * iCal channel sync: publish a berth's busy nights, and subscribe to
 * someone else's.
 *
 * Two tables, because the two directions have genuinely different needs.
 *
 * EXPORT needs no table at all. A feed URL is derived — berth id plus an
 * HMAC over a site secret — so there is no row to keep in step with the
 * berth, nothing to clean up when a berth is deleted, and revoking every
 * published URL at once is a matter of rotating one option.
 *
 * IMPORT needs both. cmr_ical_feeds is the subscription an operator
 * configures, and it carries the outcome of the last poll: a feed that has
 * been failing for a week is the failure mode of the entire feature, so
 * "when did this last work" is a column, not a log line.
 *
 * cmr_ical_blocks stores what came back, as HALF-OPEN RANGES rather than one
 * row per night — the same [arrival, departure) shape as reservations and
 * holds, so the overlap predicate and the index shape are the ones already
 * used everywhere else in this plugin.
 */
final class Migration011IcalChannels implements Migration {

	public function up( \wpdb $wpdb ): void {
		$charset = $wpdb->get_charset_collate();
		$feeds   = Tables::ical_feeds();
		$blocks  = Tables::ical_blocks();

		/*
		 * last_error is sized, not TEXT: it holds a message shown in a table
		 * cell, and an unbounded remote error string does not belong in a
		 * column that every feed list query reads.
		 */
		$sql = "CREATE TABLE IF NOT EXISTS {$feeds} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			property_id BIGINT UNSIGNED NOT NULL,
			berth_id BIGINT UNSIGNED NOT NULL,
			label VARCHAR(100) NOT NULL DEFAULT '',
			url TEXT NOT NULL,
			status VARCHAR(12) NOT NULL DEFAULT 'active',
			last_synced_at DATETIME NULL,
			last_status VARCHAR(12) NOT NULL DEFAULT '',
			last_error VARCHAR(255) NOT NULL DEFAULT '',
			last_event_count INT UNSIGNED NOT NULL DEFAULT 0,
			last_conflict_count INT UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			KEY property_id (property_id),
			KEY berth_id (berth_id),
			KEY due (status, last_synced_at)
		) ENGINE=InnoDB {$charset}";

		$wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared -- DDL from a trusted, versioned migration.
		SchemaCheck::ok( $wpdb, '011' );

		/*
		 * The unique key carries `arrival` as well as the remote UID: a
		 * recurring VEVENT legitimately repeats its UID across instances, and
		 * a feed that does that must not silently lose all but one of them.
		 *
		 * uid is 191 characters because a remote UID can be long and this is
		 * a utf8mb4 index; the berth_range key is what queries actually use.
		 */
		$sql = "CREATE TABLE IF NOT EXISTS {$blocks} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			feed_id BIGINT UNSIGNED NOT NULL,
			property_id BIGINT UNSIGNED NOT NULL,
			berth_id BIGINT UNSIGNED NOT NULL,
			uid VARCHAR(191) NOT NULL DEFAULT '',
			summary VARCHAR(190) NOT NULL DEFAULT '',
			arrival DATE NOT NULL,
			departure DATE NOT NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			KEY berth_range (berth_id, arrival, departure),
			KEY property_range (property_id, arrival, departure),
			KEY feed_id (feed_id),
			UNIQUE KEY feed_event (feed_id, uid, arrival)
		) ENGINE=InnoDB {$charset}";

		$wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared -- DDL from a trusted, versioned migration.
		SchemaCheck::ok( $wpdb, '011' );
	}
}
