<?php
namespace CalendaristaMarina\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Metres in storage, the marina's unit on screen.
 *
 * Every length column is metres to two decimals. A marina that works in
 * feet types feet and reads feet; the conversion happens at the edge, here
 * and in its two TypeScript twins (admin/src/units.tsx, the guest map's
 * shown()/metres()).
 *
 * Feet are shown and priced to ONE decimal. That is what makes the round
 * trip exact: 40 ft is stored as 12.19 m, which is 39.993 ft, which reads
 * and bills as 40.0. At two decimals it would read 39.99 and a per-foot
 * tariff would be a few cents short on every night.
 *
 * Pure: no WordPress, no database.
 */
final class Length {

	public const METRE = 'm';
	public const FOOT  = 'ft';

	public const METRES_PER_FOOT = 0.3048;

	public static function unit( mixed $unit ): string {
		return self::FOOT === $unit ? self::FOOT : self::METRE;
	}

	/** A stored length in the marina's unit. */
	public static function shown( float $metres, string $unit ): float {
		return self::FOOT === $unit ? round( $metres / self::METRES_PER_FOOT, 1 ) : round( $metres, 2 );
	}

	/** "12.5 m" or "41 ft". */
	public static function label( float $metres, string $unit ): string {
		return rtrim( rtrim( number_format( self::shown( $metres, $unit ), 2, '.', '' ), '0' ), '.' ) . ' ' . self::unit( $unit );
	}
}
