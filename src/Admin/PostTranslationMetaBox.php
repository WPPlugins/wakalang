<?php
/**
 * Post-editor meta box for linking a post to a translation group.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Language\Flag;
use WakaLang\Language\LanguageRepository;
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
 */
class PostTranslationMetaBox {

	const NONCE         = 'wakalang_post_translation';
	const CREATE_NONCE  = 'wakalang_create_translation';
	const CREATE_ACTION = 'wakalang_create_translation';
	const UNLINK_NONCE  = 'wakalang_unlink_translation';
	const UNLINK_ACTION = 'wakalang_unlink_translation';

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
	 * Constructor.
	 *
	 * @param TranslationRepository $translations Translation links repository.
	 * @param LanguageRepository    $languages    Language registry.
	 */
	public function __construct( TranslationRepository $translations, LanguageRepository $languages ) {
		$this->translations = $translations;
		$this->languages    = $languages;
	}

	/**
	 * Hook into the post editor.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ) );
		add_action( 'save_post', array( $this, 'save' ) );
		add_action( 'admin_post_' . self::CREATE_ACTION, array( $this, 'handle_create_translation' ) );
		add_action( 'admin_post_' . self::UNLINK_ACTION, array( $this, 'handle_unlink_translation' ) );
	}

	/**
	 * Register the meta box on the supported post types.
	 *
	 * @return void
	 */
	public function add_meta_box() {
		foreach ( array( 'post', 'page' ) as $post_type ) {
			add_meta_box(
				'wakalang-translations',
				__( 'WakaLang — Translations', 'wakalang' ),
				array( $this, 'render' ),
				$post_type,
				'side'
			);
		}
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

		if ( '' !== $group_id ) {
			$this->render_group( $group_id, $post_id );
			$this->render_unlink( $post_id );
		} else {
			echo '<p class="description">' . esc_html__( 'Save the post to start a translation group.', 'wakalang' ) . '</p>';
		}

		echo '<p class="description">' . esc_html__( 'Each translated post keeps its own WordPress slug; WakaLang resolves switcher, hreflang and internal links to that translated permalink.', 'wakalang' ) . '</p>';

		$this->render_link_existing();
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
		);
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
		$flag = Flag::for_language( $language );

		return esc_html( '' === $flag ? $language->display_name() : $flag );
	}

	/**
	 * Build a nonce-protected "create translation" link (returns escaped HTML).
	 *
	 * @param int    $post_id Source post id.
	 * @param string $code    Target language code.
	 * @return string
	 */
	private function create_link( $post_id, $code ) {
		$url = wp_nonce_url(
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

		echo '<p><a href="' . esc_url( $url ) . '" class="button-link button-link-delete">'
			. esc_html__( 'Unlink from translation group', 'wakalang' ) . '</a></p>';
	}

	/**
	 * Render the "link an existing post" field (applied on Save).
	 *
	 * @return void
	 */
	private function render_link_existing() {
		echo '<details class="wakalang-link-existing-post"><summary>' . esc_html__( 'Advanced: link an existing post', 'wakalang' ) . '</summary>';
		echo '<p><label for="wakalang-link-post"><strong>' . esc_html__( 'Existing post ID', 'wakalang' ) . '</strong></label><br />';
		echo '<input type="number" min="1" step="1" class="widefat" id="wakalang-link-post" name="wakalang_link_post" value="" />';
		echo '<span class="description">' . esc_html__( "Enter another post's ID to join its translation group when you save.", 'wakalang' ) . '</span></p>';
		echo '</details>';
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
		$language = isset( $_POST['wakalang_language'] ) ? sanitize_key( wp_unslash( $_POST['wakalang_language'] ) ) : '';
		if ( ! $this->languages->is_valid_code( $language ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified inside should_save().
		$raw_group = isset( $_POST['wakalang_group_id'] ) ? sanitize_text_field( wp_unslash( $_POST['wakalang_group_id'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified inside should_save().
		$link_post = isset( $_POST['wakalang_link_post'] ) ? (int) $_POST['wakalang_link_post'] : 0;

		$group_id = $this->target_group_for( $raw_group, $link_post, (int) $post_id );

		$this->translations->link( 'post', (int) $post_id, $language, $group_id, get_post_type( (int) $post_id ) );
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
		$link_post = $this->valid_link_post( $link_post, (int) $current_post_id );

		if ( $link_post > 0 ) {
			$target = $this->translations->find_for_object( 'post', $link_post );
			if ( null !== $target ) {
				return $target->group_id();
			}
		}

		return $this->valid_group_id( (string) $raw_group );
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

		if ( ! current_user_can( 'edit_post', $source_id ) || ! $this->languages->is_valid_code( $target ) ) {
			wp_die( esc_html__( 'You are not allowed to do that.', 'wakalang' ) );
		}

		$source_post = get_post( $source_id );
		if ( ! $source_post ) {
			wp_die( esc_html__( 'Source post not found.', 'wakalang' ) );
		}

		$source_link = $this->translations->find_for_object( 'post', $source_id );
		$source_lang = $source_link ? $source_link->language_code() : $this->languages->default_code();
		$group_id    = $source_link ? $source_link->group_id() : null;
		$post_type   = (string) $source_post->post_type;

		// Ensure the source itself is linked so the group exists.
		if ( null === $group_id ) {
			$group_id = $this->translations->link( 'post', $source_id, $source_lang, null, $post_type );
		}

		$new_id = wp_insert_post(
			array(
				'post_title'  => $source_post->post_title,
				'post_type'   => $post_type,
				'post_status' => 'draft',
			)
		);

		// wp_insert_post() returns the new id (>0) or 0; no WP_Error without $wp_error.
		if ( $new_id > 0 && null !== $group_id ) {
			$this->translations->link( 'post', (int) $new_id, $target, $group_id, $post_type, $source_lang );
		}

		$redirect = $new_id > 0
			? get_edit_post_link( (int) $new_id, 'url' )
			: get_edit_post_link( $source_id, 'url' );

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

	/**
	 * A positive "link existing post" id that is not the current post, else 0.
	 *
	 * @param int $value           Raw id.
	 * @param int $current_post_id Post being saved.
	 * @return int
	 */
	private function valid_link_post( $value, $current_post_id ) {
		$id = (int) $value;

		return ( $id > 0 && $id !== (int) $current_post_id ) ? $id : 0;
	}

	/**
	 * Validate a UUID v4 group id, returning it or null.
	 *
	 * @param string $value Candidate group id.
	 * @return string|null
	 */
	private function valid_group_id( $value ) {
		$value = (string) $value;

		return preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value )
			? $value
			: null;
	}
}
