<?php
namespace CalendaristaMarina\Platform;

defined( 'ABSPATH' ) || exit;

/**
 * The public-checkout anti-spam gate, ported from Solo's proven layering:
 *
 *  1. per-client rate limit (transient keyed by an HMAC of the IP — the raw
 *     IP is never persisted, which keeps GDPR out of the picture),
 *  2. honeypot: a visually hidden "website" field a human never fills,
 *  3. render-time HMAC form token with a minimum age (bots submit instantly;
 *     humans cannot fill a checkout form in under 3 seconds) and a maximum
 *     age (stops replay from scraped pages; generous because page caches
 *     serve the token for a while).
 *
 * Deliberately fail-CLOSED on token problems and fail-OPEN on nothing: a
 * booking gate that silently waves requests through protects nobody.
 */
final class AntiSpam {

	private const TOKEN_MIN_AGE = 3;
	private const TOKEN_MAX_AGE = DAY_IN_SECONDS;
	private const RATE_LIMIT    = 10;
	private const RATE_WINDOW   = 10 * MINUTE_IN_SECONDS;

	public static function create_form_token(): string {
		$timestamp = (string) time();
		return $timestamp . '.' . hash_hmac( 'sha256', $timestamp, wp_salt( 'calendarista_marina_form_token' ) );
	}

	/**
	 * @return true|\WP_Error
	 */
	public static function gate( \WP_REST_Request $request ) {
		$limited = self::rate_limit();
		if ( true !== $limited ) {
			return $limited;
		}

		if ( '' !== trim( (string) $request->get_param( 'website' ) ) ) {
			return self::rejection();
		}

		if ( ! self::verify_form_token( (string) $request->get_param( 'formToken' ) ) ) {
			return self::rejection();
		}

		return true;
	}

	private static function verify_form_token( string $token ): bool {
		$parts = explode( '.', $token, 2 );
		if ( 2 !== count( $parts ) ) {
			return false;
		}
		list( $timestamp, $signature ) = $parts;
		$expected                      = hash_hmac( 'sha256', $timestamp, wp_salt( 'calendarista_marina_form_token' ) );
		if ( ! hash_equals( $expected, $signature ) ) {
			return false;
		}
		$age = time() - (int) $timestamp;
		return $age >= self::TOKEN_MIN_AGE && $age <= self::TOKEN_MAX_AGE;
	}

	/**
	 * @return true|\WP_Error
	 */
	private static function rate_limit() {
		$key   = 'calendarista_marina_rl_' . self::client_ip_hash();
		$count = (int) get_transient( $key );
		if ( $count >= self::RATE_LIMIT ) {
			return new \WP_Error(
				'calendarista_marina_rate_limited',
				__( 'Too many booking attempts from your network. Please wait a few minutes and try again.', 'calendarista-marina-lite' ),
				array( 'status' => 429 )
			);
		}
		set_transient( $key, $count + 1, self::RATE_WINDOW );
		return true;
	}

	private static function client_ip_hash(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '';
		return substr( hash_hmac( 'sha256', $ip, wp_salt( 'calendarista_marina_form_token' ) ), 0, 32 );
	}

	private static function rejection(): \WP_Error {
		// One deliberately vague message for honeypot and token failures —
		// detailed rejections teach bots which layer they tripped.
		return new \WP_Error(
			'calendarista_marina_invalid_submission',
			__( 'Your booking could not be submitted. Please refresh the page and try again.', 'calendarista-marina-lite' ),
			array( 'status' => 400 )
		);
	}
}
