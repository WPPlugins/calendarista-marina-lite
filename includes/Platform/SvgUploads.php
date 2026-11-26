<?php
namespace CalendaristaMarina\Platform;

defined( 'ABSPATH' ) || exit;

/**
 * Optional SVG uploads for the marina plan.
 *
 * WordPress refuses SVG for a good reason: it is an executable XML document,
 * not a picture. It can carry <script>, event-handler attributes, HTML inside
 * <foreignObject>, external <use href> references and DOCTYPE entities — and
 * an uploaded file is served from the site's own origin, so opening it
 * directly runs whatever it contains in the site's context. The marina map
 * itself is safe (an SVG drawn through <image href> cannot execute), but the
 * FILE sitting in the media library is reachable by other means, which is the
 * whole risk.
 *
 * So this is off by default, and when the operator turns it on:
 *
 *   - only the SITE OWNER may upload one. That group can already install
 *     plugins, so it grants no privilege they did not have — it just saves
 *     them installing an SVG plugin to do the same thing.
 *   - every uploaded SVG is rewritten by SvgSanitizer before it lands, so
 *     what is stored is inert. An SVG that cannot be parsed is rejected
 *     rather than passed through.
 *
 * The allowance is added at upload time only. It is deliberately NOT a
 * site-wide policy change: nothing else on the site gains the ability to
 * accept SVG because a booking plugin is installed.
 */
final class SvgUploads {

	private const MIME = 'image/svg+xml';

	public static function register(): void {
		add_filter( 'upload_mimes', array( self::class, 'allow_mime' ) );
		add_filter( 'wp_handle_upload_prefilter', array( self::class, 'sanitize_upload' ) );
		// Sideloads (importers, programmatic media) run a DIFFERENT prefilter;
		// without this one they would slip past the sanitizer entirely.
		add_filter( 'wp_handle_sideload_prefilter', array( self::class, 'sanitize_upload' ) );
	}

	/** Whether the operator has switched SVG plans on. */
	public static function enabled(): bool {
		return ! empty( Access::get_settings()['general']['allowSvgUploads'] );
	}

	/**
	 * Who may upload one: the site owner only, matching who may flip the
	 * setting. A granted Calendarista tier is NOT enough — that capability is
	 * handed out to staff, and this is a whole-site concern.
	 */
	private static function may_upload(): bool {
		return self::enabled() && Access::current_user_is_main_admin();
	}

	/**
	 * @param array<string, string> $mimes
	 * @return array<string, string>
	 */
	public static function allow_mime( $mimes ) {
		if ( ! is_array( $mimes ) ) {
			return $mimes;
		}
		if ( self::may_upload() ) {
			$mimes['svg']  = self::MIME;
			$mimes['svgz'] = self::MIME;
		}
		return $mimes;
	}

	/**
	 * Rewrites an incoming SVG to its sanitized form, in place.
	 *
	 * Runs for EVERY SVG upload on the site, not just ours: if another
	 * plugin has opened SVG up, its files are sanitized by us too. It never
	 * blocks such an upload, though — only uploads that nothing on the site
	 * permits, where WordPress was going to refuse them regardless.
	 *
	 * @param array<string, mixed> $file
	 * @return array<string, mixed>
	 */
	public static function sanitize_upload( $file ) {
		if ( ! is_array( $file ) || ! empty( $file['error'] ) ) {
			return $file;
		}

		$name = strtolower( (string) ( $file['name'] ?? '' ) );
		$type = strtolower( (string) ( $file['type'] ?? '' ) );
		$is_svg = self::MIME === $type
			|| str_ends_with( $name, '.svg' )
			|| str_ends_with( $name, '.svgz' );
		if ( ! $is_svg ) {
			return $file;
		}

		/*
		 * Refuse only what is going to be refused anyway. Another plugin may
		 * legitimately allow SVG on this site; blocking that because OUR
		 * switch is off would make a booking plugin break someone else's
		 * feature. When nobody allows it, WordPress would reject this with a
		 * generic message, so we say something more useful first.
		 */
		if ( ! array_key_exists( 'svg', (array) get_allowed_mime_types() ) ) {
			$file['error'] = __( 'SVG plans are switched off. Turn them on under Marina map, or upload a JPG, PNG or WebP instead.', 'calendarista-marina-lite' );
			return $file;
		}

		$path = (string) ( $file['tmp_name'] ?? '' );
		if ( '' === $path || ! is_readable( $path ) ) {
			$file['error'] = __( 'The SVG could not be read.', 'calendarista-marina-lite' );
			return $file;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$raw = file_get_contents( $path );
		if ( false === $raw || '' === trim( (string) $raw ) ) {
			$file['error'] = __( 'The SVG could not be read.', 'calendarista-marina-lite' );
			return $file;
		}

		// A .svgz is a gzipped SVG; sanitize the markup, not the envelope.
		$gzipped = str_ends_with( $name, '.svgz' ) || ( "\x1f\x8b" === substr( (string) $raw, 0, 2 ) );
		if ( $gzipped ) {
			$raw = @gzdecode( (string) $raw ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false === $raw ) {
				$file['error'] = __( 'The SVG could not be read.', 'calendarista-marina-lite' );
				return $file;
			}
		}

		$clean = self::sanitize( (string) $raw );
		if ( null === $clean ) {
			$file['error'] = __( 'That SVG could not be made safe, so it was not uploaded. Export it again from your drawing tool, or use a JPG, PNG or WebP.', 'calendarista-marina-lite' );
			return $file;
		}

		if ( $gzipped ) {
			$clean = (string) gzencode( $clean );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_put_contents_file_put_contents
		if ( false === file_put_contents( $path, $clean ) ) {
			$file['error'] = __( 'The sanitized SVG could not be saved.', 'calendarista-marina-lite' );
		}

		return $file;
	}


	/**
	 * The sanitized markup, or null when the file is not usable SVG at all.
	 *
	 * The rules live in SvgSanitizer, which touches neither WordPress nor the
	 * database, so every dangerous case is unit-testable without booting a
	 * site (see tests/phpunit/SvgSanitizerTest.php).
	 */
	public static function sanitize( string $markup ): ?string {
		$clean = SvgSanitizer::sanitize( $markup );
		if ( null === $clean || '' === trim( $clean ) ) {
			// Fail CLOSED: what cannot be made inert is not stored.
			return null;
		}
		// Whatever survived must still actually be a drawing.
		if ( false === stripos( $clean, '<svg' ) ) {
			return null;
		}
		return $clean;
	}
}
