<?php
namespace CalendaristaMarina\Domain\Ical;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Domain\Availability\AvailabilityService;
use CalendaristaMarina\Install\Tables;
use CalendaristaMarina\Support\Transaction;

/**
 * iCal channel sync: publishing a berth's busy nights, and subscribing to
 * somebody else's.
 *
 * WHAT THIS IS AND IS NOT. This is not a channel manager. A channel manager
 * holds a live two-way connection to an OTA's API and moves rates, content
 * and reservations. iCal moves one fact — "these nights are not available" —
 * on a polling schedule that the OTA chooses, typically every one to four
 * hours. That window is real and it is the honest limitation of the feature:
 * two guests booking the same berth on two platforms inside the same polling
 * window will both succeed, and neither system will know until the next poll.
 * Say so in the interface; an operator who understands the window can work
 * with it, and one who thinks this is real-time protection cannot.
 *
 * WHY EXPORT NEEDS NO TABLE. A feed URL is derived — the berth id plus an
 * HMAC over one site secret — so there is nothing to keep in step with the
 * berth, nothing orphaned when it is deleted, and revoking every published
 * URL at once is a matter of rotating the secret. That is also the ONLY
 * revocation available, which is why the interface says so plainly.
 *
 * WHAT THE FEED DELIBERATELY DOES NOT SAY. No guest names, no email
 * addresses, no party sizes, no prices. A published feed is protected by an
 * unguessable URL and nothing more — it must be assumed readable by anyone
 * who ever holds the link, so it carries occupancy and a reservation
 * reference and stops there.
 *
 * EXPORTING IMPORTED BLOCKS IS DELIBERATE. If Airbnb sells a night, that
 * night must also disappear from Booking.com, and the only path between them
 * is this marina. The cost is an echo — a partner may re-import a block that
 * began with it — which resolves on its own because each sync REPLACES a
 * feed's blocks wholesale rather than accumulating them: when the original
 * booking goes, the block goes, and the echo drains one poll behind it.
 */
final class ChannelService {

	/** Rotating this revokes every published feed URL at once. */
	private const SECRET_OPTION = 'calendarista_marina_ical_secret';

	/** Days of history a published feed carries. */
	private const EXPORT_PAST_DAYS = 30;

	/** How far ahead a published feed looks. */
	private const EXPORT_FUTURE_DAYS = 730;

	/** Politeness to the remote host: how stale a feed must be to re-poll. */
	private const SYNC_INTERVAL_MINUTES = 15;

	/** Feeds polled per cron tick, so one marina cannot monopolise the run. */
	private const SYNC_BATCH = 10;

	/** A calendar larger than this is not a calendar; stop reading it. */
	private const MAX_BODY_BYTES = 2097152;

	/*
	 * ---------------------------------------------------------------
	 * Publishing
	 * ---------------------------------------------------------------
	 */

	/**
	 * The site's feed secret, minted on first use.
	 *
	 * Deliberately NOT wp_salt(): a salt rotation is a site-wide security
	 * action taken for unrelated reasons, and it must not silently break
	 * every URL an operator has pasted into five OTA back-offices.
	 */
	public static function secret(): string {
		$secret = (string) get_option( self::SECRET_OPTION, '' );
		if ( '' === $secret ) {
			$secret = wp_generate_password( 48, false, false );
			update_option( self::SECRET_OPTION, $secret, false );
		}
		return $secret;
	}

	/** Mint a new secret. Every previously published URL stops working. */
	public static function rotate_secret(): string {
		$secret = wp_generate_password( 48, false, false );
		update_option( self::SECRET_OPTION, $secret, false );
		return $secret;
	}

	public static function export_token( int $berth_id ): string {
		return substr( hash_hmac( 'sha256', 'ical-export|' . $berth_id, self::secret() ), 0, 32 );
	}

	/** Constant-time comparison: a token check is an authentication check. */
	public static function token_is_valid( int $berth_id, string $token ): bool {
		return '' !== $token && hash_equals( self::export_token( $berth_id ), $token );
	}

	public static function export_url( int $berth_id ): string {
		return add_query_arg(
			'token',
			self::export_token( $berth_id ),
			rest_url( 'calendarista-marina/v1/ical/' . $berth_id . '.ics' )
		);
	}

