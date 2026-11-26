<?php
namespace CalendaristaMarina\Domain\Quote;

defined( 'ABSPATH' ) || exit;

/**
 * A quote could not be produced for a *business* reason — no rate covers a
 * requested night, a stay rule (min/max stay, arrival day) is violated, the
 * party exceeds occupancy, an extra is out of stock. Carries a stable
 * machine code so REST can return it and the SPA can map it to a translated,
 * guest-facing message; the exception message itself is operator-facing.
 *
 * Deliberately distinct from InvalidArgumentException (malformed input) and
 * from BookingConflictException (a concurrency loss): a QuoteException is
 * the guest's dates/party being unbookable under current pricing rules.
 */
final class QuoteException extends \RuntimeException {

	public readonly string $error_code;

	public function __construct( string $error_code, string $message ) {
		parent::__construct( $message );
		$this->error_code = $error_code;
	}
}
