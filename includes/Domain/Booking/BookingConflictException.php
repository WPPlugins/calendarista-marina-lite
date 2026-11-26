<?php
namespace CalendaristaMarina\Domain\Booking;

defined( 'ABSPATH' ) || exit;

/**
 * The requested berth/date combination is taken (by a reservation or a live
 * hold). Deliberately a distinct type: callers translate this to a 409 and a
 * "someone got there first" message, never to a 500.
 */
class BookingConflictException extends \RuntimeException {
}
