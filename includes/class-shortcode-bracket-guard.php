<?php
/**
 * Keeps shortcodes in post titles, author names and term names from running inside
 * Ultimate Post Kit widgets.
 *
 * Ultimate Post Kit and Ultimate Post Kit Pro ship this file byte for byte. Whichever
 * plugin loads first defines the class, so a site that has updated only one of them is
 * still covered. Keep both copies identical.
 *
 * @package UltimatePostKit
 */

namespace UltimatePostKit\Includes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( __NAMESPACE__ . '\Shortcode_Bracket_Guard' ) ) {

	/**
	 * Neutralises [ and ] in post titles, author display names and term names while one
	 * of the plugin's widgets renders.
	 *
	 * Elementor output is part of the_content, and core runs do_shortcode() over it
	 * afterwards, including inside quoted attribute values. The widgets print these
	 * values in hundreds of places (titles, image alt text, aria labels, author lines,
	 * term badges, the tag cloud, the news ticker), so a title, display name or tag name
	 * such as [gallery ids=5] would run for every visitor of the page. Contributors write
	 * titles and create tags (the Tag Cloud lists a new tag before its post is reviewed),
	 * and users can change their display name after their post has been published.
	 *
	 * The values are filtered only between Elementor's before_render and after_render of
	 * one of these widgets: the rest of the page, the editor and the admin keep the raw
	 * values. The entities display as the same characters, and esc_html() and esc_attr()
	 * leave them as they are.
	 *
	 * wp_kses_post() does not: it decodes character references inside attribute values.
	 * A title placed in an alt="" that the widget then passes through kses, or a title or
	 * biography with an allowed attribute such as <abbr title="[...]">, would get its
	 * literal brackets back. So the widget's finished markup also has the brackets inside
	 * attribute values neutralised, after any kses. Text between tags is left alone, so a
	 * shortcode an editor typed into a widget's own text still runs.
	 */
	final class Shortcode_Bracket_Guard {

		/**
		 * Whether the hooks are in place.
		 *
		 * @var bool
		 */
		private static $initialized = false;

		/**
		 * One entry per widget currently rendering: whether it is guarded.
		 *
		 * @var bool[]
		 */
		private static $stack = [];

		/**
		 * How many guarded widgets are currently rendering.
		 *
		 * @var int
		 */
		private static $active = 0;

		/**
		 * Hooks the guard once, whichever plugin calls it first.
		 */
		public static function init() {
			if ( self::$initialized ) {
				return;
			}
			self::$initialized = true;

			add_action( 'elementor/frontend/widget/before_render', [ __CLASS__, 'start' ] );
			add_action( 'elementor/frontend/widget/after_render', [ __CLASS__, 'stop' ] );
			add_filter( 'elementor/widget/render_content', [ __CLASS__, 'escape_attributes' ], PHP_INT_MAX, 2 );
		}

		/**
		 * Whether an element is one of the plugin's widgets (Free and Pro both use upk-).
		 *
		 * @param mixed $element Element being rendered.
		 * @return bool
		 */
		private static function is_guarded( $element ) {
			$guarded = is_object( $element )
				&& method_exists( $element, 'get_name' )
				&& 0 === strpos( (string) $element->get_name(), 'upk-' );

			/**
			 * Filters whether post titles, author names and term names have their
			 * shortcode brackets neutralised while a widget renders.
			 *
			 * @param bool  $guarded Whether the widget is guarded.
			 * @param mixed $element The Elementor element.
			 */
			return (bool) apply_filters( 'ultimate_post_kit/shortcode_bracket_guard', $guarded, $element );
		}

		/**
		 * Starts guarding before one of the plugin's widgets renders.
		 *
		 * @param mixed $element Element about to render.
		 */
		public static function start( $element ) {
			$guarded       = self::is_guarded( $element );
			self::$stack[] = $guarded;

			if ( $guarded && 1 === ++self::$active ) {
				add_filter( 'the_title', [ __CLASS__, 'escape' ], PHP_INT_MAX );
				add_filter( 'the_author', [ __CLASS__, 'escape' ], PHP_INT_MAX );
				add_filter( 'get_the_author_display_name', [ __CLASS__, 'escape' ], PHP_INT_MAX );
				add_filter( 'get_term', [ __CLASS__, 'escape_term' ], PHP_INT_MAX );
			}
		}

