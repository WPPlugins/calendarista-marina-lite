<?php
/**
 * Plugin Name: Calendarista Marina Lite – Marina, Berth & Boat Slip Booking
 * Plugin URI: https://www.calendarista.com/calendarista-marina/
 * Description: Marina and harbour berth booking on your own website. Real berths on an interactive marina map, boat-size fit, rates per night or per metre, and a front desk for arrivals and departures. No commission per booking.
 * Version: 1.1.1
 * Author: Alessandro Zifiglio
 * Author URI: https://calendarista.com
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: calendarista-marina-lite
 * Requires at least: 6.4
 * Requires PHP: 8.1
 */

defined( 'ABSPATH' ) || exit;

/*
 * Lite is built from the same code as the full Calendarista Marina
 * plugin: the same classes, constants and database tables. The two must
 * never run at once, so Lite stands down whenever the full plugin is active
 * (or has already loaded in this request). Nothing is lost by standing down:
 * the full plugin reads the very same marinas, bookings and settings.
 */
$calendarista_marina_lite_full = 'calendarista-marina/calendarista-marina.php';
if (
	defined( 'CALENDARISTA_MARINA_VERSION' )
	|| in_array( $calendarista_marina_lite_full, (array) get_option( 'active_plugins', array() ), true )
	|| ( is_multisite() && array_key_exists( $calendarista_marina_lite_full, (array) get_site_option( 'active_sitewide_plugins', array() ) ) )
) {
	add_action(
		'admin_notices',
		static function (): void {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( null === $screen || 'plugins' !== $screen->id ) {
				return;
			}
			echo '<div class="notice notice-info"><p>' . esc_html__( 'Calendarista Marina is active, so Calendarista Marina Lite has stepped aside. Your marinas, bookings and settings are all in use by Calendarista Marina. You can deactivate and delete Lite; deleting it never removes data.', 'calendarista-marina-lite' ) . '</p></div>';
		}
	);
	unset( $calendarista_marina_lite_full );
	return;
}
unset( $calendarista_marina_lite_full );

define( 'CALENDARISTA_MARINA_LITE', plugin_basename( __FILE__ ) );
define( 'CALENDARISTA_MARINA_VERSION', '1.1.1' );
define( 'CALENDARISTA_MARINA_PLUGIN_FILE', __FILE__ );
define( 'CALENDARISTA_MARINA_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'CALENDARISTA_MARINA_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

/*
 * PSR-4 autoloader for the CalendaristaMarina\ namespace, rooted at
 * includes/.
 */
spl_autoload_register(
	static function ( $class ) {
		$prefix = 'CalendaristaMarina\\';
		if ( 0 !== strpos( $class, $prefix ) ) {
			return;
		}
		$relative = substr( $class, strlen( $prefix ) );
		$path     = CALENDARISTA_MARINA_PLUGIN_DIR . 'includes/' . str_replace( '\\', '/', $relative ) . '.php';
		if ( is_readable( $path ) ) {
			require $path;
		}
	}
);

register_activation_hook( __FILE__, array( 'CalendaristaMarina\\Install\\Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'CalendaristaMarina\\Install\\Activator', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'CalendaristaMarina\\Plugin', 'boot' ) );
