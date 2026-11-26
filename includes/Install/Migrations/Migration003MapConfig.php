<?php
namespace CalendaristaMarina\Install\Migrations;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Install\SchemaCheck;
use CalendaristaMarina\Install\Tables;

/**
 * Marina-map schema: one JSON config column on properties.
 *
 * The map itself needs almost no schema: berth geometry already lives in
 * cmr_berths.map_shape (a {x,y,w,h,rot} blob in normalised canvas units —
 * rendered, never filtered, so JSON is correct), and this migration adds the
 * property-level counterpart: canvas dimensions and the operator's marina-plan
 * background image. Plan mode by default — operators upload the plan they
 * already own and draw berths over it; nobody surveys a marina into
 * geographic tiles just to sell a night (the RMS cautionary tale in the
 * prototype's decision notes).
 */
final class Migration003MapConfig implements Migration {

	public function up( \wpdb $wpdb ): void {
		$properties = Tables::properties();

		// Guarded, so a re-run after a mid-migration failure is safe.
		if ( SchemaCheck::has_column( $wpdb, $properties, 'map_config' ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- versioned migration.
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN map_config LONGTEXT NULL', $properties ) );
		SchemaCheck::ok( $wpdb, '003' );
	}
}
