<?php
/**
 * Front-end language switcher.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Infrastructure\Options;
use WakaLang\Language\Flag;
use WakaLang\Language\FlagImage;
use WakaLang\Language\Language;
use WakaLang\Language\LanguageContext;
use WakaLang\Language\LanguageRepository;
use WakaLang\Language\LanguageTag;
use WakaLang\Language\TextDirection;
use WakaLang\Routing\FallbackResolver;
use WakaLang\Routing\UrlResolver;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the `[wakalang_switcher]` shortcode and the wakalang_language_switcher()
 * template function. Each enabled language links to its translation of the
 * current page; when no translation exists the configured fallback decides
 * whether to hide the language or link to a substitute (the URL prefix remains
 * the source of truth for the current language). Link hrefs are always the
 * clean translation URLs — identical to the hreflang alternates (Issue #633);
 * when the preferred-language cookie is enabled, a small front-end script
 * persists it on click instead of a query-parameter redirect hop.
 */
class LanguageSwitcher {
	const STYLE_HANDLE = 'wakalang-switcher';

	/**
	 * Front-end script persisting the preferred-language cookie on click.
	 *
	 * The switcher hrefs are the clean translation URLs (identical to the
	 * hreflang alternates, Issue #633); this script carries the cookie write
	 * instead of a `?wakalang_switch_language=` redirect hop.
	 */
	const COOKIE_SCRIPT_HANDLE = 'wakalang-switcher-cookie';

	/**
	 * Localized JS config object for {@see self::COOKIE_SCRIPT_HANDLE}.
	 */
	const COOKIE_CONFIG_NAME = 'wakalangSwitcherCookie';

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $repository;

	/**
	 * Current-language context (the single source of truth for the active language).
	 *
	 * @var LanguageContext
	 */
	private $context;

	/**
	 * Request-context URL resolver.
	 *
	 * @var UrlResolver
	 */
	private $resolver;

	/**
	 * Missing-translation fallback policy.
	 *
	 * @var FallbackResolver
	 */
	private $fallback;

	/**
	 * Redirect controller supplying the cookie-persistence script config.
	 *
	 * @var RedirectController|null
	 */
	private $redirects;

	/**
	 * Options gateway (for the global show/hide toggle). Optional for callers
	 * that don't need the gate (the toggle then defaults to "show").
	 *
	 * @var Options|null
	 */
	private $options;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository $repository Language registry.
	 * @param LanguageContext    $context    Current-language context.
	 * @param UrlResolver        $resolver   Request-context URL resolver.
	 * @param FallbackResolver   $fallback   Missing-translation fallback policy.
	 * @param RedirectController $redirects  Redirect controller.
	 * @param Options            $options    Options gateway for the global toggle.
	 */
	public function __construct( LanguageRepository $repository, LanguageContext $context, UrlResolver $resolver, FallbackResolver $fallback, ?RedirectController $redirects = null, ?Options $options = null ) {
		$this->repository = $repository;
		$this->context    = $context;
		$this->resolver   = $resolver;
		$this->fallback   = $fallback;
		$this->redirects  = $redirects;
		$this->options    = $options;
	}

	/**
	 * Allowed HTML for echoing the switcher (used by the template function).
	 *
	 * @return array<string,array<string,bool>>
	 */
	public static function allowed_html() {
		return array(
			'nav'     => array(
				'class'               => true,
				'aria-label'          => true,
				'data-wp-interactive' => true,
				'data-wp-on--click'   => true,
			),
			'ul'      => array(),
			'li'      => array( 'class' => true ),
			'a'       => array(
				'href'                   => true,
				'hreflang'               => true,
				'lang'                   => true,
				'dir'                    => true,
				'aria-current'           => true,
				'aria-label'             => true,
				'title'                  => true,
				'data-wakalang-language' => true,
			),
			'details' => array(
				'class'                      => true,
				'data-wp-context'            => true,
				'data-wp-bind--open'         => true,
				'data-wp-on--toggle'         => true,
				'data-wp-on-document--click' => true,
				'data-wp-on-window--keydown' => true,
			),
			'summary' => array(
				'class'      => true,
				'aria-label' => true,
				'lang'       => true,
				'dir'        => true,
			),
			'span'    => array(
				'aria-current' => true,
				'aria-hidden'  => true,
				'lang'         => true,
				'dir'          => true,
				'class'        => true,
			),
			'img'     => array(
				'class'    => true,
				'src'      => true,
				'alt'      => true,
				'width'    => true,
				'height'   => true,
				'decoding' => true,
			),
		);
	}

