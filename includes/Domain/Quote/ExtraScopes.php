<?php
namespace CalendaristaMarina\Domain\Quote;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Install\Tables;

/**
 * Which berth types an extra is offered on, with an optional per-type cap
 * (cmr_extra_berth_types, migration 013).
 *
 * A scope is `array<berth_type_id, max_quantity|null>`. An extra with NO
 * rows has no scope (null): offered on every type, uncapped — the meaning
 * every extra had before scoping existed. The quote path, the admin and the
 * guest map all read scopes through here so they share one definition.
 */
final class ExtraScopes {

	/**
	 * @param array<int, int> $extra_ids
	 * @return array<int, array<int, int|null>> Only extras that HAVE a scope.
	 */
	public static function for_extras( array $extra_ids ): array {
		global $wpdb;

		$extra_ids = array_values( array_unique( array_filter( array_map( 'intval', $extra_ids ) ) ) );
		if ( array() === $extra_ids ) {
			return array();
		}
		$table        = Tables::extra_berth_types();
		$placeholders = implode( ',', array_fill( 0, count( $extra_ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT extra_id, berth_type_id, max_quantity FROM %i WHERE extra_id IN ($placeholders)", array_merge( array( $table ), $extra_ids ) ), ARRAY_A );

		$scopes = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$scopes[ (int) $row['extra_id'] ][ (int) $row['berth_type_id'] ] = null === $row['max_quantity'] ? null : (int) $row['max_quantity'];
		}
		return $scopes;
	}

	/**
	 * Replace an extra's scope. An empty list clears it (= every type).
	 * Type ids are kept only if they belong to the extra's property.
	 *
	 * @param array<int, array{berthTypeId:int|string, maxQuantity?:int|string|null}> $rows
	 */
	public static function save( int $extra_id, int $property_id, array $rows ): void {
		global $wpdb;

		$table = Tables::extra_berth_types();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->delete( $table, array( 'extra_id' => $extra_id ), array( '%d' ) );

		$types = Tables::berth_types();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$valid = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE property_id = %d', $types, $property_id ) ) );

		$seen = array();
		foreach ( $rows as $row ) {
			$type_id = (int) ( $row['berthTypeId'] ?? 0 );
			if ( ! in_array( $type_id, $valid, true ) || isset( $seen[ $type_id ] ) ) {
				continue;
			}
			$seen[ $type_id ] = true;
			$max              = $row['maxQuantity'] ?? null;
			$max              = null === $max || '' === $max ? null : max( 1, (int) $max );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->insert(
				$table,
				array(
					'extra_id'      => $extra_id,
					'berth_type_id' => $type_id,
					'max_quantity'  => $max,
				),
				// wpdb writes a null value as SQL NULL whatever its format.
				array( '%d', '%d', '%d' )
			);
		}
	}

	public static function delete_for_extra( int $extra_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->delete( Tables::extra_berth_types(), array( 'extra_id' => $extra_id ), array( '%d' ) );
	}

	public static function delete_for_type( int $berth_type_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->delete( Tables::extra_berth_types(), array( 'berth_type_id' => $berth_type_id ), array( '%d' ) );
	}

	/**
	 * Names of extras whose scope is this type and nothing else.
	 *
	 * @return array<int, string>
	 */
	public static function extras_only_on( int $berth_type_id ): array {
		global $wpdb;

		$table  = Tables::extra_berth_types();
		$extras = Tables::extras();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$names = $wpdb->get_col( $wpdb->prepare( 'SELECT e.name FROM %i s INNER JOIN %i e ON e.id = s.extra_id WHERE s.berth_type_id = %d AND NOT EXISTS (SELECT 1 FROM %i o WHERE o.extra_id = s.extra_id AND o.berth_type_id <> s.berth_type_id) ORDER BY e.name ASC', $table, $extras, $berth_type_id, $table ) );
		return array_map( 'strval', is_array( $names ) ? $names : array() );
	}

	/**
	 * The REST shape of one extra's scope: null = every type.
	 *
	 * @param array<int, int|null>|null $scope
	 * @return array<int, array{berthTypeId:int, maxQuantity:int|null}>|null
	 */
	public static function present( ?array $scope ): ?array {
		if ( null === $scope ) {
			return null;
		}
		$out = array();
		foreach ( $scope as $type_id => $max ) {
			$out[] = array(
				'berthTypeId' => (int) $type_id,
				'maxQuantity' => $max,
			);
		}
		return $out;
	}
}
