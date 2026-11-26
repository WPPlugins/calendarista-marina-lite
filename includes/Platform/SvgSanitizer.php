<?php
namespace CalendaristaMarina\Platform;

defined( 'ABSPATH' ) || exit;

/**
 * Makes an uploaded SVG marina plan inert.
 *
 * ALLOW-LIST, never a block-list. Anything not named here is removed, so a
 * vector nobody thought of is refused by default rather than admitted by
 * default. The lists below are sized for a MARINA PLAN — shapes, text, paint
 * and the odd embedded raster — not for arbitrary artwork, because the
 * narrower the surface the less there is to get wrong.
 *
 * What it defends against, and why an SVG needs defending at all: an SVG is
 * an executable XML document served from the site's own origin. Opened
 * directly it can run <script>, event-handler attributes, HTML smuggled
 * inside <foreignObject>, or a javascript: URL; at PARSE time on the server
 * it can read local files through a DOCTYPE entity (XXE); and rendered to a
 * guest it can beacon their IP to a third party through any remote
 * reference. Each of those has a rule here and a test in
 * tests/phpunit/SvgSanitizerTest.php.
 *
 * Pure: no WordPress, no database, no network. The only extension it needs
 * is DOM, which the plugin already requires.
 */
final class SvgSanitizer {

	/**
	 * Elements a marina plan can legitimately contain.
	 *
	 * @var string[]
	 */
	private const ALLOWED_ELEMENTS = array(
		// structure
		'svg', 'g', 'defs', 'symbol', 'use', 'title', 'desc', 'style', 'switch',
		// shapes
		'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon',
		// text
		'text', 'tspan', 'textpath',
		// paint and clipping
		'lineargradient', 'radialgradient', 'stop', 'pattern', 'clippath', 'mask', 'image', 'marker',
		// the filter subset a drawing tool actually emits
		'filter', 'fegaussianblur', 'feoffset', 'feblend', 'fecolormatrix', 'femerge',
		'femergenode', 'feflood', 'fecomposite', 'fedropshadow',
	);

	/**
	 * Elements removed WITH their contents. Everything else that is not
	 * allowed is unwrapped instead — a drawing inside an unknown container
	 * survives, but nothing inside these ever should.
	 *
	 * @var string[]
	 */
	private const DANGEROUS_ELEMENTS = array(
		'script', 'foreignobject', 'iframe', 'embed', 'object', 'frame', 'frameset',
		'handler', 'listener', 'set', 'animate', 'animatemotion', 'animatetransform',
		'audio', 'video', 'meta', 'link', 'base', 'form', 'input', 'button',
	);

	/**
	 * Attributes allowed on any element.
	 *
	 * @var string[]
	 */
	private const ALLOWED_ATTRIBUTES = array(
		// identity and geometry
		'id', 'class', 'transform', 'viewbox', 'version', 'preserveaspectratio', 'baseprofile',
		'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'fx', 'fy',
		'width', 'height', 'd', 'points', 'dx', 'dy', 'rotate', 'pathlength',
		// paint
		'style', 'fill', 'fill-opacity', 'fill-rule', 'stroke', 'stroke-width', 'stroke-opacity',
		'stroke-linecap', 'stroke-linejoin', 'stroke-dasharray', 'stroke-dashoffset',
		'stroke-miterlimit', 'opacity', 'color', 'display', 'visibility', 'paint-order',
		'shape-rendering', 'text-rendering', 'vector-effect', 'mix-blend-mode', 'isolation',
		'mask-type', 'enable-background', 'overflow', 'pointer-events', 'image-rendering',
		'transform-origin', 'xml:lang',
		'clip-path', 'clip-rule', 'mask', 'filter', 'marker-start', 'marker-mid', 'marker-end',
		// text
		'font-family', 'font-size', 'font-weight', 'font-style', 'font-variant', 'font-stretch',
		'letter-spacing', 'word-spacing', 'text-anchor', 'text-decoration', 'dominant-baseline',
		'textlength', 'lengthadjust', 'startoffset', 'method', 'spacing',
		'systemlanguage', 'requiredfeatures', 'requiredextensions',
		'alignment-baseline', 'baseline-shift', 'writing-mode', 'xml:space',
		// gradients, patterns, markers, clips
		'offset', 'stop-color', 'stop-opacity', 'gradientunits', 'gradienttransform', 'spreadmethod',
		'patternunits', 'patterncontentunits', 'patterntransform',
		'markerwidth', 'markerheight', 'refx', 'refy', 'orient', 'markerunits',
		'clippathunits', 'maskunits', 'maskcontentunits',
		// filters
		'filterunits', 'primitiveunits', 'result', 'in', 'in2', 'stddeviation', 'mode', 'values',
		'type', 'flood-color', 'flood-opacity', 'operator', 'k1', 'k2', 'k3', 'k4',
		// accessibility
		'role', 'aria-label', 'aria-labelledby', 'aria-describedby', 'aria-hidden',
		// referenced content, value-checked separately
		'href', 'xlink:href',
	);

