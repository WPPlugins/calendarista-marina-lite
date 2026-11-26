<?php
namespace CalendaristaMarina;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Domain\Booking\HoldService;
use CalendaristaMarina\Install\Migrator;
use CalendaristaMarina\Platform\Access;
use CalendaristaMarina\Rest\Routes;

/**
 * Plugin orchestrator. Wires hooks; owns no business logic.
 *
 * Kept deliberately small: every subsystem registers itself through one call
 * from boot() so the full startup surface is readable in a single screen —
 * the antidote to the god-class growth pattern both older Calendarista
 * products fell into.
 */
final class Plugin {

	public const VERSION_OPTION = 'calendarista_marina_version';

	/**
	 * Custom cron interval used by all recurring jobs.
	 */
	public const CRON_INTERVAL = 'calendarista_marina_five_minutes';

	/**
	 * Hook name for the recurring hold-expiry job.
	 */
	public const CRON_HOLD_EXPIRY = 'calendarista_marina_expire_holds';


	/**
	 * Hook name for the recurring iCal channel poll.
	 */
	public const CRON_ICAL_SYNC = 'calendarista_marina_ical_sync';


	private static bool $booted = false;

	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;


		/*
		 * Upgrades run on a normal request, not only on activation — WordPress
		 * does not fire the activation hook when a plugin is updated in place,
		 * so schema migrations must be checked here too. Cheap when current:
		 * a single autoloaded-option comparison.
		 */
		add_action( 'init', array( Migrator::class, 'maybe_upgrade' ), 1 );
		add_action( 'admin_notices', array( Migrator::class, 'render_failure_notice' ) );
		add_action( 'init', array( Access::class, 'ensure_default_capabilities' ), 5 );
		add_action( 'init', array( self::class, 'ensure_cron_schedules' ), 20 );

		add_filter( 'cron_schedules', array( self::class, 'register_cron_intervals' ) );
		add_action( self::CRON_HOLD_EXPIRY, array( HoldService::class, 'purge_expired' ) );
		add_action(
			self::CRON_ICAL_SYNC,
			static function (): void {
				\CalendaristaMarina\Domain\Ical\ChannelService::sync_due();
			}
		);

		add_action( 'rest_api_init', array( Routes::class, 'register' ) );

		if ( is_admin() ) {
			\CalendaristaMarina\Admin\AdminPage::register();
		}

		\CalendaristaMarina\Frontend\MapShortcode::register();

		\CalendaristaMarina\Frontend\MapBlock::register();

		\CalendaristaMarina\Frontend\GuestPreview::register();

		\CalendaristaMarina\Domain\Email\Mailer::register();

		\CalendaristaMarina\Platform\Privacy::register();


		// Optional, off by default, and sanitizes what it admits.
		\CalendaristaMarina\Platform\SvgUploads::register();

	}

	/**
	 * @param array<string, array{interval:int, display:string}> $schedules
	 * @return array<string, array{interval:int, display:string}>
	 */
	public static function register_cron_intervals( array $schedules ): array {
		if ( ! isset( $schedules[ self::CRON_INTERVAL ] ) ) {
			/*
			 * Other plugins can ask for the schedule list before init (the
			 * update checker schedules its own event on plugins_loaded), and
			 * translating then makes WordPress log "translation loading
			 * triggered too early". The label only shows in cron tools, so
			 * English is fine for that one early call.
			 */
			$label = 'Every five minutes (Calendarista Marina)';
			if ( did_action( 'init' ) ) {
				$label = __( 'Every five minutes (Calendarista Marina)', 'calendarista-marina-lite' );
			}
			$schedules[ self::CRON_INTERVAL ] = array(
				'interval' => 5 * MINUTE_IN_SECONDS,
				'display'  => $label,
			);
		}
		return $schedules;
	}

	/**
	 * Self-healing scheduler: re-registers the recurring jobs whenever they are
	 * missing instead of trusting the one-time registration at activation.
	 * WP-Cron events are lost surprisingly often in the wild (cache flushes,
	 * broken migrations, cron plugins), and holds that never expire are
	 * berths that can never be booked.
	 */
	public static function ensure_cron_schedules(): void {
		if ( ! wp_next_scheduled( self::CRON_HOLD_EXPIRY ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::CRON_INTERVAL, self::CRON_HOLD_EXPIRY );
		}
		/*
		 * Runs on the five-minute tick but polls each subscription at most
		 * every quarter of an hour — the interval lives in ChannelService,
		 * because being a polite client of somebody else's server is a
		 * property of the sync, not of the scheduler.
		 */
		if ( ! wp_next_scheduled( self::CRON_ICAL_SYNC ) ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, self::CRON_INTERVAL, self::CRON_ICAL_SYNC );
		}
	}

	public static function clear_cron_schedules(): void {
		wp_clear_scheduled_hook( self::CRON_HOLD_EXPIRY );
		wp_clear_scheduled_hook( self::CRON_ICAL_SYNC );
	}
}
