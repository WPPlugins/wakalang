<?php
/**
 * Translation URL binding and its editor data.
 *
 * @package WakaLang
 */

namespace WakaLang\Blocks;

use WakaLang\Frontend\LinkFilter;
use WakaLang\Infrastructure\TranslatablePostTypes;
use WakaLang\Language\LanguageRepository;
use WakaLang\Language\LanguageTag;
use WakaLang\Routing\FallbackResolver;
use WakaLang\Routing\UrlBuilder;
use WakaLang\Translation\TranslationResolver;

defined( 'ABSPATH' ) || exit;

/**
 * Connects Button (and, on WordPress 6.9+, Navigation Link / Submenu) URLs to
 * their contextual post's translation (Free, local only).
 */
class TranslationUrlBinding {
	const SOURCE = 'wakalang/translation-url';
	const HANDLE = 'wakalang-translation-url';

	/**
	 * Navigation item blocks whose `url` core binds from WordPress 6.9.
	 */
	const NAVIGATION_BLOCKS = array( 'core/navigation-link', 'core/navigation-submenu' );

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;
	/**
	 * Translation graph.
	 *
	 * @var TranslationResolver
	 */
	private $translations;
	/**
	 * Missing-translation policy.
	 *
	 * @var FallbackResolver
	 */
	private $fallback;
	/**
	 * Language URL builder.
	 *
	 * @var UrlBuilder
	 */
	private $builder;
	/**
	 * Supported content types.
	 *
	 * @var TranslatablePostTypes
	 */
	private $post_types;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository    $languages Language registry.
	 * @param TranslationResolver   $translations Translation graph.
	 * @param FallbackResolver      $fallback Fallback policy.
	 * @param UrlBuilder            $builder URL builder.
	 * @param TranslatablePostTypes $post_types Supported content types.
	 */
	public function __construct( LanguageRepository $languages, TranslationResolver $translations, FallbackResolver $fallback, UrlBuilder $builder, TranslatablePostTypes $post_types ) {
		$this->languages    = $languages;
		$this->translations = $translations;
		$this->fallback     = $fallback;
		$this->builder      = $builder;
		$this->post_types   = $post_types;
	}

