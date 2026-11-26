<?php
namespace CalendaristaMarina\Domain\Email;

defined( 'ABSPATH' ) || exit;

/**
 * The template language for operator-editable emails: Mustache's token
 * subset, implemented in thirty lines instead of vendoring the 3,000-line
 * library Classic ships. Operators write {{guestName}}; that is the whole
 * contract.
 *
 *   {{token}}    — substituted HTML-ESCAPED (an operator pasting a template
 *                  from a forum must not create an injection vector),
 *   {{{token}}}  — substituted raw, for values the PLUGIN builds as HTML
 *                  (the items table, action buttons). Which tokens are safe
 *                  raw is decided by the caller, never by the template.
 *
 * Unknown tokens render empty rather than leaking curly braces into a
 * guest's inbox. No sections/partials/lambdas — lists are pre-rendered by
 * the mailer into raw tokens, which keeps templates writable by humans.
 *
 * Pure PHP, no WP, fully unit-tested.
 */
final class TokenEngine {

	/**
	 * @param array<string, string|int|float> $tokens
	 */
	public static function render( string $template, array $tokens ): string {
		// Triple-stache first — otherwise {{token}} would eat the inner pair.
		$result = preg_replace_callback(
			'/\{\{\{\s*([A-Za-z0-9_.]+)\s*\}\}\}/',
			static function ( array $match ) use ( $tokens ): string {
				return isset( $tokens[ $match[1] ] ) ? (string) $tokens[ $match[1] ] : '';
			},
			$template
		);

		$result = preg_replace_callback(
			'/\{\{\s*([A-Za-z0-9_.]+)\s*\}\}/',
			static function ( array $match ) use ( $tokens ): string {
				return isset( $tokens[ $match[1] ] )
					? htmlspecialchars( (string) $tokens[ $match[1] ], ENT_QUOTES, 'UTF-8' )
					: '';
			},
			(string) $result
		);

		return (string) $result;
	}

	private function __construct() {
	}
}
