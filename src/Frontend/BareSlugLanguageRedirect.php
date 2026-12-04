<?php
/**
 * Redirects a non-default-language post requested at a bare URL to the default
 * language's translation.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Infrastructure\Options;
use WakaLang\Infrastructure\TranslatablePostTypes;
use WakaLang\Language\LanguageRepository;
use WakaLang\Routing\UrlPrefixParser;
use WakaLang\Translation\TranslationRepository;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * With `url_mode=hide_default_prefix` a bare URL belongs to the default language.
 * WordPress resolves a post by its slug alone, so `/<en-slug>/` (no `/en/`) used
 * to render the English post at 200 under `<html lang="ja">`, a second URL for the
 * same article (Issue #903). WPML answered that URL with a 301 to the Japanese
 * translation, and so does this redirect, which keeps the pre-migration behavior.
 *
 * Only a published translation in the default language is a redirect target; a
 * post with none is left alone rather than turned into a 404. The language-prefixed
 * URL of the post itself is untouched, and `/en/<ja-only-slug>/` stays a 404
 * ({@see SingularLanguageGuard}).
 */
class BareSlugLanguageRedirect {

	use FrontRequestGuard;

	/**
	 * Translation links repository.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * URL prefix parser.
	 *
	 * @var UrlPrefixParser
	 */
	private $parser;

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $repository;

	/**
	 * Plugin options.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Translatable post types.
	 *
	 * @var TranslatablePostTypes
	 */
	private $types;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository $translations Translation links repository.
	 * @param UrlPrefixParser       $parser       URL prefix parser.
	 * @param LanguageRepository    $repository   Language registry.
	 * @param Options               $options      Plugin options.
	 * @param TranslatablePostTypes $types        Translatable post types.
	 */
	public function __construct( TranslationRepository $translations, UrlPrefixParser $parser, LanguageRepository $repository, Options $options, TranslatablePostTypes $types ) {
		$this->translations = $translations;
		$this->parser       = $parser;
		$this->repository   = $repository;
		$this->options      = $options;
		$this->types        = $types;
	}

	/**
	 * Register the redirect (front-end requests only).
	 *
	 * Runs before core's `redirect_canonical` (priority 10) so the canonical
	 * redirect never sees the foreign-language post.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->is_front_request() ) {
			return;
		}

		add_action( 'template_redirect', array( $this, 'maybe_redirect' ), 5 );
	}

	/**
	 * Send the request to the default-language translation when it applies.
	 *
	 * @param WP_Query|null $query Main query; defaults to the global one.
	 * @return void
	 */
	public function maybe_redirect( $query = null ) {
		if ( ! $query instanceof WP_Query ) {
			$query = isset( $GLOBALS['wp_query'] ) ? $GLOBALS['wp_query'] : null;
		}

		$target = $query instanceof WP_Query ? $this->target( $query ) : null;
		if ( null === $target ) {
			return;
		}

		wp_safe_redirect( $target, 301 );
		exit;
	}

	/**
	 * The redirect target, or null when the request is not a mismatched bare URL.
	 *
	 * @param WP_Query $query Main query.
	 * @return string|null
	 */
	private function target( WP_Query $query ) {
		if ( ! $this->options->hides_default_prefix() ) {
			return null;
		}

		if ( ! $query->is_main_query() || ! $query->is_singular() || $query->is_front_page() || $query->is_preview() || $query->is_404() ) {
			return null;
		}

		if ( null !== $this->parser->parse_from_request() ) {
			return null;
		}

		$post = $query->get_queried_object();
		if ( ! is_object( $post ) || empty( $post->ID ) || ! $this->types->supports( (string) get_post_type( (int) $post->ID ) ) ) {
			return null;
		}

		$default = $this->repository->default_code();
		$link    = $this->translations->find_for_object( 'post', (int) $post->ID );
		if ( null === $link || $link->language_code() === $default ) {
			return null;
		}

		$sibling = $this->translations->find_in_group_by_language( $link->group_id(), 'post', $default );
		if ( null === $sibling || (int) $sibling->object_id() === (int) $post->ID || 'publish' !== get_post_status( $sibling->object_id() ) ) {
			return null;
		}

		$url = get_permalink( $sibling->object_id() );

		return ( is_string( $url ) && '' !== $url ) ? $url : null;
	}
}
