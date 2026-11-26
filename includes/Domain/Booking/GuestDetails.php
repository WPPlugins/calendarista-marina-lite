<?php
namespace CalendaristaMarina\Domain\Booking;

defined( 'ABSPATH' ) || exit;

/**
 * The optional checkout fields a marina asks for beyond name and email:
 * phone, vehicle registration, expected arrival time, special requests, and
 * an accepted-terms stamp.
 *
 * ONE place owns the field list, the cleaning rules and the required-field
 * check, so the public checkout, the front desk, the emails and the GDPR
 * exporter/eraser can never disagree about what a guest
 * detail is. Values live in the reservation's meta JSON under the META keys
 * below — they are displayed, never filtered, so no column is warranted.
 *
 * Pure PHP (no WordPress calls): the cleaning is covered by unit tests.
 */
final class GuestDetails {

	public const OFF      = 'off';
	public const OPTIONAL = 'optional';
	public const REQUIRED = 'required';

	/** Settings key => reservation meta key. */
	public const FIELDS = array(
		'phone'       => 'guest_phone',
		'vehicle'     => 'vehicle_reg',
		'arrivalTime' => 'arrival_time',
		'notes'       => 'guest_notes',
	);

	/** Meta key recording when the guest ticked the terms box. */
	public const TERMS_META = 'terms_accepted_at';

	private const MAX_LENGTH = array(
		'guest_phone'  => 40,
		'vehicle_reg'  => 80,
		'arrival_time' => 5,
		'guest_notes'  => 1000,
	);

	/**
	 * What a fresh install asks for. Phone, plates and requests are what
	 * front desks need most, so they start OPTIONAL — visible, never a
	 * barrier; arrival time and terms stay off until the operator wants them.
	 *
	 * @return array<string, string>
	 */
	public static function default_config(): array {
		return array(
			'phone'       => self::OPTIONAL,
			'vehicle'     => self::OPTIONAL,
			'arrivalTime' => self::OFF,
			'notes'       => self::OPTIONAL,
			'terms'       => self::OFF,
			'termsUrl'    => '',
		);
	}

	/**
	 * @param mixed $raw
	 * @return array<string, string>
	 */
	public static function sanitize_config( $raw ): array {
		$raw    = is_array( $raw ) ? $raw : array();
		$config = self::default_config();
		foreach ( array_keys( self::FIELDS ) as $key ) {
			$mode = (string) ( $raw[ $key ] ?? $config[ $key ] );
			if ( in_array( $mode, array( self::OFF, self::OPTIONAL, self::REQUIRED ), true ) ) {
				$config[ $key ] = $mode;
			}
		}
		// Terms are all-or-nothing: an optional terms box means nothing.
		$config['terms']    = self::REQUIRED === ( $raw['terms'] ?? '' ) ? self::REQUIRED : self::OFF;
		$url                = trim( (string) ( $raw['termsUrl'] ?? '' ) );
		$config['termsUrl'] = 1 === preg_match( '#^https?://[^\s"<>]+$#i', $url ) ? $url : '';
		return $config;
	}

	/**
	 * Cleans submitted values, keyed by META key. Unknown keys are dropped;
	 * empty values are omitted so meta stays small. An arrival time that is
	 * not a real HH:MM is dropped rather than stored as junk.
	 *
	 * @param array<string, mixed> $input Keyed by META key.
	 * @return array<string, string>
	 */
	public static function clean( array $input ): array {
		$out = array();
		foreach ( self::FIELDS as $meta ) {
			if ( ! isset( $input[ $meta ] ) || ! is_scalar( $input[ $meta ] ) ) {
				continue;
			}
			$value = (string) $input[ $meta ];
			$value = 'guest_notes' === $meta
				? self::clean_multiline( $value )
				: trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $value ) ) );
			if ( 'arrival_time' === $meta ) {
				$value = 1 === preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $value ) ? $value : '';
			}
			if ( function_exists( 'mb_substr' ) ) {
				$value = mb_substr( $value, 0, self::MAX_LENGTH[ $meta ] );
			} else {
				$value = substr( $value, 0, self::MAX_LENGTH[ $meta ] );
			}
			if ( '' !== $value ) {
				$out[ $meta ] = $value;
			}
		}
		return $out;
	}

	/**
	 * The fields a checkout config makes mandatory but the guest left empty,
	 * as settings keys ('phone', 'vehicle'…, and 'terms').
	 *
	 * @param array<string, string> $config  From sanitize_config().
	 * @param array<string, string> $details From clean().
	 * @return array<int, string>
	 */
	public static function missing( array $config, array $details, bool $terms_accepted ): array {
		$missing = array();
		foreach ( self::FIELDS as $key => $meta ) {
			if ( self::REQUIRED === ( $config[ $key ] ?? self::OFF ) && '' === ( $details[ $meta ] ?? '' ) ) {
				$missing[] = $key;
			}
		}
		if ( self::REQUIRED === ( $config['terms'] ?? self::OFF ) && ! $terms_accepted ) {
			$missing[] = 'terms';
		}
		return $missing;
	}

	/**
	 * Only the fields the config switches on survive: a crafted request
	 * cannot store a field the operator turned off.
	 *
	 * @param array<string, string> $config
	 * @param array<string, string> $details
	 * @return array<string, string>
	 */
	public static function allowed( array $config, array $details ): array {
		foreach ( self::FIELDS as $key => $meta ) {
			if ( self::OFF === ( $config[ $key ] ?? self::OFF ) ) {
				unset( $details[ $meta ] );
			}
		}
		return $details;
	}

	/**
	 * The REST/SPA shape (camelCase), always every key.
	 *
	 * @param array<string, mixed> $meta
	 * @return array<string, string>
	 */
	public static function present( array $meta ): array {
		return array(
			'guestPhone'      => (string) ( $meta['guest_phone'] ?? '' ),
			'vehicleReg'      => (string) ( $meta['vehicle_reg'] ?? '' ),
			'arrivalTime'     => (string) ( $meta['arrival_time'] ?? '' ),
			'guestNotes'      => (string) ( $meta['guest_notes'] ?? '' ),
			'termsAcceptedAt' => (string) ( $meta[ self::TERMS_META ] ?? '' ),
		);
	}

	private static function clean_multiline( string $value ): string {
		$value = wp_strip_all_tags( str_replace( array( "\r\n", "\r" ), "\n", $value ) );
		$lines = array_map( static fn( string $line ): string => trim( (string) preg_replace( '/[ \t]+/u', ' ', $line ) ), explode( "\n", $value ) );
		return trim( (string) preg_replace( "/\n{3,}/", "\n\n", implode( "\n", $lines ) ) );
	}
}
