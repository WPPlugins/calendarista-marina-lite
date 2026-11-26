<?php
namespace CalendaristaMarina\Domain\Vessel;

defined( 'ABSPATH' ) || exit;

/**
 * The boat a booking is for, and whether a berth can take it.
 *
 * A berth is not a room: a boat either physically goes into it or it does
 * not, and no amount of availability changes that. Three numbers decide it —
 * overall length, beam and draft — so they travel together as one value and
 * the fit rule lives here, in one place, for the map, the assigner and the
 * booking transaction to share.
 *
 * Everything is in METRES. A marina that works in feet converts at the edge
 * (Length), never in storage: two units in one column is how a 40 ft boat
 * ends up in a 12 m berth it does not fit.
 *
 * Pure: no WordPress, no database.
 */
final class Vessel {

	public const TYPE_SAIL      = 'sail';
	public const TYPE_MOTOR     = 'motor';
	public const TYPE_MULTIHULL = 'multihull';

	/** @var string[] */
	public const TYPES = array( self::TYPE_SAIL, self::TYPE_MOTOR, self::TYPE_MULTIHULL );

	/** Longer than any berth a marina plugin will see; rejects typos like 1250. */
	private const MAX_METRES = 200.0;

	public function __construct(
		public readonly ?float $length = null,
		public readonly ?float $beam = null,
		public readonly ?float $draft = null,
		public readonly string $type = '',
		public readonly string $name = '',
		public readonly string $registration = ''
	) {
	}

	/**
	 * @param array<string, mixed> $raw Keys: length, beam, draft (metres), type, name, registration.
	 */
	public static function from_array( array $raw ): self {
		$type = strtolower( trim( (string) ( $raw['type'] ?? '' ) ) );

		return new self(
			self::metres( $raw['length'] ?? null ),
			self::metres( $raw['beam'] ?? null ),
			self::metres( $raw['draft'] ?? null ),
			in_array( $type, self::TYPES, true ) ? $type : '',
			self::text( $raw['name'] ?? '', 120 ),
			self::text( $raw['registration'] ?? '', 60 )
		);
	}

	/**
	 * The boat stored on a reservation row (its six vessel_* columns).
	 *
	 * @param array<string, mixed> $row
	 */
	public static function from_row( array $row ): self {
		return self::from_array(
			array(
				'length'       => $row['vessel_length'] ?? null,
				'beam'         => $row['vessel_beam'] ?? null,
				'draft'        => $row['vessel_draft'] ?? null,
				'type'         => $row['vessel_type'] ?? '',
				'name'         => $row['vessel_name'] ?? '',
				'registration' => $row['vessel_registration'] ?? '',
			)
		);
	}

	public function is_empty(): bool {
		return null === $this->length && null === $this->beam && null === $this->draft
			&& '' === $this->type && '' === $this->name && '' === $this->registration;
	}

	/**
	 * The boat as the REST API shows it, or null when nothing was recorded.
	 *
	 * @return array{length: float|null, beam: float|null, draft: float|null, type: string, name: string, registration: string}|null
	 */
	public function present(): ?array {
		if ( $this->is_empty() ) {
			return null;
		}
		return array(
			'length'       => $this->length,
			'beam'         => $this->beam,
			'draft'        => $this->draft,
			'type'         => $this->type,
			'name'         => $this->name,
			'registration' => $this->registration,
		);
	}

	public function is_multihull(): bool {
		return self::TYPE_MULTIHULL === $this->type;
	}

	/**
	 * Which dimension keeps this boat out of a berth, or null when it fits.
	 *
	 * A limit the marina has not entered is no limit, and a dimension the
	 * skipper has not given cannot be judged: both mean "fits", because a
	 * refusal has to be something the harbour office can point at.
	 *
	 * @param array<string, mixed> $berth Row with max_vessel_length, max_beam, depth.
	 * @return 'length'|'beam'|'draft'|null
	 */
	public function misfit( array $berth ): ?string {
		$checks = array(
			'length' => array( $this->length, $berth['max_vessel_length'] ?? null ),
			'beam'   => array( $this->beam, $berth['max_beam'] ?? null ),
			'draft'  => array( $this->draft, $berth['depth'] ?? null ),
		);
		foreach ( $checks as $dimension => $pair ) {
			list( $boat, $limit ) = $pair;
			if ( null === $boat || null === $limit || (float) $limit <= 0 ) {
				continue;
			}
			// Compared in centimetres: 12.10 against a 12.1 limit must fit,
			// whatever the two floats' last bits say.
			if ( (int) round( $boat * 100 ) > (int) round( (float) $limit * 100 ) ) {
				return $dimension;
			}
		}
		return null;
	}

	/**
	 * The reservation columns this boat fills.
	 *
	 * @return array<string, float|string|null>
	 */
	public function columns(): array {
		return array(
			'vessel_length'       => $this->length,
			'vessel_beam'         => $this->beam,
			'vessel_draft'        => $this->draft,
			'vessel_type'         => $this->type,
			'vessel_name'         => $this->name,
			'vessel_registration' => $this->registration,
		);
	}

	/** @param mixed $value */
	private static function metres( $value ): ?float {
		if ( null === $value || '' === $value || ! is_numeric( $value ) ) {
			return null;
		}
		$metres = round( (float) $value, 2 );
		return $metres > 0 && $metres <= self::MAX_METRES ? $metres : null;
	}

	/** @param mixed $value */
	private static function text( $value, int $limit ): string {
		$text = trim( (string) preg_replace( '/[\x00-\x1F\x7F<>]/u', '', (string) $value ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $limit ) : substr( $text, 0, $limit );
	}
}
