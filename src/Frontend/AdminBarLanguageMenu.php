<?php
/**
 * Admin bar language indicator + switcher.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Infrastructure\Options;
use WakaLang\Language\Flag;
use WakaLang\Language\LanguageContext;
use WakaLang\Language\LanguageRepository;
use WakaLang\Routing\UrlResolver;
use WakaLang\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Surfaces the current language in the WordPress admin bar (Issue #635).
 *
 * On the front end the node shows the current language with a submenu
 * linking to the other enabled languages' versions of the current page,
 * reusing {@see LanguageSwitcher::build_items()} — so it shares the same
 * translation resolution and missing-translation fallback behaviour
 * (PRODUCT_SPEC §7.3) as the shortcode/block/template switcher.
 *
 * On admin screens the node shows the language assigned to the post being
 * edited, if any (`$post` is reliably available by the time `admin_bar_menu`
 * fires — see the hook's own docblock in WordPress core). Switching a post's
 * language there is a content-assignment decision, not a navigation one, so
 * no submenu of links is offered.
 *
 * Display is gated by its own setting, independent of {@see
 * Options::show_switcher()} — the admin bar is a different UI surface from
 * the shortcode/block/template switcher. No capability check is added on top
 * of it: whether the admin bar is shown at all follows WordPress core's own
 * `is_admin_bar_showing()` default (PRODUCT_SPEC §9.1 style).
 */
class AdminBarLanguageMenu {

	const NODE_ID = 'wakalang-language';

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $repository;

	/**
	 * Current-language context.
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
	 * Front-end language switcher (reused for its item resolution).
	 *
	 * @var LanguageSwitcher
	 */
	private $switcher;

	/**
	 * Translation links repository (post -> language lookup).
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Options gateway.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository    $repository   Language registry.
	 * @param LanguageContext       $context      Current-language context.
	 * @param UrlResolver           $resolver     Request-context URL resolver.
	 * @param LanguageSwitcher      $switcher     Front-end switcher (item resolution reuse).
	 * @param TranslationRepository $translations Translation links repository.
	 * @param Options               $options      Options gateway.
	 */
	public function __construct( LanguageRepository $repository, LanguageContext $context, UrlResolver $resolver, LanguageSwitcher $switcher, TranslationRepository $translations, Options $options ) {
		$this->repository   = $repository;
		$this->context      = $context;
		$this->resolver     = $resolver;
		$this->switcher     = $switcher;
		$this->translations = $translations;
		$this->options      = $options;
	}

	/**
	 * Register the admin_bar_menu hook.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_bar_menu', array( $this, 'add_nodes' ) );
	}

	/**
	 * Add the language indicator (and, on the front end, its submenu) to the
	 * admin bar.
	 *
	 * @param \WP_Admin_Bar $wp_admin_bar Admin bar instance.
	 * @return void
	 */
	public function add_nodes( $wp_admin_bar ) {
		if ( ! $this->options->admin_bar_language_menu_enabled() ) {
			return;
		}

		if ( is_admin() ) {
			$this->add_admin_node( $wp_admin_bar );
			return;
		}

		$this->add_frontend_node( $wp_admin_bar );
	}

	/**
	 * Build the front-end switcher items for the current request (testable
	 * seam — delegates entirely to {@see LanguageSwitcher::build_items()}).
	 *
	 * @param string $current_url  Absolute current URL.
	 * @param string $current_lang Current language code.
	 * @return array<int,array<string,mixed>>
	 */
	public function build_frontend_items( $current_url, $current_lang ) {
		return $this->switcher->build_items(
			$current_url,
			$current_lang,
			array(
				'show'  => 'native',
				'flags' => 'flag_and_name',
			)
		);
	}

	/**
	 * Front-end: current language node, with a submenu of the other enabled
	 * languages' links (fallback-aware, same as the switcher).
	 *
	 * @param \WP_Admin_Bar $wp_admin_bar Admin bar instance.
	 * @return void
	 */
	private function add_frontend_node( $wp_admin_bar ) {
		$items = $this->build_frontend_items( $this->resolver->current_url(), $this->context->get_current_language() );

		$current = null;
		foreach ( $items as $item ) {
			if ( ! empty( $item['is_current'] ) ) {
				$current = $item;
				break;
			}
		}

		if ( null === $current ) {
			return;
		}

		$wp_admin_bar->add_node(
			array(
				'id'    => self::NODE_ID,
				'title' => $this->item_title( $current ),
				// WordPress core's own admin-bar renderer treats an empty href
				// the same as an absent one — a "menupop" node with no
				// destination of its own — via !empty( $node->href ); an
				// explicit `false` fails PHPStan's WP_Admin_Bar::add_node()
				// stub, which types 'href' as `string`.
				'href'  => '',
			)
		);

		foreach ( $items as $item ) {
			if ( ! empty( $item['is_current'] ) ) {
				continue;
			}

			$wp_admin_bar->add_node(
				array(
					'id'     => self::NODE_ID . '-' . $item['code'],
					'parent' => self::NODE_ID,
					'title'  => $this->item_title( $item ),
					'href'   => $item['url'],
				)
			);
		}
	}

	/**
	 * Admin: the language assigned to the post being edited, if any. A
	 * disabled (not merely unassigned) language is treated the same as no
	 * assignment — consistent with every other language-scoped surface,
	 * which reads {@see LanguageRepository::enabled()}, not the raw registry.
	 *
	 * @param \WP_Admin_Bar $wp_admin_bar Admin bar instance.
	 * @return void
	 */
	private function add_admin_node( $wp_admin_bar ) {
		$post = get_post();
		if ( ! $post || empty( $post->ID ) ) {
			return;
		}

		$link = $this->translations->find_for_object( 'post', (int) $post->ID );
		if ( ! $link ) {
			return;
		}

		$language = $this->repository->get( $link->language_code() );
		if ( ! $language || ! $language->is_enabled() ) {
			return;
		}

		$wp_admin_bar->add_node(
			array(
				'id'    => self::NODE_ID,
				'title' => $this->title_markup( Flag::for_language( $language ), $language->display_name() ),
				// See add_frontend_node() above: '' renders as no destination.
				'href'  => '',
			)
		);
	}

	/**
	 * Toolbar node title for a resolved switcher item.
	 *
	 * @param array<string,mixed> $item Switcher item (code, label, flag, url, is_current).
	 * @return string Escaped HTML.
	 */
	private function item_title( array $item ) {
		return $this->title_markup( (string) $item['flag'], (string) $item['label'] );
	}

	/**
	 * Build a toolbar node's inner markup (flag icon, when resolvable, plus
	 * the language label — the label is always shown, so an unmapped
	 * language never renders an empty node).
	 *
	 * @param string $flag  Flag emoji, or '' when unresolvable.
	 * @param string $label Language label.
	 * @return string Escaped HTML.
	 */
	private function title_markup( $flag, $label ) {
		$label = esc_html( $label );

		if ( '' === $flag ) {
			return $label;
		}

		return '<span class="ab-icon" aria-hidden="true">' . esc_html( $flag ) . '</span><span class="wakalang-admin-bar__label">' . $label . '</span>';
	}
}
