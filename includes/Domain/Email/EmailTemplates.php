<?php
namespace CalendaristaMarina\Domain\Email;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Platform\Access;
use CalendaristaMarina\Platform\Brand;

/**
 * The template registry: three email types, each a subject + body of
 * {{tokens}}, shipped with sensible defaults and overridable per-site from
 * the Emails settings screen (an empty override means "use the default", so
 * updates can improve defaults without stomping operator edits — Classic's
 * template-resolution rule).
 *
 * Bodies are the INNER content; layout() wraps them in one email-safe,
 * inline-styled shell so operators edit words, not table soup.
 */
final class EmailTemplates {

	public const GUEST_CONFIRMATION    = 'guest_confirmation';
	public const GUEST_CANCELLATION    = 'guest_cancellation';
	public const OPERATOR_NOTIFICATION = 'operator_notification';

	/**
	 * @return string[]
	 */
	public static function types(): array {
		return array( self::GUEST_CONFIRMATION, self::GUEST_CANCELLATION, self::OPERATOR_NOTIFICATION );
	}

	/**
	 * @return array{subject:string, body:string}
	 */
	public static function defaults( string $type ): array {
		switch ( $type ) {
			case self::GUEST_CANCELLATION:
				return array(
					'subject' => __( 'Reservation {{ref}} cancelled — {{propertyName}}', 'calendarista-marina-lite' ),
					'body'    => __(
						'<p>Hello {{guestName}},</p>
<p>Your reservation <strong>{{ref}}</strong> at {{propertyName}} for {{arrival}} → {{departure}} has been cancelled.</p>
{{{itemsTable}}}
<p>If this was unexpected, just reply to this email.</p>',
						'calendarista-marina-lite'
					),
				);
			case self::OPERATOR_NOTIFICATION:
				return array(
					'subject' => __( 'New booking {{ref}} — {{berthCodes}} · {{arrival}}', 'calendarista-marina-lite' ),
					'body'    => __(
						'<p><strong>{{guestName}}</strong> ({{guestEmail}}) booked {{nights}} night(s), arriving {{arrival}}.</p>
{{{guestDetails}}}
{{{itemsTable}}}
<p>Total {{totalFormatted}} · paid now {{paidFormatted}} · balance {{balanceFormatted}} · via {{paymentMethod}}.</p>
<p>{{{adminLink}}}</p>',
						'calendarista-marina-lite'
					),
				);
			case self::GUEST_CONFIRMATION:
			default:
				return array(
					'subject' => __( 'Booking confirmed — {{ref}} at {{propertyName}}', 'calendarista-marina-lite' ),
					'body'    => __(
						'<p>Hello {{guestName}},</p>
<p>Your stay at <strong>{{propertyName}}</strong> is confirmed. Your reference is <strong>{{ref}}</strong>.</p>
{{{itemsTable}}}
<p>Total {{totalFormatted}} · paid {{paidFormatted}} · balance due {{balanceFormatted}}.</p>
<p>{{{addToCalendar}}}</p>
<p>We look forward to welcoming you on {{arrival}}. Check-out is {{departure}}.</p>',
						'calendarista-marina-lite'
					),
				);
		}
	}

	/**
	 * Operator override merged over the default; empty fields fall through.
	 *
	 * @return array{subject:string, body:string, enabled:bool}
	 */
	public static function resolve( string $type ): array {
		$defaults = self::defaults( $type );
		$settings = Access::get_settings()['emails'];
		$override = isset( $settings['templates'][ $type ] ) && is_array( $settings['templates'][ $type ] ) ? $settings['templates'][ $type ] : array();

		$own_subject = '' !== trim( (string) ( $override['subject'] ?? '' ) );
		$own_body    = '' !== trim( (string) ( $override['body'] ?? '' ) );
		$subject     = $own_subject ? (string) $override['subject'] : $defaults['subject'];
		$body        = $own_body ? (string) $override['body'] : $defaults['body'];
		return array(
			'subject' => $subject,
			'body'    => $body,
			'enabled' => ! isset( $override['enabled'] ) || ! empty( $override['enabled'] ),
		);
	}

	/**
	 * The site-wide brand color ({@see Brand}) — one choice drives emails
	 * and the guest map. Pass $draft to render a not-yet-saved value (the
	 * preview). Validated to a hex literal — safe inside style attributes.
	 */
	public static function accent_color( ?string $draft = null ): string {
		return Brand::accent( $draft );
	}

