<?php
namespace CalendaristaMarina\Domain\Availability;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Install\Tables;
use CalendaristaMarina\Support\DateRange;
use CalendaristaMarina\Support\Transaction;

/**
 * Closures: nights the marina takes off sale itself. One store for every
 * writer: they share the validation, the writes and the affected-bookings
 * count below, so no two screens can disagree about what a closure is.
 *
 * DAYS AND NIGHTS. An operator closes DAYS ("closed 24 to 26 November");
 * the engine sells NIGHTS. Closing a day closes the night that starts on it:
 * days date_from..date_to (both inclusive) become the half-open night range
 * [date_from, date_to + 1 day). So for a closure of 24–26 November:
 *
 *   - the nights of the 24th, 25th and 26th cannot be booked;
 *   - a guest may still DEPART on the 24th (their last night is the 23rd);
 *   - a guest may ARRIVE on the 27th, but not on the 26th, because the night
 *     of the 26th is closed.
 *
 * That is the same convention a reservation uses (a stay 12→15 occupies the
 * nights of 12, 13 and 14), so a closure and a stay that share a changeover
 * date never collide.
 *
 * A closure is honoured on exactly the paths an imported channel block is:
 * holds, checkout and the front desk's manual booking (BookingService),
 * moving a stay (FrontDeskService::reschedule), book-by-type assignment
 * (BerthAssigner), the marina map (state_map, where a closed berth reads as
 * "blocked") and the availability calendar. The published iCal feed lists
 * it too, so other channels stop selling the night.
 *
 * WHAT A CLOSURE COVERS (a "target"): one berth; one marina (berth_id NULL,
 * property_id set — the admin's "All berths", which also covers berths
 * added to that marina later); or every marina (both NULL — the app's "all").
 *
 * Shared by both editions: a site that moves between them keeps its
 * database, and nights the operator closed must stay closed either way.
 * Messages are escaped where they are thrown, like every domain message
 * here, and decoded once by the REST layer.
 */
final class Closures {

	/** Longest closure, in days — the same cap a stay has. */
	public const MAX_DAYS = 366;

	/** Longest note, in characters (the column is VARCHAR(190)). */
	public const NOTE_MAX = 190;

	/**
	 * The night range a run of whole days closes.
	 *
	 * @throws \InvalidArgumentException On a malformed date, an end before the start, or a run longer than MAX_DAYS.
	 */
	public static function nights_for_days( string $date_from, string $date_to ): DateRange {
		if ( ! DateRange::is_valid_date( $date_from ) || ! DateRange::is_valid_date( $date_to ) ) {
			throw new \InvalidArgumentException( 'Dates must be Y-m-d.' );
		}
		if ( $date_to < $date_from ) {
			throw new \InvalidArgumentException( 'The last day is before the first.' );
		}
		$departure = ( new \DateTimeImmutable( $date_to ) )->modify( '+1 day' )->format( 'Y-m-d' );
		return DateRange::create( $date_from, $departure, self::MAX_DAYS );
	}

	/**
	 * The whole days a stored night range closes: the inverse of
	 * nights_for_days().
	 *
	 * @return array{0: string, 1: string} date_from, date_to (inclusive).
	 */
	public static function days_for_nights( string $arrival, string $departure ): array {
		return array( $arrival, ( new \DateTimeImmutable( $departure ) )->modify( '-1 day' )->format( 'Y-m-d' ) );
	}

	/**
	 * True when no closure covers any night of the range on this berth:
	 * neither one on the berth itself, nor one on its marina, nor one on
	 * every marina.
	 */
	public static function berth_free( int $berth_id, DateRange $range ): bool {
		global $wpdb;

		$closures = Tables::closures();
		$berths  = Tables::berths();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		return null === $wpdb->get_var(
			$wpdb->prepare(
				'SELECT c.id FROM %i c
				WHERE c.arrival < %s AND c.departure > %s
				  AND ( c.berth_id = %d
				     OR ( c.berth_id IS NULL AND ( c.property_id IS NULL OR c.property_id = ( SELECT p.property_id FROM %i p WHERE p.id = %d ) ) ) )
				LIMIT 1',
				$closures,
				$range->departure,
				$range->arrival,
				$berth_id,
				$berths,
				$berth_id
			)
		);
	}

