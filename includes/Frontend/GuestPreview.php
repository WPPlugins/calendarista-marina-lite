<?php
namespace CalendaristaMarina\Frontend;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Install\Tables;
use CalendaristaMarina\Platform\Access;

/**
 * "Preview as a guest": the marina's booking map on the front end of the
 * site, exactly as a guest gets it, whether or not a booking page exists.
 *
 * The page is the SAME rendering path as a published page
 * (MapShortcode::render) inside the theme's own header and footer — a
 * classic theme's header.php/footer.php, a block theme's header/footer
 * template parts — so it looks like a page of the site. The map itself sends no nonce, so its
 * REST calls run as an anonymous visitor even for a logged-in owner —
 * prices, availability and checkout are the guest's, not staff's.
 *
 * Only staff reach it (capability + nonce), it is never indexed, and it is
 * served no-cache. A booking made here is a real web booking — the banner
 * says so, and the Dashboard checklist counts it as the test booking.
 */
final class GuestPreview {

	public const QUERY = 'calendarista-marina-preview';
	private const NONCE = 'calendarista_marina_preview';

	/** Whether the bar was printed through wp_body_open (older themes skip that hook). */
	private static bool $bar_printed = false;

	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'maybe_render' ), 0 );
		// Decided before core's admin-bar init (also template_redirect, 0),
		// or the bar's 32px page offset is printed anyway.
		add_filter(
			'show_admin_bar',
			static function ( $show ) {
				return isset( $_GET[ self::QUERY ] ) ? false : $show; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only hides the bar.
			}
		);
	}

	/**
	 * The preview URL for the current user; the SPA appends the marina id.
	 * Empty for users who may not preview.
	 */
	public static function base_url(): string {
		if ( ! current_user_can( Access::CAPABILITY ) ) {
			return '';
		}
		return add_query_arg( '_calendarista_marina_nonce', wp_create_nonce( self::NONCE ), home_url( '/' ) );
	}

	public static function maybe_render(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- verified below.
		if ( ! isset( $_GET[ self::QUERY ] ) ) {
			return;
		}
		$property_id = absint( wp_unslash( $_GET[ self::QUERY ] ) );
		$nonce       = sanitize_text_field( wp_unslash( (string) ( $_GET['_calendarista_marina_nonce'] ?? '' ) ) );
		// phpcs:enable

		if ( ! is_user_logged_in() ) {
			auth_redirect();
		}
		if ( ! current_user_can( Access::CAPABILITY ) || ! wp_verify_nonce( $nonce, self::NONCE ) ) {
			wp_die( esc_html__( 'This preview link has expired. Open it again from the Marina admin.', 'calendarista-marina-lite' ), '', array( 'response' => 403 ) );
		}

		global $wpdb;
		$table = Tables::properties();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$name = $wpdb->get_var( $wpdb->prepare( 'SELECT name FROM %i WHERE id = %d', $table, $property_id ) );
		if ( null === $name ) {
			wp_die( esc_html__( 'Unknown marina.', 'calendarista-marina-lite' ), '', array( 'response' => 404 ) );
		}

		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		add_filter( 'wp_robots', 'wp_robots_no_robots' );
		// Render first: the map enqueues its script and style while
		// rendering, and they must be queued before wp_head() prints.
		$map = MapShortcode::render( array( 'property' => (string) $property_id ) );

		// The phone view is this page again inside a 390px frame: the map's
		// layout follows the VIEWPORT (media queries), so only a real narrow
		// viewport shows guests' phone layout. The framed copy has no bar.
		$bare = ! empty( $_GET['bare'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce verified above.
		self::page( (string) $name, $map, $bare );
		exit;
	}

	private static function page( string $name, string $map, bool $bare ): void {
		$bar = $bare ? '' : self::bar();
		// The bar goes in first thing in <body>, via the theme's own hook;
		// it is pinned to the BOTTOM, where no fixed theme header can cover it.
		add_action(
			'wp_body_open',
			static function () use ( $bar ) {
				self::$bar_printed = true;
				echo $bar; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
			},
			0
		);
		add_filter(
			'pre_get_document_title',
			static function () use ( $name ): string {
				/* translators: %s: marina name */
				return sprintf( __( 'Guest preview — %s', 'calendarista-marina-lite' ), $name );
			}
		);
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ), 20 );
		if ( ! $bare ) {
			add_filter(
				'body_class',
				static function ( array $classes ): array {
					$classes[] = 'cmr-guest-preview';
					return $classes;
				}
			);
		}

		$main = '<div class="cmr-preview-stage' . ( $bare ? ' is-bare' : '' ) . '">' . $map . '</div>'
			. ( $bare ? '' : '<iframe class="cmr-preview-phone" title="' . esc_attr__( 'Phone', 'calendarista-marina-lite' ) . '" data-src="' . esc_url( add_query_arg( 'bare', '1' ) ) . '"></iframe>' );

		if ( ! wp_is_block_theme() ) {
			get_header();
			echo ( self::$bar_printed ? '' : $bar ) . $main; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- MapShortcode escapes its own output.
			get_footer();
			return;
		}

		// Block theme: render the template parts first — their blocks
		// enqueue the styles wp_head() must print.
		ob_start();
		block_template_part( 'header' );
		$header = (string) ob_get_clean();
		ob_start();
		block_template_part( 'footer' );
		$footer = (string) ob_get_clean();
		?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php wp_head(); ?>
</head>
<body <?php body_class(); ?>>
<?php wp_body_open(); ?>
<div class="wp-site-blocks">
<?php
		echo $header . $main . $footer; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core-rendered blocks + escaped map.
?>
</div>
<?php wp_footer(); ?>
</body>
</html>
		<?php
	}

	private static function bar(): string {
		return '<div class="cmr-preview-bar" role="region" aria-label="' . esc_attr__( 'Guest preview', 'calendarista-marina-lite' ) . '">'
			. '<div><strong>' . esc_html__( 'Guest preview', 'calendarista-marina-lite' ) . '</strong> '
			. '<span>' . esc_html__( 'This is exactly what guests see. Bookings made here are real — cancel test bookings in Reservations.', 'calendarista-marina-lite' ) . '</span></div>'
			. '<div class="cmr-preview-tools">'
			. '<button type="button" data-cmr-width="full" aria-pressed="true">' . esc_html__( 'Computer', 'calendarista-marina-lite' ) . '</button>'
			. '<button type="button" data-cmr-width="phone" aria-pressed="false">' . esc_html__( 'Phone', 'calendarista-marina-lite' ) . '</button>'
			. '<a href="' . esc_url( admin_url( 'admin.php?page=calendarista-marina#/dashboard' ) ) . '">' . esc_html__( 'Back to the admin', 'calendarista-marina-lite' ) . '</a>'
			. '</div></div>';
	}

	/**
	 * The preview bar's look and its Computer / Phone switch, as inline
	 * code on handles of their own: nothing here needs a file.
	 */
	public static function enqueue(): void {
		wp_register_style( 'calendarista-marina-preview', false, array(), CALENDARISTA_MARINA_VERSION );
		wp_enqueue_style( 'calendarista-marina-preview' );
		wp_add_inline_style( 'calendarista-marina-preview', self::css() );

		wp_register_script( 'calendarista-marina-preview', false, array(), CALENDARISTA_MARINA_VERSION, true );
		wp_enqueue_script( 'calendarista-marina-preview' );
		wp_add_inline_script( 'calendarista-marina-preview', self::js() );
	}

	private static function css(): string {
		return implode(
			"\n",
			array(
				'.cmr-guest-preview{padding-bottom:72px}',
				'.cmr-preview-bar{position:fixed;left:0;right:0;bottom:0;z-index:100000;box-shadow:0 -4px 16px rgba(0,0,0,.18);display:flex;flex-wrap:wrap;gap:8px 16px;align-items:center;justify-content:space-between;padding:10px 16px;background:#1f2937;color:#f9fafb;font:14px/1.4 system-ui,-apple-system,"Segoe UI",sans-serif}',
				'.cmr-preview-bar strong{font-weight:600;color:#fff}',
				'.cmr-preview-bar span{color:#e5e7eb}',
				'.cmr-preview-bar a,.cmr-preview-bar button{color:#f9fafb;background:transparent;border:1px solid rgba(255,255,255,.35);border-radius:6px;padding:4px 10px;margin:0;font:inherit;line-height:1.4;cursor:pointer;text-decoration:none;box-shadow:none}',
				'.cmr-preview-bar button[aria-pressed="true"]{background:#f9fafb;color:#1f2937}',
				'.cmr-preview-tools{display:flex;gap:6px;flex-wrap:wrap}',
				'.cmr-preview-stage{box-sizing:border-box;max-width:1200px;margin:24px auto;padding:0 16px}',
				'.cmr-preview-stage.is-bare{margin:12px auto;padding:0 12px}',
				'.cmr-preview-phone{display:none;margin:24px auto;width:390px;max-width:100%;height:780px;max-height:calc(100vh - 120px);border:10px solid #1f2937;border-radius:28px;background:#fff}',
				'body.cmr-preview-is-phone .cmr-preview-stage{display:none}',
				'body.cmr-preview-is-phone .cmr-preview-phone{display:block}',
			)
		);
	}

	private static function js(): string {
		return implode(
			"\n",
			array(
				'document.querySelectorAll(\'[data-cmr-width]\').forEach(function (b) {',
				'	b.addEventListener(\'click\', function () {',
				'		var phone = b.getAttribute(\'data-cmr-width\') === \'phone\';',
				'		var frame = document.querySelector(\'.cmr-preview-phone\');',
				'		if (phone && frame && !frame.getAttribute(\'src\')) { frame.setAttribute(\'src\', frame.getAttribute(\'data-src\')); }',
				'		document.body.classList.toggle(\'cmr-preview-is-phone\', phone);',
				'		document.querySelectorAll(\'[data-cmr-width]\').forEach(function (x) { x.setAttribute(\'aria-pressed\', String(x === b)); });',
				'	});',
				'});',
			)
		);
	}
}
