<?php
namespace CalendaristaMarina\Rest;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Domain\Vessel\Vessel;
use CalendaristaMarina\Platform\Access;
use CalendaristaMarina\Support\DateRange;

/**
 * Shared controller plumbing: permission callbacks and argument schemas.
 */
abstract class BaseController {

	abstract public function register_routes(): void;

	/**
	 * Admin surface: a logged-in user with the plugin capability (the SPA,
	 * cookie + nonce).
	 *
	 * @return bool|\WP_Error
	 */
	public function permission_admin( \WP_REST_Request $request = null ) {
		if ( current_user_can( Access::CAPABILITY ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Public read surface. Rate limiting and the anti-spam gate land here in
	 * the transact phase; availability reads leak no PII by construction.
	 */
	public function permission_public(): bool {
		return true;
	}

	/**
	 * Common date-range args, validated at the routing layer so handlers can
	 * construct DateRange without re-checking shape.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	protected function range_args(): array {
		$date_arg = array(
			'type'              => 'string',
			'required'          => true,
			'validate_callback' => static fn( $value ) => is_string( $value ) && DateRange::is_valid_date( $value ),
		);
		return array(
			'arrival'   => $date_arg,
			'departure' => $date_arg,
		);
	}

	/**
	 * The boat a request describes, from its flat `vessel_*` parameters.
	 * Null when the request names no dimension at all, so "no boat given"
	 * and "a boat with nothing to check" stay the same thing to callers.
	 */
	protected static function vessel_of( \WP_REST_Request $request ): ?Vessel {
		$vessel = Vessel::from_array(
			array(
				'length'       => $request['vessel_length'] ?? null,
				'beam'         => $request['vessel_beam'] ?? null,
				'draft'        => $request['vessel_draft'] ?? null,
				'type'         => $request['vessel_type'] ?? '',
				'name'         => $request['vessel_name'] ?? '',
				'registration' => $request['vessel_registration'] ?? '',
			)
		);
		return null === $vessel->length && null === $vessel->beam && null === $vessel->draft && '' === $vessel->type ? null : $vessel;
	}

	/**
	 * An exception's message as plain text. Domain code escapes what it
	 * throws, because a message can end up in HTML; REST hands it to the
	 * admin and the guest map as JSON, which escape it again, so it is
	 * decoded once here.
	 */
	protected static function message_of( \Throwable $e ): string {
		return wp_specialchars_decode( $e->getMessage(), ENT_QUOTES );
	}

	/**
	 * A reservation's berth codes, sorted and comma-separated, from a plain
	 * GROUP_CONCAT. The ORDER BY / SEPARATOR clauses are MySQL-only; SQLite
	 * (WordPress Playground) refuses them, so the ordering happens here.
	 */
	protected static function berth_codes( $raw ): string {
		$codes = array_values( array_filter( array_map( 'trim', explode( ',', (string) $raw ) ), 'strlen' ) );
		sort( $codes, SORT_STRING | SORT_FLAG_CASE );
		return implode( ', ', $codes );
	}

	protected function conflict( string $message ): \WP_Error {
		return new \WP_Error( 'calendarista_marina_conflict', $message, array( 'status' => 409 ) );
	}

	protected function bad_request( string $message ): \WP_Error {
		return new \WP_Error( 'calendarista_marina_bad_request', $message, array( 'status' => 400 ) );
	}

	protected function missing( string $message ): \WP_Error {
		return new \WP_Error( 'calendarista_marina_not_found', $message, array( 'status' => 404 ) );
	}

	/**
	 * Whether a row exists — and, with an owner column, belongs to that owner
	 * (a rule to its plan). An UPDATE or DELETE that matches nothing is not an
	 * error to $wpdb, so without this a write to a missing id answered 200.
	 */
	protected static function row_exists( string $table, int $id, string $owner_column = '', int $owner_id = 0 ): bool {
		global $wpdb;
		if ( '' === $owner_column ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d', $table, $id ) );
		}
		// $owner_column is a literal from the calling controller; whitelisted all the same.
		if ( ! in_array( $owner_column, array( 'rate_plan_id' ), true ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d AND %i = %d', $table, $id, $owner_column, $owner_id ) );
	}
}
