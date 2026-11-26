<?php
namespace CalendaristaMarina\Frontend;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Platform\Access;
use CalendaristaMarina\Platform\Brand;
use CalendaristaMarina\Rest\Routes;

/**
 * [calendarista_marina_map property="1"] — the guest-facing marina map.
 *
 * Display options (the block exposes the same ones, so the two stay one
 * rendering path — see MapBlock): view="map|list", map="yes|no",
 * filters="yes|no", vessel="yes|no", frame="card|flat",
 * corners="rounded|square", theme="auto|light|dark" (empty = the site's
 * Settings choice), accent="#hex" (empty = the site brand color). Every
 * value is whitelisted in options(); anything else falls back to the
 * default, so a typo never breaks a page.
 *
 * Renders one root div and enqueues the standalone frontend bundle (no
 * Mantine, no React — the map is plain SVG/DOM, ~a tenth of the admin
 * bundle, and must survive inside any theme). Assets enqueue only when the
 * shortcode actually renders, versioned by bundle md5.
 *
 * The boot payload carries no nonce: every endpoint the map calls is public
 * by design (availability + pricing leak no PII), and page caches would
 * serve a stale nonce anyway — the lesson from Classic's front-end preload.
 */
final class MapShortcode {

	private const TAG        = 'calendarista_marina_map';
	private const SCRIPT_REL = 'frontend/build/calendarista-marina-map.js';
	private const STYLE_REL  = 'frontend/build/calendarista-marina-map.css';

	public static function register(): void {
		add_shortcode( self::TAG, array( self::class, 'render' ) );
	}

	/** Per-page counter: each map root gets its own id for scoped styles. */
	private static int $instance = 0;

	/**
	 * The shortcode's display options, whitelisted. Shared with MapBlock,
	 * which maps its attributes onto the same keys.
	 *
	 * @param array<string, mixed> $atts
	 * @return array{view:string, map:bool, filters:bool, vessel:bool, frame:string, corners:string, theme:string, accent:string}
	 */
	public static function options( array $atts ): array {
		$pick = static function ( string $key, array $allowed, string $fallback ) use ( $atts ): string {
			$value = strtolower( trim( (string) ( $atts[ $key ] ?? '' ) ) );
			return in_array( $value, $allowed, true ) ? $value : $fallback;
		};
		$flag = static function ( string $key ) use ( $atts ): bool {
			$value = $atts[ $key ] ?? true;
			if ( is_bool( $value ) ) {
				return $value;
			}
			return ! in_array( strtolower( trim( (string) $value ) ), array( 'no', 'false', '0', 'off', 'hide' ), true );
		};

		$options = array(
			'view'    => $pick( 'view', array( 'map', 'list' ), 'map' ),
			'map'     => $flag( 'map' ),
			'filters' => $flag( 'filters' ),
			'vessel'     => $flag( 'vessel' ),
			'frame'   => $pick( 'frame', array( 'card', 'flat' ), 'card' ),
			'corners' => $pick( 'corners', array( 'rounded', 'square' ), 'rounded' ),
			'theme'   => $pick( 'theme', array( 'auto', 'light', 'dark' ), '' ),
			'accent'  => Brand::normalize_hex( (string) ( $atts['accent'] ?? '' ) ),
		);
		// No map means the list is the only way in.
		if ( ! $options['map'] ) {
			$options['view'] = 'list';
		}
		return $options;
	}

