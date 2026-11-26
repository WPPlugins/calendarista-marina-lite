<?php
namespace CalendaristaMarina\Platform;

defined( 'ABSPATH' ) || exit;

/**
 * The site-wide brand color: one operator-chosen accent
 * (`general.accentColor`, main-admin-saved, hard-validated to a hex
 * literal) driving every surface — the email layout and link tokens, and
 * the guest map/checkout palette.
 *
 * The color MATH is pure and unit-tested; only accent() touches WordPress.
 * Surfaces need derived tones, not just the accent itself: a light tint
 * for selected states, readable text on the accent, and dark-theme
 * variants (the shipped palette lightens the accent and darkens its tint
 * in dark mode — a brand override must do the same or dark mode breaks).
 */
final class Brand {

	public const DEFAULT_ACCENT = '#173f5f';

	/** The guest map's dark-theme ground — dark tints blend toward it. */
	private const DARK_GROUND = '#0e1411';

	/*
	 * Wayfinding colours for berth types — the filter-chip dots, seeded from
	 * the prototype (grass, hardstanding, full hookup, cabin). Types are
	 * operator-defined, so a type with no colour of its own gets one by its
	 * POSITION in its property's ordered list: every marina gets
	 * distinguishable dots with no configuration, adjacent types never
	 * collide, and a marina with more types than colours cycles.
	 *
	 * Deliberately NOT the map's state colours — a dot answers "which kind
	 * of berth", never "is it free".
	 */
	public const TYPE_COLORS = array( '#7fa85c', '#c8842a', '#2f7fa8', '#8b5e3c', '#7c6aa8', '#3f8f80', '#b0605f', '#9a8b3f' );

	/** The automatic colour for the type sitting at $index in its marina. */
	public static function type_color( int $index ): string {
		$count = count( self::TYPE_COLORS );
		return self::TYPE_COLORS[ ( ( $index % $count ) + $count ) % $count ];
	}

	/**
	 * A hex literal in its long form, or '' when the input is not one.
	 *
	 * Shorthand is expanded because these values land in style attributes
	 * the guest bundle re-validates as six digits before using them — a
	 * stored '#abc' would silently render no dot at all.
	 */
	public static function normalize_hex( string $color ): string {
		$color = strtolower( trim( $color ) );
		if ( ! self::is_hex( $color ) ) {
			return '';
		}
		if ( 4 === strlen( $color ) ) {
			return '#' . $color[1] . $color[1] . $color[2] . $color[2] . $color[3] . $color[3];
		}
		return $color;
	}

	public static function is_hex( string $color ): bool {
		return 1 === preg_match( '/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/', strtolower( trim( $color ) ) );
	}

	/**
	 * The saved accent or the shipped default. Pass $draft to resolve a
	 * not-yet-saved value (the email live preview).
	 */
	public static function accent( ?string $draft = null ): string {
		$candidate = null !== $draft
			? strtolower( trim( $draft ) )
			: (string) ( Access::get_settings()['general']['accentColor'] ?? '' );
		return self::is_hex( $candidate ) ? $candidate : self::DEFAULT_ACCENT;
	}

	/**
	 * Black or white, whichever reads on the given background. The 0.6
	 * threshold favors white text (email headers); dark-theme call sites
	 * pass a lower one to match the shipped dark palette's taste.
	 */
	public static function text_on( string $hex, float $threshold = 0.6 ): string {
		return self::luminance( $hex ) > $threshold ? '#16211c' : '#ffffff';
	}

	/** Perceived luminance 0..1 (Rec. 601 weights). */
	public static function luminance( string $hex ): float {
		list( $r, $g, $b ) = self::rgb( $hex );
		return ( 0.299 * $r + 0.587 * $g + 0.114 * $b ) / 255;
	}

	/**
	 * Blend $hex toward $toward, keeping $keep (0..1) of $hex per channel.
	 */
	public static function mix( string $hex, string $toward, float $keep ): string {
		$keep = max( 0.0, min( 1.0, $keep ) );
		$a    = self::rgb( $hex );
		$b    = self::rgb( $toward );
		$out  = '#';
		for ( $i = 0; $i < 3; $i++ ) {
			$out .= str_pad( dechex( (int) round( $keep * $a[ $i ] + ( 1 - $keep ) * $b[ $i ] ) ), 2, '0', STR_PAD_LEFT );
		}
		return $out;
	}

	/**
	 * The guest map override for the SAVED accent: '' when the default is in
	 * use (the shipped stylesheet already carries it).
	 */
	public static function frontend_css(): string {
		$accent = self::accent();
		return self::DEFAULT_ACCENT === $accent ? '' : self::frontend_css_for( $accent );
	}

	/**
	 * Pure: the .cmr-map rule blocks (light + dark) deriving the full
	 * accent family from one brand color, mirroring how the shipped palette
	 * treats #1f6b4e — light tint for soft states, lightened accent and
	 * near-ground tint in dark mode, text color by luminance in both.
	 *
	 * The dark family is emitted twice with the shipped stylesheet's exact
	 * three-state guards (see map.css): once under prefers-color-scheme for
	 * the Auto setting, once under the forced data-cmr-theme="dark"
	 * attribute — so a brand override and the operator's map theme compose
	 * instead of fighting.
	 */
	public static function frontend_css_for( string $accent, string $scope = '.cmr-map' ): string {
		$soft        = self::mix( $accent, '#ffffff', 0.12 );
		$dark_accent = self::mix( $accent, '#ffffff', 0.75 );
		$dark_soft   = self::mix( $accent, self::DARK_GROUND, 0.27 );
		$dark_family = '--cmr-pine:' . $dark_accent . ';--cmr-pine-soft:' . $dark_soft . ';--cmr-on-accent:' . self::text_on( $dark_accent, 0.45 ) . ';';

		// $scope is '.cmr-map' for the site-wide color, or one map's '#id'
		// for a per-map override (MapShortcode) — same rules, narrower target.
		return $scope . '{--cmr-pine:' . $accent . ';--cmr-pine-soft:' . $soft . ';--cmr-on-accent:' . self::text_on( $accent ) . ';}'
			. '@media (prefers-color-scheme: dark){' . $scope . ':not([data-cmr-theme="light"]){' . $dark_family . '}}'
			. $scope . '[data-cmr-theme="dark"]{' . $dark_family . '}';
	}

	/**
	 * Pure: one map's own accent as custom properties for its root's style
	 * attribute. map.css maps them onto the palette, light and dark, with the
	 * same three-state guards as frontend_css_for(), so a per-map color needs
	 * no style element and two maps on one page can still differ.
	 */
	public static function accent_style_for( string $accent ): string {
		$dark_accent = self::mix( $accent, '#ffffff', 0.75 );
		return '--cmr-a-pine:' . $accent
			. ';--cmr-a-soft:' . self::mix( $accent, '#ffffff', 0.12 )
			. ';--cmr-a-on:' . self::text_on( $accent )
			. ';--cmr-a-dpine:' . $dark_accent
			. ';--cmr-a-dsoft:' . self::mix( $accent, self::DARK_GROUND, 0.27 )
			. ';--cmr-a-don:' . self::text_on( $dark_accent, 0.45 ) . ';';
	}

	private function __construct() {
	}

	/**
	 * @return array{0:int, 1:int, 2:int}
	 */
	private static function rgb( string $hex ): array {
		$hex = ltrim( strtolower( trim( $hex ) ), '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		return array(
			(int) hexdec( substr( $hex, 0, 2 ) ),
			(int) hexdec( substr( $hex, 2, 2 ) ),
			(int) hexdec( substr( $hex, 4, 2 ) ),
		);
	}
}
