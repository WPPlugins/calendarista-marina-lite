<?php
namespace CalendaristaMarina\Support;

defined( 'ABSPATH' ) || exit;

/**
 * A half-open date range [arrival, departure).
 *
 * The half-open convention is load-bearing across the whole engine: a stay
 * 12→15 July occupies nights 12, 13, 14, so back-to-back stays sharing a
 * changeover date (one departs the 15th, the next arrives the 15th) never
 * overlap and never fight over a berth_nights row. All maths in this class
 * is pure string/integer work on Y-m-d values — no timezone conversion,
 * because a marina night is a calendar concept in the property's local
 * calendar, not an instant.
 */
final class DateRange {

	public readonly string $arrival;
	public readonly string $departure;

	private function __construct( string $arrival, string $departure ) {
		$this->arrival   = $arrival;
		$this->departure = $departure;
	}

	/**
	 * @throws \InvalidArgumentException On malformed dates, arrival >= departure,
	 *                                   or a stay longer than the sanity cap.
	 */
	public static function create( string $arrival, string $departure, int $max_nights = 366 ): self {
		foreach ( array( $arrival, $departure ) as $date ) {
			if ( ! self::is_valid_date( $date ) ) {
				throw new \InvalidArgumentException( esc_html( 'Invalid date: ' . $date . '. Expected Y-m-d.' ) );
			}
		}
		if ( $arrival >= $departure ) {
			throw new \InvalidArgumentException( 'Departure must be after arrival.' );
		}
		$range = new self( $arrival, $departure );
		if ( $range->nights() > $max_nights ) {
			throw new \InvalidArgumentException( esc_html( 'Stay exceeds the maximum of ' . $max_nights . ' nights.' ) );
		}
		return $range;
	}

	public static function is_valid_date( string $date ): bool {
		$parsed = \DateTimeImmutable::createFromFormat( 'Y-m-d', $date );
		return false !== $parsed && $parsed->format( 'Y-m-d' ) === $date;
	}

	public function nights(): int {
		$from = new \DateTimeImmutable( $this->arrival );
		$to   = new \DateTimeImmutable( $this->departure );
		return (int) $from->diff( $to )->format( '%a' );
	}

	/**
	 * Every occupied night as Y-m-d, i.e. [arrival, departure).
	 *
	 * @return string[]
	 */
	public function night_list(): array {
		$nights  = array();
		$current = new \DateTimeImmutable( $this->arrival );
		$end     = new \DateTimeImmutable( $this->departure );
		while ( $current < $end ) {
			$nights[] = $current->format( 'Y-m-d' );
			$current  = $current->modify( '+1 day' );
		}
		return $nights;
	}

	public function overlaps( self $other ): bool {
		return $this->arrival < $other->departure && $this->departure > $other->arrival;
	}
}