	/** Raster data URIs an embedded <image> may legitimately carry. */
	private const ALLOWED_DATA_PREFIXES = array(
		'data:image/png;base64,',
		'data:image/jpeg;base64,',
		'data:image/jpg;base64,',
		'data:image/gif;base64,',
		'data:image/webp;base64,',
	);

	/**
	 * The sanitized markup, or null when the input is not usable SVG.
	 *
	 * Null means REFUSE. Callers store nothing on null rather than falling
	 * back to the original, which would defeat the whole exercise.
	 */
	public static function sanitize( string $markup ): ?string {
		if ( '' === trim( $markup ) ) {
			return null;
		}
		if ( ! class_exists( '\\DOMDocument' ) ) {
			// Fail CLOSED: no parser, no stored SVG.
			return null;
		}

		$previous = libxml_use_internal_errors( true );
		$document = new \DOMDocument();
		$document->preserveWhiteSpace = false;
		$document->formatOutput       = false;

		/*
		 * LIBXML_NONET blocks network fetches during parsing. LIBXML_NOENT is
		 * deliberately NOT passed: it would EXPAND entities, which is exactly
		 * how an XXE payload turns into the contents of a local file. The
		 * DOCTYPE and any entity references are removed below instead.
		 */
		$loaded = $document->loadXML( $markup, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		if ( ! $loaded || ! $document->documentElement instanceof \DOMElement ) {
			return null;
		}
		if ( 'svg' !== strtolower( $document->documentElement->localName ) ) {
			return null;
		}

		self::drop_doctype( $document );
		self::clean_element( $document->documentElement );

		$out = $document->saveXML();
		if ( false === $out || '' === trim( $out ) ) {
			return null;
		}
		return $out;
	}

	/**
	 * Removes the DOCTYPE and every entity reference that depended on it.
	 *
	 * The declaration is where an XXE payload lives; the references are
	 * dropped too so what remains cannot point at a definition that is no
	 * longer there.
	 */
	private static function drop_doctype( \DOMDocument $document ): void {
		if ( $document->doctype instanceof \DOMDocumentType ) {
			$document->removeChild( $document->doctype );
		}

		// Entity references survive parsing as their own node type.
		self::remove_entity_references( $document->documentElement );
	}

	private static function remove_entity_references( \DOMNode $node ): void {
		foreach ( iterator_to_array( $node->childNodes ) as $child ) {
			if ( XML_ENTITY_REF_NODE === $child->nodeType ) {
				$node->removeChild( $child );
				continue;
			}
			if ( $child->hasChildNodes() ) {
				self::remove_entity_references( $child );
			}
		}
	}

	/**
	 * Walks one element: removes what is not allowed, keeps what is, and
	 * recurses. Children are copied out of the live NodeList first, because
	 * removing from it while iterating skips siblings.
	 */
	private static function clean_element( \DOMElement $element ): void {
		self::clean_attributes( $element );

		foreach ( iterator_to_array( $element->childNodes ) as $child ) {
			if ( $child instanceof \DOMElement ) {
				$name = strtolower( $child->localName );

				if ( in_array( $name, self::DANGEROUS_ELEMENTS, true ) ) {
					$element->removeChild( $child );
					continue;
				}

				if ( ! in_array( $name, self::ALLOWED_ELEMENTS, true ) ) {
					// Unwrap: the container goes, anything it was wrapping stays.
					self::clean_element( $child );
					while ( $child->firstChild instanceof \DOMNode ) {
						$element->insertBefore( $child->firstChild, $child );
					}
					$element->removeChild( $child );
					continue;
				}

				if ( 'style' === $name ) {
					$child->textContent = self::clean_css( $child->textContent );
				}

				self::clean_element( $child );
				continue;
			}

			// Comments can carry markup that some parsers resurrect; the
			// drawing never needs them.
			if ( XML_COMMENT_NODE === $child->nodeType || XML_PI_NODE === $child->nodeType ) {
				$element->removeChild( $child );
			}
		}
	}

	private static function clean_attributes( \DOMElement $element ): void {
		$doomed = array();
		foreach ( iterator_to_array( $element->attributes ) as $attribute ) {
			$name  = strtolower( (string) $attribute->nodeName );
			$value = (string) $attribute->nodeValue;

			// Namespace declarations are URLs by nature and must survive, or
			// the document stops being SVG at all.
			if ( 'xmlns' === $name || 0 === strpos( $name, 'xmlns:' ) ) {
				continue;
			}

			if ( ! in_array( $name, self::ALLOWED_ATTRIBUTES, true ) ) {
				$doomed[] = $attribute->nodeName;
				continue;
			}

			if ( 'href' === $name || 'xlink:href' === $name ) {
				if ( ! self::href_is_safe( $value ) ) {
					$doomed[] = $attribute->nodeName;
				}
				continue;
			}

			if ( 'style' === $name ) {
				$cleaned = self::clean_css( $value );
				if ( '' === trim( $cleaned ) ) {
					$doomed[] = $attribute->nodeName;
				} elseif ( $cleaned !== $value ) {
					$element->setAttribute( $attribute->nodeName, $cleaned );
				}
				continue;
			}

			if ( self::has_remote_reference( $value ) || self::has_script_scheme( $value ) ) {
				$doomed[] = $attribute->nodeName;
			}
		}

		foreach ( $doomed as $name ) {
			$element->removeAttribute( $name );
		}
	}

	/**
	 * A reference may point INSIDE this document, or carry a raster inline.
	 * Anything else — another host, another file, a scheme — is refused.
	 */
	private static function href_is_safe( string $value ): bool {
		$value = trim( $value );
		if ( '' === $value ) {
			return false;
		}
		if ( 0 === strpos( $value, '#' ) ) {
			return true;
		}
		foreach ( self::ALLOWED_DATA_PREFIXES as $prefix ) {
			if ( 0 === stripos( $value, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Strips what CSS can do beyond painting: pulling in another file, or
	 * (on older engines) evaluating an expression.
	 */
	private static function clean_css( string $css ): string {
		$css = (string) preg_replace( '~@import\b[^;]*;?~i', '', $css );
		$css = (string) preg_replace( '~url\s*\([^)]*\)~i', '', $css );
		$css = (string) preg_replace( '~expression\s*\(~i', '', $css );
		$css = (string) preg_replace( '~(javascript|vbscript|data)\s*:~i', '', $css );
		// A "</style>" smuggled inside would end the block early once parsed.
		return str_replace( array( '<', '>' ), '', $css );
	}

	/** Anything that would make a viewer's browser call another host. */
	private static function has_remote_reference( string $value ): bool {
		return 1 === preg_match( '~(?:^|[\s(\'"])(?:(?:https?|ftp|file):)?//~i', $value );
	}

	private static function has_script_scheme( string $value ): bool {
		return 1 === preg_match( '~(?:javascript|vbscript|livescript|mocha)\s*:~i', $value );
	}
}
