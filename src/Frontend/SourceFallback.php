<?php
/**
 * Explicit public-source rendering for an untranslated singular URL.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Infrastructure\Options;
use WakaLang\Language\LanguageRepository;
use WakaLang\Routing\RequestUri;
use WakaLang\Routing\UrlBuilder;
use WakaLang\Routing\UrlPrefixParser;
use WakaLang\Translation\PostLanguageScope;
use WakaLang\Translation\TranslationRepository;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * A narrow exception to SingularLanguageGuard; never searches arbitrary slugs.
 * See docs/SOURCE_FALLBACK.md for the request and SEO ownership contracts.
 */
class SourceFallback {

	use FrontRequestGuard;

	const QUERY_VAR = '_wakalang_source_fallback';

	/**
	 * Modes that accept the exact virtual source path (Issue #712 / W15).
	 *
	 * @var string[]
	 */
	const MODES = array( 'show_source', 'redirect_source' );

	/**
	 * Core public query vars, kept when the global `$wp` is not available yet.
	 * The live `$wp->public_query_vars` (after the `query_vars` filter) is
	 * merged in at request time (Issue W21).
	 *
	 * @var string[]
	 */
	const CORE_QUERY_VARS = array( 'm', 'p', 'posts', 'w', 'cat', 'withcomments', 'withoutcomments', 's', 'search', 'exact', 'sentence', 'calendar', 'page', 'paged', 'more', 'tb', 'pb', 'author', 'order', 'orderby', 'year', 'monthnum', 'day', 'hour', 'minute', 'second', 'name', 'category_name', 'tag', 'feed', 'author_name', 'pagename', 'page_id', 'error', 'attachment', 'attachment_id', 'subpost', 'subpost_id', 'preview', 'robots', 'favicon', 'taxonomy', 'term', 'cpage', 'post_type', 'embed' );

	/**
	 * Request keys core reads straight from `$_GET` without a query var; they
	 * change what the page renders, so the request stays outside the exception.
	 *
	 * @var string[]
	 */
	const CORE_GET_KEYS = array( 'replytocom', 'unapproved', 'moderation-hash', 'preview_id', 'preview_nonce', 'wp_customize', 'customized' );

	/**
	 * Options.
	 *
	 * @var Options
	 */
	private $options;
	/**
	 * Languages.
	 *
	 * @var LanguageRepository
	 */
	private $languages;
	/**
	 * Parser.
	 *
	 * @var UrlPrefixParser
	 */
	private $parser;
	/**
	 * Builder.
	 *
	 * @var UrlBuilder
	 */
	private $builder;
	/**
	 * Translations.
	 *
	 * @var TranslationRepository
	 */
	private $translations;
	/**
	 * Scope.
	 *
	 * @var PostLanguageScope
	 */
	private $scope;
	/**
	 * Source id.
	 *
	 * @var int
	 */
	private $source_id = 0;
	/**
	 * Source url.
	 *
	 * @var string
	 */
	private $source_url = '';
	/**
	 * Target code.
	 *
	 * @var string
	 */
	private $target_code = '';
	/**
	 * Redirect url.
	 *
	 * @var string
	 */
	private $redirect_url = '';

	/**
	 * Redirect status: 301 to the source; 302 (or 301 when the
	 * `translation_alias_redirect` setting is `permanent`, Issue W17) to a
	 * published translation.
	 *
	 * @var int
	 */
	private $redirect_status = 302;

	/**
	 * A foreign source path that must remain a 404 instead of being guessed.
	 *
	 * @var bool
	 */
	private $rejected = false;

	/**
	 * Notice-only catalogs for locales without an installed core language pack.
	 *
	 * @var array<string,\MO>
	 */
	private $notice_catalogs = array();

	/**
	 * Construct the request policy.
	 *
	 * @param Options               $options Settings.
	 * @param LanguageRepository    $languages Languages.
	 * @param UrlPrefixParser       $parser URL language.
	 * @param UrlBuilder            $builder Prefix builder.
	 * @param TranslationRepository $translations Translation groups.
	 * @param PostLanguageScope     $scope Existing multi-language integrations.
	 */
	public function __construct( Options $options, LanguageRepository $languages, UrlPrefixParser $parser, UrlBuilder $builder, TranslationRepository $translations, PostLanguageScope $scope ) {
		$this->options      = $options;
		$this->languages    = $languages;
		$this->parser       = $parser;
		$this->builder      = $builder;
		$this->translations = $translations;
		$this->scope        = $scope;
	}

