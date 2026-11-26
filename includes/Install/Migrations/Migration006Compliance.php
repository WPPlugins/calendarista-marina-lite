<?php
namespace CalendaristaMarina\Install\Migrations;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Install\SchemaCheck;
use CalendaristaMarina\Install\Tables;

/**
 * properties.compliance_config: the per-PROPERTY tourist-tax rules as a
 * JSON config blob (rendered/applied, never filtered on). Per property
 * because tourist tax is municipal law — two marinas of one owner can sit in
 * two comuni with different rates, exemptions and caps. Rules are
 * configurable, never hard-coded (the brief's explicit instruction).
 */
final class Migration006Compliance implements Migration {

	public function up( \wpdb $wpdb ): void {
		$charset    = $wpdb->get_charset_collate();
		$properties = Tables::properties();

		if ( ! SchemaCheck::has_column( $wpdb, $properties, 'compliance_config' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- versioned migration.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN compliance_config LONGTEXT NULL', $properties ) );
			SchemaCheck::ok( $wpdb, '006' );
		}

	}
}
