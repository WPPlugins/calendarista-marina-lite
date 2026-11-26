<?php
namespace CalendaristaMarina\Domain\Quote;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Domain\Booking\ExtraInventory;
use CalendaristaMarina\Domain\Vessel\Vessel;
use CalendaristaMarina\Install\Tables;
use CalendaristaMarina\Support\DateRange;

/**
 * Loads everything a quote needs from the database and hands plain arrays to
 * QuoteCalculator — all plumbing, no pricing.
 *
 * This split is the "port the algorithm, rewrite the plumbing" instruction
 * from Appendix C.2 made literal: the algorithm is pure and unit-tested; the
 * queries live here where they are trivially reviewable.
 *
 * The security boundary sits at this seam. The request contributes dates,
 * party size and extra QUANTITIES; every price, rule, tier and tax rate is
 * re-read from the database on each call, and extras are
 * accepted only if they belong to the property being quoted. Classic learned
 * this the hard way — a crafted payload once posted its own (negative)
 * per-guest price.
 */
final class QuoteService {

	/**
	 * @param array{
	 *   property_id:int, arrival:string, departure:string,
	 *   rate_plan_id?:int, berth_type_id?:int,
	 *   adults?:int, children?:int,
	 *   vessel?: Vessel|null, berth_id?:int,
	 *   extras?: array<int, array{id:int|string, quantity?:int|string}>
	 * } $args
	 * @return array<string, mixed> Calculator breakdown plus resolved
	 *                              rate_plan_id / berth_type_id / property_id.
	 * @throws QuoteException           Business rule prevents a quote.
	 * @throws \InvalidArgumentException Malformed input or unknown entities.
	 */
	public static function quote( array $args ): array {
		$property_id = (int) ( $args['property_id'] ?? 0 );
		$range       = DateRange::create( (string) ( $args['arrival'] ?? '' ), (string) ( $args['departure'] ?? '' ) );

		$property = self::load_property( $property_id );
		$plan     = self::resolve_plan( $property_id, (int) ( $args['rate_plan_id'] ?? 0 ), (int) ( $args['berth_type_id'] ?? 0 ) );
		$type     = self::load_berth_type( (int) $plan['berth_type_id'] );

		$rules = self::load_rules( (int) $plan['id'], $range );
		$tiers = self::load_los_tiers( (int) $plan['id'] );

		$tax_config = json_decode( (string) ( $property['tax_config'] ?? '' ), true );

		$compliance  = json_decode( (string) ( $property['compliance_config'] ?? '' ), true );
		$tourist_tax = is_array( $compliance['touristTax'] ?? null ) && ! empty( $compliance['touristTax']['enabled'] )
			? $compliance['touristTax']
			: null;

		$breakdown = QuoteCalculator::calculate(
			array(
				'range'          => $range,
				'adults'         => (int) ( $args['adults'] ?? 1 ),
				'children'       => (int) ( $args['children'] ?? 0 ),
				'base_occupancy' => (int) $type['base_occupancy'],
				'max_occupancy'  => (int) $type['max_occupancy'],
				'currency'       => (string) $property['currency'],
				'rules'          => $rules,
				'los_tiers'      => $tiers,
				'length'         => self::length_config( $property, $plan, $args['vessel'] ?? null, (int) ( $args['berth_id'] ?? 0 ) ),
				'extras'         => self::load_extras( $property_id, $args['extras'] ?? array(), (int) $plan['berth_type_id'], $range ),
				'tax'            => is_array( $tax_config ) ? $tax_config : null,
				'tourist_tax'    => $tourist_tax,
			)
		);

		$breakdown['property_id']   = $property_id;
		$breakdown['rate_plan_id']  = (int) $plan['id'];
		$breakdown['berth_type_id'] = (int) $plan['berth_type_id'];
		$breakdown['arrival']       = $range->arrival;
		$breakdown['departure']     = $range->departure;

		return $breakdown;
	}