	/**
	 * Register before the language guard and core redirect handling.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->is_front_request() ) {
			return;
		}
		add_filter( 'pre_handle_404', array( $this, 'maybe_render' ), 9, 2 );
		add_action( 'template_redirect', array( $this, 'prepare_response' ), 0 );
		add_filter( 'redirect_canonical', array( $this, 'redirect_canonical' ) );
		add_filter( 'the_content', array( $this, 'content' ), 99 );
		add_filter( 'the_excerpt', array( $this, 'content' ), 99 );
		add_filter( 'wp_robots', array( $this, 'core_robots' ), 99 );
		add_filter( 'wpseo_robots_array', array( $this, 'seo_robots' ), 99 );
		add_filter( 'rank_math/frontend/robots', array( $this, 'seo_robots' ), 99 );
		add_filter( 'wpseo_canonical', array( $this, 'suppress_canonical' ), 99 );
		add_filter( 'rank_math/frontend/canonical', array( $this, 'suppress_canonical' ), 99 );
		add_filter( 'wakalang_canonical_url', array( $this, 'canonical' ), 99, 3 );
		add_action( 'wp_head', array( $this, 'head' ), 9 );
	}

	/**
	 * Accept only the exact virtual permalink of a public default-language post.
	 *
	 * @param mixed $preempt Existing 404 decision.
	 * @param mixed $query Main query.
	 * @return mixed
	 */
	public function maybe_render( $preempt, $query ) {
		$this->rejected        = false;
		$this->source_id       = 0;
		$this->source_url      = '';
		$this->redirect_url    = '';
		$this->redirect_status = 302;
		$this->target_code     = '';
		if ( $query instanceof WP_Query ) {
			$query->set( self::QUERY_VAR, false );
		}
		$settings = $this->options->get_settings();
		$mode     = $settings['missing_translation_mode'];
		if ( $preempt || ! in_array( $mode, self::MODES, true ) || ! $query instanceof WP_Query || ! $query->is_main_query() || ! $query->is_singular( array( 'post', 'page' ) ) || $query->is_front_page() || $query->is_home() || $query->is_preview() || $query->is_feed() || $query->is_embed() ) {
			return $preempt;
		}

		$target  = $this->parser->parse_from_request();
		$default = $this->languages->default_code();
		$post    = $query->get_queried_object();
		if ( null === $target || $target === $default || ! $post instanceof \WP_Post || ! $this->public_source( $post, $default ) || $this->scope->is_served_in( $post->ID, $target ) ) {
			return $preempt;
		}

		$this->rejected = true;
		if ( ! $this->eligible_query( $query ) ) {
			return $preempt;
		}

		$source_url = $this->permalink( $post->ID, $default );
		$virtual    = $this->builder->build( $source_url, $target );
		if ( '' === $source_url || ! $this->same_path( RequestUri::current( '/' ), $virtual ) ) {
			return $preempt;
		}

		$link   = $this->translations->find_for_object( 'post', $post->ID );
		$member = null !== $link ? $this->translations->find_in_group_by_language( $link->group_id(), 'post', $target ) : null;
		if ( null !== $member ) {
			$translated = get_post( $member->object_id() );
			if ( $translated instanceof \WP_Post && 'publish' === $translated->post_status && $translated->post_type === $post->post_type ) {
				$this->redirect_url = $this->permalink( $translated->ID, $target );
				if ( '' === $this->redirect_url || $this->same_path( RequestUri::current( '/' ), $this->redirect_url ) ) {
					return $preempt;
				}
				$this->redirect_status = $this->options->translation_alias_redirect_status();
			}
		}

		if ( 'redirect_source' === $mode && '' === $this->redirect_url ) {
			// W15: permanently send the virtual path to the same default-language page.
			$this->redirect_url    = $source_url;
			$this->redirect_status = 301;
		}
		if ( '' !== $this->redirect_url ) {
			// W21: campaign parameters (utm_*, fbclid, ...) follow the visitor.
			$this->redirect_url = $this->with_request_query( $this->redirect_url );
		}

		$this->source_id   = (int) $post->ID;
		$this->source_url  = $source_url;
		$this->target_code = $target;
		$query->set( self::QUERY_VAR, true );
		status_header( 200 );
		return true;
	}

	/**
	 * Exclude non-HTML, alternate endpoints, pagination and WordPress query vars.
	 *
	 * @param WP_Query $query Main query.
	 * @return bool
	 */
	private function eligible_query( WP_Query $query ) {
		if ( ! $query->is_main_query() || ! $query->is_singular( array( 'post', 'page' ) ) || $query->is_front_page() || $query->is_home() || $query->is_preview() || $query->is_feed() || $query->is_embed() || $query->is_paged() ) {
			return false;
		}
		foreach ( array( 'page', 'paged', 'cpage' ) as $key ) {
			if ( (int) $query->get( $key ) > 1 ) {
				return false;
			}
		}
		return $this->neutral_query( $this->request_query() );
	}

	/**
	 * The raw query string of the current request ('' when absent).
	 *
	 * @return string
	 */
	private function request_query() {
		$query = wp_parse_url( RequestUri::current( '/' ), PHP_URL_QUERY );
		return is_string( $query ) ? $query : '';
	}

