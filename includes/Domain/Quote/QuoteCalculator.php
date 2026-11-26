<?php
namespace CalendaristaMarina\Domain\Quote;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Support\DateRange;

/**
 * The pricing algorithm, pure and WordPress-free.
 *
 * This is the port of Classic's CostHelper::calculateTotalCost() order of
 * operations (Appendix C.2), stripped of its twelve calendar modes down to
 * the one that matters here — nightly stays — and rebuilt on per-night rate
 * matching:
 *
 *   per-night price (rate rule = season)            SeasonHelper::getCost
 *   + per-night extra-occupant charges              seats multiplication
 *   -> length-of-stay tier                          applyPricingScheme
 *   + extras                                        OptionalsHelper
 *   -> tax                                          applyTax
 *
 * Differences from Classic, all deliberate:
 * - Seasons matched PER NIGHT, not once for the whole range. A stay spanning
 *   a season boundary prices each night under its own rule (Classic priced
 *   the whole range by its start date in several modes).
 * - A night no rule covers is an ERROR, never free. Classic fell back to a
 *   base cost of zero in edge cases, silently producing free bookings.
 * - Stay rules (min/max stay, arrival day) are enforced HERE, server-side,
 *   because every caller funnels through the calculator. Classic checked
 *   min-stay only in its JS calendar; a crafted request walked past it.
 * - All money is rounded to 2dp at each aggregation boundary; no currency
 *   conversion ever happens here.
 *
 * The security invariant carried over verbatim: the client contributes
 * QUANTITIES ONLY (dates, party size, extra counts). Every price in the
 * input arrays was read from the database by QuoteService — nothing priced
 * here originated in the request.
 *
 * No wpdb, no WP functions, no I/O: everything arrives as plain arrays so
 * the whole engine runs under plain PHPUnit (tests/phpunit).
 */
final class QuoteCalculator {

	public const LOS_PERCENT_DISCOUNT = 'percent_discount';
	public const LOS_FLAT_DISCOUNT    = 'flat_discount';
	public const LOS_NIGHTLY_OVERRIDE = 'nightly_override';


	public const EXTRA_PER_STAY         = 'per_stay';
	public const EXTRA_PER_NIGHT        = 'per_night';
	public const EXTRA_PER_PERSON       = 'per_person';
	public const EXTRA_PER_PERSON_NIGHT = 'per_person_night';