	/**
	 * Register the shortcode.
	 *
	 * @return void
	 */
	public function register() {
		add_shortcode( 'wakalang_switcher', array( $this, 'shortcode' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_styles' ) );

		if ( ! $this->options ) {
			return;
		}

		$location = $this->options->switcher_location();

		if ( 'header' === $location ) {
			add_action( 'wp_body_open', array( $this, 'render_header' ) );
		}

		if ( 'footer' === $location ) {
			add_action( 'wp_footer', array( $this, 'render_footer' ) );
		}

		if ( 'post_start' === $location || 'post_end' === $location ) {
			add_filter( 'the_content', array( $this, 'render_content' ), 99 );
		}
	}

	/**
	 * Echo the switcher from the theme header area.
	 *
	 * @return void
	 */
	public function render_header() {
		$this->output_automatic_switcher( 'wakalang-switcher--header' );
	}

	/**
	 * Echo the switcher from the theme footer area.
	 *
	 * @return void
	 */
	public function render_footer() {
		$this->output_automatic_switcher( 'wakalang-switcher--footer' );
	}

	/**
	 * Enqueue the frontend stylesheet used by all switcher placements, plus
	 * the cookie-persistence script when the preferred-language cookie is on
	 * (Issue #633: switcher hrefs stay clean, the script writes the cookie).
	 *
	 * @return void
	 */
	public function enqueue_styles() {
		if ( is_admin() ) {
			return;
		}

		wp_register_style(
			self::STYLE_HANDLE,
			plugins_url( 'assets/frontend/language-switcher.css', WAKALANG_PLUGIN_FILE ),
			array(),
			defined( 'WAKALANG_VERSION' ) ? WAKALANG_VERSION : false
		);
		wp_enqueue_style( self::STYLE_HANDLE );

		$data = $this->redirects && $this->options && ! empty( $this->options->get_settings()['store_preferred_language_cookie'] )
			? $this->redirects->switch_script_data() : array();
		if ( LanguageInteractivity::available() ) {
			if ( $data || ( $this->options && $this->options->show_switcher() ) ) {
				LanguageInteractivity::configure( 'switcher', $data, $this->options && $this->options->show_switcher() );
			}
			return;
		}
		if ( ! $data ) {
			return;
		}
		LanguageInteractivity::enqueue_helper();

		wp_register_script(
			self::COOKIE_SCRIPT_HANDLE,
			plugins_url( 'assets/frontend/language-switcher.js', WAKALANG_PLUGIN_FILE ),
			array( LanguageInteractivity::HELPER_HANDLE ),
			defined( 'WAKALANG_VERSION' ) ? WAKALANG_VERSION : false,
			true
		);
		wp_localize_script( self::COOKIE_SCRIPT_HANDLE, self::COOKIE_CONFIG_NAME, $data );
		wp_enqueue_script( self::COOKIE_SCRIPT_HANDLE );
	}

	/**
	 * Inject the switcher around singular post content.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public function render_content( $content ) {
		if ( ! $this->options || ! is_singular() ) {
			return $content;
		}

		$location = $this->options->switcher_location();
		if ( 'post_start' !== $location && 'post_end' !== $location ) {
			return $content;
		}

		$switcher = wp_kses(
			$this->render(
				array(
					'class' => 'post_start' === $location ? 'wakalang-switcher--post-start' : 'wakalang-switcher--post-end',
				)
			),
			self::allowed_html()
		);

		if ( '' === $switcher ) {
			return $content;
		}

		return 'post_start' === $location ? $switcher . $content : $content . $switcher;
	}

	/**
	 * Shortcode handler.
	 *
	 * @param array<string,mixed>|string $atts Shortcode attributes.
	 * @return string
	 */
	public function shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'show'         => 'native',
				'flags'        => null,
				'hide_current' => '0',
				'style'        => null,
				'class'        => '',
			),
			is_array( $atts ) ? $atts : array(),
			'wakalang_switcher'
		);

