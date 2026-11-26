<?php
/**
 * Uninstall handler.
 *
 * Deliberately conservative: deleting the plugin from the admin must never
 * destroy a marina's booking history. Real data removal goes through the
 * recoverable reset (Platform\Trash) inside the product, which renames
 * tables into a 14-day trash instead of dropping them. Here we remove only
 * cheap, regenerable state.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'calendarista_marina_version' );
delete_option( 'calendarista_marina_schema_failure' );
delete_transient( 'calendarista_marina_holds_purged' );


/*
 * Left in place on purpose: calendarista_marina_settings,
 * calendarista_marina_schema_version, calendarista_marina_trash_manifest,
 * and every cmr_* table. Reinstalling picks the install back up losslessly.
 */
