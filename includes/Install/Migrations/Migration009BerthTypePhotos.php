<?php
namespace CalendaristaMarina\Install\Migrations;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Install\SchemaCheck;
use CalendaristaMarina\Install\Tables;

/**
 * Berth-type photos for the guest map's detail panel.
 *
 * The prototype's panel led with a photo block ("photos → type badge →
 * title → …", brief line 519) and the schema reserved content_post_id for
 * rich content, but neither was ever wired. Photos are per TYPE, not per
 * berth — the prototype keys its art off the type (guests choose by type
 * and attributes), and one gallery per type is what a small operator will
 * actually maintain.
 *
 * Stored as a JSON array of attachment ids — rendered, never filtered, the
 * same rule that admits map_shape as JSON. URLs are derived at read time so
 * a deleted attachment fails soft instead of shipping a dead link.
 */
final class Migration009BerthTypePhotos implements Migration {

	public function up( \wpdb $wpdb ): void {
		$types = Tables::berth_types();
		if ( ! SchemaCheck::has_column( $wpdb, $types, 'photos' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- versioned migration.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN photos LONGTEXT NULL', $types ) );
			SchemaCheck::ok( $wpdb, '009' );
		}
	}
}
