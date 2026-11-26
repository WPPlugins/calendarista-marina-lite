<?php
namespace CalendaristaMarina\Install\Migrations;

defined( 'ABSPATH' ) || exit;

interface Migration {

	/**
	 * Apply the migration. Statements must be individually idempotent
	 * (CREATE TABLE IF NOT EXISTS, guarded ALTERs) because a partially
	 * failed migration is retried from its first statement — see Migrator.
	 */
	public function up( \wpdb $wpdb ): void;
}
