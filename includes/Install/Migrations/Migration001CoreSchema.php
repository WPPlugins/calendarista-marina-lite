<?php
namespace CalendaristaMarina\Install\Migrations;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Install\SchemaCheck;
use CalendaristaMarina\Install\Tables;

/**
 * Core booking schema.
 *
 * Design decisions carried over from the product brief (§7.3–7.5):
 *
 * - Dates are half-open ranges [arrival, departure): a stay 12→15 July
 *   occupies nights 12, 13, 14. Every overlap predicate in the codebase is
 *   `arrival < :departure AND departure > :arrival` on indexed DATE columns —
 *   never wrap the column in DATE() or any function, which discards the index.
 *
 * - cmr_berth_nights carries the hard double-booking guarantee: one row per
 *   berth per occupied night, PRIMARY KEY (berth_id, night). Two concurrent
 *   confirmations of the same night collide at the storage engine no matter
 *   what the application layer got wrong. Everything else (overlap checks,
 *   holds) is an optimisation layered over this invariant.
 *
 * - property_id appears on nearly every table not for tenant isolation
 *   (single-tenant product) but so a multi-marina owner gets cross-marina
 *   queries without a schema migration later.
 *
 * - No SQL foreign keys, per WordPress convention; referential integrity is
 *   enforced in services. JSON columns (meta, map_shape, policy…) hold
 *   configuration blobs only — anything that is filtered or joined on gets a
 *   real column. That split is the lesson of Solo's LIKE-scans over a JSON
 *   data column.
 */
final class Migration001CoreSchema implements Migration {

	public function up( \wpdb $wpdb ): void {
		$charset = $wpdb->get_charset_collate();

		foreach ( $this->statements( $charset ) as $sql ) {
			$wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.NotPrepared -- DDL from a trusted, versioned migration.
			SchemaCheck::ok( $wpdb, '001' );
		}
	}

	/**
	 * @return string[]
	 */
	private function statements( string $charset ): array {
		$properties         = Tables::properties();
		$berth_types        = Tables::berth_types();
		$berths            = Tables::berths();
		$berth_attributes   = Tables::berth_attributes();
		$guests             = Tables::guests();
		$reservations       = Tables::reservations();
		$reservation_items  = Tables::reservation_items();
		$berth_nights       = Tables::berth_nights();
		$holds              = Tables::holds();
		$rate_plans         = Tables::rate_plans();
		$rate_rules         = Tables::rate_rules();
		$extras             = Tables::extras();
		$reservation_extras = Tables::reservation_extras();
		$payments           = Tables::payments();
		$audit              = Tables::audit();

		return array(
			"CREATE TABLE IF NOT EXISTS {$properties} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				name VARCHAR(190) NOT NULL,
				timezone VARCHAR(64) NOT NULL DEFAULT 'UTC',
				currency CHAR(3) NOT NULL DEFAULT 'USD',
				berth_label VARCHAR(40) NOT NULL DEFAULT '',
				address TEXT NULL,
				tax_config LONGTEXT NULL,
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				PRIMARY KEY (id)
			) ENGINE=InnoDB {$charset}",

			"CREATE TABLE IF NOT EXISTS {$berth_types} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				property_id BIGINT UNSIGNED NOT NULL,
				name VARCHAR(190) NOT NULL,
				slug VARCHAR(190) NOT NULL,
				base_occupancy SMALLINT UNSIGNED NOT NULL DEFAULT 2,
				max_occupancy SMALLINT UNSIGNED NOT NULL DEFAULT 6,
				content_post_id BIGINT UNSIGNED NULL,
				sort_order INT NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				KEY property_id (property_id)
			) ENGINE=InnoDB {$charset}",

