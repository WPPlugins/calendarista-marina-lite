<?php
namespace CalendaristaMarina\Domain\Quote;

defined( 'ABSPATH' ) || exit;

/**
 * Which rate rule governs one night.
 *
 * Extracted from QuoteCalculator so the read-side availability calendar
 * answers "is this night sellable, and what does it demand of a stay?" with
 * the EXACT semantics that will later price it. Two implementations of
 * priority and tie-breaking would drift, and the calendar would quietly
 * promise nights the quote engine then refuses.
 *
 * Pure: no WordPress, no database.
 */
final class RuleMatcher {

	/**
	 * Find the rate rule covering one night: date window inclusive on both
	 * ends (operator-facing config), day-of-week mask bit set (bit 0 =
	 * Monday, ISO-8601), highest priority wins, ties broken by lowest id so
	 * the outcome is deterministic — operators override by raising priority,
	 * never by relying on creation order.
	 *
	 * @param array<int, array<string, mixed>> $rules
	 * @return array<string, mixed>|null
	 */
	public static function match( string $night, array $rules ): ?array {
		$dow_bit = 1 << ( (int) ( new \DateTimeImmutable( $night ) )->format( 'N' ) - 1 );
		$best    = null;

		foreach ( $rules as $rule ) {
			if ( $night < (string) $rule['date_from'] || $night > (string) $rule['date_to'] ) {
				continue;
			}
			if ( ! ( ( (int) ( $rule['dow_mask'] ?? 127 ) ) & $dow_bit ) ) {
				continue;
			}
			if ( null === $best
				|| (int) ( $rule['priority'] ?? 0 ) > (int) ( $best['priority'] ?? 0 )
				|| ( (int) ( $rule['priority'] ?? 0 ) === (int) ( $best['priority'] ?? 0 ) && (int) ( $rule['id'] ?? 0 ) < (int) ( $best['id'] ?? 0 ) ) ) {
				$best = $rule;
			}
		}
		return $best;
	}

	/**
	 * Whether a rule permits arrivals on the given night.
	 *
	 * @param array<string, mixed>|null $rule
	 */
	public static function allows_arrival( string $night, ?array $rule ): bool {
		if ( null === $rule ) {
			return true;
		}
		$bit = 1 << ( (int) ( new \DateTimeImmutable( $night ) )->format( 'N' ) - 1 );
		return (bool) ( ( (int) ( $rule['arrival_dow_mask'] ?? 127 ) ) & $bit );
	}
}
