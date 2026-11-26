<?php
namespace CalendaristaMarina\Rest;

defined( 'ABSPATH' ) || exit;

/**
 * REST route registry for the calendarista-marina/v1 namespace.
 *
 * Structural rule, learned the hard way from both predecessors' ten-thousand-
 * line REST god-classes: this class only *lists* routes; every handler lives
 * in a controller scoped to one resource. When a controller file passes ~500
 * lines, split the resource.
 */
final class Routes {

	public const REST_NAMESPACE = 'calendarista-marina/v1';

	public static function register(): void {
		( new AvailabilityController() )->register_routes();
		( new QuotesController() )->register_routes();
		( new HoldsController() )->register_routes();
		( new ReservationsController() )->register_routes();
		( new PropertiesController() )->register_routes();
		( new BerthTypesController() )->register_routes();
		( new BerthsController() )->register_routes();
		( new RatePlansController() )->register_routes();
		( new RateRulesController() )->register_routes();
		( new ExtrasController() )->register_routes();
		( new DashboardController() )->register_routes();
		( new SettingsController() )->register_routes();
		( new MarinaMapController() )->register_routes();
		( new CalendarController() )->register_routes();
		( new CheckoutController() )->register_routes();
		( new EmailSettingsController() )->register_routes();
		( new ComplianceController() )->register_routes();
		( new ChannelsController() )->register_routes();
		( new ClosuresController() )->register_routes();
		( new SetupController() )->register_routes();
	}
}