			// hookups is a bitmask (electric=1, water=2, sewer=4, cable=8,
			// wifi=16…) because it is filtered with bitwise AND, never joined.
			// Sparse one-off attributes go to cmr_berth_attributes instead.
			// is_accessible (not `accessible`): ACCESSIBLE is reserved in MySQL.
			"CREATE TABLE IF NOT EXISTS {$berths} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				property_id BIGINT UNSIGNED NOT NULL,
				berth_type_id BIGINT UNSIGNED NOT NULL,
				code VARCHAR(32) NOT NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'active',
				max_vessel_length DECIMAL(5,2) NULL,
				amps SMALLINT UNSIGNED NULL,
				hookups SMALLINT UNSIGNED NOT NULL DEFAULT 0,
				orientation VARCHAR(20) NULL,
				pets_ok TINYINT(1) NOT NULL DEFAULT 1,
				is_accessible TINYINT(1) NOT NULL DEFAULT 0,
				map_shape LONGTEXT NULL,
				sort_order INT NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY property_code (property_id, code),
				KEY berth_type_id (berth_type_id),
				KEY search (property_id, berth_type_id, status)
			) ENGINE=InnoDB {$charset}",

			"CREATE TABLE IF NOT EXISTS {$berth_attributes} (
				berth_id BIGINT UNSIGNED NOT NULL,
				attr_key VARCHAR(64) NOT NULL,
				attr_value VARCHAR(190) NOT NULL,
				PRIMARY KEY (berth_id, attr_key),
				KEY attr (attr_key, attr_value)
			) ENGINE=InnoDB {$charset}",

			"CREATE TABLE IF NOT EXISTS {$guests} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				name VARCHAR(190) NOT NULL,
				email VARCHAR(190) NOT NULL DEFAULT '',
				phone VARCHAR(64) NOT NULL DEFAULT '',
				address TEXT NULL,
				documents LONGTEXT NULL,
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				KEY email (email)
			) ENGINE=InnoDB {$charset}",

			"CREATE TABLE IF NOT EXISTS {$reservations} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				property_id BIGINT UNSIGNED NOT NULL,
				ref VARCHAR(32) NOT NULL,
				guest_id BIGINT UNSIGNED NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'pending',
				arrival DATE NOT NULL,
				departure DATE NOT NULL,
				adults SMALLINT UNSIGNED NOT NULL DEFAULT 1,
				children SMALLINT UNSIGNED NOT NULL DEFAULT 0,
				pets SMALLINT UNSIGNED NOT NULL DEFAULT 0,
				vessel_length DECIMAL(5,2) NULL,
				source VARCHAR(32) NOT NULL DEFAULT 'direct',
				currency CHAR(3) NOT NULL DEFAULT 'USD',
				total DECIMAL(12,2) NOT NULL DEFAULT 0,
				balance DECIMAL(12,2) NOT NULL DEFAULT 0,
				meta LONGTEXT NULL,
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				cancelled_at DATETIME NULL,
				PRIMARY KEY (id),
				UNIQUE KEY ref (ref),
				KEY property_status (property_id, status),
				KEY guest_id (guest_id),
				KEY arrival (arrival),
				KEY departure (departure)
			) ENGINE=InnoDB {$charset}",

			// berth_id is NULL for book-by-type reservations awaiting physical
			// assignment (Marina tier). Only assigned items own berth_nights rows.
			"CREATE TABLE IF NOT EXISTS {$reservation_items} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				reservation_id BIGINT UNSIGNED NOT NULL,
				property_id BIGINT UNSIGNED NOT NULL,
				berth_id BIGINT UNSIGNED NULL,
				berth_type_id BIGINT UNSIGNED NOT NULL,
				arrival DATE NOT NULL,
				departure DATE NOT NULL,
				rate_plan_id BIGINT UNSIGNED NULL,
				nightly_breakdown LONGTEXT NULL,
				subtotal DECIMAL(12,2) NOT NULL DEFAULT 0,
				PRIMARY KEY (id),
				KEY reservation_id (reservation_id),
				KEY berth_overlap (berth_id, arrival, departure),
				KEY type_search (property_id, berth_type_id, arrival)
			) ENGINE=InnoDB {$charset}",

			// THE make-or-break table. One row per berth per occupied night;
			// the composite primary key IS the double-booking guarantee.
			// Confirming a booking inserts all its nights in one transaction;
			// a concurrent overlapping confirm fails on duplicate key at the
			// storage engine, independent of application correctness.
			"CREATE TABLE IF NOT EXISTS {$berth_nights} (
				berth_id BIGINT UNSIGNED NOT NULL,
				night DATE NOT NULL,
				reservation_item_id BIGINT UNSIGNED NOT NULL,
				PRIMARY KEY (berth_id, night),
				KEY reservation_item_id (reservation_item_id)
			) ENGINE=InnoDB {$charset}",

			// Holds are advisory (TTL'd checkout carts). They participate in
			// availability reads but the berth_nights constraint remains the
			// only hard guarantee — an expired-but-unpurged hold can never
			// cause a double booking, only a temporary false 'unavailable'.
			"CREATE TABLE IF NOT EXISTS {$holds} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				session_key VARCHAR(64) NOT NULL,
				property_id BIGINT UNSIGNED NOT NULL,
				berth_id BIGINT UNSIGNED NOT NULL,
				arrival DATE NOT NULL,
				departure DATE NOT NULL,
				expires_at DATETIME NOT NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				KEY berth_overlap (berth_id, arrival, departure),
				KEY expires_at (expires_at),
				KEY session_key (session_key)
			) ENGINE=InnoDB {$charset}",

			"CREATE TABLE IF NOT EXISTS {$rate_plans} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				property_id BIGINT UNSIGNED NOT NULL,
				berth_type_id BIGINT UNSIGNED NOT NULL,
				name VARCHAR(190) NOT NULL,
				policy LONGTEXT NULL,
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				KEY berth_type_id (berth_type_id),
				KEY property_id (property_id)
			) ENGINE=InnoDB {$charset}",

			// dow_mask / arrival_dow_mask: bit 0 = Monday … bit 6 = Sunday
			// (ISO-8601 numbering), 127 = every day. min/max stay and
			// arrival-day rules live here so they are validated SERVER-SIDE
			// in the quote engine — Classic enforced min/max stay only in the
			// client calendar, which a crafted request walks straight past.
			"CREATE TABLE IF NOT EXISTS {$rate_rules} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				rate_plan_id BIGINT UNSIGNED NOT NULL,
				date_from DATE NOT NULL,
				date_to DATE NOT NULL,
				dow_mask TINYINT UNSIGNED NOT NULL DEFAULT 127,
				arrival_dow_mask TINYINT UNSIGNED NOT NULL DEFAULT 127,
				min_stay SMALLINT UNSIGNED NULL,
				max_stay SMALLINT UNSIGNED NULL,
				price DECIMAL(12,2) NOT NULL,
				extra_adult DECIMAL(12,2) NOT NULL DEFAULT 0,
				extra_child DECIMAL(12,2) NOT NULL DEFAULT 0,
				priority INT NOT NULL DEFAULT 0,
				PRIMARY KEY (id),
				KEY plan_dates (rate_plan_id, date_from, date_to)
			) ENGINE=InnoDB {$charset}",

			"CREATE TABLE IF NOT EXISTS {$extras} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				property_id BIGINT UNSIGNED NOT NULL,
				name VARCHAR(190) NOT NULL,
				pricing_mode VARCHAR(20) NOT NULL DEFAULT 'per_stay',
				price DECIMAL(12,2) NOT NULL DEFAULT 0,
				tax_class VARCHAR(32) NULL,
				stock INT NULL,
				sort_order INT NOT NULL DEFAULT 0,
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				KEY property_id (property_id)
			) ENGINE=InnoDB {$charset}",

			"CREATE TABLE IF NOT EXISTS {$reservation_extras} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				reservation_id BIGINT UNSIGNED NOT NULL,
				extra_id BIGINT UNSIGNED NOT NULL,
				quantity INT UNSIGNED NOT NULL DEFAULT 1,
				unit_price DECIMAL(12,2) NOT NULL DEFAULT 0,
				total DECIMAL(12,2) NOT NULL DEFAULT 0,
				PRIMARY KEY (id),
				KEY reservation_id (reservation_id)
			) ENGINE=InnoDB {$charset}",

			"CREATE TABLE IF NOT EXISTS {$payments} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				reservation_id BIGINT UNSIGNED NOT NULL,
				gateway VARCHAR(32) NOT NULL,
				intent_id VARCHAR(190) NULL,
				amount DECIMAL(12,2) NOT NULL,
				currency CHAR(3) NOT NULL,
				status VARCHAR(20) NOT NULL DEFAULT 'pending',
				idempotency_key VARCHAR(190) NULL,
				created_at DATETIME NOT NULL,
				updated_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				UNIQUE KEY idempotency_key (idempotency_key),
				KEY reservation_id (reservation_id),
				KEY intent (gateway, intent_id)
			) ENGINE=InnoDB {$charset}",


			"CREATE TABLE IF NOT EXISTS {$audit} (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
				actor BIGINT UNSIGNED NULL,
				entity VARCHAR(64) NOT NULL,
				entity_id BIGINT UNSIGNED NOT NULL,
				action VARCHAR(32) NOT NULL,
				before_json LONGTEXT NULL,
				after_json LONGTEXT NULL,
				created_at DATETIME NOT NULL,
				PRIMARY KEY (id),
				KEY entity (entity, entity_id),
				KEY created_at (created_at)
			) ENGINE=InnoDB {$charset}",
		);
	}
}