		/**
		 * Stops guarding once the outermost guarded widget has rendered.
		 *
		 * @param mixed $element Element that has rendered.
		 */
		public static function stop( $element ) {
			if ( ! self::$stack ) {
				return;
			}

			if ( array_pop( self::$stack ) && 0 === --self::$active ) {
				remove_filter( 'the_title', [ __CLASS__, 'escape' ], PHP_INT_MAX );
				remove_filter( 'the_author', [ __CLASS__, 'escape' ], PHP_INT_MAX );
				remove_filter( 'get_the_author_display_name', [ __CLASS__, 'escape' ], PHP_INT_MAX );
				remove_filter( 'get_term', [ __CLASS__, 'escape_term' ], PHP_INT_MAX );
			}
		}

		/**
		 * Turns [ and ] into hexadecimal entities. do_shortcode() turns &#91; and
		 * &#93; back into brackets, see ultimate_post_kit_escape_shortcode_brackets().
		 *
		 * @param mixed $text Title or name.
		 * @return mixed
		 */
		public static function escape( $text ) {
			return is_string( $text ) ? str_replace( [ '[', ']' ], [ '&#x5B;', '&#x5D;' ], self::escape_references( $text ) ) : $text;
		}

		/**
		 * Rewrites references to [ and ], decimal or hexadecimal, zero-padded, in either
		 * case or without the semicolon (kses adds it), as the hexadecimal ones used
		 * here. Literal brackets stay.
		 *
		 * @param string $text Text or markup.
		 * @return string
		 */
		private static function escape_references( $text ) {
			return (string) preg_replace( [ '/&#(?:0*+91(?![0-9])|[xX]0*+5[bB](?![0-9a-fA-F]));?/', '/&#(?:0*+93(?![0-9])|[xX]0*+5[dD](?![0-9a-fA-F]));?/' ], [ '&#x5B;', '&#x5D;' ], $text );
		}

		/**
		 * Neutralises [ and ] inside the attribute values of a guarded widget's markup,
		 * and decimal references to them anywhere in it: those display as brackets, but
		 * do_shortcode() would turn them into real ones.
		 *
		 * Browsers decode the entities, so scripts reading the attributes (JSON settings
		 * included) see the same values. URL attributes get %5B and %5D instead.
		 * set_attribute() escapes the value it is given, so entities written into it would
		 * be double encoded: the brackets are marked with private-use characters, and the
		 * marks become entities in the finished markup.
		 *
		 * @param mixed $content Widget markup.
		 * @param mixed $widget  The widget.
		 * @return mixed
		 */
		public static function escape_attributes( $content, $widget = null ) {
			if ( ! is_string( $content ) || ! self::is_guarded( $widget ) ) {
				return $content;
			}

			$content = self::escape_references( $content );

			if ( false === strpbrk( $content, '[]' ) || ! class_exists( '\WP_HTML_Tag_Processor' ) ) {
				return $content;
			}

			$marks   = [ '[' => "\u{E000}", ']' => "\u{E001}" ];
			$tags    = new \WP_HTML_Tag_Processor( $content );
			$changed = false;

			while ( $tags->next_tag() ) {
				foreach ( (array) $tags->get_attribute_names_with_prefix( '' ) as $name ) {
					$value = $tags->get_attribute( $name );

					if ( ! is_string( $value ) || false === strpbrk( $value, '[]' ) ) {
						continue;
					}

					$is_url = in_array( $name, wp_kses_uri_attributes(), true );
					$tags->set_attribute( $name, strtr( $value, $is_url ? [ '[' => '%5B', ']' => '%5D' ] : $marks ) );
					$changed = true;
				}
			}

			if ( ! $changed ) {
				return $content;
			}

			return strtr( $tags->get_updated_html(), [ "\u{E000}" => '&#x5B;', "\u{E001}" => '&#x5D;' ] );
		}

		/**
		 * Returns a copy of the term with [ and ] in its name turned into entities.
		 *
		 * The copy keeps an object the caller passed to get_term() untouched.
		 *
		 * @param mixed $term Term from get_term(), which get_terms() and get_the_terms() use.
		 * @return mixed
		 */
		public static function escape_term( $term ) {
			if ( $term instanceof \WP_Term && is_string( $term->name ) ) {
				$name = self::escape( $term->name );

				if ( $name !== $term->name ) {
					$term       = clone $term;
					$term->name = $name;
				}
			}

			return $term;
		}
	}
}
