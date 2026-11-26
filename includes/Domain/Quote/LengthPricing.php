<?php
namespace CalendaristaMarina\Domain\Quote;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Support\Length;

/**
 * What a marina charges for is length, and which length is a tariff rule.
 *
 * Three things every published berthing tariff settles, each a setting on
 * the rate plan rather than a habit of the code:
 *
 *   - the BASIS: a flat price per night, or a price per metre (or foot) of
 *     length per night;
 *   - the CHARGEABLE LENGTH: the boat's overall length, or the greater of
 *     boat and berth when the marina bills the berth it gives up, and never
 *     less than the plan's minimum;
 *   - the MULTIHULL surcharge: a percentage on the berthing price, because a
 *     catamaran takes a berth and a half.
 *
 * Length BANDS ("up to 10 m", "10 to 12 m") are rate rules that carry a
 * length window; they work on either basis, so "boats up to 10 m: 35 a
 * night" and "boats over 12 m: 4.20 per metre" are both plain rules.
 *
 * Every length is metres in storage and in here. The unit only decides what
 * one priced unit is: a per-foot tariff multiplies by feet.
 *
 * Pure: no WordPress, no database.
 */
final class LengthPricing {

	public const BASIS_FLAT       = 'flat';
	public const BASIS_PER_LENGTH = 'per_length';

	public const UNIT_METRE = Length::METRE;
	public const UNIT_FOOT  = Length::FOOT;

	/**
	 * @param array{
	 *   basis?: string, unit?: string, boat?: float|int|string|null,
	 *   berth?: float|int|string|null, charge_berth?: bool|int|string,
	 *   min?: float|int|string|null, multihull_pct?: float|int|string|null,
	 *   multihull?: bool
	 * }|null $config
	 * @return array{
	 *   basis: string, unit: string, boat: float|null, berth: float|null,
	 *   chargeable: float, units: float, multihull_pct: float
	 * }
	 */
	public static function resolve( ?array $config ): array {
		$config = $config ?? array();
		$basis  = self::BASIS_PER_LENGTH === ( $config['basis'] ?? '' ) ? self::BASIS_PER_LENGTH : self::BASIS_FLAT;
		$unit   = self::UNIT_FOOT === ( $config['unit'] ?? '' ) ? self::UNIT_FOOT : self::UNIT_METRE;

		$boat  = self::positive( $config['boat'] ?? null );
		$berth = ! empty( $config['charge_berth'] ) ? self::positive( $config['berth'] ?? null ) : null;
		$min   = self::positive( $config['min'] ?? null );

		$chargeable = round( max( (float) $boat, (float) $berth, (float) $min ), 2 );

		return array(
			'basis'         => $basis,
			'unit'          => $unit,
			'boat'          => $boat,
			'berth'         => $berth,
			'chargeable'    => $chargeable,
			// Feet to one decimal, so a typed 40 ft bills as 40 (see Length).
			'units'         => Length::shown( $chargeable, $unit ),
			'multihull_pct' => ! empty( $config['multihull'] ) ? max( 0.0, (float) ( $config['multihull_pct'] ?? 0 ) ) : 0.0,
		);
	}

	/**
	 * The rules that can price this length: those with no band, and those
	 * whose band holds it. A band runs from just above `length_from` up to
	 * and including `length_to` ("over 10 m, up to 12 m"), compared in whole
	 * centimetres so 12.00 never falls on both sides of a boundary.
	 *
	 * @param array<int, array<string, mixed>> $rules
	 * @param array{chargeable: float}         $length As returned by resolve().
	 * @return array<int, array<string, mixed>>
	 */
	public static function rules_for( array $rules, array $length ): array {
		$cm = (int) round( $length['chargeable'] * 100 );

		return array_values(
			array_filter(
				$rules,
				static function ( array $rule ) use ( $cm ): bool {
					$from = self::positive( $rule['length_from'] ?? null );
					$to   = self::positive( $rule['length_to'] ?? null );
					if ( null === $from && null === $to ) {
						return true;
					}
					if ( $cm <= 0 ) {
						return false;
					}
					if ( null !== $from && $cm <= (int) round( $from * 100 ) ) {
						return false;
					}
					return null === $to || $cm <= (int) round( $to * 100 );
				}
			)
		);
	}

	/**
	 * Whether pricing cannot proceed until the guest says how long the boat
	 * is: a per-length plan with nothing to multiply by, or a tariff made
	 * only of bands.
	 *
	 * @param array<int, array<string, mixed>>          $rules  Every rule of the plan for the stay.
	 * @param array{basis: string, chargeable: float}   $length
	 */
	public static function needs_length( array $rules, array $length ): bool {
		if ( $length['chargeable'] > 0 ) {
			return false;
		}
		if ( self::BASIS_PER_LENGTH === $length['basis'] ) {
			return true;
		}
		return array() !== $rules && array() === self::rules_for( $rules, $length );
	}

	/**
	 * @param mixed $value
	 */
	private static function positive( $value ): ?float {
		if ( null === $value || '' === $value || ! is_numeric( $value ) ) {
			return null;
		}
		$number = round( (float) $value, 2 );
		return $number > 0 ? $number : null;
	}
}