	/**
	 * @param array<string, string>|string $atts
	 */
	public static function render( $atts ): string {
		$atts        = is_array( $atts ) ? $atts : array();
		$options     = self::options( $atts );
		$atts        = shortcode_atts( array( 'property' => '' ), $atts, self::TAG );
		// No marina named: the first one that exists, like the block — not a
		// hard-wired 1, which is gone once that marina is deleted.
		$property_id = (int) $atts['property'] > 0 ? (int) $atts['property'] : max( 1, MapBlock::first_property_id() );
		$root_id     = 'cmr-map-' . ( ++self::$instance );

		$script_path = CALENDARISTA_MARINA_PLUGIN_DIR . self::SCRIPT_REL;
		if ( ! file_exists( $script_path ) ) {
			return current_user_can( 'manage_options' )
				? '<p>' . esc_html__( 'Calendarista Marina: the map bundle is missing — run npm run build.', 'calendarista-marina-lite' ) . '</p>'
				: '';
		}

		wp_enqueue_script(
			'calendarista-marina-map',
			plugins_url( self::SCRIPT_REL, CALENDARISTA_MARINA_PLUGIN_FILE ),
			array(),
			(string) md5_file( $script_path ),
			true
		);
		$style_path = CALENDARISTA_MARINA_PLUGIN_DIR . self::STYLE_REL;
		if ( file_exists( $style_path ) ) {
			wp_enqueue_style(
				'calendarista-marina-map',
				plugins_url( self::STYLE_REL, CALENDARISTA_MARINA_PLUGIN_FILE ),
				array(),
				(string) md5_file( $style_path )
			);
			// The site-wide brand color: a derived light/dark accent family
			// appended after the stylesheet, so it wins the custom-property
			// cascade in both themes. Empty when the default is in use.
			$brand_css = Brand::frontend_css();
			if ( '' !== $brand_css ) {
				wp_add_inline_style( 'calendarista-marina-map', $brand_css );
			}
		}
		add_filter(
			'script_loader_tag',
			static function ( $tag, $handle ) {
				if ( 'calendarista-marina-map' === $handle && is_string( $tag ) ) {
					$tag = str_replace( '<script ', '<script type="module" ', $tag );
				}
				return $tag;
			},
			10,
			2
		);

		$config = array(
			'restUrl'    => esc_url_raw( rest_url( Routes::REST_NAMESPACE . '/' ) ),
			'propertyId' => $property_id,
			'lengthUnit' => self::length_unit( $property_id ),
			'i18n'       => self::strings(),
			/*
			 * Locale and week start for the date picker: static site facts, so
			 * they ride the cached shortcode output. Intl wants a BCP-47 tag.
			 */
			'dateLocale' => str_replace( '_', '-', get_locale() ),
			'weekStart'  => (int) get_option( 'start_of_week', 1 ),
			// What this map shows; styling rides the root's data attributes.
			'ui'         => array(
				'view'    => $options['view'],
				'map'     => $options['map'],
				'filters' => $options['filters'],
				'vessel'     => $options['vessel'],
			),
		);

		/*
		 * The operator's map theme (Settings screen, front-end only): 'auto'
		 * stamps nothing and the stylesheet's prefers-color-scheme block
		 * decides per visitor; 'light'/'dark' force one look via the same
		 * data-attribute override the prototype used. Rendered server-side
		 * on the root the bundle mounts (that div IS .cmr-map), so it is
		 * page-cache-safe and costs no script.
		 */
		// A map's own theme choice beats the site setting ('auto' included).
		$theme      = '' !== $options['theme'] ? $options['theme'] : (string) ( Access::get_settings()['general']['mapTheme'] ?? 'auto' );
		$theme_attr = in_array( $theme, array( 'light', 'dark' ), true ) ? ' data-cmr-theme="' . esc_attr( $theme ) . '"' : '';
		$style_attr = ( 'flat' === $options['frame'] ? ' data-cmr-frame="flat"' : '' )
			. ( 'square' === $options['corners'] ? ' data-cmr-corners="square"' : '' );

		// This map's own accent, as custom properties on its root so two maps
		// on one page can differ; map.css turns them into the palette (light
		// and dark) and outranks the site-wide rule. An attribute rather than
		// a style element or wp_add_inline_style, which is silently dropped
		// once the stylesheet has already been printed.
		$accent_attr = '' !== $options['accent'] ? ' data-cmr-accent style="' . esc_attr( Brand::accent_style_for( $options['accent'] ) ) . '"' : '';

		// Multiple shortcodes on one page each get their own root; the bundle
		// mounts every element carrying the class.
		return '<div id="' . esc_attr( $root_id ) . '" class="cmr-map-root"' . $theme_attr . $style_attr . $accent_attr . ' data-cmr-map="' . esc_attr( (string) wp_json_encode( $config ) ) . '"></div>';
	}

	/**
	 * The unit this marina shows lengths in ('m' or 'ft'); the API stays metres.
	 */
	private static function length_unit( int $property_id ): string {
		global $wpdb;

		$table = \CalendaristaMarina\Install\Tables::properties();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		return \CalendaristaMarina\Support\Length::unit( $wpdb->get_var( $wpdb->prepare( 'SELECT length_unit FROM %i WHERE id = %d', $table, $property_id ) ) );
	}