	/**
	 * The tariff settings of the plan plus the two lengths it may charge:
	 * the boat's, from the request, and the berth's, re-read here. The berth
	 * only counts when it belongs to the plan's berth type, so a request
	 * cannot borrow a shorter berth from elsewhere to shrink its bill.
	 *
	 * @param array<string, mixed> $property
	 * @param array<string, mixed> $plan
	 * @return array<string, mixed>
	 */
	private static function length_config( array $property, array $plan, ?Vessel $vessel, int $berth_id ): array {
		global $wpdb;

		$berth_length = null;
		if ( $berth_id > 0 && ! empty( $plan['charge_berth_length'] ) ) {
			$table = Tables::berths();
			$types = Tables::berth_types();
			// A type booked "any berth of this type" bills the boat, never the
			// berth: the guest did not choose it, the marina may move them,
			// and the price shown before a berth is assigned must be the one
			// charged after.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$berth_length = $wpdb->get_var( $wpdb->prepare( "SELECT b.max_vessel_length FROM %i b JOIN %i t ON t.id = b.berth_type_id WHERE b.id = %d AND b.berth_type_id = %d AND t.booking_mode <> 'type'", $table, $types, $berth_id, (int) $plan['berth_type_id'] ) );
		}

		return array(
			'basis'         => (string) ( $plan['pricing_basis'] ?? LengthPricing::BASIS_FLAT ),
			'unit'          => (string) ( $property['length_unit'] ?? LengthPricing::UNIT_METRE ),
			'boat'          => null !== $vessel ? $vessel->length : null,
			'berth'         => $berth_length,
			'charge_berth'  => ! empty( $plan['charge_berth_length'] ),
			'min'           => $plan['min_length'] ?? null,
			'multihull_pct' => $plan['multihull_pct'] ?? null,
			'multihull'     => null !== $vessel && $vessel->is_multihull(),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function load_property( int $property_id ): array {
		global $wpdb;

		$table = Tables::properties();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, currency, length_unit, tax_config, compliance_config FROM %i WHERE id = %d', $table, $property_id ), ARRAY_A );
		if ( null === $row ) {
			throw new \InvalidArgumentException( esc_html( 'Unknown property: ' . $property_id ) );
		}
		return $row;
	}

	/**
	 * A plan chosen by id must belong to the property being quoted. Without
	 * an explicit id, the berth type's first plan (lowest id) is the default
	 * — one plan per type is the common case; multi-plan setups always pass
	 * the id.
	 *
	 * @return array<string, mixed>
	 */
	private static function resolve_plan( int $property_id, int $rate_plan_id, int $berth_type_id ): array {
		global $wpdb;

		$table = Tables::rate_plans();
		if ( $rate_plan_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, property_id, berth_type_id, policy, pricing_basis, charge_berth_length, min_length, multihull_pct FROM %i WHERE id = %d AND property_id = %d', $table, $rate_plan_id, $property_id ), ARRAY_A );
			if ( null === $row ) {
				throw new \InvalidArgumentException( esc_html( 'Unknown rate plan for this property: ' . $rate_plan_id ) );
			}
			return $row;
		}
		if ( $berth_type_id <= 0 ) {
			throw new \InvalidArgumentException( 'Either rate_plan_id or berth_type_id is required.' );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, property_id, berth_type_id, policy, pricing_basis, charge_berth_length, min_length, multihull_pct FROM %i WHERE property_id = %d AND berth_type_id = %d ORDER BY id ASC LIMIT 1', $table, $property_id, $berth_type_id ), ARRAY_A );
		if ( null === $row ) {
			throw new QuoteException( 'no_rate_plan', 'No rate plan is configured for this berth type.' );
		}
		return $row;
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function load_berth_type( int $berth_type_id ): array {
		global $wpdb;

		$table = Tables::berth_types();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, base_occupancy, max_occupancy FROM %i WHERE id = %d', $table, $berth_type_id ), ARRAY_A );
		if ( null === $row ) {
			throw new \InvalidArgumentException( esc_html( 'Unknown berth type: ' . $berth_type_id ) );
		}
		return $row;
	}

	/**
	 * Only rules whose window can touch the stay: date_from <= last night
	 * and date_to >= arrival (rule windows are inclusive; the stay is
	 * half-open, so the departure date itself needs no rule).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function load_rules( int $rate_plan_id, DateRange $range ): array {
		global $wpdb;

		$nights     = $range->night_list();
		$last_night = end( $nights );

		$table = Tables::rate_rules();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, date_from, date_to, dow_mask, arrival_dow_mask, min_stay, max_stay, price, extra_adult, extra_child, priority, length_from, length_to FROM %i WHERE rate_plan_id = %d AND date_from <= %s AND date_to >= %s', $table, $rate_plan_id, $last_night, $range->arrival ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * @return array<int, array<string, mixed>>
	 */
	private static function load_los_tiers( int $rate_plan_id ): array {
		global $wpdb;

		$table = Tables::los_tiers();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, min_nights, mode, amount FROM %i WHERE rate_plan_id = %d', $table, $rate_plan_id ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Re-read every requested extra from the database, keeping only the
	 * quantity from the request — and only extras of the quoted property, so
	 * a payload cannot borrow a cheaper (or negative-priced) extra from
	 * elsewhere. Unknown ids are ignored rather than fatal: a stale cart
	 * whose extra an operator just deleted should still price, minus the
	 * vanished line.
	 *
	 * An extra scoped to other berth types IS fatal: the guest chose
	 * something they would silently not get (or not pay for). Its per-type
	 * cap rides along as max_quantity for the calculator to enforce.
	 *
	 * @param array<int, array{id:int|string, quantity?:int|string}> $requested
	 * @return array<int, array<string, mixed>>
	 * @throws QuoteException When an extra is not offered on this berth type.
	 */
	private static function load_extras( int $property_id, array $requested, int $berth_type_id, DateRange $range ): array {
		global $wpdb;

		$quantities = array();
		foreach ( $requested as $item ) {
			$id = (int) ( $item['id'] ?? 0 );
			if ( $id > 0 ) {
				$quantities[ $id ] = max( 1, (int) ( $item['quantity'] ?? 1 ) );
			}
		}
		if ( array() === $quantities ) {
			return array();
		}

		$table        = Tables::extras();
		$placeholders = implode( ',', array_fill( 0, count( $quantities ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $placeholders is literal %d only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, name, pricing_mode, price, stock FROM %i WHERE property_id = %d AND id IN ($placeholders)", array_merge( array( $table, $property_id ), array_keys( $quantities ) ) ), ARRAY_A );

		// Stock is shared across bookings, so what the calculator checks is
		// what is LEFT for these dates. An early warning only — the booking
		// transaction re-checks under lock.
		$left = ExtraInventory::remaining(
			array_column(
				array_map( static fn( array $row ): array => array( (int) $row['id'], null === $row['stock'] ? null : (int) $row['stock'] ), is_array( $rows ) ? $rows : array() ),
				1,
				0
			),
			$range
		);

		$scopes = ExtraScopes::for_extras( array_map( static fn( array $row ): int => (int) $row['id'], is_array( $rows ) ? $rows : array() ) );

		$extras = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$scope = $scopes[ (int) $row['id'] ] ?? null;
			if ( null !== $scope && ! array_key_exists( $berth_type_id, $scope ) ) {
				throw new QuoteException( 'extra_unavailable', esc_html( sprintf( '%s is not available on this berth type.', (string) $row['name'] ) ) );
			}
			$row['quantity']     = $quantities[ (int) $row['id'] ];
			$row['stock']        = $left[ (int) $row['id'] ] ?? null;
			$row['max_quantity'] = null === $scope ? null : $scope[ $berth_type_id ];
			$extras[]            = $row;
		}
		return $extras;
	}
}