	/**
	 * Register feature-detected hooks on every request, including REST.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'render_block_core/button', array( $this, 'remove_empty_link' ), 20, 2 );
		foreach ( self::NAVIGATION_BLOCKS as $block_name ) {
			add_filter( 'render_block_' . $block_name, array( $this, 'remove_empty_navigation_link' ), 20, 2 );
		}
		if ( ! function_exists( 'register_block_bindings_source' ) ) {
			return;
		}
		add_action( 'init', array( $this, 'register_source' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_data' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue' ) );
	}

	/**
	 * Empty href would reload the current page. Keep only the button's text.
	 * Also fail closed for saved bindings on a WordPress 6.4 downgrade.
	 *
	 * @param string              $html Rendered Button HTML.
	 * @param array<string,mixed> $block Parsed block.
	 * @return string
	 */
	public function remove_empty_link( $html, $block ) {
		if ( self::SOURCE !== ( $block['attrs']['metadata']['bindings']['url']['source'] ?? '' ) ) {
			return $html;
		}
		$processor = new \WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag( array( 'tag_name' => 'A' ) ) ) {
			if ( ! function_exists( 'register_block_bindings_source' ) || '' === $processor->get_attribute( 'href' ) ) {
				$processor->remove_attribute( 'href' );
			}
		}
		return $processor->get_updated_html();
	}

	/**
	 * Navigation variant: only the item's own anchor, never a submenu's
	 * nested links. An empty bound destination (a `hide` fallback, or a
	 * downgrade below 6.9 where core leaves the saved `''`) loses its href; a
	 * real one gains `hreflang`, so BlockLinkFilter leaves it alone when the
	 * parent Navigation is filtered too.
	 *
	 * @param mixed               $html  Rendered block HTML.
	 * @param array<string,mixed> $block Parsed block.
	 * @return mixed
	 */
	public function remove_empty_navigation_link( $html, $block ) {
		$binding = $block['attrs']['metadata']['bindings']['url'] ?? array();
		if ( ! is_string( $html ) || ! in_array( $block['blockName'] ?? '', self::NAVIGATION_BLOCKS, true ) || self::SOURCE !== ( $binding['source'] ?? '' ) ) {
			return $html;
		}
		$processor = new \WP_HTML_Tag_Processor( $html );
		if ( ! $processor->next_tag( array( 'tag_name' => 'A' ) ) ) {
			return $html;
		}
		$href = $processor->get_attribute( 'href' );
		$code = sanitize_key( (string) ( $binding['args']['language'] ?? '' ) );
		if ( '' === $href ) {
			$processor->remove_attribute( 'href' );
		} elseif ( is_string( $href ) && '' !== $code ) {
			$processor->set_attribute( 'hreflang', LanguageTag::canonical( $code ) );
		}
		return $processor->get_updated_html();
	}

	/**
	 * Blocks whose `url` this source fills on the running WordPress version.
	 *
	 * @return string[]
	 */
	public static function supported_blocks() {
		$blocks = array( 'core/button' );
		foreach ( self::NAVIGATION_BLOCKS as $block_name ) {
			if ( BindingSupport::core_supports( $block_name, 'url' ) ) {
				$blocks[] = $block_name;
			}
		}
		return $blocks;
	}

	/**
	 * Register the server source (WordPress 6.5+).
	 *
	 * @return void
	 */
	public function register_source() {
		register_block_bindings_source(
			self::SOURCE,
			array(
				'label'              => __( 'Translation link', 'wakalang' ),
				'uses_context'       => array( 'postId', 'postType' ),
				'get_value_callback' => array( $this, 'get_value' ),
			)
		);
	}

	/**
	 * Resolve only a link destination, never an image's source URL.
	 *
	 * A navigation renders its items with the navigation's own attributes as
	 * context, so a Navigation Link never receives `postId` from the page.
	 * There the item follows the post being viewed; on a request without a
	 * single post (archive, search, blog home) the missing-translation
	 * policy decides, exactly as for a missing translation.
	 *
	 * @param array<string,mixed> $args Source arguments.
	 * @param \WP_Block           $block Block instance.
	 * @param string              $attribute Bound attribute.
	 * @return string|null
	 */
	public function get_value( $args, $block, $attribute ) {
		if ( 'url' !== $attribute || ! in_array( $block->name, self::supported_blocks(), true ) ) {
			return null;
		}
		$code = isset( $args['language'] ) && is_string( $args['language'] ) ? $args['language'] : '';
		$id   = isset( $block->context['postId'] ) ? absint( $block->context['postId'] ) : 0;
		if ( 0 === $id && in_array( $block->name, self::NAVIGATION_BLOCKS, true ) ) {
			return $this->navigation_url( $code );
		}
		return $this->url( $id, $code );
	}

	/**
	 * Destination for a navigation item rendered outside any post context.
	 *
	 * @param string $code Target language code.
	 * @return string
	 */
	public function navigation_url( $code ) {
		$post_id = is_singular() ? (int) get_queried_object_id() : 0;
		if ( $post_id > 0 ) {
			return $this->url( $post_id, $code );
		}
		$language = $this->languages->get( $code );
		if ( ! $language || ! $language->is_enabled() ) {
			return '';
		}
		return $this->fallback->resolve(
			'',
			$code,
			static function () {
				return '';
			}
		);
	}

	/**
	 * Resolve a content post identically for editor previews and public render.
	 *
	 * @param int    $post_id Contextual content post id.
	 * @param string $code Target language code.
	 * @return string
	 */
	public function url( $post_id, $code ) {
		$language = $this->languages->get( $code );
		$post     = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $language || ! $language->is_enabled() || ! $post || ! $this->post_types->supports( $post->post_type ) ) {
			return '';
		}
		$url = $this->translation_url( $post_id, $code );
		if ( '' !== $url ) {
			return $url;
		}
		return $this->fallback->resolve(
			'',
			$code,
			function ( $default_code ) use ( $post_id ) {
				return $this->translation_url( $post_id, $default_code );
			}
		);
	}

	/**
	 * Reuse translation resolution, with public destinations even for editors.
	 *
	 * @param int    $post_id Source post.
	 * @param string $code Destination language.
	 * @return string
	 */
	private function translation_url( $post_id, $code ) {
		$target = $this->translations->resolve_object_id( 'post', $post_id, $code );
		if ( null !== $target && ! is_post_publicly_viewable( $target ) ) {
			return '';
		}
		$url = LinkFilter::without(
			function () use ( $post_id, $code ) {
				return $this->translations->resolve_post_url( 'post', $post_id, $code );
			}
		);
		if ( null === $url ) {
			$permalink = LinkFilter::without(
				static function () use ( $post_id ) {
					return get_permalink( $post_id );
				}
			);
			return is_post_publicly_viewable( $post_id ) && is_string( $permalink ) ? $this->builder->build( $permalink, $code ) : '';
		}
		return $url;
	}

	/**
	 * Read-only REST field; core controls access to the source post itself.
	 *
	 * @return void
	 */
	public function register_rest_data() {
		register_rest_field(
			$this->post_types->all(),
			'wakalang_translation_urls',
			array(
				'get_callback' => array( $this, 'rest_urls' ),
				'schema'       => array(
					'type'     => 'object',
					'context'  => array( 'edit' ),
					'readonly' => true,
				),
			)
		);
	}

	/**
	 * Translation URL map for editor data.
	 *
	 * @param array<string,mixed> $post REST post representation.
	 * @return array<string,string>
	 */
	public function rest_urls( $post ) {
		$urls = array();
		foreach ( $this->languages->enabled() as $language ) {
			$urls[ $language->code() ] = $this->url( (int) $post['id'], $language->code() );
		}
		return $urls;
	}

	/**
	 * Load progressive editor UI only on the supported editor API generation.
	 *
	 * @return void
	 */
	public function enqueue() {
		global $wp_version;
		if ( version_compare( $wp_version, '6.7', '<' ) ) {
			return;
		}
		$asset_file = dirname( __DIR__, 2 ) . '/assets/editor/translation-url/build/index.asset.php';
		if ( ! is_readable( $asset_file ) ) {
			return;
		}
		$asset = include $asset_file;
		wp_enqueue_script( self::HANDLE, plugins_url( 'assets/editor/translation-url/build/index.js', WAKALANG_PLUGIN_FILE ), $asset['dependencies'], $asset['version'], true );
		$choices = array();
		foreach ( $this->languages->enabled() as $language ) {
			$choices[] = array(
				'value' => $language->code(),
				'label' => $language->display_name() . ' (' . $language->code() . ')',
			);
		}
		wp_localize_script(
			self::HANDLE,
			'wakalangTranslationUrl',
			array(
				'languages' => $choices,
				'postTypes' => $this->post_types->all(),
				'blocks'    => self::supported_blocks(),
			)
		);
		wp_set_script_translations( self::HANDLE, 'wakalang', dirname( __DIR__, 2 ) . '/languages' );
	}
}