	/**
	 * Whether a query string only carries parameters WordPress does not read
	 * (Issue W21). Any public query var, pagination key or core `$_GET` key
	 * keeps the request outside the exception, as before.
	 *
	 * @param string $query Raw query string.
	 * @return bool
	 */
	public function neutral_query( $query ) {
		if ( '' === $query ) {
			return true;
		}
		$args = array();
		parse_str( $query, $args );
		$blocked = self::CORE_QUERY_VARS;
		if ( isset( $GLOBALS['wp'] ) && is_object( $GLOBALS['wp'] ) && isset( $GLOBALS['wp']->public_query_vars ) && is_array( $GLOBALS['wp']->public_query_vars ) ) {
			$blocked = array_merge( $blocked, $GLOBALS['wp']->public_query_vars );
		}
		$blocked = array_merge( $blocked, self::CORE_GET_KEYS );
		foreach ( array_keys( $args ) as $key ) {
			$key = (string) $key;
			if ( in_array( $key, $blocked, true ) || 0 === strpos( $key, 'customize_' ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Append the request's query string to a redirect target unchanged.
	 *
	 * @param string $url Redirect target.
	 * @return string
	 */
	private function with_request_query( $url ) {
		$query = $this->request_query();
		if ( '' === $query ) {
			return $url;
		}
		return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . $query;
	}

	/**
	 * A source never depends on the visitor capability or password cookie.
	 *
	 * @param \WP_Post $post Resolved post.
	 * @param string   $default_code Default language.
	 * @return bool
	 */
	private function public_source( \WP_Post $post, $default_code ) {
		return in_array( $post->post_type, array( 'post', 'page' ), true )
			&& 'publish' === $post->post_status && '' === $post->post_password
			&& $this->scope->language_of( $post->ID ) === $default_code;
	}

	/**
	 * Build the actual object permalink without current-language localization.
	 *
	 * @param int    $id Post id.
	 * @param string $language Language code.
	 * @return string
	 */
	private function permalink( $id, $language ) {
		$url = HomeUrlFilter::without(
			static function () use ( $id ) {
				return LinkFilter::without(
					static function () use ( $id ) {
						return get_permalink( $id );
					}
				);
			}
		);
		return is_string( $url ) && '' !== $url ? $this->builder->build( $url, $language ) : '';
	}

	/**
	 * Compare whole paths, allowing encoded UTF-8 and optional trailing slash.
	 *
	 * @param string $request Request URI.
	 * @param string $expected Virtual permalink.
	 * @return bool
	 */
	public function same_path( $request, $expected ) {
		$a = wp_parse_url( $request, PHP_URL_PATH );
		$b = wp_parse_url( $expected, PHP_URL_PATH );
		if ( ! is_string( $a ) || ! is_string( $b ) || false !== strpos( $a, '//' ) || preg_match( '/%2f|%5c|\\\\/i', $a ) ) {
			return false;
		}
		$a = rawurldecode( $a );
		if ( preg_match( '~(?:^|/)\.\.?(?:/|$)~', $a ) ) {
			return false;
		}
		return rtrim( $a, '/' ) === rtrim( rawurldecode( $b ), '/' );
	}

	/**
	 * Set headers and transfer old aliases to a newly published translation.
	 *
	 * Every 301 (redirect_source to the source, Issue W15, or a permanent
	 * translation alias, Issue W17) is a plain redirect sent before any
	 * virtual-view header, so it never carries noindex or no-cache.
	 *
	 * @return void
	 */
	public function prepare_response() {
		if ( ! $this->active() ) {
			return;
		}
		if ( 301 === $this->redirect_status ) {
			wp_safe_redirect( $this->redirect_url, 301, 'WakaLang' );
			exit;
		}
		nocache_headers();
		header( 'X-Robots-Tag: noindex', true );
		header( 'Link: <' . $this->source_url . '>; rel="canonical"', false );
		if ( '' !== $this->redirect_url ) {
			wp_safe_redirect( $this->redirect_url, 302, 'WakaLang' );
			exit;
		}
		wp_enqueue_style( 'wakalang-source-fallback', plugins_url( 'assets/frontend/source-fallback.css', WAKALANG_PLUGIN_FILE ), array(), WAKALANG_VERSION );
		remove_action( 'wp_head', 'rel_canonical' );
		if ( has_action( 'wpseo_head' ) || has_action( 'rank_math/head' ) ) {
			remove_action( 'wp_head', 'wp_robots', 1 );
		}
	}

	/**
	 * Whether the current main query is the accepted virtual view.
	 *
	 * @return bool
	 */
	private function active() {
		return $this->source_id > 0 && (bool) get_query_var( self::QUERY_VAR );
	}

	/**
	 * Keep the virtual path instead of core redirecting it to the source.
	 *
	 * @param mixed $url Core redirect.
	 * @return mixed
	 */
	public function redirect_canonical( $url ) {
		return $this->active() || $this->rejected ? false : $url;
	}

	/**
	 * Wrap main object content; the notice inherits the URL language.
	 *
	 * @param string $html Rendered source body/excerpt.
	 * @return string
	 */
	public function content( $html ) {
		if ( ! $this->active() || doing_filter( 'get_the_excerpt' ) || ! in_the_loop() || ! is_main_query() || get_the_ID() !== $this->source_id ) {
			return $html;
		}
		$language = $this->languages->get( $this->languages->default_code() );
		$target   = $this->languages->get( $this->target_code );
		if ( null === $language || null === $target ) {
			return $html;
		}
		$messages = $this->notice_messages( $target->locale() );
		$notice   = '<aside class="wakalang-source-notice" lang="' . esc_attr( $this->target_code ) . '" aria-label="' . esc_attr( $messages['label'] ) . '"><p>'
			. esc_html( $messages['message'] ) . ' <a href="' . esc_url( $this->source_url ) . '">'
			. esc_html( $messages['link'] ) . '</a></p></aside>';
		return $notice . '<div class="wakalang-source-content" lang="' . esc_attr( $language->code() ) . '" dir="auto">' . $html . '</div>';
	}

	/**
	 * Translate just the notice, even without an installed core language pack.
	 *
	 * @param string $locale URL language locale.
	 * @return array<string,string>
	 */
	private function notice_messages( $locale ) {
		$switched = '' !== $locale ? switch_to_locale( $locale ) : false;
		try {
			$messages = array(
				'label'   => __( 'Translation in progress', 'wakalang' ),
				'message' => __( 'Translation is in progress. The original text is shown below.', 'wakalang' ),
				'link'    => __( 'Read the original page', 'wakalang' ),
			);
			if ( $switched || get_locale() === $locale || ! preg_match( '/^[a-zA-Z0-9_@-]+$/D', $locale ) ) {
				return $messages;
			}
			// switch_to_locale() requires a core pack. Our bundled plugin catalog
			// is sufficient for these three messages and never changes global l10n.
			if ( ! isset( $this->notice_catalogs[ $locale ] ) ) {
				$catalog = new \MO();
				$paths   = array( WP_LANG_DIR . '/plugins/wakalang-' . $locale . '.mo', dirname( WAKALANG_PLUGIN_FILE ) . '/languages/wakalang-' . $locale . '.mo' );
				foreach ( $paths as $path ) {
					if ( is_readable( $path ) && $catalog->import_from_file( $path ) ) {
						break;
					}
				}
				$this->notice_catalogs[ $locale ] = $catalog;
			}
			$originals = array(
				'label'   => 'Translation in progress',
				'message' => 'Translation is in progress. The original text is shown below.',
				'link'    => 'Read the original page',
			);
			foreach ( $originals as $key => $original ) {
				$messages[ $key ] = $this->notice_catalogs[ $locale ]->translate( $original );
			}
			return $messages;
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * Core robots uses boolean values, unlike SEO plugins string maps.
	 *
	 * @param array<string,bool|string|int> $robots Robots directives.
	 * @return array<string,bool|string|int>
	 */
	public function core_robots( $robots ) {
		if ( $this->active() ) {
			unset( $robots['index'] );
			$robots['noindex'] = true;
		}
		return $robots;
	}

	/**
	 * Both Yoast and Rank Math use an index directive containing noindex.
	 *
	 * @param array<string,bool|string|int> $robots Robots directives.
	 * @return array<string,bool|string|int>
	 */
	public function seo_robots( $robots ) {
		if ( $this->active() ) {
			unset( $robots['noindex'] );
			$robots['index'] = 'noindex';
		}
		return $robots;
	}

	/**
	 * Prevent duplicate SEO-plugin canonicals on this exceptional view.
	 *
	 * @param mixed $url SEO canonical.
	 * @return mixed
	 */
	public function suppress_canonical( $url ) {
		return $this->active() ? false : $url;
	}

	/**
	 * Keep the public canonical seam truthful for this queried object only.
	 *
	 * @param string $url Resolved canonical.
	 * @param int    $id Object id.
	 * @param string $language Requested language.
	 * @return string
	 */
	public function canonical( $url, $id, $language ) {
		return $this->active() && (int) $id === $this->source_id && $language === $this->target_code ? $this->source_url : $url;
	}

	/**
	 * Sole canonical owner for the virtual view.
	 *
	 * @return void
	 */
	public function head() {
		if ( $this->active() ) {
			echo '<link rel="canonical" href="' . esc_url( $this->source_url ) . '" />' . "\n";
		}
	}
}
