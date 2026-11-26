<?php
namespace CalendaristaMarina\Domain\Ical;

defined( 'ABSPATH' ) || exit;

/**
 * Dependency-free RFC 5545 writer (Solo's approach — its iCal output is the
 * cleaner of the two sibling implementations, ported here without the
 * booking-specific plumbing).
 *
 * A marina stay is an ALL-DAY event: DTSTART;VALUE=DATE arrival,
 * DTEND;VALUE=DATE departure — and iCal's DTEND is exclusive, which lines
 * up exactly with this plugin's half-open [arrival, departure) convention.
 * No timezone maths, by construction.
 *
 *
 * Two shapes come out of here. `build()` writes the single event that goes
 * to a guest as an email attachment. `feed()` writes the published calendar
 * an OTA subscribes to — many events in one VCALENDAR, no METHOD (a feed is
 * a subscription, not an invitation), and TRANSP:OPAQUE, because the whole
 * point of a channel feed is to say "this is busy".
 *
 * Pure PHP (the UID host and timestamps are injected), fully unit-tested.
 */
final class IcsWriter {

	/**
	 * @param array{
	 *   uid:string, summary:string, description?:string, location?:string,
	 *   arrival:string, departure:string, stamp?:string, url?:string
	 * } $event  Dates as Y-m-d; stamp as a UTC "Ymd\THis\Z" string.
	 */
	public static function build( array $event ): string {
		$lines = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//Calendarista Marina//EN',
			'CALSCALE:GREGORIAN',
			'METHOD:PUBLISH',
			'BEGIN:VEVENT',
			'UID:' . self::escape( (string) $event['uid'] ),
			'DTSTAMP:' . ( isset( $event['stamp'] ) && '' !== (string) $event['stamp'] ? (string) $event['stamp'] : gmdate( 'Ymd\THis\Z' ) ),
			'DTSTART;VALUE=DATE:' . str_replace( '-', '', (string) $event['arrival'] ),
			'DTEND;VALUE=DATE:' . str_replace( '-', '', (string) $event['departure'] ),
			'SUMMARY:' . self::escape( (string) $event['summary'] ),
		);
		if ( '' !== (string) ( $event['description'] ?? '' ) ) {
			$lines[] = 'DESCRIPTION:' . self::escape( (string) $event['description'] );
		}
		if ( '' !== (string) ( $event['location'] ?? '' ) ) {
			$lines[] = 'LOCATION:' . self::escape( (string) $event['location'] );
		}
		if ( '' !== (string) ( $event['url'] ?? '' ) ) {
			$lines[] = 'URL:' . self::escape( (string) $event['url'] );
		}
		$lines[] = 'STATUS:CONFIRMED';
		$lines[] = 'TRANSP:TRANSPARENT';
		$lines[] = 'END:VEVENT';
		$lines[] = 'END:VCALENDAR';

		$folded = array();
		foreach ( $lines as $line ) {
			$folded[] = self::fold( $line );
		}
		return implode( "\r\n", $folded ) . "\r\n";
	}

	/**
	 * The Google Calendar add-to-calendar link for the same all-day span.
	 */
	public static function google_link( string $summary, string $arrival, string $departure, string $details = '', string $location = '' ): string {
		$params = array(
			'action'   => 'TEMPLATE',
			'text'     => $summary,
			'dates'    => str_replace( '-', '', $arrival ) . '/' . str_replace( '-', '', $departure ),
			'details'  => $details,
			'location' => $location,
		);
		return 'https://calendar.google.com/calendar/render?' . http_build_query( array_filter( $params, static fn( $value ) => '' !== $value ) );
	}

	/**
	 * A published busy-time feed: one VEVENT per occupied span.
	 *
	 * METHOD is deliberately absent. METHOD:PUBLISH marks a calendar as an
	 * iTIP message, and some clients then treat each event as an invitation
	 * to accept; a subscription feed is neither. X-WR-CALNAME is not in RFC
	 * 5545 but every consumer that matters reads it, and a feed that shows up
	 * named after the berth is worth a non-standard line.
	 *
	 * TRANSP:OPAQUE, the opposite of the guest attachment: the guest's own
	 * copy should not make them look busy to their colleagues, while a feed
	 * exists precisely to mark the berth unavailable.
	 *
	 * @param array<int, array{uid:string, summary:string, arrival:string, departure:string, description?:string, stamp?:string}> $events
	 */
	public static function feed( array $events, string $calendar_name = '' ): string {
		$lines = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//Calendarista Marina//EN',
			'CALSCALE:GREGORIAN',
		);
		if ( '' !== $calendar_name ) {
			$lines[] = 'X-WR-CALNAME:' . self::escape( $calendar_name );
		}

		foreach ( $events as $event ) {
			$lines[] = 'BEGIN:VEVENT';
			$lines[] = 'UID:' . self::escape( (string) $event['uid'] );
			$lines[] = 'DTSTAMP:' . ( isset( $event['stamp'] ) && '' !== (string) $event['stamp'] ? (string) $event['stamp'] : gmdate( 'Ymd\THis\Z' ) );
			$lines[] = 'DTSTART;VALUE=DATE:' . str_replace( '-', '', (string) $event['arrival'] );
			$lines[] = 'DTEND;VALUE=DATE:' . str_replace( '-', '', (string) $event['departure'] );
			$lines[] = 'SUMMARY:' . self::escape( (string) $event['summary'] );
			if ( '' !== (string) ( $event['description'] ?? '' ) ) {
				$lines[] = 'DESCRIPTION:' . self::escape( (string) $event['description'] );
			}
			$lines[] = 'STATUS:CONFIRMED';
			$lines[] = 'TRANSP:OPAQUE';
			$lines[] = 'END:VEVENT';
		}

		$lines[] = 'END:VCALENDAR';

		$folded = array();
		foreach ( $lines as $line ) {
			$folded[] = self::fold( $line );
		}
		return implode( "\r\n", $folded ) . "\r\n";
	}

	/** RFC 5545 3.3.11: escape backslash, comma, semicolon; encode newlines. */
	private static function escape( string $value ): string {
		return str_replace(
			array( '\\', ',', ';', "\r\n", "\n" ),
			array( '\\\\', '\,', '\;', '\n', '\n' ),
			$value
		);
	}

	/** RFC 5545 3.1: content lines fold at 75 octets with a leading space. */
	private static function fold( string $line ): string {
		if ( strlen( $line ) <= 75 ) {
			return $line;
		}
		$out   = '';
		$chunk = substr( $line, 0, 75 );
		$rest  = substr( $line, 75 );
		$out  .= $chunk;
		while ( '' !== $rest ) {
			$out .= "\r\n " . substr( $rest, 0, 74 );
			$rest = substr( $rest, 74 );
		}
		return $out;
	}

	private function __construct() {
	}
}
