<?php
/**
 * Post-editor meta box for linking a post to a translation group.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Application\TranslationDraftService;
use WakaLang\Infrastructure\Options;
use WakaLang\Infrastructure\TranslatablePostTypes;
use WakaLang\Language\Flag;
use WakaLang\Language\LanguageRepository;
use WakaLang\Language\LanguageValidator;
use WakaLang\Translation\SourceChangeDiffLocator;
use WakaLang\Translation\StructureCheckStore;
use WakaLang\Translation\TranslationCandidateFinder;
use WakaLang\Translation\TranslationFreshnessTracker;
use WakaLang\Translation\TranslationGroupResolver;
use WakaLang\Translation\TranslationLink;
use WakaLang\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Shows the current language, the other-language versions in the translation
 * group, and the link/unlink/create actions. Writes go through the translation
 * repository; the language-integrity decision (which language a post is) lives
 * with the editor here, not in the persistence layer.
 *
 * Actions that change state on their own (create a draft, unlink) are plain
 * nonce-protected links to admin-post.php — NOT nested <form>s, which are invalid
 * inside the editor's form and break in the block editor. Joining an existing
 * post's group rides the normal Save (the `wakalang_link_post` field), so it
 * works identically in the classic and block editors (PRODUCT_SPEC §9.3 / §12).
 *
 * This class does not self-register: its visible UI is rendered as a section of
 * the unified {@see EditorMetaBox}, and its save / admin-post handlers are wired
 * centrally in {@see \WakaLang\Plugin::boot()} (the single source of truth for
 * editor-meta-box hook registration).
 */
class PostTranslationMetaBox {

	const NONCE                = 'wakalang_post_translation';
	const CREATE_NONCE         = 'wakalang_create_translation';
	const CREATE_ACTION        = 'wakalang_create_translation';
	const UNLINK_NONCE         = 'wakalang_unlink_translation';
	const UNLINK_ACTION        = 'wakalang_unlink_translation';
	const SEARCH_SCRIPT_HANDLE = 'wakalang-post-translation-search';

	/**
	 * Translation links repository.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Shared draft-creation logic (no transport concerns).
	 *
	 * @var TranslationDraftService
	 */
	private $draft_service;

	/**
	 * Translatable post type resolver (search-filter choices).
	 *
	 * @var TranslatablePostTypes
	 */
	private $post_types;

	/**
	 * Source-content change diff locator (issue #439).
	 *
	 * @var SourceChangeDiffLocator
	 */
	private $diff_locator;

	/**
	 * Stored structure-check results (Issue #715).
	 *
	 * @var StructureCheckStore
	 */
	private $structure;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository        $translations  Translation links repository.
	 * @param LanguageRepository           $languages     Language registry.
	 * @param TranslationDraftService|null $draft_service Shared draft-creation logic;
	 *                                                   defaults to a new instance over
	 *                                                   the same repositories (injectable
	 *                                                   for testing / shared wiring).
	 * @param TranslatablePostTypes|null   $post_types    Translatable post type resolver
	 *                                                   (search-filter choices); defaults to
	 *                                                   a new instance over the live options
	 *                                                   (injectable for testing / shared wiring).
	 * @param SourceChangeDiffLocator|null $diff_locator  Source-content change diff locator;
	 *                                                   defaults to a new instance over the
	 *                                                   same repository and the default
	 *                                                   language (injectable for testing).
	 * @param StructureCheckStore|null     $structure     Stored structure-check results;
	 *                                                   defaults to a new store (injectable
	 *                                                   for testing / shared wiring).
	 */
	public function __construct(
		TranslationRepository $translations,
		LanguageRepository $languages,
		?TranslationDraftService $draft_service = null,
		?TranslatablePostTypes $post_types = null,
		?SourceChangeDiffLocator $diff_locator = null,
		?StructureCheckStore $structure = null
	) {
		$this->translations  = $translations;
		$this->languages     = $languages;
		$this->draft_service = null !== $draft_service ? $draft_service : new TranslationDraftService( $translations, $languages );
		$this->post_types    = null !== $post_types ? $post_types : new TranslatablePostTypes( new Options() );
		$this->diff_locator  = null !== $diff_locator ? $diff_locator : new SourceChangeDiffLocator( $translations, $languages->default_code() );
		$this->structure     = null !== $structure ? $structure : new StructureCheckStore();
	}

