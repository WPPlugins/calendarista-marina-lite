<?php
namespace CalendaristaMarina\Install\Migrations;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Install\SchemaCheck;
use CalendaristaMarina\Install\Tables;

/**
 * An operator-chosen wayfinding colour per berth type.
 *
 * The guest map already dots its type filter chips, assigning a colour by
 * the type's position in the marina (Platform\Brand::type_color). This column
 * lets an operator override that for a type. Empty means "use the automatic
 * colour", so existing installs keep exactly the dots they have today and an
 * operator can always get back to them by clearing the field.
 */
final class Migration010BerthTypeColor implements Migration {

	public function up( \wpdb $wpdb ): void {
		$types = Tables::berth_types();
		if ( ! SchemaCheck::has_column( $wpdb, $types, 'color' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- versioned migration.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN color VARCHAR(7) NOT NULL DEFAULT \'\'', $types ) );
			SchemaCheck::ok( $wpdb, '010' );
		}
	}
}
