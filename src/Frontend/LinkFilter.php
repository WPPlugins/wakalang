<?php
/**
 * Keeps theme/core permalinks on the current language.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Language\LanguageContext;
use WakaLang\Routing\LinkLocalizer;

defined( 'ABSPATH' ) || exit;

/**
 * Filters the core permalink filters (post_link / page_link / post_type_link /
 * term_link) so internal links carry the current language prefix. The exclusion
 * policy lives in LinkLocalizer; this class only wires the hooks and supplies the
 * current language.
 */
class LinkFilter {

	use FrontRequestGuard;

	/**
	 * URL localizer (prefix + exclusion policy).
	 *
	 * @var LinkLocalizer
	 */
	private $localizer;

	/**
	 * Current-language context.
	 *
	 * @var LanguageContext
	 */
	private $context;

	/**
	 * Constructor.
	 *
	 * @param LinkLocalizer   $localizer URL localizer.
	 * @param LanguageContext $context   Current-language context.
	 */
	public function __construct( LinkLocalizer $localizer, LanguageContext $context ) {
		$this->localizer = $localizer;
		$this->context   = $context;
	}

	/**
	 * Register the permalink filters (front-end requests only).
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->is_front_request() ) {
			return;
		}

		add_filter( 'post_link', array( $this, 'filter' ), 10, 2 );
		add_filter( 'page_link', array( $this, 'filter' ), 10, 2 );
		add_filter( 'post_type_link', array( $this, 'filter' ), 10, 2 );
		add_filter( 'term_link', array( $this, 'filter_term' ), 10, 3 );
	}

	/**
	 * Localize a permalink to the current language.
	 *
	 * Carries WordPress' known post (or page id) through to the translation
	 * resolver. This avoids a url_to_postid() rewrite lookup for every permalink
	 * rendered in a loop.
	 *
	 * @param string            $url  Permalink.
	 * @param \WP_Post|int|null $post Source post object (or page id).
	 * @return string
	 */
	public function filter( $url, $post = null ) {
		return $this->localizer->localize_post( (string) $url, $this->context->get_current_language(), $post );
	}

	/**
	 * Localize a term link and expose the source term to the translation resolver.
	 *
	 * @param string          $url      Term link.
	 * @param \WP_Term|object $term     Term object.
	 * @param string          $taxonomy Taxonomy name.
	 * @return string
	 */
	public function filter_term( $url, $term, $taxonomy ) {
		$language  = $this->context->get_current_language();
		$localized = $this->localizer->localize( (string) $url, $language );

		/**
		 * Filter a localized term URL with term context. (Provisional — the
		 * signature may change before 1.0.)
		 *
		 * @since 0.1.0
		 *
		 * @param string          $url          Localized URL.
		 * @param string          $original_url Original URL.
		 * @param string          $code         Target language code.
		 * @param \WP_Term|object $term         Source term.
		 * @param string          $taxonomy     Taxonomy name.
		 */
		return (string) apply_filters( 'wakalang_localized_term_url', $localized, (string) $url, $language, $term, (string) $taxonomy );
	}
}
