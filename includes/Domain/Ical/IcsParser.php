<?php
namespace CalendaristaMarina\Domain\Ical;

defined( 'ABSPATH' ) || exit;

/**
 * A small, deliberately forgiving RFC 5545 reader for busy-time feeds.
 *
 * Own code, not a library: the subset a channel feed actually needs is
 * small enough to write and test properly. What it reads is VEVENT blocks and
 * a handful of properties out of them — UID, SUMMARY, DTSTART, DTEND,
 * DURATION, STATUS. Everything else in the file is skipped by design; alarms,
 * attendees and recurrence rules have no bearing on "is this berth occupied".
 *
 * FORGIVING IS THE REQUIREMENT. The input comes from Airbnb, Booking.com,
 * Pitchup, Vrbo and a dozen smaller systems, each with its own reading of the
 * spec, and a parser that rejects a whole feed over one malformed event has
 * turned a small problem into a double booking. So a bad event is dropped and
 * the rest of the feed is kept, and every value is treated as untrusted text.
 *
 * DATES COLLAPSE TO DAYS. A marina night is a day, and this plugin's
 * ranges are half-open [arrival, departure) throughout — which is also iCal's
 * own DTEND convention for all-day events, so the two models agree with no
 * timezone arithmetic at all. A DTSTART carrying a time (some systems send
 * 20260907T140000Z for a 2pm check-in) is reduced to its date: the night of
 * the 7th is occupied either way, and guessing at the remote system's
 * timezone could only move an occupied night to the wrong side of midnight.
 *
 * Pure PHP, no WordPress, no I/O — fetching is somebody else's job.
 */
final class IcsParser {

	/** Refuse to build an unbounded array from a hostile or broken feed. */
	public const MAX_EVENTS = 5000;

	/**
	 * Busy spans found in the calendar, in file order.
	 *
	 * Events that are cancelled, undated, or that resolve to an empty span
	 * are dropped silently — they carry no occupancy.
	 *
	 * @return array<int, array{uid:string, summary:string, arrival:string, departure:string}>
	 */
	public static function events( string $ics ): array {
		$lines   = self::unfold( $ics );
		$events  = array();
		$current = null;

		foreach ( $lines as $line ) {
			$upper = strtoupper( $line );

			if ( 'BEGIN:VEVENT' === $upper ) {
				$current = array();
				continue;
			}
			if ( null === $current ) {
				continue;
			}
			if ( 'END:VEVENT' === $upper ) {
				$event = self::to_event( $current );
				if ( null !== $event ) {
					$events[] = $event;
					if ( count( $events ) >= self::MAX_EVENTS ) {
						return $events;
					}
				}
				$current = null;
				continue;
			}

			/*
			 * A nested component (VALARM) carries properties whose names
			 * collide with the ones read here — most importantly DURATION,
			 * which on an alarm is a reminder offset, not the length of the
			 * stay. Skipping everything between a nested BEGIN: and its END:
			 * is the cheap, correct way not to read an alarm's fields.
			 */
			if ( 0 === strpos( $upper, 'BEGIN:' ) ) {
				$current['_depth'] = ( (int) ( $current['_depth'] ?? 0 ) ) + 1;
				continue;
			}
			if ( 0 === strpos( $upper, 'END:' ) ) {
				$current['_depth'] = max( 0, ( (int) ( $current['_depth'] ?? 0 ) ) - 1 );
				continue;
			}
			if ( (int) ( $current['_depth'] ?? 0 ) > 0 ) {
				continue;
			}

			$parsed = self::split_line( $line );
			if ( null === $parsed ) {
				continue;
			}
			// First occurrence wins. A duplicated property is a broken feed,
			// and the first value is the one a strict reader would have used.
			if ( ! isset( $current[ $parsed['name'] ] ) ) {
				$current[ $parsed['name'] ] = $parsed['value'];
			}
		}

		return $events;
	}

	/**
	 * @param array<string, mixed> $props
	 * @return array{uid:string, summary:string, arrival:string, departure:string}|null
	 */
	private static function to_event( array $props ): ?array {
		if ( isset( $props['STATUS'] ) && 'CANCELLED' === strtoupper( trim( (string) $props['STATUS'] ) ) ) {
			return null;
		}
		if ( ! isset( $props['DTSTART'] ) ) {
			return null;
		}

		$arrival = self::to_date( (string) $props['DTSTART'] );
		if ( '' === $arrival ) {
			return null;
		}

		$departure = '';
		if ( isset( $props['DTEND'] ) ) {
			$departure = self::to_date( (string) $props['DTEND'] );
		} elseif ( isset( $props['DURATION'] ) ) {
			$days = self::duration_days( (string) $props['DURATION'] );
			if ( $days > 0 ) {
				$departure = self::add_days( $arrival, $days );
			}
		}

		/*
		 * No DTEND and no usable DURATION means a one-day event (RFC 5545
		 * 3.6.1). The same correction rescues a feed that sends DTEND equal
		 * to DTSTART, which several systems do when they mean "one night":
		 * read literally that is a zero-length span occupying nothing, and
		 * honouring it literally would leave a sold night on sale.
		 */
		if ( '' === $departure || $departure <= $arrival ) {
			$departure = self::add_days( $arrival, 1 );
		}

		$uid = isset( $props['UID'] ) ? self::unescape( (string) $props['UID'] ) : '';
		if ( '' === $uid ) {
			// A UID is required by the spec and missing in the wild. Deriving
			// one from the span keeps the stored row's unique key meaningful
			// and stable across polls, which is all this UID is used for.
			$uid = 'cmr-derived-' . md5( $arrival . '|' . $departure );
		}

		return array(
			'uid'       => self::clip( $uid, 191 ),
			'summary'   => self::clip( isset( $props['SUMMARY'] ) ? self::unescape( (string) $props['SUMMARY'] ) : '', 190 ),
			'arrival'   => $arrival,
			'departure' => $departure,
		);
	}