	/**
	 * Which of a marina's berths are closed for any night of the range, in
	 * one query. `true` instead of a list means every berth is.
	 *
	 * @return array<int, true>|true
	 */
	public static function closed_berths( int $property_id, DateRange $range ) {
		global $wpdb;

		$closures = Tables::closures();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT COALESCE(berth_id, 0) FROM %i
				WHERE ( property_id = %d OR property_id IS NULL ) AND arrival < %s AND departure > %s',
				$closures,
				$property_id,
				$range->departure,
				$range->arrival
			)
		);
		$ids = array_map( 'intval', is_array( $rows ) ? $rows : array() );
		if ( in_array( 0, $ids, true ) ) {
			return true;
		}
		return array_fill_keys( $ids, true );
	}

	/**
	 * Closed nights of a marina's ACTIVE berths as ranges, one row per berth
	 * a closure covers — the shape the availability calendar folds in with
	 * holds and channel blocks.
	 *
	 * @return array<int, array{berth_id: int|string, arrival: string, departure: string, berth_type_id: int|string}>
	 */
	public static function ranges( int $property_id, string $start, string $end, int $berth_id = 0 ): array {
		global $wpdb;

		$closures = Tables::closures();
		$berths  = Tables::berths();

		// Non-positive means "every berth", as before.
		$berth_id = max( 0, $berth_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.id AS berth_id, c.arrival, c.departure, p.berth_type_id
			FROM %i c
			INNER JOIN %i p
			   ON ( c.berth_id = p.id OR ( c.berth_id IS NULL AND ( c.property_id IS NULL OR c.property_id = p.property_id ) ) )
			WHERE p.property_id = %d
			  AND p.status = 'active'
			  AND c.arrival < %s
			  AND c.departure > %s
			  AND ( %d = 0 OR p.id = %d )",
				$closures,
				$berths,
				$property_id,
				$end,
				$start,
				$berth_id,
				$berth_id
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Closures that cover one berth inside a window, for its published feed.
	 *
	 * @return array<int, array{id: int|string, arrival: string, departure: string}>
	 */
	public static function for_berth( int $berth_id, string $from, string $to ): array {
		global $wpdb;

		$closures = Tables::closures();
		$berths  = Tables::berths();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT c.id, c.arrival, c.departure FROM %i c
				INNER JOIN %i p ON p.id = %d
				WHERE c.arrival < %s AND c.departure > %s
				  AND ( c.berth_id = p.id OR ( c.berth_id IS NULL AND ( c.property_id IS NULL OR c.property_id = p.property_id ) ) )
				ORDER BY c.arrival ASC',
				$closures,
				$berths,
				$berth_id,
				$to,
				$from
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	// ── writing ──────────────────────────────────────────────────────────

	/**
	 * A closure covering every berth of every marina.
	 *
	 * @return array<int, array{berth_id: int|null, property_id: int|null}>
	 */
	public static function whole_site(): array {
		return array(
			array(
				'berth_id'    => null,
				'property_id' => null,
			),
		);
	}

	/**
	 * A closure covering every berth of one marina, today's and tomorrow's.
	 *
	 * @return array<int, array{berth_id: int|null, property_id: int|null}>
	 * @throws \InvalidArgumentException When the marina does not exist.
	 */
	public static function whole_marina( int $property_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $property_id <= 0 || null === $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d', Tables::properties(), $property_id ) ) ) {
			throw new \InvalidArgumentException( esc_html__( 'That marina does not exist.', 'calendarista-marina-lite' ) );
		}
		return array(
			array(
				'berth_id'    => null,
				'property_id' => $property_id,
			),
		);
	}

	/**
	 * One target per berth. Each berth must exist and not be retired, and,
	 * when $property_id is given, belong to that marina.
	 *
	 * @param int[] $berth_ids From parse_berth_ids().
	 * @return array<int, array{berth_id: int|null, property_id: int|null}>
	 * @throws \InvalidArgumentException When the list is empty or names a berth that cannot be closed.
	 */
	public static function berths( array $berth_ids, int $property_id = 0 ): array {
		global $wpdb;

		if ( array() === $berth_ids ) {
			throw new \InvalidArgumentException( esc_html__( 'Choose at least one berth, or all of them.', 'calendarista-marina-lite' ) );
		}
		$berths = Tables::berths();
		$in     = implode( ',', array_fill( 0, count( $berth_ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT id, property_id FROM %i WHERE status <> 'retired' AND id IN ($in)", array_merge( array( $berths ), $berth_ids ) ), ARRAY_A );
		$found = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( $property_id <= 0 || (int) $row['property_id'] === $property_id ) {
				$found[ (int) $row['id'] ] = (int) $row['property_id'];
			}
		}
		if ( count( $found ) !== count( $berth_ids ) ) {
			throw new \InvalidArgumentException( esc_html__( 'One of those berths does not exist.', 'calendarista-marina-lite' ) );
		}

		$targets = array();
		foreach ( $berth_ids as $id ) {
			$targets[] = array(
				'berth_id'    => $id,
				'property_id' => $found[ $id ],
			);
		}
		return $targets;
	}

	/**
	 * A non-empty list of positive integer ids (numbers or numeric
	 * strings), de-duplicated; null for anything else.
	 *
	 * @param mixed $raw
	 * @return int[]|null
	 */
	public static function parse_berth_ids( $raw ): ?array {
		if ( ! is_array( $raw ) || array() === $raw || count( $raw ) > 500 ) {
			return null;
		}
		$ids = array();
		foreach ( $raw as $value ) {
			if ( is_int( $value ) && $value > 0 ) {
				$ids[] = $value;
			} elseif ( is_string( $value ) && 1 === preg_match( '/^[1-9]\d{0,18}$/', $value ) ) {
				$ids[] = (int) $value;
			} else {
				return null;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Close whole days on some targets, in one transaction. Never touches a
	 * booking; the count of stays already on those nights comes back so the
	 * caller can warn.
	 *
	 * @param array<int, array{berth_id: int|null, property_id: int|null}> $targets
	 * @param string                                                     $note Plain text; sanitised here.
	 * @return array{ids: int[], affected: int}
	 * @throws \InvalidArgumentException On bad days or an over-long note (user-facing message).
	 * @throws \RuntimeException When the rows could not be written.
	 */
	public static function create( array $targets, string $date_from, string $date_to, string $note, int $user_id ): array {
		global $wpdb;

		try {
			$range = self::nights_for_days( trim( $date_from ), trim( $date_to ) );
		} catch ( \InvalidArgumentException $e ) {
			throw new \InvalidArgumentException(
				esc_html(
					sprintf(
						/* translators: %d: the longest closure allowed, in days. */
						__( 'Choose the first and the last closed day. The last day cannot be before the first, and one closure covers at most %d days.', 'calendarista-marina-lite' ),
						self::MAX_DAYS
					)
				)
			);
		}

		$note = sanitize_text_field( $note );
		if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $note ) : strlen( $note ) ) > self::NOTE_MAX ) {
			throw new \InvalidArgumentException(
				esc_html(
					sprintf(
						/* translators: %d: the longest note allowed, in characters. */
						__( 'Write a note of up to %d characters.', 'calendarista-marina-lite' ),
						self::NOTE_MAX
					)
				)
			);
		}
		if ( array() === $targets ) {
			throw new \InvalidArgumentException( esc_html__( 'Choose at least one berth, or all of them.', 'calendarista-marina-lite' ) );
		}

		$now = gmdate( 'Y-m-d H:i:s' );
		$ids = Transaction::run(
			static function () use ( $wpdb, $targets, $range, $note, $user_id, $now ): array {
				$ids = array();
				foreach ( $targets as $target ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
					$inserted = $wpdb->insert(
						Tables::closures(),
						array(
							'property_id' => $target['property_id'],
							'berth_id'    => $target['berth_id'],
							'arrival'     => $range->arrival,
							'departure'   => $range->departure,
							'note'        => $note,
							'created_by'  => $user_id,
							'created_at'  => $now,
						),
						array( '%d', '%d', '%s', '%s', '%s', '%d', '%s' )
					);
					if ( false === $inserted ) {
						throw new \RuntimeException( 'Could not save the closure.' );
					}
					$ids[] = (int) $wpdb->insert_id;
				}
				return $ids;
			}
		);

		return array(
			'ids'      => $ids,
			'affected' => self::affected_bookings( $targets, $range ),
		);
	}

	/**
	 * Delete one closure.
	 *
	 * @return bool False when there was no such closure.
	 * @throws \RuntimeException When the delete failed.
	 */
	public static function delete( int $id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$deleted = $wpdb->delete( Tables::closures(), array( 'id' => $id ), array( '%d' ) );
		if ( false === $deleted ) {
			throw new \RuntimeException( 'Could not remove the closure.' );
		}
		return $deleted > 0;
	}

	/**
	 * Non-cancelled stays already on any night the targets close.
	 *
	 * @param array<int, array{berth_id: int|null, property_id: int|null}> $targets
	 */
	public static function affected_bookings( array $targets, DateRange $range ): int {
		global $wpdb;

		$items        = Tables::reservation_items();
		$reservations = Tables::reservations();
		$statuses     = AvailabilityService::blocking_statuses();

		$berth_ids = array();
		$marina_ids  = array();
		$all       = false;
		foreach ( $targets as $target ) {
			if ( null !== $target['berth_id'] ) {
				$berth_ids[] = (int) $target['berth_id'];
			} elseif ( null !== $target['property_id'] ) {
				$marina_ids[] = (int) $target['property_id'];
			} else {
				$all = true;
			}
		}

		// Each id list is switched on by its flag; an empty list is padded
		// with one dummy id (its flag is 0, so it never matches) to keep the
		// IN () valid.
		$use_berths  = array() !== $berth_ids ? 1 : 0;
		$use_marinas = array() !== $marina_ids ? 1 : 0;
		$berth_ids   = $use_berths ? $berth_ids : array( 0 );
		$marina_ids  = $use_marinas ? $marina_ids : array( 0 );

		$status_in = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		$berth_in  = implode( ',', array_fill( 0, count( $berth_ids ), '%d' ) );
		$marina_in = implode( ',', array_fill( 0, count( $marina_ids ), '%d' ) );
		$args      = array_merge(
			array( $items, $reservations, $range->departure, $range->arrival ),
			$statuses,
			array( $all ? 1 : 0, $use_berths ),
			$berth_ids,
			array( $use_marinas ),
			$marina_ids
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT r.id) FROM %i ri INNER JOIN %i r ON r.id = ri.reservation_id
			WHERE ri.arrival < %s AND ri.departure > %s AND r.status IN ($status_in)
			  AND ( %d = 1 OR ( %d = 1 AND ri.berth_id IN ($berth_in) ) OR ( %d = 1 AND ri.property_id IN ($marina_in) ) )",
				$args
			)
		);
	}

	/**
	 * Stored closures touching the days from $from to $to (inclusive; '' =
	 * no end), oldest first, with the berth code and marina name. With a marina,
	 * only what closes something there: its berths, the marina itself, and
	 * closures of every marina. The ids list narrows it to those rows.
	 *
	 * @param int[] $ids
	 * @return array<int, array<string, mixed>>
	 */
	public static function rows( string $from, string $to = '', int $property_id = 0, array $ids = array() ): array {
		global $wpdb;

		$closures   = Tables::closures();
		$berths    = Tables::berths();
		$properties = Tables::properties();

		// A closure covers days arrival .. departure-1, so it touches the
		// window when departure > from and arrival <= to ('' = no end).
		// Non-positive marina = every marina; an empty ids list = no narrowing
		// (padded with one dummy id so the IN () stays valid).
		$property_id = max( 0, $property_id );
		$use_ids     = array() !== $ids ? 1 : 0;
		$ids         = $use_ids ? array_map( 'intval', $ids ) : array( 0 );
		$in          = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$args        = array_merge(
			// MySQL refuses to compare a DATE with '' even on the dead side of an OR, so "no end" is an open bound.
			array( $closures, $berths, $properties, $from, '' === $to ? '9999-12-31' : $to, $property_id, $property_id, $use_ids ),
			$ids
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT x.id, x.property_id, x.berth_id, x.arrival, x.departure, x.note, x.created_by, x.created_at, p.code, pr.name AS property_name FROM %i x LEFT JOIN %i p ON p.id = x.berth_id LEFT JOIN %i pr ON pr.id = x.property_id WHERE x.departure > %s AND x.arrival <= %s AND ( %d = 0 OR x.property_id = %d OR x.property_id IS NULL ) AND ( %d = 0 OR x.id IN ($in) ) ORDER BY x.arrival ASC, x.id ASC", $args ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/** Remove the closures of a berth that is being deleted. */
	public static function forget_berth( int $berth_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->delete( Tables::closures(), array( 'berth_id' => $berth_id ), array( '%d' ) );
	}

	private function __construct() {
	}
}