	/**
	 * @param array{
	 *   range: DateRange,
	 *   adults: int,
	 *   children?: int,
	 *   base_occupancy?: int,
	 *   max_occupancy?: int,
	 *   currency?: string,
	 *   rules: array<int, array<string, mixed>>,
	 *   los_tiers?: array<int, array<string, mixed>>,
	 *   extras?: array<int, array<string, mixed>>,
	 *   length?: array<string, mixed>|null,
	 *   tax?: array{rate?: float|int, mode?: string}|null,
	 *   tourist_tax?: array{perPersonNight?: float|int, childrenExempt?: bool, maxNights?: int, online?: bool, label?: string}|null,
	 * } $args
	 * @return array<string, mixed> The full breakdown; see the return array literal.
	 * @throws QuoteException On unpriceable nights or violated stay rules.
	 */
	public static function calculate( array $args ): array {
		$range    = $args['range'];
		$adults   = max( 1, (int) $args['adults'] );
		$children = max( 0, (int) ( $args['children'] ?? 0 ) );
		$nights   = $range->nights();
		$persons  = $adults + $children;

		$max_occupancy = (int) ( $args['max_occupancy'] ?? 0 );
		if ( $max_occupancy > 0 && $persons > $max_occupancy ) {
			throw new QuoteException( 'over_occupancy', esc_html( sprintf( 'This berth type takes at most %d people.', $max_occupancy ) ) );
		}

		// --- Per-night pricing (the season engine) -----------------------
		$included_guests   = max( 0, (int) ( $args['base_occupancy'] ?? 0 ) );
		$billable_adults   = max( 0, $adults - $included_guests );
		$billable_children = max( 0, $children - max( 0, $included_guests - $adults ) );

		// --- Length (the marina tariff: see LengthPricing) ----------------
		$length = LengthPricing::resolve( $args['length'] ?? null );
		if ( LengthPricing::needs_length( $args['rules'], $length ) ) {
			throw new QuoteException( 'vessel_length', 'Enter your boat length to see a price.' );
		}
		$rules      = LengthPricing::rules_for( $args['rules'], $length );
		$per_length = LengthPricing::BASIS_PER_LENGTH === $length['basis'];

		$nightly          = array();
		$lodging_subtotal = 0.0;
		$surcharge_total  = 0.0;
		$arrival_rule     = null;

		foreach ( $range->night_list() as $night ) {
			$rule = self::match_rule( $night, $rules );
			if ( null === $rule ) {
				throw new QuoteException( 'no_rate', esc_html( sprintf( 'No rate is configured for %s.', $night ) ) );
			}
			if ( null === $arrival_rule ) {
				$arrival_rule = $rule;
			}

			$occupancy_charge = round(
				$billable_adults * (float) ( $rule['extra_adult'] ?? 0 )
				+ $billable_children * (float) ( $rule['extra_child'] ?? 0 ),
				2
			);
			// The rule's price is the night's price on a flat plan and the
			// price of ONE metre (or foot) on a per-length plan.
			$unit_price  = round( (float) $rule['price'], 2 );
			$price       = $per_length ? round( $unit_price * $length['units'], 2 ) : $unit_price;
			$surcharge   = round( $price * $length['multihull_pct'] / 100, 2 );
			$night_total = round( $price + $surcharge + $occupancy_charge, 2 );

			$nightly[]         = array(
				'night'      => $night,
				'rule_id'    => (int) ( $rule['id'] ?? 0 ),
				'unit_price' => $unit_price,
				'price'      => $price,
				'surcharge'  => $surcharge,
				'occupancy'  => $occupancy_charge,
				'total'      => $night_total,
			);
			$lodging_subtotal += $night_total;
			$surcharge_total  += $surcharge;
		}
		$lodging_subtotal = round( $lodging_subtotal, 2 );

		self::enforce_stay_rules( $range, $nights, $arrival_rule );

		// --- Length-of-stay tier (Classic's pricing scheme) --------------
		$los = self::apply_los_tier( $args['los_tiers'] ?? array(), $nights, $lodging_subtotal );

		$lodging_total = max( 0.0, round( $lodging_subtotal + $los['adjustment'], 2 ) );

		// --- Extras -------------------------------------------------------
		$extras_lines = array();
		$extras_total = 0.0;
		foreach ( $args['extras'] ?? array() as $extra ) {
			$line           = self::price_extra( $extra, $nights, $persons );
			$extras_lines[] = $line;
			$extras_total  += $line['total'];
		}
		$extras_total = round( $extras_total, 2 );

		// Extras may carry negative prices (Classic's discount optionals);
		// the order total never goes below zero.
		$subtotal = max( 0.0, round( $lodging_total + $extras_total, 2 ) );

		// --- Tax ----------------------------------------------------------
		$tax = self::apply_tax( $args['tax'] ?? null, $subtotal );

		$total = $tax['total'];

		// --- Tourist tax (EU city tax, §7.9) ------------------------------
		// Outside VAT by law, so it applies AFTER the tax step. When the
		// municipality allows online collection it joins the total (the guest
		// pays it with everything else); collected-on-arrival it is
		// informational — shown, never charged here.
		$tourist_tax = self::apply_tourist_tax( $args['tourist_tax'] ?? null, $adults, $children, $nights );
		if ( null !== $tourist_tax && $tourist_tax['includedInTotal'] ) {
			$total = round( $total + $tourist_tax['amount'], 2 );
		}

		$split = array(
			'due_now' => $total,
			'balance' => 0.0,
		);

		return array(
			'currency'         => strtoupper( (string) ( $args['currency'] ?? 'USD' ) ),
			'nights'           => $nights,
			'adults'           => $adults,
			'children'         => $children,
			'nightly'          => $nightly,
			'length'           => $length['chargeable'] > 0 || $per_length
				? array(
					'basis'        => $length['basis'],
					'unit'         => $length['unit'],
					'boat'         => $length['boat'],
					'berth'        => $length['berth'],
					'chargeable'   => $length['chargeable'],
					'units'        => $length['units'],
					'multihullPct' => $length['multihull_pct'],
					'surcharge'    => round( $surcharge_total, 2 ),
				)
				: null,
			'lodging_subtotal' => $lodging_subtotal,
			'los'              => $los['line'],
			'lodging_total'    => $lodging_total,
			'extras'           => $extras_lines,
			'extras_total'     => $extras_total,
			'subtotal'         => $subtotal,
			'tax'              => $tax['line'],
			'touristTax'       => $tourist_tax,
			'total'            => $total,
			'due_now'          => $split['due_now'],
			'balance'          => $split['balance'],
		);
	}

	/**
	 * Which rate rule covers one night. Delegates to RuleMatcher so the
	 * read-side availability calendar and this pricing path can never
	 * disagree about priority or tie-breaking.
	 *
	 * @param array<int, array<string, mixed>> $rules
	 * @return array<string, mixed>|null
	 */
	private static function match_rule( string $night, array $rules ): ?array {
		return RuleMatcher::match( $night, $rules );
	}