	/**
	 * The published calendar for one berth: its own reservations, the
	 * blocks imported from every other channel, and the marina's closures.
	 */
	public static function build_feed( int $berth_id ): string {
		global $wpdb;

		$today = gmdate( 'Y-m-d' );
		$from  = gmdate( 'Y-m-d', strtotime( $today . ' -' . self::EXPORT_PAST_DAYS . ' days' ) );
		$to    = gmdate( 'Y-m-d', strtotime( $today . ' +' . self::EXPORT_FUTURE_DAYS . ' days' ) );

		$berth = self::berth( $berth_id );
		$name  = null === $berth ? '' : trim( (string) $berth['property_name'] . ' — ' . (string) $berth['code'] );

		$items        = Tables::reservation_items();
		$reservations = Tables::reservations();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the status list is AvailabilityService::blocking_statuses(), written out (tests/phpunit/BlockingStatusesSqlTest.php).
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ri.id, ri.arrival, ri.departure, r.ref
				FROM %i ri
				INNER JOIN %i r ON r.id = ri.reservation_id
				WHERE ri.berth_id = %d
				  AND ri.arrival < %s
				  AND ri.departure > %s
				  AND r.status IN ('pending', 'confirmed', 'checked_in', 'checked_out')
				ORDER BY ri.arrival ASC",
				array( $items, $reservations, $berth_id, $to, $from )
			),
			ARRAY_A
		);

		$host   = self::uid_host();
		$stamp  = gmdate( 'Ymd\THis\Z' );
		$events = array();

		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$events[] = array(
				'uid'       => 'cmr-res-' . (int) $row['id'] . '@' . $host,
				// The reference, never the guest: see the class docblock.
				'summary'   => 'Booked — ' . (string) $row['ref'],
				'arrival'   => (string) $row['arrival'],
				'departure' => (string) $row['departure'],
				'stamp'     => $stamp,
			);
		}

		$blocks = Tables::ical_blocks();
		$feeds  = Tables::ical_feeds();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$block_rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT b.id, b.arrival, b.departure, f.label
				FROM %i b
				LEFT JOIN %i f ON f.id = b.feed_id
				WHERE b.berth_id = %d AND b.arrival < %s AND b.departure > %s
				ORDER BY b.arrival ASC',
				$blocks,
				$feeds,
				$berth_id,
				$to,
				$from
			),
			ARRAY_A
		);

		foreach ( is_array( $block_rows ) ? $block_rows : array() as $row ) {
			$label = trim( (string) $row['label'] );
			$events[] = array(
				'uid'       => 'cmr-blk-' . (int) $row['id'] . '@' . $host,
				'summary'   => '' === $label ? 'Blocked' : 'Blocked — ' . $label,
				'arrival'   => (string) $row['arrival'],
				'departure' => (string) $row['departure'],
				'stamp'     => $stamp,
			);
		}

		// Nights the marina closed itself: published so other channels stop
		// selling them too. The note stays private, like a guest's name.
		foreach ( \CalendaristaMarina\Domain\Availability\Closures::for_berth( $berth_id, $from, $to ) as $row ) {
			$events[] = array(
				'uid'       => 'cmr-cls-' . (int) $row['id'] . '-' . $berth_id . '@' . $host,
				'summary'   => 'Closed',
				'arrival'   => (string) $row['arrival'],
				'departure' => (string) $row['departure'],
				'stamp'     => $stamp,
			);
		}

		return IcsWriter::feed( $events, $name );
	}

	/**
	 * The host part of generated UIDs.
	 *
	 * A UID must be globally unique, and "1@localhost" from two different
	 * marinas is not. The site host is the one stable identifier available.
	 */
	private static function uid_host(): string {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		return is_string( $host ) && '' !== $host ? $host : 'calendarista-marina';
	}

	/*
	 * ---------------------------------------------------------------
	 * Subscriptions
	 * ---------------------------------------------------------------
	 */

	/**
	 * Every subscription for a property, newest last, with its berth's code.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function feeds( int $property_id ): array {
		global $wpdb;

		$feeds   = Tables::ical_feeds();
		$berths = Tables::berths();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT f.*, p.code AS berth_code
				FROM %i f
				LEFT JOIN %i p ON p.id = f.berth_id
				WHERE f.property_id = %d
				ORDER BY p.code ASC, f.id ASC',
				$feeds,
				$berths,
				$property_id
			),
			ARRAY_A
		);

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = self::shape( $row );
		}
		return $out;
	}

	/** @return array<string, mixed>|null */
	public static function feed( int $feed_id ): ?array {
		global $wpdb;

		$feeds   = Tables::ical_feeds();
		$berths = Tables::berths();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT f.*, p.code AS berth_code FROM %i f LEFT JOIN %i p ON p.id = f.berth_id WHERE f.id = %d',
				$feeds,
				$berths,
				$feed_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? self::shape( $row ) : null;
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	private static function shape( array $row ): array {
		return array(
			'id'            => (int) $row['id'],
			'propertyId'    => (int) $row['property_id'],
			'berthId'       => (int) $row['berth_id'],
			'berthCode'     => (string) ( $row['berth_code'] ?? '' ),
			'label'         => (string) $row['label'],
			'url'           => (string) $row['url'],
			'status'        => (string) $row['status'],
			'lastSyncedAt'  => null === $row['last_synced_at'] ? '' : (string) $row['last_synced_at'],
			'lastStatus'    => (string) $row['last_status'],
			'lastError'     => (string) $row['last_error'],
			'eventCount'    => (int) $row['last_event_count'],
			'conflictCount' => (int) $row['last_conflict_count'],
		);
	}

	/**
	 * Normalise a pasted subscription URL.
	 *
	 * webcal:// is not a protocol any HTTP client speaks — it is a hint to
	 * the desktop telling it to subscribe rather than download — and several
	 * OTAs hand it to operators anyway. Rewriting it is the difference
	 * between "it just worked" and a support ticket.
	 */
	public static function normalise_url( string $url ): string {
		$url = trim( $url );
		if ( 0 === stripos( $url, 'webcal://' ) ) {
			$url = 'https://' . substr( $url, 9 );
		}
		return $url;
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function create_feed( array $args ) {
		global $wpdb;

		$berth_id = (int) ( $args['berthId'] ?? 0 );
		$berth    = self::berth( $berth_id );
		if ( null === $berth ) {
			return new \WP_Error( 'calendarista_marina_bad_request', __( 'That berth does not exist.', 'calendarista-marina-lite' ), array( 'status' => 400 ) );
		}

		$url = self::normalise_url( (string) ( $args['url'] ?? '' ) );
		if ( '' === $url || ! wp_http_validate_url( $url ) ) {
			return new \WP_Error( 'calendarista_marina_bad_request', __( 'That does not look like a calendar address. It should begin with https:// or webcal://', 'calendarista-marina-lite' ), array( 'status' => 400 ) );
		}

		$now = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			Tables::ical_feeds(),
			array(
				'property_id' => (int) $berth['property_id'],
				'berth_id'    => $berth_id,
				'label'       => sanitize_text_field( (string) ( $args['label'] ?? '' ) ),
				'url'         => esc_url_raw( $url ),
				'status'      => 'paused' === (string) ( $args['status'] ?? 'active' ) ? 'paused' : 'active',
				'created_at'  => $now,
				'updated_at'  => $now,
			)
		);

		$id = (int) $wpdb->insert_id;
		if ( $id < 1 ) {
			return new \WP_Error( 'calendarista_marina_error', __( 'The subscription could not be saved.', 'calendarista-marina-lite' ), array( 'status' => 500 ) );
		}

		// Sync straight away: an operator who has just pasted a URL wants to
		// know THEN whether it works, not at the next quarter-hour.
		self::sync_feed( $id );
		return self::feed( $id );
	}

	/**
	 * @param array<string, mixed> $args
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_feed( int $feed_id, array $args ) {
		global $wpdb;

		$existing = self::feed( $feed_id );
		if ( null === $existing ) {
			return new \WP_Error( 'calendarista_marina_not_found', __( 'That subscription no longer exists.', 'calendarista-marina-lite' ), array( 'status' => 404 ) );
		}

		$data = array( 'updated_at' => current_time( 'mysql', true ) );

		if ( array_key_exists( 'label', $args ) ) {
			$data['label'] = sanitize_text_field( (string) $args['label'] );
		}
		if ( array_key_exists( 'status', $args ) ) {
			$data['status'] = 'paused' === (string) $args['status'] ? 'paused' : 'active';
		}
		if ( array_key_exists( 'url', $args ) ) {
			$url = self::normalise_url( (string) $args['url'] );
			if ( '' === $url || ! wp_http_validate_url( $url ) ) {
				return new \WP_Error( 'calendarista_marina_bad_request', __( 'That does not look like a calendar address. It should begin with https:// or webcal://', 'calendarista-marina-lite' ), array( 'status' => 400 ) );
			}
			$data['url'] = esc_url_raw( $url );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->update( Tables::ical_feeds(), $data, array( 'id' => $feed_id ) );

		/*
		 * A changed address makes the stored blocks answers to a question
		 * nobody asked any more. Clear them and re-poll rather than leaving
		 * nights blocked by a feed the operator has moved away from.
		 */
		if ( isset( $data['url'] ) && $data['url'] !== $existing['url'] ) {
			self::delete_blocks( $feed_id );
			self::sync_feed( $feed_id );
		}

		// A paused subscription must stop holding nights, or pausing it
		// would look like it had done nothing at all.
		if ( isset( $data['status'] ) && 'paused' === $data['status'] ) {
			self::delete_blocks( $feed_id );
		}

		return self::feed( $feed_id );
	}

	public static function delete_feed( int $feed_id ): bool {
		global $wpdb;

		self::delete_blocks( $feed_id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		return false !== $wpdb->delete( Tables::ical_feeds(), array( 'id' => $feed_id ), array( '%d' ) );
	}

	/** Remove every subscription and block belonging to a berth, and its closures. */
	public static function forget_berth( int $berth_id ): void {
		global $wpdb;

		\CalendaristaMarina\Domain\Availability\Closures::forget_berth( $berth_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->delete( Tables::ical_blocks(), array( 'berth_id' => $berth_id ), array( '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->delete( Tables::ical_feeds(), array( 'berth_id' => $berth_id ), array( '%d' ) );
	}

	private static function delete_blocks( int $feed_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->delete( Tables::ical_blocks(), array( 'feed_id' => $feed_id ), array( '%d' ) );
	}

	/*
	 * ---------------------------------------------------------------
	 * Polling
	 * ---------------------------------------------------------------
	 */

	/** Cron entry point: poll the feeds that are due, oldest first. */
	public static function sync_due(): void {
		global $wpdb;

		$feeds  = Tables::ical_feeds();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( self::SYNC_INTERVAL_MINUTES * MINUTE_IN_SECONDS ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM %i
				WHERE status = 'active' AND ( last_synced_at IS NULL OR last_synced_at < %s )
				ORDER BY last_synced_at IS NOT NULL, last_synced_at ASC
				LIMIT %d",
				$feeds,
				$cutoff,
				self::SYNC_BATCH
			)
		);

		foreach ( (array) $ids as $id ) {
			self::sync_feed( (int) $id );
		}
	}

	/**
	 * Poll every active subscription of one property, whatever its age.
	 *
	 * This is the "sync now" button, so it ignores the politeness interval:
	 * the operator is standing there asking.
	 *
	 * @return array<string, mixed>
	 */
	public static function sync_property( int $property_id ): array {
		global $wpdb;

		$feeds = Tables::ical_feeds();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE property_id = %d AND status = 'active'", $feeds, $property_id ) );

		$ok     = 0;
		$failed = 0;
		foreach ( (array) $ids as $id ) {
			if ( self::sync_feed( (int) $id ) ) {
				$ok++;
			} else {
				$failed++;
			}
		}
		return array(
			'synced' => $ok,
			'failed' => $failed,
		);
	}

	/**
	 * Fetch one subscription and replace its blocks with what came back.
	 *
	 * REPLACE, not merge. A booking that disappears from the remote calendar
	 * has been cancelled, and merging would keep its nights off sale forever
	 * — the failure that makes operators distrust iCal sync and turn it off.
	 *
	 * @return bool True when the feed was read and stored.
	 */
	public static function sync_feed( int $feed_id ): bool {
		$feed = self::feed( $feed_id );
		if ( null === $feed ) {
			return false;
		}

		$response = wp_safe_remote_get(
			$feed['url'],
			array(
				'timeout'     => 15,
				'redirection' => 3,
				'user-agent'  => 'Calendarista Marina/' . ( defined( 'CALENDARISTA_MARINA_VERSION' ) ? CALENDARISTA_MARINA_VERSION : '1.0' ) . '; ' . home_url(),
				'headers'     => array( 'Accept' => 'text/calendar, text/plain;q=0.9, */*;q=0.5' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return self::record_failure( $feed_id, $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			/* translators: %d: HTTP status code returned by the remote calendar. */
			return self::record_failure( $feed_id, sprintf( __( 'The calendar address answered with HTTP %d.', 'calendarista-marina-lite' ), $code ) );
		}

		$body = (string) wp_remote_retrieve_body( $response );
		if ( strlen( $body ) > self::MAX_BODY_BYTES ) {
			return self::record_failure( $feed_id, __( 'That calendar is too large to be a booking feed.', 'calendarista-marina-lite' ) );
		}

		/*
		 * The distinction that matters: a calendar with no events is a marina
		 * with nothing booked, and must CLEAR the blocks. A login page or an
		 * error document is a broken subscription, and must keep them — the
		 * nights it is holding may well be sold.
		 */
		if ( false === stripos( $body, 'BEGIN:VCALENDAR' ) ) {
			return self::record_failure( $feed_id, __( 'That address did not return a calendar. Check that the link is the iCal export and not the web page.', 'calendarista-marina-lite' ) );
		}

		$events = IcsParser::events( $body );
		return self::store( $feed, $events );
	}

	/**
	 * @param array<string, mixed>                                                              $feed
	 * @param array<int, array{uid:string, summary:string, arrival:string, departure:string}>   $events
	 */
	private static function store( array $feed, array $events ): bool {
		global $wpdb;

		$feed_id     = (int) $feed['id'];
		$berth_id    = (int) $feed['berthId'];
		$property_id = (int) $feed['propertyId'];
		$now         = current_time( 'mysql', true );
		$stored      = 0;

		try {
			Transaction::run(
				static function () use ( $wpdb, $feed_id, $berth_id, $property_id, $events, $now, &$stored ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
					$wpdb->delete( Tables::ical_blocks(), array( 'feed_id' => $feed_id ), array( '%d' ) );

					$seen = array();
					foreach ( $events as $event ) {
						// The unique key is (feed, uid, arrival); a feed that
						// repeats one would otherwise abort the whole insert.
						$key = $event['uid'] . '|' . $event['arrival'];
						if ( isset( $seen[ $key ] ) ) {
							continue;
						}
						$seen[ $key ] = true;

						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
						$wpdb->insert(
							Tables::ical_blocks(),
							array(
								'feed_id'     => $feed_id,
								'property_id' => $property_id,
								'berth_id'    => $berth_id,
								'uid'         => $event['uid'],
								'summary'     => $event['summary'],
								'arrival'     => $event['arrival'],
								'departure'   => $event['departure'],
								'created_at'  => $now,
							)
						);
						$stored++;
					}
					return true;
				}
			);
		} catch ( \Throwable $e ) {
			// Transaction::run rolls back and rethrows. The subscription's
			// previous blocks survive the rollback, which is the safe side:
			// nights stay held rather than quietly going back on sale.
			return self::record_failure( $feed_id, __( 'The imported dates could not be saved.', 'calendarista-marina-lite' ) );
		}

		self::record_success( $feed_id, $stored, self::count_conflicts( $berth_id ) );
		return true;
	}

	/**
	 * Imported nights that this marina has ALREADY sold directly.
	 *
	 * Not an error and not something to reject — both bookings exist and one
	 * of them has to be moved. Counting it is what turns a silent
	 * double-booking into a number the operator can act on.
	 */
	private static function count_conflicts( int $berth_id ): int {
		global $wpdb;

		$blocks       = Tables::ical_blocks();
		$items        = Tables::reservation_items();
		$reservations = Tables::reservations();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- the status list is AvailabilityService::blocking_statuses(), written out (tests/phpunit/BlockingStatusesSqlTest.php).
		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT b.id)
				FROM %i b
				INNER JOIN %i ri ON ri.berth_id = b.berth_id AND ri.arrival < b.departure AND ri.departure > b.arrival
				INNER JOIN %i r ON r.id = ri.reservation_id
				WHERE b.berth_id = %d AND r.status IN ('pending', 'confirmed', 'checked_in', 'checked_out')",
				array( $blocks, $items, $reservations, $berth_id )
			)
		);

		return (int) $count;
	}

	private static function record_success( int $feed_id, int $events, int $conflicts ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->update(
			Tables::ical_feeds(),
			array(
				'last_synced_at'      => current_time( 'mysql', true ),
				'last_status'         => 'ok',
				'last_error'          => '',
				'last_event_count'    => $events,
				'last_conflict_count' => $conflicts,
				'updated_at'          => current_time( 'mysql', true ),
			),
			array( 'id' => $feed_id )
		);
	}

	/**
	 * Record why a poll failed, and leave the existing blocks alone.
	 *
	 * last_synced_at moves even on failure, so a permanently broken feed is
	 * retried on the same schedule as a healthy one instead of being tried
	 * on every single cron tick.
	 */
	private static function record_failure( int $feed_id, string $message ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->update(
			Tables::ical_feeds(),
			array(
				'last_synced_at' => current_time( 'mysql', true ),
				'last_status'    => 'error',
				'last_error'     => mb_substr( wp_strip_all_tags( $message ), 0, 255 ),
				'updated_at'     => current_time( 'mysql', true ),
			),
			array( 'id' => $feed_id )
		);
		return false;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private static function berth( int $berth_id ): ?array {
		global $wpdb;

		$berths    = Tables::berths();
		$properties = Tables::properties();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT p.id, p.property_id, p.code, p.status, pr.name AS property_name
				FROM %i p
				INNER JOIN %i pr ON pr.id = p.property_id
				WHERE p.id = %d',
				$berths,
				$properties,
				$berth_id
			),
			ARRAY_A
		);

		return is_array( $row ) ? $row : null;
	}

	private function __construct() {
	}
}
