<?php
namespace CalendaristaMarina\Domain\Setup;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Frontend\MapBlock;
use CalendaristaMarina\Install\Tables;

/**
 * "Get your marina ready": the Dashboard checklist, from an empty marina to a
 * test booking made the way a guest makes one.
 *
 * Every step is DERIVED from real data — never a box the owner ticks — so
 * it cannot say "done" about something that is not, and it ticks itself as
 * the owner works on the normal screens. It ends in a test booking through
 * the published page because that is the only proof the whole chain
 * (page → map → prices → checkout → email) works; an owner who has made one
 * booking as a guest does not later conclude the plugin "doesn't work".
 */
final class ChecklistService {

	private const HIDDEN_OPTION = 'calendarista_marina_checklist_hidden';

	/**
	 * @return array{steps: array<int, array<string, mixed>>, ready:bool, hidden:bool, page: array<string, mixed>}
	 */
	public static function for_property( int $property_id ): array {
		global $wpdb;

		$today = gmdate( 'Y-m-d' );
		$p     = array(
			'types'   => Tables::berth_types(),
			'berths' => Tables::berths(),
			'plans'   => Tables::rate_plans(),
			'rules'   => Tables::rate_rules(),
			'props'   => Tables::properties(),
			'res'     => Tables::reservations(),
		);

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery
		$active_berths = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE property_id = %d AND status = 'active'", $p['berths'], $property_id ) );
		$types_in_use   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT berth_type_id) FROM %i WHERE property_id = %d AND status = 'active'", $p['berths'], $property_id ) );
		// A type in use is priced when a rule of one of its plans still runs.
		$types_priced   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT rp.berth_type_id) FROM %i rp INNER JOIN %i rr ON rr.rate_plan_id = rp.id WHERE rp.property_id = %d AND rr.date_to >= %s AND rp.berth_type_id IN (SELECT berth_type_id FROM %i WHERE property_id = %d AND status = 'active')", $p['plans'], $p['rules'], $property_id, $today, $p['berths'], $property_id ) );
		$unplaced       = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE property_id = %d AND status = 'active' AND (map_shape IS NULL OR map_shape = '')", $p['berths'], $property_id ) );
		$map_config     = json_decode( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT map_config FROM %i WHERE id = %d', $p['props'], $property_id ) ), true );
		$web_bookings   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE property_id = %d AND source = 'web'", $p['res'], $property_id ) );
		// phpcs:enable

		$page     = self::booking_page( $property_id );

		$steps = array(
			array(
				'key'      => 'marina',
				'done'     => true, // A property is what the checklist belongs to.
				'optional' => false,
			),
			array(
				'key'      => 'berths',
				'done'     => $active_berths > 0,
				'optional' => false,
				'detail'   => $active_berths,
			),
			array(
				'key'      => 'prices',
				'done'     => $types_in_use > 0 && $types_priced >= $types_in_use,
				'optional' => false,
				'detail'   => max( 0, $types_in_use - $types_priced ),
			),
			array(
				'key'      => 'page',
				'done'     => $page['published'],
				'optional' => false,
			),
			array(
				'key'      => 'test',
				'done'     => $web_bookings > 0,
				'optional' => false,
			),
			array(
				'key'      => 'plan',
				'done'     => '' !== (string) ( $map_config['background'] ?? '' ) && 0 === $unplaced,
				'optional' => true,
				'detail'   => $unplaced,
			),
		);

		$ready = true;
		foreach ( $steps as $step ) {
			if ( ! $step['optional'] && ! $step['done'] ) {
				$ready = false;
			}
		}

		return array(
			'steps'  => $steps,
			'ready'  => $ready,
			'hidden' => in_array( $property_id, self::hidden(), true ),
			'page'   => $page,
			// The demo marina shows a "this is the demo" card instead.
			'demo'   => DemoMarina::property_id() === $property_id,
		);
	}

	/**
	 * The page that shows this marina's map: published first, else a draft
	 * (the wizard creates one). A map naming no marina renders the first marina
	 * (MapBlock::first_property_id), so it counts for that marina only.
	 *
	 * @return array{published:bool, id:int, status:string, viewUrl:string, editUrl:string}
	 */
	public static function booking_page( int $property_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_status, post_content FROM %i
				WHERE post_type IN ('page', 'post') AND post_status IN ('publish', 'draft', 'pending', 'future', 'private')
				  AND (post_content LIKE %s OR post_content LIKE %s)
				ORDER BY FIELD(post_status, 'publish', 'future', 'private', 'pending', 'draft'), ID DESC",
				$wpdb->posts,
				'%' . $wpdb->esc_like( 'wp:calendarista-marina/map' ) . '%',
				'%' . $wpdb->esc_like( '[calendarista_marina_map' ) . '%'
			),
			ARRAY_A
		);
		$first = MapBlock::first_property_id();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! self::shows_property( (string) $row['post_content'], $property_id, $first ) ) {
				continue;
			}
			$id = (int) $row['ID'];
			return array(
				'published' => 'publish' === $row['post_status'],
				'id'        => $id,
				'status'    => (string) $row['post_status'],
				'viewUrl'   => 'publish' === $row['post_status'] ? (string) get_permalink( $id ) : (string) get_preview_post_link( $id ),
				'editUrl'   => (string) get_edit_post_link( $id, 'raw' ),
			);
		}
		return array(
			'published' => false,
			'id'        => 0,
			'status'    => '',
			'viewUrl'   => '',
			'editUrl'   => '',
		);
	}

	/**
	 * Does this content render this marina's map? A map naming no marina shows
	 * $first_id. Pure — unit-tested.
	 */
	public static function shows_property( string $content, int $property_id, int $first_id ): bool {
		$named = array();
		if ( preg_match_all( '/<!--\s*wp:calendarista-marina\/map\s*(\{.*?\})?\s*\/?-->/s', $content, $blocks, PREG_SET_ORDER ) ) {
			foreach ( $blocks as $block ) {
				$attrs   = isset( $block[1] ) ? json_decode( $block[1], true ) : null;
				$named[] = is_array( $attrs ) && (int) ( $attrs['property'] ?? 0 ) > 0 ? (int) $attrs['property'] : 0;
			}
		}
		if ( preg_match_all( '/\[calendarista_marina_map\b([^\]]*)\]/', $content, $codes, PREG_SET_ORDER ) ) {
			foreach ( $codes as $code ) {
				$named[] = preg_match( '/property\s*=\s*["\']?(\d+)/', $code[1], $m ) ? (int) $m[1] : 0;
			}
		}
		foreach ( $named as $id ) {
			if ( ( 0 === $id ? $first_id : $id ) === $property_id ) {
				return true;
			}
		}
		return false;
	}

	public static function set_hidden( int $property_id, bool $hidden ): void {
		$list = array_values( array_diff( self::hidden(), array( $property_id ) ) );
		if ( $hidden ) {
			$list[] = $property_id;
		}
		update_option( self::HIDDEN_OPTION, $list, false );
	}

	/**
	 * @return array<int, int>
	 */
	private static function hidden(): array {
		return array_map( 'intval', (array) get_option( self::HIDDEN_OPTION, array() ) );
	}
}
