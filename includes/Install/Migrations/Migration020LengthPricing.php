<?php
namespace CalendaristaMarina\Install\Migrations;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Install\SchemaCheck;
use CalendaristaMarina\Install\Tables;

/**
 * The marina tariff (see Domain\Quote\LengthPricing).
 *
 * A rate plan says whether its rules are a price per night or a price per
 * metre of length per night, whether the berth's length is charged when it
 * is the longer, the minimum chargeable length and the multihull surcharge.
 * A rate rule may carry a length band. A marina says whether it works in
 * metres or feet.
 *
 * Every length column is metres; the unit only decides what one priced unit
 * is and what the screens show. Existing plans default to 'flat', which is
 * exactly the behaviour they had.
 */
final class Migration020LengthPricing implements Migration {

	public function up( \wpdb $wpdb ): void {
		$plans      = Tables::rate_plans();
		$rules      = Tables::rate_rules();
		$properties = Tables::properties();
		if ( ! SchemaCheck::has_column( $wpdb, $plans, 'pricing_basis' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- versioned migration.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN pricing_basis VARCHAR(20) NOT NULL DEFAULT \'flat\'', $plans ) );
			SchemaCheck::ok( $wpdb, '020' );
		}
		if ( ! SchemaCheck::has_column( $wpdb, $plans, 'charge_berth_length' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- versioned migration.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN charge_berth_length TINYINT(1) NOT NULL DEFAULT 0', $plans ) );
			SchemaCheck::ok( $wpdb, '020' );
		}
		if ( ! SchemaCheck::has_column( $wpdb, $plans, 'min_length' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- versioned migration.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN min_length DECIMAL(5,2) NULL', $plans ) );
			SchemaCheck::ok( $wpdb, '020' );
		}
		if ( ! SchemaCheck::has_column( $wpdb, $plans, 'multihull_pct' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- versioned migration.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN multihull_pct DECIMAL(5,2) NULL', $plans ) );
			SchemaCheck::ok( $wpdb, '020' );
		}
		if ( ! SchemaCheck::has_column( $wpdb, $rules, 'length_from' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- versioned migration.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN length_from DECIMAL(5,2) NULL', $rules ) );
			SchemaCheck::ok( $wpdb, '020' );
		}
		if ( ! SchemaCheck::has_column( $wpdb, $rules, 'length_to' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- versioned migration.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN length_to DECIMAL(5,2) NULL', $rules ) );
			SchemaCheck::ok( $wpdb, '020' );
		}
		if ( ! SchemaCheck::has_column( $wpdb, $properties, 'length_unit' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- versioned migration.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN length_unit VARCHAR(2) NOT NULL DEFAULT \'m\'', $properties ) );
			SchemaCheck::ok( $wpdb, '020' );
		}
	}
}