	/**
	 * The guest map's translation table. The ENGLISH SOURCE is the key — the
	 * bundle's t() falls back to it, so this list and map.ts can never render
	 * a missing key as blank, and translators work THIS one gettext catalog
	 * (no separate JS extraction). Keys with %s/%1$s are replaced client-side.
	 *
	 * @return array<string, string>
	 */
	private static function strings(): array {
		return array(
			'Available' => __( 'Available', 'calendarista-marina-lite' ),
			'Selected' => __( 'Selected', 'calendarista-marina-lite' ),
			'In your trip' => __( 'In your trip', 'calendarista-marina-lite' ),
			'On hold' => __( 'On hold', 'calendarista-marina-lite' ),
			'Maintenance' => __( 'Maintenance', 'calendarista-marina-lite' ),
			'Occupied' => __( 'Occupied', 'calendarista-marina-lite' ),
			"Won't fit your vessel" => __( "Won't fit your vessel", 'calendarista-marina-lite' ),
			"Won't fit" => __( "Won't fit", 'calendarista-marina-lite' ),
			'Filtered out' => __( 'Filtered out', 'calendarista-marina-lite' ),
			'Berth status' => __( 'Berth status', 'calendarista-marina-lite' ),
			'Choose your dates' => __( 'Choose your dates', 'calendarista-marina-lite' ),
			'Previous month' => __( 'Previous month', 'calendarista-marina-lite' ),
			'Next month' => __( 'Next month', 'calendarista-marina-lite' ),
			'Sold out' => __( 'Sold out', 'calendarista-marina-lite' ),
			'Closed' => __( 'Closed', 'calendarista-marina-lite' ),
			'Only a few left' => __( 'Only a few left', 'calendarista-marina-lite' ),
			/* translators: %s: how many are left. */
			'Only %s left' => __( 'Only %s left', 'calendarista-marina-lite' ),
			'Arrivals are not possible on this day' => __( 'Arrivals are not possible on this day', 'calendarista-marina-lite' ),
			/* translators: %s: number of nights. */
			'Minimum stay of %s nights' => __( 'Minimum stay of %s nights', 'calendarista-marina-lite' ),
			/* translators: %s: number of nights. */
			'%s nights selected' => __( '%s nights selected', 'calendarista-marina-lite' ),
			/* translators: %s: the arrival date. */
			'Arrival %s. Choose your departure.' => __( 'Arrival %s. Choose your departure.', 'calendarista-marina-lite' ),
			'Clear dates' => __( 'Clear dates', 'calendarista-marina-lite' ),
			'Continue to checkout' => __( 'Continue to checkout', 'calendarista-marina-lite' ),
			/* translators: %s: the trip total. */
			'Continue to checkout — %s' => __( 'Continue to checkout — %s', 'calendarista-marina-lite' ),
			/* translators: %s: the berth code. */
			'Remove %s from trip' => __( 'Remove %s from trip', 'calendarista-marina-lite' ),
			/* translators: 1: what is selected (e.g. "2 berths"), 2: number of nights. */
			'%1$s selected · %2$s night' => __( '%1$s selected · %2$s night', 'calendarista-marina-lite' ),
			/* translators: 1: what is selected (e.g. "2 berths"), 2: number of nights. */
			'%1$s selected · %2$s nights' => __( '%1$s selected · %2$s nights', 'calendarista-marina-lite' ),
			'Night-by-night availability' => __( 'Night-by-night availability', 'calendarista-marina-lite' ),
			'Booked' => __( 'Booked', 'calendarista-marina-lite' ),
			/* translators: 1: number of nights, 2: the date it starts. */
			'Next free window for %1$s nights starts %2$s.' => __( 'Next free window for %1$s nights starts %2$s.', 'calendarista-marina-lite' ),
			'Previous photo' => __( 'Previous photo', 'calendarista-marina-lite' ),
			'Next photo' => __( 'Next photo', 'calendarista-marina-lite' ),
			'Trip' => __( 'Trip', 'calendarista-marina-lite' ),
			'Arrival' => __( 'Arrival', 'calendarista-marina-lite' ),
			'Departure' => __( 'Departure', 'calendarista-marina-lite' ),
			'Adults' => __( 'Adults', 'calendarista-marina-lite' ),
			'Children' => __( 'Children', 'calendarista-marina-lite' ),
			'Add-ons' => __( 'Add-ons', 'calendarista-marina-lite' ),
			/* translators: %s: a berth of the trip, e.g. "B3 · Berth up to 12 m" */
			'For %s' => __( 'For %s', 'calendarista-marina-lite' ),
			'per stay' => __( 'per stay', 'calendarista-marina-lite' ),
			'per person' => __( 'per person', 'calendarista-marina-lite' ),
			'per person per night' => __( 'per person per night', 'calendarista-marina-lite' ),
			'Tax on add-ons' => __( 'Tax on add-ons', 'calendarista-marina-lite' ),
			/* translators: %s: how many of an add-on are still free for the chosen dates */
			'only %s left' => __( 'only %s left', 'calendarista-marina-lite' ),
			'Sold out for your dates' => __( 'Sold out for your dates', 'calendarista-marina-lite' ),
			/* translators: %s: berth type name */
			'You book a %s — the marina assigns your exact berth before you arrive.' => __( 'You book a %s — the marina assigns your exact berth before you arrive.', 'calendarista-marina-lite' ),
			/* translators: 1: berth type name (used twice), 2: berth code */
			'You book a %1$s. We’ll try to give you %2$s; the marina may assign another %1$s.' => __( 'You book a %1$s. We’ll try to give you %2$s; the marina may assign another %1$s.', 'calendarista-marina-lite' ),
			/* translators: %s: berth type name */
			'Add a %s to trip' => __( 'Add a %s to trip', 'calendarista-marina-lite' ),
			/* translators: %s: how many berths of the type are free */
			'%s free' => __( '%s free', 'calendarista-marina-lite' ),
			/* translators: %s: the provisionally assigned berth code */
			'berth %s (may change)' => __( 'berth %s (may change)', 'calendarista-marina-lite' ),
			'Phone' => __( 'Phone', 'calendarista-marina-lite' ),
			'Vehicle registration' => __( 'Vehicle registration', 'calendarista-marina-lite' ),
			'Every vehicle, separated by commas' => __( 'Every vehicle, separated by commas', 'calendarista-marina-lite' ),
			'Expected arrival time' => __( 'Expected arrival time', 'calendarista-marina-lite' ),
			'Special requests' => __( 'Special requests', 'calendarista-marina-lite' ),
			'(optional)' => __( '(optional)', 'calendarista-marina-lite' ),
			'terms and conditions' => __( 'terms and conditions', 'calendarista-marina-lite' ),
			/* translators: %s: the linked words "terms and conditions" */
			'I accept the %s.' => __( 'I accept the %s.', 'calendarista-marina-lite' ),
			'Please fill in all required fields.' => __( 'Please fill in all required fields.', 'calendarista-marina-lite' ),
			'Please accept the terms and conditions.' => __( 'Please accept the terms and conditions.', 'calendarista-marina-lite' ),
			'Boat length (m)' => __( 'Boat length (m)', 'calendarista-marina-lite' ),
			'Boat length (ft)' => __( 'Boat length (ft)', 'calendarista-marina-lite' ),
			'Beam (m)' => __( 'Beam (m)', 'calendarista-marina-lite' ),
			'Beam (ft)' => __( 'Beam (ft)', 'calendarista-marina-lite' ),
			'Draft (m)' => __( 'Draft (m)', 'calendarista-marina-lite' ),
			'Draft (ft)' => __( 'Draft (ft)', 'calendarista-marina-lite' ),
			'Boat type' => __( 'Boat type', 'calendarista-marina-lite' ),
			'Any' => __( 'Any', 'calendarista-marina-lite' ),
			'Sailing boat' => __( 'Sailing boat', 'calendarista-marina-lite' ),
			'Motor boat' => __( 'Motor boat', 'calendarista-marina-lite' ),
			'Multihull' => __( 'Multihull', 'calendarista-marina-lite' ),
			'Charged length' => __( 'Charged length', 'calendarista-marina-lite' ),
			/* translators: %s: the surcharge percentage. */
			'Multihull surcharge (%s%)' => __( 'Multihull surcharge (%s%)', 'calendarista-marina-lite' ),
			'Boat name' => __( 'Boat name', 'calendarista-marina-lite' ),
			'Boat registration' => __( 'Boat registration', 'calendarista-marina-lite' ),
			'Zoom in' => __( 'Zoom in', 'calendarista-marina-lite' ),
			'Zoom out' => __( 'Zoom out', 'calendarista-marina-lite' ),
			'Reset view' => __( 'Reset view', 'calendarista-marina-lite' ),
			'View' => __( 'View', 'calendarista-marina-lite' ),
			'Map' => __( 'Map', 'calendarista-marina-lite' ),
			'List' => __( 'List', 'calendarista-marina-lite' ),
			'All' => __( 'All', 'calendarista-marina-lite' ),
			'Marina map. Use Tab to move between berths and Enter to select.' => __( 'Marina map. Use Tab to move between berths and Enter to select.', 'calendarista-marina-lite' ),
			'Select a berth on the map to see services, fit and the total for your dates.' => __( 'Select a berth on the map to see services, fit and the total for your dates.', 'calendarista-marina-lite' ),
			/* translators: 1: bookable berths, 2: all berths. */
			'%1$s of %2$s bookable' => __( '%1$s of %2$s bookable', 'calendarista-marina-lite' ),
			/* translators: %s: what the marina calls a berth (Berth, Slip, Mooring…). */
			'Book your %s' => __( 'Book your %s', 'calendarista-marina-lite' ),
			'Accessible' => __( 'Accessible', 'calendarista-marina-lite' ),
			'Water' => __( 'Water', 'calendarista-marina-lite' ),
			'Pump-out' => __( 'Pump-out', 'calendarista-marina-lite' ),
			'Shore power' => __( 'Shore power', 'calendarista-marina-lite' ),
			'Wi-Fi' => __( 'Wi-Fi', 'calendarista-marina-lite' ),
			'Cable TV' => __( 'Cable TV', 'calendarista-marina-lite' ),
			'Step-free access' => __( 'Step-free access', 'calendarista-marina-lite' ),
			"won't fit your boat" => __( "won't fit your boat", 'calendarista-marina-lite' ),
			'on hold' => __( 'on hold', 'calendarista-marina-lite' ),
			'maintenance' => __( 'maintenance', 'calendarista-marina-lite' ),
			'occupied' => __( 'occupied', 'calendarista-marina-lite' ),
			'filtered out' => __( 'filtered out', 'calendarista-marina-lite' ),
			'in your trip' => __( 'in your trip', 'calendarista-marina-lite' ),
			'/night' => __( '/night', 'calendarista-marina-lite' ),
			'per night' => __( 'per night', 'calendarista-marina-lite' ),
			/* translators: %s: what the marina calls a berth. */
			'No size limit on this %s.' => __( 'No size limit on this %s.', 'calendarista-marina-lite' ),
			/* translators: %s: a berth's maximum boat length in metres. */
			'%s m long' => __( '%s m long', 'calendarista-marina-lite' ),
			/* translators: %s: a length in feet. */
			'%s ft long' => __( '%s ft long', 'calendarista-marina-lite' ),
			/* translators: %s: a berth's maximum boat beam in metres. */
			'%s m beam' => __( '%s m beam', 'calendarista-marina-lite' ),
			/* translators: %s: a length in feet. */
			'%s ft beam' => __( '%s ft beam', 'calendarista-marina-lite' ),
			/* translators: %s: the depth of water at a berth in metres. */
			'%s m deep' => __( '%s m deep', 'calendarista-marina-lite' ),
			/* translators: %s: a length in feet. */
			'%s ft deep' => __( '%s ft deep', 'calendarista-marina-lite' ),
			/* translators: %s: the berth's limits, e.g. "12 m long · 4.2 m beam · 2.5 m deep". */
			'Takes boats up to %s' => __( 'Takes boats up to %s', 'calendarista-marina-lite' ),
			'— yours fits.' => __( '— yours fits.', 'calendarista-marina-lite' ),
			'Too short for your boat.' => __( 'Too short for your boat.', 'calendarista-marina-lite' ),
			'Too narrow for your boat.' => __( 'Too narrow for your boat.', 'calendarista-marina-lite' ),
			'Too shallow for your boat.' => __( 'Too shallow for your boat.', 'calendarista-marina-lite' ),
			/* translators: 1: what the marina calls a berth, 2: its state (taken, on hold…). */
			'This %1$s is <b>%2$s</b> for these dates.' => __( 'This %1$s is <b>%2$s</b> for these dates.', 'calendarista-marina-lite' ),
			'No rates configured for these dates.' => __( 'No rates configured for these dates.', 'calendarista-marina-lite' ),
			/* translators: %s: number of nights. */
			'%s nights lodging' => __( '%s nights lodging', 'calendarista-marina-lite' ),
			/* translators: %s: the tax rate in percent. */
			'Tax (%s%)' => __( 'Tax (%s%)', 'calendarista-marina-lite' ),
			'(collected on arrival)' => __( '(collected on arrival)', 'calendarista-marina-lite' ),
			/* translators: %s: number of nights. */
			'Total for %s night' => __( 'Total for %s night', 'calendarista-marina-lite' ),
			/* translators: %s: number of nights. */
			'Total for %s nights' => __( 'Total for %s nights', 'calendarista-marina-lite' ),
			'incl. tax' => __( 'incl. tax', 'calendarista-marina-lite' ),
			'average per night' => __( 'average per night', 'calendarista-marina-lite' ),
			'on arrival' => __( 'on arrival', 'calendarista-marina-lite' ),
			'Rate breakdown' => __( 'Rate breakdown', 'calendarista-marina-lite' ),
			'Close details' => __( 'Close details', 'calendarista-marina-lite' ),
			/* translators: %s: the most people a berth takes. */
			'Up to %s on board' => __( 'Up to %s on board', 'calendarista-marina-lite' ),
			'In your trip ✓ — remove' => __( 'In your trip ✓ — remove', 'calendarista-marina-lite' ),
			/* translators: %s: the berth code. */
			'Add %s to trip' => __( 'Add %s to trip', 'calendarista-marina-lite' ),
			'Not available for these dates' => __( 'Not available for these dates', 'calendarista-marina-lite' ),
			'Nothing matches these filters for the chosen dates. Try relaxing boat size or services.' => __( 'Nothing matches these filters for the chosen dates. Try relaxing boat size or services.', 'calendarista-marina-lite' ),
			/* translators: %s: length in metres. */
			'up to %s m' => __( 'up to %s m', 'calendarista-marina-lite' ),
			/* translators: %s: a length in feet. */
			'up to %s ft' => __( 'up to %s ft', 'calendarista-marina-lite' ),
			'total incl. tax' => __( 'total incl. tax', 'calendarista-marina-lite' ),
			'Pay on arrival' => __( 'Pay on arrival', 'calendarista-marina-lite' ),
			'Your trip is empty — add a berth from the map first.' => __( 'Your trip is empty — add a berth from the map first.', 'calendarista-marina-lite' ),
			'Back to the map' => __( 'Back to the map', 'calendarista-marina-lite' ),
			'Your trip' => __( 'Your trip', 'calendarista-marina-lite' ),
			'Total incl. tax' => __( 'Total incl. tax', 'calendarista-marina-lite' ),
			/* translators: %s: the tourist tax amount. */
			'%s tourist tax will be collected on arrival.' => __( '%s tourist tax will be collected on arrival.', 'calendarista-marina-lite' ),
			'Name' => __( 'Name', 'calendarista-marina-lite' ),
			'Email' => __( 'Email', 'calendarista-marina-lite' ),
			'Payment method' => __( 'Payment method', 'calendarista-marina-lite' ),
			'Online booking is not available' => __( 'Online booking is not available', 'calendarista-marina-lite' ),
			'Complete booking' => __( 'Complete booking', 'calendarista-marina-lite' ),
			'Please fill in your name and a valid email.' => __( 'Please fill in your name and a valid email.', 'calendarista-marina-lite' ),
			/* translators: 1: booking reference, 2: total amount. */
			'Booking confirmed — your reference is %1$s. Total %2$s, payable on arrival.' => __( 'Booking confirmed — your reference is %1$s. Total %2$s, payable on arrival.', 'calendarista-marina-lite' ),
		);
	}
}