		return wp_kses( $this->render( $atts ), self::allowed_html() );
	}

	/**
	 * Build the switcher items for the current request.
	 *
	 * @param array<string,mixed> $args Render args.
	 * @return array<int,array<string,mixed>>
	 */
	public function items( array $args = array() ) {
		return $this->items_for( $this->normalize_args( $args ) );
	}

	/**
	 * Build items for the current request from already-normalised args.
	 *
	 * @param array<string,mixed> $args Normalised render args.
	 * @return array<int,array<string,mixed>>
	 */
	private function items_for( array $args ) {
		return $this->build_items( $this->resolver->current_url(), $this->context->get_current_language(), $args );
	}

	/**
	 * Build switcher items from an explicit current URL + language (testable seam).
	 *
	 * @param string              $current_url  Absolute current URL.
	 * @param string              $current_lang Current language code.
	 * @param array<string,mixed> $args         Normalised render args.
	 * @return array<int,array<string,mixed>>
	 */
	public function build_items( $current_url, $current_lang, array $args ) {
		$show         = isset( $args['show'] ) ? $args['show'] : 'native';
		$hide_current = ! empty( $args['hide_current'] );
		// Resolve flags only when a flag mode is active; the default text-only
		// mode never renders them, so skip the per-language locale parsing.
		$want_flag = isset( $args['flags'] ) && 'name' !== $args['flags'];

		$items = array();

		foreach ( $this->repository->enabled() as $language ) {
			$code       = $language->code();
			$is_current = ( $code === $current_lang );

			if ( $hide_current && $is_current ) {
				continue;
			}

			$url = $this->resolver->resolve_for_language( $current_url, $code );

			// No real translation for this language. The current language always
			// keeps the URL the visitor is on; other languages defer to the
			// configured fallback (hide / language home / default-language).
			if ( '' === $url ) {
				$url = $is_current ? $current_url : $this->fallback->resolve( $current_url, $code );
			}

			if ( '' === $url ) {
				continue;
			}

			$items[] = array_merge(
				array(
					'code'       => $code,
					'label'      => $language->display_name( $show ),
					'url'        => $url,
					'is_current' => $is_current,
					'dir'        => TextDirection::resolve( $language ),
				),
				$this->flag_fields( $language, $want_flag )
			);
		}

		/**
		 * Filter the language switcher items before HTML is built.
		 *
		 * Each item is `{ code, label, flag, flag_url, url, is_current, dir }`
		 * (`flag_url`: the bundled SVG flag when the flag style setting is
		 * `image`, else ''). Return a
		 * new array to add, remove, or reorder items. Entries missing `code`
		 * or `url` are dropped. HTML-level replacement remains
		 * `wakalang_language_switcher_html` (provisional).
		 *
		 * @since 0.6.24
		 *
		 * @param array<int,array<string,mixed>> $items         Resolved items.
		 * @param array<string,mixed>            $args          Normalised render args.
		 * @param string                         $current_lang  Current language code.
		 */
		$items = apply_filters( 'wakalang_language_switcher_items', $items, $args, $current_lang );

		return self::sanitize_items( $items );
	}

	/**
	 * Drop malformed switcher items after the public items filter.
	 *
	 * @param mixed $items Filtered items.
	 * @return array<int,array<string,mixed>>
	 */
	private static function sanitize_items( $items ) {
		if ( ! is_array( $items ) ) {
			return array();
		}

		$clean = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}

			$code = isset( $item['code'] ) ? sanitize_key( (string) $item['code'] ) : '';
			$url  = isset( $item['url'] ) ? esc_url_raw( (string) $item['url'] ) : '';
			if ( '' === $code || '' === $url ) {
				continue;
			}

			$clean[] = array(
				'code'       => $code,
				'label'      => isset( $item['label'] ) ? (string) $item['label'] : $code,
				'flag'       => isset( $item['flag'] ) ? (string) $item['flag'] : '',
				'flag_url'   => isset( $item['flag_url'] ) && preg_match( '#^(https?:)?//#i', (string) $item['flag_url'] ) ? esc_url_raw( (string) $item['flag_url'] ) : '',
				'url'        => $url,
				'is_current' => ! empty( $item['is_current'] ),
				'dir'        => ( isset( $item['dir'] ) && 'rtl' === $item['dir'] ) ? 'rtl' : 'ltr',
			);
		}

		return $clean;
	}

	/**
	 * Render the switcher HTML.
	 *
	 * @param array<string,mixed> $args Render args (show, hide_current, class).
	 * @return string
	 */
	public function render( array $args = array() ) {
		// Global on/off (Issue #83): a single chokepoint covering every output
		// path (shortcode, block render_callback, template functions). When no
		// Options gateway is wired the switcher defaults to visible.
		if ( $this->options && ! $this->options->show_switcher() ) {
			return '';
		}

		$args  = $this->normalize_args( $args );
		$items = $this->items_for( $args );

		if ( empty( $items ) ) {
			return (string) apply_filters( 'wakalang_language_switcher_html', '', $items, $args );
		}

		$flags         = $args['flags'];
		$style         = $args['style'];
		$style_class   = 'list' === $style ? '' : ' wakalang-switcher--' . $style;
		$wrapper_class = trim( 'wakalang-switcher' . $style_class . ' ' . $args['class'] );
		$html          = 'dropdown' === $style
			? $this->render_dropdown( $items, $args, $wrapper_class )
			: $this->render_list( $items, $flags, $wrapper_class );

		/**
		 * Filter the rendered language switcher HTML. (Provisional — the
		 * signature may change before 1.0.)
		 *
		 * @since 0.1.0
		 *
		 * @param string                          $html  Switcher HTML.
		 * @param array<int,array<string,mixed>>  $items Resolved items.
		 * @param array<string,mixed>             $args  Render args.
		 */
		return (string) apply_filters( 'wakalang_language_switcher_html', $html, $items, $args );
	}

	/**
	 * Render the legacy inline-list switcher structure.
	 *
	 * @param array<int,array<string,mixed>> $items         Resolved items.
	 * @param string                         $flags         Flag display mode.
	 * @param string                         $wrapper_class Sanitised wrapper classes.
	 * @return string
	 */
	private function render_list( array $items, $flags, $wrapper_class ) {
		$html = '<nav class="' . esc_attr( $wrapper_class ) . '" aria-label="' . esc_attr__( 'Language', 'wakalang' ) . '"' . LanguageInteractivity::navigation_attributes() . '><ul>';

		foreach ( $items as $item ) {
			$item_class = 'wakalang-switcher__item' . ( $item['is_current'] ? ' is-current' : '' );
			$inner      = $this->item_content( $item, $flags );

			$html .= '<li class="' . esc_attr( $item_class ) . '">';

			if ( $item['is_current'] ) {
				$html .= '<span aria-current="true" lang="' . esc_attr( LanguageTag::canonical( $item['code'] ) ) . '"' . $this->dir_attr( $item ) . '>' . $inner . '</span>';
			} else {
				// Flag-only links carry the language name for assistive tech.
				$label_attr = ( 'flag' === $flags && ( '' !== $item['flag'] || '' !== $item['flag_url'] ) )
					? ' aria-label="' . esc_attr( $item['label'] ) . '" title="' . esc_attr( $item['label'] ) . '"'
					: '';

				// hreflang/lang are display-facing (BCP 47 casing via
				// LanguageTag); data-wakalang-language stays the raw stored
				// code, which the click-handler script matches verbatim.
				$html .= '<a href="' . esc_url( $item['url'] ) . '" hreflang="' . esc_attr( LanguageTag::canonical( $item['code'] ) ) . '" lang="' . esc_attr( LanguageTag::canonical( $item['code'] ) ) . '"' . $this->dir_attr( $item ) . ' data-wakalang-language="' . esc_attr( $item['code'] ) . '"' . $label_attr . '>' . $inner . '</a>';
			}

			$html .= '</li>';
		}

		$html .= '</ul></nav>';

		return $html;
	}

	/**
	 * Render a native details/summary dropdown switcher.
	 *
	 * @param array<int,array<string,mixed>> $items         Resolved items.
	 * @param array<string,mixed>            $args          Normalised render args.
	 * @param string                         $wrapper_class Sanitised wrapper classes.
	 * @return string
	 */
	private function render_dropdown( array $items, array $args, $wrapper_class ) {
		$flags   = $args['flags'];
		$current = $this->current_item( $items );
		if ( ! $current ) {
			$current = $this->current_item_for_summary( $args );
		}

		if ( ! $current ) {
			$current = $items[0];
		}

		$html  = '<nav class="' . esc_attr( $wrapper_class ) . '" aria-label="' . esc_attr__( 'Language', 'wakalang' ) . '"' . LanguageInteractivity::navigation_attributes() . '>';
		$html .= '<details class="wakalang-switcher__dropdown"' . LanguageInteractivity::dropdown_attributes() . '>';
		/* translators: %s: current language label. */
		$html .= '<summary class="wakalang-switcher__summary" lang="' . esc_attr( LanguageTag::canonical( $current['code'] ) ) . '"' . $this->dir_attr( $current ) . ' aria-label="' . esc_attr( sprintf( __( 'Current language: %s', 'wakalang' ), $current['label'] ) ) . '">' . $this->item_content( $current, $flags ) . '</summary><ul>';

		foreach ( $items as $item ) {
			$item_class = 'wakalang-switcher__item' . ( $item['is_current'] ? ' is-current' : '' );
			$inner      = $this->item_content( $item, $flags );
			$aria       = $item['is_current'] ? ' aria-current="true"' : '';
			$label_attr = ( 'flag' === $flags && ( '' !== $item['flag'] || '' !== $item['flag_url'] ) )
				? ' aria-label="' . esc_attr( $item['label'] ) . '" title="' . esc_attr( $item['label'] ) . '"'
				: '';

			$html .= '<li class="' . esc_attr( $item_class ) . '"><a href="' . esc_url( $item['url'] ) . '" hreflang="' . esc_attr( LanguageTag::canonical( $item['code'] ) ) . '" lang="' . esc_attr( LanguageTag::canonical( $item['code'] ) ) . '"' . $this->dir_attr( $item ) . ' data-wakalang-language="' . esc_attr( $item['code'] ) . '"' . $aria . $label_attr . '>' . $inner . '</a></li>';
		}

		$html .= '</ul></details></nav>';

		return $html;
	}

	/**
	 * Find the current-language item in a resolved switcher item list.
	 *
	 * @param array<int,array<string,mixed>> $items Resolved items.
	 * @return array<string,mixed>|null
	 */
	private function current_item( array $items ) {
		foreach ( $items as $item ) {
			if ( ! empty( $item['is_current'] ) ) {
				return $item;
			}
		}

		return null;
	}

	/**
	 * Build the current-language summary item when hide_current removed it.
	 *
	 * @param array<string,mixed> $args Normalised render args.
	 * @return array<string,mixed>|null
	 */
	private function current_item_for_summary( array $args ) {
		$current_lang = $this->context->get_current_language();
		foreach ( $this->repository->enabled() as $language ) {
			if ( $language->code() !== $current_lang ) {
				continue;
			}

			return array_merge(
				array(
					'code'       => $language->code(),
					'label'      => $language->display_name( $args['show'] ),
					'url'        => $this->resolver->current_url(),
					'is_current' => true,
					'dir'        => TextDirection::resolve( $language ),
				),
				$this->flag_fields( $language, 'name' !== $args['flags'] )
			);
		}

		return null;
	}

	/**
	 * The `flag` (emoji) and `flag_url` (bundled SVG) of a switcher item.
	 *
	 * The English flag choice (`switcher_flag_english`) applies to both. The
	 * image URL is resolved only with the `image` flag style
	 * (`switcher_flag_style`); a country without a bundled image keeps the
	 * emoji. Both are '' when flags are off.
	 *
	 * @param Language $language  Language value object.
	 * @param bool     $want_flag Whether the display mode shows flags.
	 * @return array{flag:string,flag_url:string}
	 */
	private function flag_fields( Language $language, $want_flag ) {
		if ( ! $want_flag ) {
			return array(
				'flag'     => '',
				'flag_url' => '',
			);
		}

		$english = $this->options ? $this->options->switcher_flag_english() : 'locale';
		$country = Flag::country_for_language( $language, $english );
		$image   = $this->options && 'image' === $this->options->switcher_flag_style();

		return array(
			'flag'     => Flag::emoji( $country ),
			'flag_url' => $image ? FlagImage::url( $country ) : '',
		);
	}

	/**
	 * A leading-space `dir="rtl"` attribute for an RTL item, or '' otherwise
	 * (Issue #707). Only RTL is ever rendered — an explicit `dir="ltr"` on
	 * every item would be redundant noise given the page's own `<html dir>`.
	 *
	 * @param array<string,mixed> $item Resolved item (carries 'dir').
	 * @return string
	 */
	private function dir_attr( array $item ) {
		return 'rtl' === $item['dir'] ? ' dir="rtl"' : '';
	}

	/**
	 * Build the inner markup of a switcher item (flag and/or text label).
	 *
	 * `name` (default) renders the text label only — the pre-flags behaviour.
	 * `flag` renders the flag emoji with the name kept for screen readers (and
	 * as a no-emoji visual fallback). `flag_and_name` shows both. When the flag
	 * is unresolvable the item degrades to the text label regardless of mode.
	 * An item with a `flag_url` (image flag style) draws the bundled SVG in
	 * place of the emoji, as a decorative image (`alt=""`).
	 *
	 * @param array<string,mixed> $item  Resolved item (code, label, flag, ...).
	 * @param string              $flags Flag display mode.
	 * @return string Escaped HTML.
	 */
	private function item_content( array $item, $flags ) {
		$label = esc_html( $item['label'] );

		$flag_url = isset( $item['flag_url'] ) ? (string) $item['flag_url'] : '';

		if ( 'name' === $flags || ( '' === $item['flag'] && '' === $flag_url ) ) {
			return $label;
		}

		$flag = '' !== $flag_url
			? '<img class="wakalang-switcher__flag wakalang-switcher__flag--image" src="' . esc_url( $flag_url ) . '" alt="" width="24" height="18" decoding="async">'
			: '<span class="wakalang-switcher__flag" aria-hidden="true">' . esc_html( $item['flag'] ) . '</span>';

		if ( 'flag' === $flags ) {
			return $flag . '<span class="screen-reader-text">' . $label . '</span>';
		}

		return $flag . '<span class="wakalang-switcher__label">' . $label . '</span>';
	}

	/**
	 * Output an automatically placed switcher.
	 *
	 * @param string $placement_class Placement-specific CSS class.
	 * @return void
	 */
	private function output_automatic_switcher( $placement_class ) {
		echo wp_kses(
			$this->render(
				array(
					'class' => $placement_class,
				)
			),
			self::allowed_html()
		);
	}

	/**
	 * Normalise render args.
	 *
	 * @param array<string,mixed> $args Raw args.
	 * @return array<string,mixed>
	 */
	private function normalize_args( array $args ) {
		$args = array_merge(
			array(
				'show'         => 'native',
				'flags'        => null,
				'hide_current' => false,
				'style'        => null,
				'class'        => '',
				'echo'         => true,
			),
			$args
		);

		$args['show']         = in_array( $args['show'], array( 'native', 'name', 'code' ), true ) ? $args['show'] : 'native';
		$args['hide_current'] = in_array( $args['hide_current'], array( true, 1, '1', 'true', 'yes' ), true );
		$flags                = null !== $args['flags'] && '' !== $args['flags']
			? sanitize_key( (string) $args['flags'] )
			: ( $this->options ? $this->options->switcher_display_mode() : 'name' );
		$args['flags']        = in_array( $flags, array( 'name', 'flag', 'flag_and_name' ), true ) ? $flags : 'name';
		$style                = null !== $args['style'] && '' !== $args['style']
			? sanitize_key( (string) $args['style'] )
			: ( $this->options ? $this->options->switcher_style() : 'list' );
		$args['style']        = in_array( $style, array( 'list', 'inline', 'dropdown' ), true ) ? $style : 'list';

		$classes       = preg_split( '/\s+/', (string) $args['class'], -1, PREG_SPLIT_NO_EMPTY );
		$args['class'] = implode( ' ', array_map( 'sanitize_html_class', $classes ? $classes : array() ) );

		return $args;
	}
}
