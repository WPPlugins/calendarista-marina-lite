<?php
namespace CalendaristaMarina\Admin;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Platform\Access;
use CalendaristaMarina\Rest\Routes;

/**
 * The WordPress side of the admin SPA: one top-level menu entry, one root
 * <div>, one built bundle. Every screen is a section of the SPA reached via
 * its own sidebar (Solo's pattern) — WordPress submenus would duplicate the
 * SPA's navigation and drift from it.
 *
 * Asset versioning is the bundle's md5, so a rebuild busts caches and an
 * unchanged bundle keeps its cache entry — plugin-version query strings do
 * neither.
 */
final class AdminPage {

	private const MENU_SLUG    = 'calendarista-marina';
	private const SCRIPT_REL   = 'admin/build/calendarista-marina.js';
	private const STYLE_REL    = 'admin/build/calendarista-marina.css';
	private const ROOT_ID      = 'calendarista-marina-root';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_assets' ) );
	}

	public static function register_menu(): void {
		$label = __( 'Calendarista Marina Lite', 'calendarista-marina-lite' );
		add_menu_page(
			$label,
			$label,
			Access::CAPABILITY,
			self::MENU_SLUG,
			array( self::class, 'render_page' ),
			self::menu_icon(),
			57
		);
	}

	/**
	 * The anchor from the SPA header as a data-URI menu icon — FILLED, so
	 * wp-admin's svg-painter recolors it with the admin color scheme on
	 * load/hover/active exactly like a dashicon. The painter works by
	 * rewriting fill="…" attributes, so the silhouette is ONE path with a
	 * plain fill and no stroke: ring (even-odd hole), stock, shank and the
	 * crescent of the arms with their flukes.
	 */
	private static function menu_icon(): string {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24">'
			. '<path fill="#a7aaad" fill-rule="evenodd" d="M12 1.6a3.4 3.4 0 1 0 0 6.8a3.4 3.4 0 0 0 0-6.8zm0 2a1.4 1.4 0 1 1 0 2.8a1.4 1.4 0 0 1 0-2.8zM11 8h2v2h3.2v2H13v8.9a7 7 0 0 0 5.9-6.4H17l3-3.3l3 3.3h-2.1a9 9 0 0 1-17.8 0H1l3-3.3l3 3.3H5.1a7 7 0 0 0 5.9 6.4V12H7.8v-2H11z"/>'
			. '</svg>';
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- WP's documented data-URI menu-icon format.
		return 'data:image/svg+xml;base64,' . base64_encode( $svg );
	}

	public static function render_page(): void {
		$script_path = CALENDARISTA_MARINA_PLUGIN_DIR . self::SCRIPT_REL;
		if ( ! file_exists( $script_path ) ) {
			echo '<div class="notice notice-warning inline"><p>';
			echo esc_html__( 'The Calendarista Marina admin bundle is missing. Run "npm install" and "npm run build" in the plugin directory.', 'calendarista-marina-lite' );
			echo '</p></div>';
			return;
		}
		echo '<div id="' . esc_attr( self::ROOT_ID ) . '"></div>';
	}

	public static function enqueue_assets( string $hook_suffix ): void {
		unset( $hook_suffix ); // Keyed off the page query arg; hook suffixes shift with menu labels.

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$current_page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_text_field( wp_unslash( $_GET['page'] ) ) : '';
		if ( self::MENU_SLUG !== $current_page ) {
			return;
		}

		$script_path = CALENDARISTA_MARINA_PLUGIN_DIR . self::SCRIPT_REL;
		$style_path  = CALENDARISTA_MARINA_PLUGIN_DIR . self::STYLE_REL;
		if ( ! file_exists( $script_path ) ) {
			return;
		}

		// The marina-map editor picks its background plan via wp.media.
		wp_enqueue_media();

		wp_enqueue_script(
			'calendarista-marina-admin',
			plugins_url( self::SCRIPT_REL, CALENDARISTA_MARINA_PLUGIN_FILE ),
			array( 'wp-i18n' ),
			(string) md5_file( $script_path ),
			true
		);
		if ( file_exists( $style_path ) ) {
			wp_enqueue_style(
				'calendarista-marina-admin',
				plugins_url( self::STYLE_REL, CALENDARISTA_MARINA_PLUGIN_FILE ),
				array(),
				(string) md5_file( $style_path )
			);
		}

		wp_set_script_translations( 'calendarista-marina-admin', 'calendarista-marina-lite' );

		$settings = Access::get_settings();

		$config = array(
			'restUrl'    => esc_url_raw( rest_url( Routes::REST_NAMESPACE . '/' ) ),
			'nonce'      => wp_create_nonce( 'wp_rest' ),
			'version'    => CALENDARISTA_MARINA_VERSION,
			'wpVersion'  => get_bloginfo( 'version' ),
			'phpVersion' => PHP_VERSION,
			'rootId'     => self::ROOT_ID,
			'siteName'   => get_bloginfo( 'name' ),
			// The configured vocabulary for a bookable spot ("Site", "Piazzola"…);
			// empty means the SPA uses its locale default ("Berth").
			'berthLabel' => (string) ( $settings['general']['berthLabel'] ?? '' ),
			'isMainAdmin' => Access::current_user_is_main_admin(),
			'dateFormat' => (string) get_option( 'date_format', 'Y-m-d' ),
			// "Preview as a guest": the SPA appends &calendarista-marina-preview=<marina id>.
			'previewUrl' => \CalendaristaMarina\Frontend\GuestPreview::base_url(),
		);

		wp_add_inline_script(
			'calendarista-marina-admin',
			'window.calendaristaMarina = ' . wp_json_encode( $config ) . ';',
			'before'
		);

		// The bundle is an ES module (Vite output); WordPress has no first-class
		// flag for that on classic enqueues.
		add_filter(
			'script_loader_tag',
			static function ( $tag, $handle ) {
				if ( 'calendarista-marina-admin' === $handle && is_string( $tag ) ) {
					$tag = str_replace( '<script ', '<script type="module" ', $tag );
				}
				return $tag;
			},
			10,
			2
		);
	}
}