	/**
	 * Enqueue the translation-candidate search script on the post editor screens.
	 *
	 * The script (assets/admin/post-translation-search.js) drives the search
	 * widget rendered by {@see render_translation_search()}; it self-guards on
	 * that widget's [data-wakalang-translation-search] container, so gating on
	 * the editor hook suffix here is enough.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_assets( $hook_suffix ) {
		if ( ! in_array( (string) $hook_suffix, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}

		wp_enqueue_script(
			self::SEARCH_SCRIPT_HANDLE,
			plugins_url( 'assets/admin/post-translation-search.js', WAKALANG_PLUGIN_FILE ),
			array(),
			defined( 'WAKALANG_VERSION' ) ? WAKALANG_VERSION : false,
			true
		);
	}

	/**
	 * Render the meta box.
	 *
	 * @param \WP_Post $post Current post.
	 * @return void
	 */
	public function render( $post ) {
		$post_id = (int) $post->ID;

		/**
		 * Filter whether another plugin owns this object's translations, so the
		 * WakaLang grouping UI (language / group / create / link) should step
		 * aside. An external manager (e.g. a single-post multilingual renderer)
		 * returns true to take over; WakaLang then shows only the notice below
		 * and writes nothing on save (the form, including its nonce, is not
		 * rendered, so PostTranslationMetaBox::save() is a no-op and any existing
		 * translation link is preserved untouched). Provisional — signature may
		 * change before 1.0.
		 *
		 * @since 0.1.0
		 *
		 * @param bool $managed   Whether translations are externally managed.
		 * @param int  $object_id Post id.
		 */
		if ( apply_filters( 'wakalang_translations_externally_managed', false, $post_id ) ) {
			/**
			 * Filter the notice shown in place of the grouping UI when an external
			 * manager owns this object's translations. Return '' to show nothing.
			 * The value is run through wp_kses_post() before output. Provisional.
			 *
			 * @since 0.1.0
			 *
			 * @param string $notice    Notice markup (post-kses).
			 * @param int    $object_id Post id.
			 */
			$notice = (string) apply_filters( 'wakalang_translations_external_manager_notice', '', $post_id );
			if ( '' !== $notice ) {
				echo '<p>' . wp_kses_post( $notice ) . '</p>';
			}

			/**
			 * Fires in place of {@see wakalang_post_translation_metabox_after_linking}
			 * when another plugin owns this object's translations, so an add-on can
			 * still append its own tools (e.g. an action that is not itself a
			 * translation link) even though the grouping UI above stepped aside.
			 * Unlike the notice filter above, this is a plain action — a callback
			 * may echo arbitrary markup (forms, buttons, nonces) without going
			 * through wp_kses_post().
			 *
			 * @since 0.1.0
			 *
			 * @param \WP_Post $post      Current post.
			 * @param int      $object_id Post id.
			 */
			do_action( 'wakalang_post_translation_metabox_externally_managed', $post, $post_id );

			return;
		}

		$link     = $this->translations->find_for_object( 'post', $post_id );
		$current  = $link ? $link->language_code() : $this->languages->default_code();
		$group_id = $link ? $link->group_id() : '';

		wp_nonce_field( self::NONCE, self::NONCE );

		echo '<p><label for="wakalang-language"><strong>' . esc_html__( 'Language', 'wakalang' ) . '</strong></label><br />';
		echo '<select name="wakalang_language" id="wakalang-language" class="widefat">';
		foreach ( $this->languages->enabled() as $language ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $language->code() ),
				selected( $language->code(), $current, false ),
				esc_html( $language->display_name() )
			);
		}
		echo '</select></p>';

		printf( '<input type="hidden" name="wakalang_group_id" value="%s" />', esc_attr( $group_id ) );

		if ( null !== $link && '' !== $group_id ) {
			if ( $link->needs_update() ) {
				$this->render_needs_update_notice( $post_id, $link );
			}
			$this->render_structure_mismatch_notice( $post_id );
			$this->render_group( $group_id, $post_id );
			$this->render_unlink( $post_id );
		} else {
			echo '<p class="description">' . esc_html__( 'Save the post to start a translation group.', 'wakalang' ) . '</p>';
		}

		echo '<p class="description">' . esc_html__( 'Each translated post keeps its own WordPress slug; WakaLang resolves switcher, hreflang and internal links to that translated permalink.', 'wakalang' ) . '</p>';

		$this->render_link_existing( $post_id );

		/**
		 * Fires at the end of the post translation meta box so add-ons can append
		 * their own translation tools without Free bundling Pro UI.
		 *
		 * @since 0.1.0
		 *
		 * @param \WP_Post $post     Current post.
		 * @param string   $current  Current language code selected for the post.
		 * @param string   $group_id Translation group id, or '' for unlinked posts.
		 */
		do_action( 'wakalang_post_translation_metabox_after_linking', $post, $current, $group_id );
	}

	/**
	 * Fire the legacy add-on extension action without rendering the PHP
	 * translation UI.
	 *
	 * Gutenberg uses the native translation sidebar (Issue #713), but existing
	 * add-ons may still be listening to the classic action. The unified editor
	 * calls this compatibility bridge in its WakaLang meta-box shell so those
	 * add-ons remain visible until they adopt the native SlotFill.
	 *
	 * @param \WP_Post $post Current post.
	 * @return void
	 */
	public function render_addon_extensions( $post ) {
		$post_id = (int) $post->ID;
		$link    = $this->translations->find_for_object( 'post', $post_id );
		$current = $link ? $link->language_code() : $this->languages->default_code();
		$group   = $link ? $link->group_id() : '';

		do_action( 'wakalang_post_translation_metabox_after_linking', $post, $current, $group );
	}

	/**
	 * Render the other-language versions and "create translation" actions.
	 *
	 * @param string $group_id Group id.
	 * @param int    $post_id  Current post id.
	 * @return void
	 */
	private function render_group( $group_id, $post_id ) {
		$members = array();
		foreach ( $this->translations->translations_in_group( $group_id ) as $member ) {
			$members[ $member->language_code() ] = $member->object_id();
		}

		echo '<p><strong>' . esc_html__( 'Other languages', 'wakalang' ) . '</strong></p><ul>';
		foreach ( $this->languages->enabled() as $language ) {
			$code = $language->code();

			if ( isset( $members[ $code ] ) && (int) $members[ $code ] === $post_id ) {
				continue;
			}

			echo '<li>';
			if ( isset( $members[ $code ] ) ) {
				echo $this->language_flag_link( $language, (int) $members[ $code ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- language_flag_link() returns escaped HTML.
			} else {
				echo $this->language_flag( $language ) . ' ' . $this->create_link( $post_id, $code ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- helper methods return escaped HTML.
			}
			echo '</li>';
		}
		echo '</ul>';
	}

	/**
	 * Render a linked language as a flag-only edit link.
	 *
	 * @param \WakaLang\Language\Language $language Language.
	 * @param int                         $post_id  Post id.
	 * @return string
	 */
	private function language_flag_link( $language, $post_id ) {
		$edit  = get_edit_post_link( (int) $post_id );
		$label = $language->display_name();

		if ( ! $edit ) {
			return $this->language_flag( $language );
		}

		return sprintf(
			'<a href="%1$s" class="wakalang-translation-flag" aria-label="%2$s" title="%2$s">%3$s</a>',
			esc_url( $edit ),
			esc_attr( $label ),
			$this->language_flag_text( $language )
		) . $this->needs_update_badge( (int) $post_id ) . $this->structure_mismatch_badge( (int) $post_id );
	}

	/**
	 * Render the current translation's update notice and approval action.
	 *
	 * @param int             $post_id Current post id.
	 * @param TranslationLink $link    Current translation's link (stale).
	 * @return void
	 */
	private function render_needs_update_notice( $post_id, TranslationLink $link ) {
		echo '<p class="notice notice-warning inline wakalang-translation-needs-update">';
		echo '<span class="wakalang-translation-needs-update__badge">' . esc_html__( 'Needs update', 'wakalang' ) . '</span> ';
		echo esc_html__( 'The source content changed after this translation was last reviewed.', 'wakalang' ) . ' ';
		echo '<a class="button button-small" href="' . esc_url( TranslationFreshnessTracker::approve_url( (int) $post_id ) ) . '">'
			. esc_html__( 'Mark as current', 'wakalang' ) . '</a>';
		echo '</p>';

		$this->render_source_change_diff( (int) $post_id, $link );
	}

	/**
	 * Render a warning when this translation's stored structure check disagrees
	 * with the source (Issue #715). This never blocks publish.
	 *
	 * @param int $post_id Current post id.
	 * @return void
	 */
	private function render_structure_mismatch_notice( $post_id ) {
		$labels = $this->structure_labels( (int) $post_id );
		if ( empty( $labels ) ) {
			return;
		}

		echo '<p class="notice notice-warning inline wakalang-translation-structure-mismatch">';
		echo '<span class="wakalang-translation-structure-mismatch__badge">' . esc_html__( 'Structure mismatch', 'wakalang' ) . '</span> ';
		echo esc_html( implode( ' ', $labels ) );
		echo '</p>';
	}

	/**
	 * Render a collapsed "what changed in the source" panel, when a comparison
	 * is available and the current user may see both sides of it (issue #439).
	 *
	 * @param int             $post_id Current (translation) post id.
	 * @param TranslationLink $link    Current translation's link (stale).
	 * @return void
	 */
	private function render_source_change_diff( $post_id, TranslationLink $link ) {
		$source_id = $this->diff_locator->source_id_for_link( $link );
		if ( null === $source_id ) {
			return;
		}

		// #439 acceptance: only compute/draw the diff for a user who can edit
		// both the source and this translation — checked before the more
		// expensive revision fetch + block diff below.
		if ( ! current_user_can( 'edit_post', $post_id ) || ! current_user_can( 'edit_post', $source_id ) ) {
			return;
		}

		$diff = $this->diff_locator->for_link( $link );
		if ( null === $diff ) {
			return;
		}

		$title_diff   = $this->rendered_diff_segments( $diff['title'] );
		$content_diff = $this->rendered_diff_segments( $diff['content'] );

		if ( '' === $title_diff && '' === $content_diff ) {
			return;
		}

		echo '<details class="wakalang-source-change-diff">';
		echo '<summary>' . esc_html__( 'What changed in the source', 'wakalang' ) . '</summary>';

		if ( '' !== $title_diff ) {
			echo '<p><strong>' . esc_html__( 'Title', 'wakalang' ) . ':</strong> ' . $title_diff . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rendered_diff_segments() escapes.
		}

		if ( '' !== $content_diff ) {
			echo '<div class="wakalang-source-change-diff__blocks">' . $content_diff . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- rendered_diff_segments() escapes.
		}

		echo '</details>';
	}

	/**
	 * Escaped HTML for the non-unchanged segments of a diff, or '' when every
	 * segment is unchanged (i.e. the field itself did not change).
	 *
	 * @param array<int,array{status:string,before:string,after:string}> $segments Diff segments.
	 * @return string
	 */
	private function rendered_diff_segments( array $segments ) {
		$html = '';

		foreach ( $segments as $segment ) {
			if ( 'unchanged' === $segment['status'] ) {
				continue;
			}

			if ( 'added' === $segment['status'] ) {
				$html .= '<p class="wakalang-source-change-diff__added"><ins>' . esc_html( $segment['after'] ) . '</ins></p>';
			} elseif ( 'removed' === $segment['status'] ) {
				$html .= '<p class="wakalang-source-change-diff__removed"><del>' . esc_html( $segment['before'] ) . '</del></p>';
			} else {
				$html .= '<p class="wakalang-source-change-diff__changed"><del>' . esc_html( $segment['before'] ) . '</del><br /><ins>' . esc_html( $segment['after'] ) . '</ins></p>';
			}
		}

		return $html;
	}

	/**
	 * Small status badge for a linked sibling.
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	private function needs_update_badge( $post_id ) {
		$link = $this->translations->find_for_object( 'post', (int) $post_id );
		if ( ! $link || ! $link->needs_update() ) {
			return '';
		}

		return ' <span class="wakalang-translation-needs-update__badge" aria-label="'
			. esc_attr__( 'Needs update', 'wakalang' )
			. '">'
			. esc_html__( 'Needs update', 'wakalang' )
			. '</span>';
	}

	/**
	 * Small status badge for a sibling whose structure disagrees with the source.
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	private function structure_mismatch_badge( $post_id ) {
		$labels = $this->structure_labels( (int) $post_id );
		if ( empty( $labels ) ) {
			return '';
		}

		$summary = implode( ' ', $labels );

		return ' <span class="wakalang-translation-structure-mismatch__badge" aria-label="'
			. esc_attr( $summary )
			. '" title="'
			. esc_attr( $summary )
			. '">'
			. esc_html__( 'Structure mismatch', 'wakalang' )
			. '</span>';
	}

	/**
	 * Translated structure-finding labels for a post, or empty when none stored.
	 *
	 * @param int $post_id Post id.
	 * @return array<int,string>
	 */
	private function structure_labels( $post_id ) {
		$stored = $this->structure->get( (int) $post_id );
		if ( null === $stored || empty( $stored['mismatch'] ) ) {
			return array();
		}

		return StructureCheckStore::labels( $stored['findings'] );
	}

	/**
	 * Render an unlinked language as a flag-only status marker.
	 *
	 * @param \WakaLang\Language\Language $language Language.
	 * @return string
	 */
	private function language_flag( $language ) {
		$label = $language->display_name();

		return sprintf(
			'<span class="wakalang-translation-flag" aria-label="%1$s" title="%1$s">%2$s</span>',
			esc_attr( $label ),
			$this->language_flag_text( $language )
		);
	}

	/**
	 * Escaped visual flag text for a language, with language-name fallback.
	 *
	 * @param \WakaLang\Language\Language $language Language.
	 * @return string
	 */
	private function language_flag_text( $language ) {
		return esc_html( Flag::for_language_or_label( $language ) );
	}

	/**
	 * The nonce-protected "create translation" admin-post.php URL — the single
	 * source for this URL shape, shared with {@see \WakaLang\Admin\TranslationHubPage},
	 * which links the same action from its own cells.
	 *
	 * @param int    $post_id Source post id.
	 * @param string $code    Target language code.
	 * @return string
	 */
	public static function create_translation_url( $post_id, $code ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'          => self::CREATE_ACTION,
					'source_post'     => (int) $post_id,
					'target_language' => $code,
				),
				admin_url( 'admin-post.php' )
			),
			self::CREATE_NONCE
		);
	}

	/**
	 * Build a nonce-protected "create translation" link (returns escaped HTML).
	 *
	 * @param int    $post_id Source post id.
	 * @param string $code    Target language code.
	 * @return string
	 */
	private function create_link( $post_id, $code ) {
		$url = self::create_translation_url( $post_id, $code );

		return '<a href="' . esc_url( $url ) . '" class="button button-small">' . esc_html__( 'Create translation', 'wakalang' ) . '</a>';
	}

	/**
	 * Render the "unlink this post" action.
	 *
	 * @param int $post_id Current post id.
	 * @return void
	 */
	private function render_unlink( $post_id ) {
		$url = wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::UNLINK_ACTION,
					'post'   => (int) $post_id,
				),
				admin_url( 'admin-post.php' )
			),
			self::UNLINK_NONCE
		);

		printf(
			'<p><a href="%1$s" class="button-link button-link-delete" data-wakalang-confirm="%2$s">%3$s</a></p>',
			esc_url( $url ),
			esc_attr__( 'Unlink this post from its translation group? Other translations keep their own links.', 'wakalang' ),
			esc_html__( 'Unlink from translation group', 'wakalang' )
		);
	}

	/**
	 * Render the "link an existing post" controls: a search-and-select UI backed
	 * by {@see TranslationCandidateSearchController} (the primary flow), plus the
	 * raw post-ID field it fills in (kept visible under "Advanced" so direct ID
	 * entry, and every existing save()/target_group_for() behavior, is unchanged).
	 *
	 * @param int $post_id Current post id (excluded from search results).
	 * @return void
	 */
	private function render_link_existing( $post_id ) {
		$this->render_translation_search( $post_id );

		echo '<details class="wakalang-link-existing-post"><summary>' . esc_html__( 'Advanced: link an existing post', 'wakalang' ) . '</summary>';
		echo '<p><label for="wakalang-link-post"><strong>' . esc_html__( 'Existing post ID', 'wakalang' ) . '</strong></label><br />';
		echo '<input type="number" min="1" step="1" class="widefat" id="wakalang-link-post" name="wakalang_link_post" value="" />';
		echo '<span class="description">' . esc_html__( "Enter another post's ID to join its translation group when you save.", 'wakalang' ) . '</span></p>';
		echo '</details>';
	}

	/**
	 * Render the translation-candidate search widget (issue #282). Pure markup:
	 * all behavior (the ajax call, filtering, keyboard handling, writing the
	 * chosen id into #wakalang-link-post) lives in the enqueued
	 * post-translation-search.js, which self-guards on the
	 * [data-wakalang-translation-search] container below.
	 *
	 * @param int $post_id Current post id (excluded from search results).
	 * @return void
	 */
	private function render_translation_search( $post_id ) {
		$attributes = array(
			'data-wakalang-translation-search' => '1',
			'data-ajax-url'                    => admin_url( 'admin-ajax.php' ),
			'data-action'                      => TranslationCandidateSearchController::AJAX_ACTION,
			'data-nonce'                       => wp_create_nonce( TranslationCandidateSearchController::NONCE_ACTION ),
			'data-exclude'                     => (string) (int) $post_id,
			'data-language-field'              => 'wakalang-language',
			'data-target-field'                => 'wakalang-link-post',
			'data-i18n-searching'              => __( 'Searching…', 'wakalang' ),
			'data-i18n-error'                  => __( 'Something went wrong. Try again.', 'wakalang' ),
			'data-i18n-no-results'             => __( 'No matching posts found.', 'wakalang' ),
			/* translators: %s: number of search results. */
			'data-i18n-results-template'       => __( '%s results found.', 'wakalang' ),
			/* translators: %s: selected post title and language. */
			'data-i18n-selected-template'      => __( 'Selected: %s', 'wakalang' ),
			'data-i18n-clear'                  => __( 'Clear selection', 'wakalang' ),
			'data-i18n-conflict'               => __( 'The selected language already has a different post in that group; saving will not change the link.', 'wakalang' ),
		);

		echo '<div class="wakalang-translation-search"';
		foreach ( $attributes as $name => $value ) {
			printf( ' %s="%s"', esc_attr( $name ), esc_attr( $value ) );
		}
		echo '>';

		echo '<p><label for="wakalang-translation-search-input"><strong>' . esc_html__( 'Link an existing translation', 'wakalang' ) . '</strong></label></p>';

		echo '<p class="wakalang-translation-search__query">';
		echo '<input type="text" id="wakalang-translation-search-input" class="widefat" autocomplete="off" placeholder="' . esc_attr__( 'Search by title or post ID…', 'wakalang' ) . '" aria-describedby="wakalang-translation-search-status" />';
		echo '</p>';

		echo '<p class="wakalang-translation-search__filters">';
		echo '<label class="screen-reader-text" for="wakalang-translation-search-language">' . esc_html__( 'Filter by language', 'wakalang' ) . '</label>';
		echo '<select id="wakalang-translation-search-language"><option value="">' . esc_html__( 'Any language', 'wakalang' ) . '</option>';
		foreach ( $this->languages->enabled() as $language ) {
			printf( '<option value="%s">%s</option>', esc_attr( $language->code() ), esc_html( $language->display_name() ) );
		}
		echo '</select> ';

		echo '<label class="screen-reader-text" for="wakalang-translation-search-post-type">' . esc_html__( 'Filter by post type', 'wakalang' ) . '</label>';
		echo '<select id="wakalang-translation-search-post-type"><option value="">' . esc_html__( 'Any post type', 'wakalang' ) . '</option>';
		foreach ( $this->post_types->all() as $type ) {
			printf( '<option value="%s">%s</option>', esc_attr( $type ), esc_html( $this->post_types->label( $type ) ) );
		}
		echo '</select> ';

		echo '<label class="screen-reader-text" for="wakalang-translation-search-status-filter">' . esc_html__( 'Filter by status', 'wakalang' ) . '</label>';
		echo '<select id="wakalang-translation-search-status-filter"><option value="">' . esc_html__( 'Any status', 'wakalang' ) . '</option>';
		foreach ( $this->status_choices() as $status => $label ) {
			printf( '<option value="%s">%s</option>', esc_attr( $status ), esc_html( $label ) );
		}
		echo '</select>';
		echo '</p>';

		echo '<div id="wakalang-translation-search-status" class="wakalang-translation-search__status" role="status" aria-live="polite"></div>';
		echo '<ul class="wakalang-translation-search__results" aria-label="' . esc_attr__( 'Search results', 'wakalang' ) . '"></ul>';
		echo '<div class="wakalang-translation-search__selected" aria-live="polite"></div>';

		echo '</div>';
	}

	/**
	 * Status filter choices: one entry per {@see TranslationCandidateFinder::ALLOWED_STATUSES},
	 * labeled with WordPress core's own (already-translated) status labels
	 * rather than a second, wakalang-owned copy of the same five strings.
	 *
	 * @return array<string,string>
	 */
	private function status_choices() {
		$choices = array();
		foreach ( TranslationCandidateFinder::ALLOWED_STATUSES as $status ) {
			$object             = get_post_status_object( $status );
			$choices[ $status ] = ( $object && ! empty( $object->label ) ) ? (string) $object->label : $status;
		}

		return $choices;
	}

	/**
	 * Persist the language / group link on save.
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	public function save( $post_id ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified inside should_save().
		if ( ! $this->should_save( (int) $post_id, wp_unslash( $_POST ) ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified inside should_save().
		$language = isset( $_POST['wakalang_language'] ) ? LanguageValidator::sanitize_code( wp_unslash( $_POST['wakalang_language'] ) ) : '';
		if ( ! $this->languages->is_valid_code( $language ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified inside should_save().
		$raw_group = isset( $_POST['wakalang_group_id'] ) ? TranslationGroupResolver::sanitize_group_id( wp_unslash( $_POST['wakalang_group_id'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified inside should_save().
		$link_post = isset( $_POST['wakalang_link_post'] ) ? (int) $_POST['wakalang_link_post'] : 0;

		$group_id = $this->target_group_for( $raw_group, $link_post, (int) $post_id );

		// The group's default-language member as the source (issue #725): a
		// manual link never had a way to record where a translation came from,
		// so every GUI-linked row's source_language_code stayed NULL forever
		// (and was reset to NULL on every re-save, since save() runs on every
		// save_post). Recomputed fresh from current group membership on every
		// save rather than only once, so it self-heals as the group evolves.
		$source_language = TranslationGroupResolver::resolve_source_language(
			$this->translations,
			'post',
			$group_id,
			$this->languages->default_code(),
			$language,
			(int) $post_id
		);

		$this->translations->link( 'post', (int) $post_id, $language, $group_id, get_post_type( (int) $post_id ), $source_language );
	}

	/**
	 * Resolve the group the post should join: an existing post's group (when a
	 * valid `wakalang_link_post` is given), else the validated hidden group id.
	 *
	 * @param string $raw_group       Hidden group-id field value.
	 * @param int    $link_post       "Link existing post" field value.
	 * @param int    $current_post_id Post being saved.
	 * @return string|null
	 */
	public function target_group_for( $raw_group, $link_post, $current_post_id ) {
		return TranslationGroupResolver::resolve_target_group( $this->translations, 'post', $raw_group, $link_post, $current_post_id );
	}

	/**
	 * Whether the save handler should act (pure; takes the unslashed POST data).
	 *
	 * @param int                 $post_id   Post id.
	 * @param array<string,mixed> $post_data Unslashed $_POST.
	 * @return bool
	 */
	public function should_save( $post_id, array $post_data ) {
		if ( empty( $post_data[ self::NONCE ] ) || ! wp_verify_nonce( sanitize_text_field( $post_data[ self::NONCE ] ), self::NONCE ) ) {
			return false;
		}

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return false;
		}

		if ( wp_is_post_revision( $post_id ) ) {
			return false;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return false;
		}

		return ! empty( $post_data['wakalang_language'] );
	}

	/**
	 * Create a draft translation in the source post's group and redirect to it.
	 *
	 * @return void
	 */
	public function handle_create_translation() {
		check_admin_referer( self::CREATE_NONCE );

		$source_id = isset( $_GET['source_post'] ) ? (int) $_GET['source_post'] : 0;
		$target    = isset( $_GET['target_language'] ) ? sanitize_key( wp_unslash( $_GET['target_language'] ) ) : '';

		if ( ! current_user_can( 'edit_post', $source_id ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'wakalang' ) );
		}

		// The shared service owns the draft-and-link logic (validation, group prep,
		// insert, link); the meta box keeps only the admin boundary. On any failure
		// we send the editor back to the source post (admin_url() as a last resort).
		$result   = $this->draft_service->create_draft( $source_id, $target );
		$redirect = is_wp_error( $result )
			? get_edit_post_link( $source_id, 'url' )
			: get_edit_post_link( (int) $result, 'url' );

		wp_safe_redirect( $redirect ? $redirect : admin_url() );
		exit;
	}

	/**
	 * Remove the post from its translation group and redirect back to it.
	 *
	 * @return void
	 */
	public function handle_unlink_translation() {
		check_admin_referer( self::UNLINK_NONCE );

		$post_id = isset( $_GET['post'] ) ? (int) $_GET['post'] : 0;

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'wakalang' ) );
		}

		$this->translations->unlink( 'post', $post_id );

		$redirect = get_edit_post_link( $post_id, 'url' );
		wp_safe_redirect( $redirect ? $redirect : admin_url() );
		exit;
	}
}