	/**
	 * Content lines, unfolded.
	 *
	 * RFC 5545 folds with CRLF plus one leading space or tab. Feeds in the
	 * wild fold with a bare LF, so the text is normalised first and both
	 * continuations are then joined.
	 *
	 * @return array<int, string>
	 */
	private static function unfold( string $ics ): array {
		// Strip a UTF-8 BOM. Several exporters emit one, and it would
		// otherwise become part of the first property name.
		if ( 0 === strncmp( $ics, "\xEF\xBB\xBF", 3 ) ) {
			$ics = substr( $ics, 3 );
		}
		$ics = str_replace( array( "\r\n", "\r" ), "\n", $ics );
		$ics = str_replace( array( "\n ", "\n\t" ), '', $ics );

		$lines = array();
		foreach ( explode( "\n", $ics ) as $line ) {
			if ( '' !== trim( $line ) ) {
				$lines[] = trim( $line );
			}
		}
		return $lines;
	}

	/**
	 * Split "NAME;PARAM=VALUE:content" into its parts.
	 *
	 * The colon search skips quoted parameter values, because a parameter
	 * may legally contain one (CN="Reception: main gate") and splitting on
	 * that colon would cut the line in the wrong place.
	 *
	 * @return array{name:string, value:string}|null
	 */
	private static function split_line( string $line ): ?array {
		$in_quotes = false;
		$colon     = -1;
		$length    = strlen( $line );

		for ( $i = 0; $i < $length; $i++ ) {
			$char = $line[ $i ];
			if ( '"' === $char ) {
				$in_quotes = ! $in_quotes;
				continue;
			}
			if ( ':' === $char && ! $in_quotes ) {
				$colon = $i;
				break;
			}
		}
		if ( $colon < 1 ) {
			return null;
		}

		$left      = substr( $line, 0, $colon );
		$semicolon = strpos( $left, ';' );

		return array(
			'name'  => strtoupper( false === $semicolon ? $left : substr( $left, 0, $semicolon ) ),
			'value' => substr( $line, $colon + 1 ),
		);
	}

	/**
	 * The date part of an iCal DATE or DATE-TIME value, as Y-m-d.
	 *
	 * Any time and any timezone are discarded — see the class docblock.
	 */
	private static function to_date( string $value ): string {
		$value = trim( $value );
		if ( ! preg_match( '/^(\d{4})(\d{2})(\d{2})/', $value, $matches ) ) {
			return '';
		}
		$year  = (int) $matches[1];
		$month = (int) $matches[2];
		$day   = (int) $matches[3];

		if ( ! checkdate( $month, $day, $year ) ) {
			return '';
		}
		return sprintf( '%04d-%02d-%02d', $year, $month, $day );
	}

	/**
	 * An ISO 8601 duration in whole days, rounded UP.
	 *
	 * Up is the conservative direction: a stay expressed as PT20H still
	 * occupies a night, and over-blocking by a day costs one vacancy while
	 * under-blocking costs a double booking.
	 */
	private static function duration_days( string $value ): int {
		$value = strtoupper( trim( $value ) );
		if ( ! preg_match( '/^[+-]?P(?:(\d+)W)?(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?)?$/', $value, $matches ) ) {
			return 0;
		}
		$seconds = ( (int) ( $matches[1] ?? 0 ) ) * 604800
			+ ( (int) ( $matches[2] ?? 0 ) ) * 86400
			+ ( (int) ( $matches[3] ?? 0 ) ) * 3600
			+ ( (int) ( $matches[4] ?? 0 ) ) * 60
			+ ( (int) ( $matches[5] ?? 0 ) );

		return $seconds > 0 ? (int) ceil( $seconds / 86400 ) : 0;
	}

	private static function add_days( string $date, int $days ): string {
		return ( new \DateTimeImmutable( $date ) )->modify( '+' . $days . ' day' )->format( 'Y-m-d' );
	}

	/** Trim to a column width without splitting a multi-byte character. */
	private static function clip( string $value, int $length ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $length ) : substr( $value, 0, $length );
	}

	/**
	 * RFC 5545 3.3.11 text unescaping.
	 *
	 * Done in ONE left-to-right pass rather than a chain of str_replace
	 * calls: a chain turns the escaped backslash in "\\n" into a real
	 * backslash and then reads the surviving "n" as a newline marker.
	 */
	private static function unescape( string $value ): string {
		return (string) preg_replace_callback(
			'/\\\\(.)/s',
			static function ( array $matches ): string {
				switch ( strtolower( $matches[1] ) ) {
					case 'n':
						return "\n";
					case ',':
						return ',';
					case ';':
						return ';';
					case '\\':
						return '\\';
					default:
						return $matches[1];
				}
			},
			$value
		);
	}

	private function __construct() {
	}
}
