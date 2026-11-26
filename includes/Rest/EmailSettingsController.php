<?php
namespace CalendaristaMarina\Rest;

defined( 'ABSPATH' ) || exit;

use CalendaristaMarina\Domain\Email\EmailTemplates;
use CalendaristaMarina\Domain\Email\Mailer;
use CalendaristaMarina\Domain\Email\TokenEngine;
use CalendaristaMarina\Platform\Access;

/**
 * The Emails settings surface:
 *   GET  /settings/emails         — sender identity, templates (+ defaults and
 *                                   the token legend, so the editor UI cannot
 *                                   drift from the engine)
 *   PUT  /settings/emails         — save (main admin — sender identity is an
 *                                   impersonation surface)
 *   POST /settings/emails/test    — send one template with sample data
 *   POST /settings/emails/preview — render a DRAFT with sample data, exactly
 *                                   as a real send would (same fall-through,
 *                                   engine and layout); persists nothing
 */
final class EmailSettingsController extends BaseController {

	public function register_routes(): void {
		register_rest_route(
			Routes::REST_NAMESPACE,
			'/settings/emails',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'index' ),
					'permission_callback' => array( $this, 'permission_admin' ),
				),
				array(
					'methods'             => 'PUT',
					'callback'            => array( $this, 'update' ),
					'permission_callback' => array( $this, 'permission_main_admin' ),
					'args'                => array(
						'emails' => array(
							'type'     => 'object',
							'required' => true,
						),
					),
				),
			)
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/settings/emails/test',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'test' ),
				'permission_callback' => array( $this, 'permission_main_admin' ),
				'args'                => array(
					'type'      => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => EmailTemplates::types(),
					),
					'recipient' => array(
						'type'     => 'string',
						'required' => true,
						'format'   => 'email',
					),
				),
			)
		);

		register_rest_route(
			Routes::REST_NAMESPACE,
			'/settings/emails/preview',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'preview' ),
				'permission_callback' => array( $this, 'permission_admin' ),
				'args'                => array(
					'type'    => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => EmailTemplates::types(),
					),
					'subject' => array(
						'type'    => 'string',
						'default' => '',
					),
					'body'    => array(
						'type'    => 'string',
						'default' => '',
					),
					'accentColor' => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);
	}

	public function permission_main_admin(): bool {
		return Access::current_user_is_main_admin();
	}

	/**
	 * Echo-render the caller's draft with sample data. Read-only (nothing is
	 * persisted), so the viewing tier may use it; the client renders the
	 * result in a sandboxed iframe.
	 */
	public function preview( \WP_REST_Request $request ): \WP_REST_Response {
		$defaults = EmailTemplates::defaults( (string) $request['type'] );
		// The mailer's fall-through rule: an empty override means the default,
		// so what the preview shows is exactly what would be sent.
		$subject = '' !== trim( (string) $request['subject'] ) ? (string) $request['subject'] : $defaults['subject'];
		$body    = '' !== trim( (string) $request['body'] ) ? (string) $request['body'] : $defaults['body'];

		$tokens = Mailer::sample_tokens();

		// Preview the draft accent everywhere the saved accent would appear
		// (header, footer, link tokens) so the color choice is judged whole.
		$accent = EmailTemplates::accent_color( '' !== trim( (string) $request['accentColor'] ) ? (string) $request['accentColor'] : null );
		foreach ( $tokens as $key => $value ) {
			$tokens[ $key ] = str_replace( 'color:' . EmailTemplates::accent_color() . ';', 'color:' . $accent . ';', $value );
		}

		return new \WP_REST_Response(
			array(
				'subject' => wp_strip_all_tags( html_entity_decode( TokenEngine::render( $subject, $tokens ), ENT_QUOTES, 'UTF-8' ) ),
				'html'    => EmailTemplates::layout( TokenEngine::render( $body, $tokens ), $tokens['propertyName'], home_url( '/' ), $accent ),
			),
			200
		);
	}

	public function index(): \WP_REST_Response {
		return $this->present();
	}

	public function update( \WP_REST_Request $request ): \WP_REST_Response {
		$current           = Access::get_settings();
		$incoming          = is_array( $request['emails'] ) ? $request['emails'] : array();
		$merged            = $current;
		$merged['emails']  = array_replace( $current['emails'], $incoming );
		// Template overrides replace wholesale (recursive merge would make a
		// cleared override resurrect its old text).
		if ( isset( $incoming['templates'] ) && is_array( $incoming['templates'] ) ) {
			$merged['emails']['templates'] = $incoming['templates'];
		}
		update_option( Access::SETTINGS_OPTION, Access::sanitize_settings( $merged ) );

		return $this->present();
	}

	public function test( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$sent = Mailer::send_test( (string) $request['type'], sanitize_email( (string) $request['recipient'] ) );
		if ( ! $sent ) {
			return new \WP_Error(
				'calendarista_marina_mail_failed',
				__( 'The test email could not be sent — check the site\'s mail configuration.', 'calendarista-marina-lite' ),
				array( 'status' => 502 )
			);
		}
		return new \WP_REST_Response( array( 'sent' => true ), 200 );
	}

	private function present(): \WP_REST_Response {
		$settings = Access::get_settings()['emails'];

		$defaults = array();
		foreach ( EmailTemplates::types() as $type ) {
			$defaults[ $type ] = EmailTemplates::defaults( $type );
		}

		return new \WP_REST_Response(
			array(
				'emails'          => $settings,
				'defaults'        => $defaults,
				'tokens'          => EmailTemplates::token_reference(),
				'adminEmail'      => (string) get_option( 'admin_email' ),
				'canEdit'         => Access::current_user_is_main_admin(),
			),
			200
		);
	}
}