	/**
	 * The master layout: one email-safe shell (tables + inline styles — mail
	 * clients ignore stylesheets) shared by every template. $accent overrides
	 * the saved accent color (used by the live preview); null reads settings.
	 */
	public static function layout( string $inner, string $property_name, string $site_url, ?string $accent = null ): string {
		$name   = htmlspecialchars( $property_name, ENT_QUOTES, 'UTF-8' );
		$url    = htmlspecialchars( $site_url, ENT_QUOTES, 'UTF-8' );
		$accent = self::accent_color( $accent );

		return '<!DOCTYPE html><html><body style="margin:0;padding:0;background:#f1f4f0;">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f1f4f0;padding:24px 0;"><tr><td align="center">'
			. '<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="max-width:600px;width:100%;background:#ffffff;border-radius:10px;overflow:hidden;font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;color:#16211c;font-size:15px;line-height:1.6;">'
			. '<tr><td style="background:' . $accent . ';color:' . Brand::text_on( $accent ) . ';padding:18px 28px;font-size:18px;font-weight:700;">' . $name . '</td></tr>'
			. '<tr><td style="padding:24px 28px;">' . $inner . '</td></tr>'
			. '<tr><td style="padding:14px 28px;border-top:1px solid #e8ede7;color:#5c6b64;font-size:12px;"><a href="' . $url . '" style="color:' . $accent . ';">' . $name . '</a></td></tr>'
			. '</table></td></tr></table></body></html>';
	}

	/**
	 * The token legend shown in the Emails screen — one authority for both
	 * the editor UI and the docs, so they cannot drift.
	 *
	 * @return array<string, string>
	 */
	public static function token_reference(): array {
		return array(
			'ref'              => __( 'Reservation reference', 'calendarista-marina-lite' ),
			'guestName'        => __( 'Guest name', 'calendarista-marina-lite' ),
			'guestEmail'       => __( 'Guest email', 'calendarista-marina-lite' ),
			'propertyName'     => __( 'Property name', 'calendarista-marina-lite' ),
			'propertyAddress'  => __( 'Property address', 'calendarista-marina-lite' ),
			'arrival'          => __( 'First arrival date', 'calendarista-marina-lite' ),
			'departure'        => __( 'Last departure date', 'calendarista-marina-lite' ),
			'nights'           => __( 'Total nights', 'calendarista-marina-lite' ),
			'adults'           => __( 'Adults', 'calendarista-marina-lite' ),
			'children'         => __( 'Children', 'calendarista-marina-lite' ),
			'guestPhone'       => __( 'Guest phone', 'calendarista-marina-lite' ),
			'vehicleReg'       => __( 'Vehicle registration(s)', 'calendarista-marina-lite' ),
			'arrivalTime'      => __( 'Expected arrival time', 'calendarista-marina-lite' ),
			'guestNotes'       => __( 'Special requests', 'calendarista-marina-lite' ),
			'guestDetails'     => __( 'Every filled-in guest detail as a list (use {{{guestDetails}}})', 'calendarista-marina-lite' ),
			'berthCodes'       => __( 'Booked berth codes', 'calendarista-marina-lite' ),
			'vesselName'       => __( 'Boat name', 'calendarista-marina-lite' ),
			'vesselRegistration' => __( 'Boat registration', 'calendarista-marina-lite' ),
			'vesselLength'     => __( 'Boat length, with its unit', 'calendarista-marina-lite' ),
			'vesselBeam'       => __( 'Boat beam, with its unit', 'calendarista-marina-lite' ),
			'vesselDraft'      => __( 'Boat draft, with its unit', 'calendarista-marina-lite' ),
			'totalFormatted'   => __( 'Total with currency', 'calendarista-marina-lite' ),
			'paidFormatted'    => __( 'Amount paid/due now with currency', 'calendarista-marina-lite' ),
			'balanceFormatted' => __( 'Balance with currency', 'calendarista-marina-lite' ),
			'paymentMethod'    => __( 'Payment method', 'calendarista-marina-lite' ),
			'siteName'         => __( 'Site name', 'calendarista-marina-lite' ),
			'siteUrl'          => __( 'Site URL', 'calendarista-marina-lite' ),
			'itemsTable'       => __( 'Booked berths table (use {{{itemsTable}}})', 'calendarista-marina-lite' ),
			'addToCalendar'    => __( 'Add-to-calendar link (use {{{addToCalendar}}})', 'calendarista-marina-lite' ),
			'adminLink'        => __( 'Link to the reservation in wp-admin (use {{{adminLink}}})', 'calendarista-marina-lite' ),
		);
	}
}
