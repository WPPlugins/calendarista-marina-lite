<?php
namespace CalendaristaMarina\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Which database WordPress is running on.
 *
 * The plugin is written for MySQL/MariaDB with InnoDB, whose row locks and
 * transactions are what make a double booking impossible. WordPress can
 * also run on SQLite through the SQLite Database Integration drop-in — that
 * is what WordPress Playground uses — and SQLite gives the same guarantee a
 * different way: it lets only one connection write to the whole database at
 * a time, so two bookings for the last berth are settled one after the
 * other, and the UNIQUE (berth_id, night) key still refuses the loser. On
 * SQLite the InnoDB check is therefore not a requirement.
 */
final class Database {

	public static function is_sqlite(): bool {
		if ( defined( 'DB_ENGINE' ) && 'sqlite' === strtolower( (string) DB_ENGINE ) ) {
			return true;
		}
		global $wpdb;
		return is_object( $wpdb ) && false !== stripos( get_class( $wpdb ), 'sqlite' );
	}
}
