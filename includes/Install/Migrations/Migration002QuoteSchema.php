<?php
namespace CalendaristaMarina\Install\Migrations;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Install\SchemaCheck;
use CalendaristaMarina\Install\Tables;

/**
 * Quote-engine schema: length-of-stay tiers.
 *
 * Ported concept from Classic's pricing_scheme table (weekly/monthly rates
 * keyed by night count), reshaped for the marina model: a tier belongs
 * to a rate plan and fires by THRESHOLD (min_nights <= stay length, longest
 * threshold wins) rather than Classic's exact-day-count match, which forced
 * operators to enumerate every stay length one row at a time.
 *
 * Modes:
 *   percent_discount — amount% off the lodging subtotal ("10% off a week")
 *   flat_discount    — amount off the lodging subtotal
 *   nightly_override — lodging becomes nights x amount (a true weekly/
 *                      monthly nightly rate replacing the seasonal prices)
 *
 * Seasonal pricing itself needs no new table: cmr_rate_rules already IS the
 * per-night season model (date window + day-of-week mask + priority), which
 * is Appendix C.2's "change whole-range matching to per-night matching".
 */
final class Migration002QuoteSchema implements Migration {

	public function up( \wpdb $wpdb ): void {
		$charset   = $wpdb->get_charset_collate();
		$los_tiers = Tables::los_tiers();

		$sql = "CREATE TABLE IF NOT EXISTS {$los_tiers} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			rate_plan_id BIGINT UNSIGNED NOT NULL,
			min_nights SMALLINT UNSIGNED NOT NULL,
			mode VARCHAR(20) NOT NULL DEFAULT 'percent_discount',
			amount DECIMAL(12,2) NOT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NOT NULL,
			PRIMARY KEY (id),
			KEY plan_nights (rate_plan_id, min_nights)
		) ENGINE=InnoDB {$charset}";

		$wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared -- DDL from a trusted, versioned migration.
		SchemaCheck::ok( $wpdb, '002' );
	}
}
