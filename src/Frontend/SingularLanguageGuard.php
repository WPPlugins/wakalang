<?php
/**
 * Answers 404 for a post requested under another language's URL prefix.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Infrastructure\TranslatablePostTypes;
use WakaLang\Routing\UrlPrefixParser;
use WakaLang\Translation\PostLanguageScope;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * `/en/<slug>/` of a post that belongs to another language is a 404, not the
 * other language's content under an English URL (Issue #878). WordPress resolves
 * a post by its slug alone and the language prefix is only a rewrite prefix, so
 * without this guard every untranslated Japanese post answered 200 under
 * `/en/`, with hreflang and the switcher advertising it as English.
 *
 * Only a request that carries an explicit language prefix is judged: a bare URL
 * is the default language's, and the default-prefix-hidden mode never makes a
 * post unreachable at its own URL. The language home / static front page keeps
 * rendering the default language's page when a language has no translation
 * ({@see StaticPageFilter}), so it is exempt, as are previews.
 *
 * `fallback_mode` is the switcher/link display policy and is deliberately not
 * applied to direct requests. The separate opt-in SourceFallback may preempt
 * this guard only for a validated public-source view (Issue #712). The optional
 * 404 notice (Issue #348) can still point visitors at the real version.
 */
class SingularLanguageGuard {

	use FrontRequestGuard;

	/**
	 * URL prefix parser.
	 *
	 * @var UrlPrefixParser
	 */
	private $parser;

	/**
	 * Post language scope.
	 *
	 * @var PostLanguageScope
	 */
	private $scope;

	/**
	 * Translatable post types.
	 *
	 * @var TranslatablePostTypes
	 */
	private $types;

	/**
	 * Whether this request has been answered with a 404 by the guard.
	 *
	 * @var bool
	 */
	private $flagged = false;

	/**
	 * Constructor.
	 *
	 * @param UrlPrefixParser       $parser URL prefix parser.
	 * @param PostLanguageScope     $scope  Post language scope.
	 * @param TranslatablePostTypes $types  Translatable post types.
	 */
	public function __construct( UrlPrefixParser $parser, PostLanguageScope $scope, TranslatablePostTypes $types ) {
		$this->parser = $parser;
		$this->scope  = $scope;
		$this->types  = $types;
	}

	/**
	 * Register the 404 hooks (front-end requests only).
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->is_front_request() ) {
			return;
		}

		add_filter( 'pre_handle_404', array( $this, 'maybe_404' ), 10, 2 );
		add_filter( 'do_redirect_guess_404_permalink', array( $this, 'suppress_slug_guess' ) );
	}

	/**
	 * Turn a language-mismatched singular request into a real 404.
	 *
	 * @param bool|mixed $preempt Whether another callback already handled the 404.
	 * @param mixed      $query   The main query.
	 * @return bool|mixed
	 */
	public function maybe_404( $preempt, $query ) {
		if ( $preempt || ! $query instanceof WP_Query || ! $this->mismatched( $query ) ) {
			return $preempt;
		}

		$query->set_404();
		status_header( 404 );
		nocache_headers();

		$this->flagged = true;

		return true;
	}

	/**
	 * Keep core from redirecting the 404 to the same slug's real permalink.
	 *
	 * `redirect_canonical()` guesses a similar post for any 404 and would send
	 * `/en/<ja-slug>/` to `/<ja-slug>/`; the answer here is a plain 404.
	 *
	 * @param bool|mixed $enabled Whether to guess the permalink.
	 * @return bool|mixed
	 */
	public function suppress_slug_guess( $enabled ) {
		return $this->flagged ? false : $enabled;
	}

	/**
	 * Whether the main query is a post requested under a foreign language prefix.
	 *
	 * @param WP_Query $query Main query.
	 * @return bool
	 */
	private function mismatched( WP_Query $query ) {
		if ( ! $query->is_main_query() || ! $query->is_singular() || $query->is_front_page() || $query->is_preview() ) {
			return false;
		}

		$language = $this->parser->parse_from_request();
		if ( null === $language ) {
			return false;
		}

		$post = $query->get_queried_object();
		if ( ! is_object( $post ) || empty( $post->ID ) || ! $this->types->supports( (string) get_post_type( (int) $post->ID ) ) ) {
			return false;
		}

		return ! $this->scope->is_served_in( (int) $post->ID, $language );
	}
}
