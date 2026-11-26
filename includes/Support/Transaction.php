<?php
namespace CalendaristaMarina\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Explicit transaction wrapper around $wpdb.
 *
 * WordPress runs MySQL in autocommit; nothing in core ever opens a
 * transaction, so we do it ourselves. Any exception rolls back and
 * re-throws; the callable's return value is passed through on commit.
 *
 * MySQL DDL statements auto-commit and must never appear inside the
 * callable — this wrapper is for DML on the booking path only.
 */
final class Transaction {

	/**
	 * @template T
	 * @param callable():T $callback
	 * @return T
	 */
	public static function run( callable $callback ) {
		global $wpdb;

		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery

		try {
			$result = $callback();
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			return $result;
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			throw $e;
		}
	}

	/**
	 * Row-lock a berth for the duration of the surrounding transaction.
	 *
	 * SELECT … FOR UPDATE serialises all writers (hold creation and booking
	 * confirmation) touching the same berth, so the subsequent availability
	 * re-check reads settled state. Throws if the berth does not exist —
	 * which conveniently also validates the id.
	 */
	public static function lock_berth( int $berth_id ): array {
		global $wpdb;

		$table = \CalendaristaMarina\Install\Tables::berths();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', $table, $berth_id ), ARRAY_A );

		if ( null === $row ) {
			throw new \InvalidArgumentException( esc_html( 'Unknown berth: ' . $berth_id ) );
		}
		return $row;
	}
}
