<?php
namespace CalendaristaMarina\Install\Migrations;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Install\SchemaCheck;
use CalendaristaMarina\Install\Tables;

/**
 * A boat is three numbers and a name, and so is the hole it goes into.
 *
 * The schema inherited one length on each side (the berth's maximum and the
 * booking's own). A berth also has a width between its fingers and a depth
 * at low water, and a harbour office needs to know which boat is coming, not
 * only how long it is. Real columns, not the reservation's meta document:
 * the arrivals list is searched by boat name and the fit check reads the
 * berth's limits under its row lock.
 *
 * All lengths are metres (see Domain\Vessel\Vessel).
 */
final class Migration019VesselDimensions implements Migration {

	public function up( \wpdb $wpdb ): void {
		$berths       = Tables::berths();
		$reservations = Tables::reservations();
		if ( ! SchemaCheck::has_column( $wpdb, $berths, 'max_beam' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- versioned migration.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN max_beam DECIMAL(5,2) NULL', $berths ) );
			SchemaCheck::ok( $wpdb, '019' );
		}
		if ( ! SchemaCheck::has_column( $wpdb, $berths, 'depth' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- versioned migration.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN depth DECIMAL(5,2) NULL', $berths ) );
			SchemaCheck::ok( $wpdb, '019' );
		}
		if ( ! SchemaCheck::has_column( $wpdb, $reservations, 'vessel_beam' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- versioned migration.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN vessel_beam DECIMAL(5,2) NULL', $reservations ) );
			SchemaCheck::ok( $wpdb, '019' );
		}
		if ( ! SchemaCheck::has_column( $wpdb, $reservations, 'vessel_draft' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- versioned migration.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN vessel_draft DECIMAL(5,2) NULL', $reservations ) );
			SchemaCheck::ok( $wpdb, '019' );
		}
		if ( ! SchemaCheck::has_column( $wpdb, $reservations, 'vessel_type' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- versioned migration.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN vessel_type VARCHAR(20) NOT NULL DEFAULT \'\'', $reservations ) );
			SchemaCheck::ok( $wpdb, '019' );
		}
		if ( ! SchemaCheck::has_column( $wpdb, $reservations, 'vessel_name' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- versioned migration.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN vessel_name VARCHAR(120) NOT NULL DEFAULT \'\'', $reservations ) );
			SchemaCheck::ok( $wpdb, '019' );
		}
		if ( ! SchemaCheck::has_column( $wpdb, $reservations, 'vessel_registration' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- versioned migration.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN vessel_registration VARCHAR(60) NOT NULL DEFAULT \'\'', $reservations ) );
			SchemaCheck::ok( $wpdb, '019' );
		}
	}
}