	/**
	 * Stay rules come from the ARRIVAL night's rule — the season the guest
	 * arrives in governs how long they must stay and which weekday they may
	 * arrive on. (Evaluating every night's rule instead would let a mid-stay
	 * high-season rule retroactively forbid a stay that legitimately began
	 * earlier — surprising for operators and guests alike.)
	 *
	 * @param array<string, mixed>|null $rule
	 */
	private static function enforce_stay_rules( DateRange $range, int $nights, ?array $rule ): void {
		if ( null === $rule ) {
			return;
		}
		if ( ! RuleMatcher::allows_arrival( $range->arrival, $rule ) ) {
			throw new QuoteException( 'arrival_day', esc_html( sprintf( 'Arrivals on %s are not possible for these dates.', ( new \DateTimeImmutable( $range->arrival ) )->format( 'l' ) ) ) );
		}
		$min_stay = (int) ( $rule['min_stay'] ?? 0 );
		if ( $min_stay > 0 && $nights < $min_stay ) {
			throw new QuoteException( 'min_stay', esc_html( sprintf( 'These dates require a stay of at least %d nights.', $min_stay ) ) );
		}
		$max_stay = (int) ( $rule['max_stay'] ?? 0 );
		if ( $max_stay > 0 && $nights > $max_stay ) {
			throw new QuoteException( 'max_stay', esc_html( sprintf( 'These dates allow a stay of at most %d nights.', $max_stay ) ) );
		}
	}

	/**
	 * Pick the tier with the longest qualifying threshold (min_nights <=
	 * stay), ties broken by lowest id. Threshold semantics replace Classic's
	 * exact-night-count match, which required a row per stay length.
	 *
	 * @param array<int, array<string, mixed>> $tiers
	 * @return array{line: array<string, mixed>|null, adjustment: float}
	 */
	private static function apply_los_tier( array $tiers, int $nights, float $lodging_subtotal ): array {
		$best = null;
		foreach ( $tiers as $tier ) {
			$min_nights = (int) ( $tier['min_nights'] ?? 0 );
			if ( $min_nights <= 0 || $nights < $min_nights ) {
				continue;
			}
			if ( null === $best
				|| $min_nights > (int) $best['min_nights']
				|| ( $min_nights === (int) $best['min_nights'] && (int) ( $tier['id'] ?? 0 ) < (int) ( $best['id'] ?? 0 ) ) ) {
				$best = $tier;
			}
		}
		if ( null === $best ) {
			return array(
				'line'       => null,
				'adjustment' => 0.0,
			);
		}

		$amount = (float) ( $best['amount'] ?? 0 );
		$mode   = (string) ( $best['mode'] ?? self::LOS_PERCENT_DISCOUNT );
		switch ( $mode ) {
			case self::LOS_NIGHTLY_OVERRIDE:
				// A true weekly/monthly rate: lodging becomes nights x amount.
				// May adjust upward as well as down — it is an override, not a cap.
				$adjustment = round( $nights * $amount - $lodging_subtotal, 2 );
				break;
			case self::LOS_FLAT_DISCOUNT:
				$adjustment = -min( round( $amount, 2 ), $lodging_subtotal );
				break;
			case self::LOS_PERCENT_DISCOUNT:
			default:
				$mode       = self::LOS_PERCENT_DISCOUNT;
				$adjustment = -round( $lodging_subtotal * $amount / 100, 2 );
				break;
		}

		return array(
			'line'       => array(
				'tier_id'    => (int) ( $best['id'] ?? 0 ),
				'min_nights' => (int) $best['min_nights'],
				'mode'       => $mode,
				'amount'     => $amount,
				'adjustment' => $adjustment,
			),
			'adjustment' => $adjustment,
		);
	}

	/**
	 * Price one extra. Quantity is the ONLY client-supplied number and it is
	 * ignored for the per-person modes, where the multiplier is derived from
	 * the party the guest already declared — a pet fee cannot be gamed by
	 * sending quantity zero.
	 *
	 * @param array<string, mixed> $extra
	 * @return array<string, mixed>
	 */
	private static function price_extra( array $extra, int $nights, int $persons ): array {
		$mode       = (string) ( $extra['pricing_mode'] ?? self::EXTRA_PER_STAY );
		$unit_price = round( (float) ( $extra['price'] ?? 0 ), 2 );

		switch ( $mode ) {
			case self::EXTRA_PER_PERSON:
				$quantity   = $persons;
				$multiplier = 1;
				break;
			case self::EXTRA_PER_PERSON_NIGHT:
				$quantity   = $persons;
				$multiplier = $nights;
				break;
			case self::EXTRA_PER_NIGHT:
				$quantity   = max( 1, (int) ( $extra['quantity'] ?? 1 ) );
				$multiplier = $nights;
				break;
			case self::EXTRA_PER_STAY:
			default:
				$mode       = self::EXTRA_PER_STAY;
				$quantity   = max( 1, (int) ( $extra['quantity'] ?? 1 ) );
				$multiplier = 1;
				break;
		}

		$stock = $extra['stock'] ?? null;
		if ( null !== $stock && $quantity > (int) $stock ) {
			// $stock is what is LEFT for the dates (QuoteService subtracts
			// other bookings), so zero reads as sold out.
			throw new QuoteException(
				'extra_stock',
				esc_html(
					(int) $stock <= 0
						? sprintf( '%s is sold out for these dates.', (string) ( $extra['name'] ?? 'extra' ) )
						: sprintf( 'Only %d x %s available.', (int) $stock, (string) ( $extra['name'] ?? 'extra' ) )
				)
			);
		}

		// The berth type's own cap ("two cars on a hardstanding"). It limits
		// what the guest CHOOSES; per-person counts come from the party, so
		// a type row only scopes those.
		$max = $extra['max_quantity'] ?? null;
		if ( null !== $max && ( self::EXTRA_PER_STAY === $mode || self::EXTRA_PER_NIGHT === $mode ) && $quantity > (int) $max ) {
			throw new QuoteException( 'extra_limit', esc_html( sprintf( 'This berth type allows at most %d x %s.', (int) $max, (string) ( $extra['name'] ?? 'extra' ) ) ) );
		}

		return array(
			'id'           => (int) ( $extra['id'] ?? 0 ),
			'name'         => (string) ( $extra['name'] ?? '' ),
			'pricing_mode' => $mode,
			'quantity'     => $quantity,
			'unit_price'   => $unit_price,
			'total'        => round( $unit_price * $quantity * $multiplier, 2 ),
		);
	}

	/**
	 * Municipal tourist tax: per person, per night, with a child exemption
	 * and a taxed-nights cap — the three levers every comune tunes
	 * differently. Rules arrive as CONFIG; nothing municipal is hard-coded.
	 *
	 * @param array{perPersonNight?: float|int, childrenExempt?: bool, maxNights?: int, online?: bool, label?: string}|null $config
	 * @return array<string, mixed>|null
	 */
	private static function apply_tourist_tax( ?array $config, int $adults, int $children, int $nights ): ?array {
		$rate = (float) ( $config['perPersonNight'] ?? 0 );
		if ( $rate <= 0 ) {
			return null;
		}
		$taxable_persons = $adults + ( ! empty( $config['childrenExempt'] ) ? 0 : $children );
		$max_nights      = max( 0, (int) ( $config['maxNights'] ?? 0 ) );
		$taxed_nights    = $max_nights > 0 ? min( $nights, $max_nights ) : $nights;
		$amount          = round( $taxable_persons * $taxed_nights * $rate, 2 );
		if ( $amount <= 0 ) {
			return null;
		}
		return array(
			'label'           => '' !== trim( (string) ( $config['label'] ?? '' ) ) ? trim( (string) $config['label'] ) : 'Tourist tax',
			'perPersonNight'  => $rate,
			'taxablePersons'  => $taxable_persons,
			'exemptChildren'  => ! empty( $config['childrenExempt'] ) ? $children : 0,
			'taxedNights'     => $taxed_nights,
			'amount'          => $amount,
			'includedInTotal' => ! empty( $config['online'] ),
		);
	}

	/**
	 * @param array{rate?: float|int, mode?: string}|null $tax
	 * @return array{line: array<string, mixed>|null, total: float}
	 */
	private static function apply_tax( ?array $tax, float $subtotal ): array {
		$rate = (float) ( $tax['rate'] ?? 0 );
		if ( $rate <= 0 ) {
			return array(
				'line'  => null,
				'total' => $subtotal,
			);
		}
		$mode = (string) ( $tax['mode'] ?? 'exclusive' );
		if ( 'inclusive' === $mode ) {
			// Informational: the advertised price already contains the tax.
			$amount = round( $subtotal - $subtotal / ( 1 + $rate / 100 ), 2 );
			$total  = $subtotal;
		} else {
			$mode   = 'exclusive';
			$amount = round( $subtotal * $rate / 100, 2 );
			$total  = round( $subtotal + $amount, 2 );
		}
		return array(
			'line'  => array(
				'rate'   => $rate,
				'mode'   => $mode,
				'amount' => $amount,
			),
			'total' => $total,
		);
	}

}
