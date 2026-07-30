<?php
/**
 * Post-editor meta box for assigning grouped categories.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Language\LanguageRepository;
use WakaLang\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Shows one category checkbox per WakaLang term translation group and stores the
 * language-specific term that matches the edited post.
 *
 * This class does not self-register: its visible UI is rendered as a section of
 * the unified {@see EditorMetaBox}, and its save / asset hooks are wired centrally
 * in {@see \WakaLang\Plugin::boot()}.
 */
class PostCategoryMetaBox {

	const NONCE         = 'wakalang_post_categories';
	const SCRIPT_HANDLE = 'wakalang-post-category-sync';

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
	 * Render grouped category checkboxes.
	 *
	 * @param \WP_Post $post Current post.
	 * @return void
	 */
	public function render( $post ) {
		$post_id     = (int) $post->ID;
		$assigned    = $this->representative_assigned_terms( $post_id );
		$categories  = $this->representative_terms();
		$has_terms   = ! empty( $categories );
		$language    = $this->post_language_code( $post_id );
		$is_readonly = $this->is_controlled_translation_post( $post_id );

		wp_nonce_field( self::NONCE, self::NONCE );
		echo '<input type="hidden" name="wakalang_category_terms_present" value="1" />';

		if ( ! $has_terms ) {
			echo '<p class="description">' . esc_html__( 'No categories are available.', 'wakalang' ) . '</p>';
			return;
		}

		if ( $is_readonly ) {
			$this->render_readonly_notice( $post_id );
		} else {
			printf(
				'<p class="description">%s</p>',
				esc_html(
					sprintf(
						/* translators: %s: post language code. */
						__( 'Select the shared WakaLang category group. The saved post receives the matching %s category when that translation exists.', 'wakalang' ),
						$language
					)
				)
			);
		}

		echo '<ul class="categorychecklist form-no-clear">';
		foreach ( $categories as $category ) {
			$term_id        = (int) $category->term_id;
			$target_term_id = $this->term_id_for_post_language( $term_id, $language );
			$group_terms    = implode( ',', array_map( 'intval', $this->group_term_ids( $term_id ) ) );
			$is_managed     = $this->is_managed_category_term( $term_id );
			printf(
				'<li><label><input type="checkbox" name="wakalang_category_terms[]" value="%1$s"%2$s data-wakalang-target-term="%3$s" data-wakalang-group-terms="%4$s" data-wakalang-managed="%5$d"%6$s /> %7$s</label></li>',
				esc_attr( (string) $term_id ),
				checked( in_array( $term_id, $assigned, true ), true, false ),
				esc_attr( (string) $target_term_id ),
				esc_attr( $group_terms ),
				$is_managed ? 1 : 0,
				( $is_readonly && $is_managed ) ? ' disabled="disabled"' : '',
				esc_html( $category->name )
			);
		}
		echo '</ul>';
	}

	/**
	 * Enqueue the editor category-sync script on the post editor screens.
	 *
	 * The script (assets/admin/post-category-sync.js) keeps the block editor's
	 * canonical categories state aligned with the grouped checkboxes and locks
	 * managed inputs on controlled translations. It is a static asset: the
	 * read-only state is derived from the rendered `.wakalang-category-sync-notice`
	 * element, so no per-post data needs to be localized. It self-guards (no-op
	 * without the WakaLang category box), so gating on the editor hook suffix is
	 * enough.
	 *
	 * @param string $hook_suffix Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_assets( $hook_suffix ) {
		if ( ! in_array( (string) $hook_suffix, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}

		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			plugins_url( 'assets/admin/post-category-sync.js', WAKALANG_PLUGIN_FILE ),
			array(),
			defined( 'WAKALANG_VERSION' ) ? WAKALANG_VERSION : false,
			true
		);
	}

	/**
	 * Save selected grouped categories.
	 *
	 * @param int $post_id Current post id.
	 * @return \WP_Error|null A category assignment error, when WordPress rejects the write.
	 */
	public function save( $post_id ) {
		if ( ! $this->should_save( (int) $post_id, wp_unslash( $_POST ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- should_save() verifies the nonce.
			return null;
		}

		if ( $this->is_controlled_translation_post( (int) $post_id ) ) {
			return $this->restore_categories_from_main_post( (int) $post_id );
		}

		$selected = isset( $_POST['wakalang_category_terms'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- should_save() verifies the nonce.
			? array_map( 'absint', (array) wp_unslash( $_POST['wakalang_category_terms'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- should_save() verifies the nonce.
			: array();
		$term_ids = array();
		foreach ( $selected as $term_id ) {
			$term_id = (int) $term_id;
			if ( $term_id > 0 ) {
				$term_ids[] = $this->term_id_for_post_language( $term_id, $this->post_language_code( (int) $post_id ) );
			}
		}

		$existing = wp_get_object_terms(
			(int) $post_id,
			'category',
			array(
				'fields' => 'ids',
			)
		);

		if ( is_wp_error( $existing ) ) {
			return null;
		}

		$preserved = array();
		foreach ( (array) $existing as $term_id ) {
			if ( ! $this->is_managed_category_term( (int) $term_id ) ) {
				$preserved[] = (int) $term_id;
			}
		}

		$result = wp_set_object_terms( (int) $post_id, array_values( array_unique( array_merge( $preserved, array_filter( array_map( 'intval', $term_ids ) ) ) ) ), 'category', false );

		return is_wp_error( $result ) ? $result : null;
	}

	/**
	 * Action callback wrapper that emits a typed failure signal for the admin
	 * save path without returning a value to WordPress's action dispatcher.
	 *
	 * @param int $post_id Current post id.
	 * @return void
	 */
	public function handle_save( $post_id ) {
		$result = $this->save( $post_id );
		if ( is_wp_error( $result ) ) {
			do_action( 'wakalang_term_sync_failed', $result, (int) $post_id, 'category' );
		}
	}

	/**
	 * Whether the current save request should write category terms.
	 *
	 * @param int                 $post_id Current post id.
	 * @param array<string,mixed> $post    Request payload.
	 * @return bool
	 */
	public function should_save( $post_id, array $post ) {
		if ( empty( $post[ self::NONCE ] ) || ! wp_verify_nonce( sanitize_text_field( $post[ self::NONCE ] ), self::NONCE ) ) {
			return false;
		}

		if ( empty( $post['wakalang_category_terms_present'] ) ) {
			return false;
		}

		if ( wp_is_post_revision( $post_id ) ) {
			return false;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return false;
		}

		return 'post' === get_post_type( $post_id );
	}

	/**
	 * One display term per WakaLang category translation group.
	 *
	 * @return object[]
	 */
	private function representative_terms() {
		$terms = get_terms(
			array(
				'taxonomy'   => 'category',
				'hide_empty' => false,
			)
		);

		if ( is_wp_error( $terms ) ) {
			return array();
		}

		$seen_groups = array();
		$results     = array();
		foreach ( $terms as $term ) {
			$representative = $this->representative_term( (int) $term->term_id, $seen_groups );
			if ( null !== $representative ) {
				$results[] = $representative;
			}
		}

		return $results;
	}

	/**
	 * Main-language representative for a managed term group.
	 *
	 * @param int                $term_id     Term id.
	 * @param array<string,bool> $seen_groups Group ids already rendered.
	 * @return object|null
	 */
	private function representative_term( $term_id, array &$seen_groups ) {
		$link = $this->translations->find_for_object( 'term', $term_id );
		if ( null === $link || 'category' !== $link->object_subtype() ) {
			return null;
		}

		if ( isset( $seen_groups[ $link->group_id() ] ) ) {
			return null;
		}
		$seen_groups[ $link->group_id() ] = true;

		$main = $this->translations->find_in_group_by_language( $link->group_id(), 'term', $this->main_language_code() );
		if ( null !== $main && 'category' === $main->object_subtype() ) {
			$term = get_term( $main->object_id(), 'category' );
			if ( ! is_wp_error( $term ) ) {
				return $term;
			}
		}

		return null;
	}

	/**
	 * Assigned categories converted to their displayed representative ids.
	 *
	 * @param int $post_id Post id.
	 * @return int[]
	 */
	private function representative_assigned_terms( $post_id ) {
		$terms = wp_get_object_terms(
			$post_id,
			'category',
			array(
				'fields' => 'ids',
			)
		);

		if ( is_wp_error( $terms ) ) {
			return array();
		}

		$assigned = array();
		foreach ( (array) $terms as $term_id ) {
			$assigned[] = $this->representative_term_id( (int) $term_id );
		}

		return array_values( array_unique( $assigned ) );
	}

	/**
	 * Render the controlled-translation notice.
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	private function render_readonly_notice( $post_id ) {
		$link = $this->main_post_link_for( (int) $post_id );
		$text = __( 'Categories are synced from the main-language post. Edit categories on the main-language post to change this translation.', 'wakalang' );

		echo '<p class="description wakalang-category-sync-notice"><strong>' . esc_html__( 'Synced from the main-language post.', 'wakalang' ) . '</strong><br />';
		echo esc_html( $text );
		if ( null !== $link ) {
			$edit = get_edit_post_link( $link->object_id() );
			if ( $edit ) {
				printf(
					' <a href="%1$s">%2$s</a>',
					esc_url( $edit ),
					esc_html__( 'Edit main-language post', 'wakalang' )
				);
			}
		}
		echo '</p>';
	}

	/**
	 * Main-language representative id for an assigned term.
	 *
	 * @param int $term_id Term id.
	 * @return int
	 */
	private function representative_term_id( $term_id ) {
		$link = $this->translations->find_for_object( 'term', $term_id );
		if ( null === $link || 'category' !== $link->object_subtype() ) {
			return $term_id;
		}

		$main = $this->translations->find_in_group_by_language( $link->group_id(), 'term', $this->main_language_code() );
		return ( null !== $main && 'category' === $main->object_subtype() ) ? $main->object_id() : $term_id;
	}

	/**
	 * Translate a selected representative term into the edited post's language.
	 *
	 * @param int    $term_id       Representative term id.
	 * @param string $language_code Target language code.
	 * @return int
	 */
	private function term_id_for_post_language( $term_id, $language_code ) {
		$link = $this->translations->find_for_object( 'term', $term_id );
		if ( null === $link || 'category' !== $link->object_subtype() ) {
			return $term_id;
		}

		$target = $this->translations->find_in_group_by_language( $link->group_id(), 'term', $language_code );
		return ( null !== $target && 'category' === $target->object_subtype() ) ? $target->object_id() : $term_id;
	}

	/**
	 * Category term ids that belong to the selected term's translation group.
	 *
	 * @param int $term_id Representative term id.
	 * @return int[]
	 */
	private function group_term_ids( $term_id ) {
		$link = $this->translations->find_for_object( 'term', $term_id );
		if ( null === $link || 'category' !== $link->object_subtype() ) {
			return array( $term_id );
		}

		$ids = array();
		foreach ( $this->translations->translations_in_group( $link->group_id() ) as $member ) {
			if ( 'term' === $member->object_type() && 'category' === $member->object_subtype() ) {
				$ids[] = $member->object_id();
			}
		}

		return empty( $ids ) ? array( $term_id ) : array_values( array_unique( $ids ) );
	}

	/**
	 * Whether a category is controlled by a WakaLang translation group.
	 *
	 * @param int $term_id Term id.
	 * @return bool
	 */
	private function is_managed_category_term( $term_id ) {
		$link = $this->translations->find_for_object( 'term', (int) $term_id );
		if ( null === $link || 'category' !== $link->object_subtype() ) {
			return false;
		}

		return null !== $this->translations->find_in_group_by_language( $link->group_id(), 'term', $this->main_language_code() );
	}

	/**
	 * Whether this post receives categories from the main-language post.
	 *
	 * @param int $post_id Post id.
	 * @return bool
	 */
	private function is_controlled_translation_post( $post_id ) {
		$link = $this->translations->find_for_object( 'post', (int) $post_id );
		if ( null === $link || $link->language_code() === $this->main_language_code() ) {
			return false;
		}

		return null !== $this->main_post_link_for( (int) $post_id );
	}

	/**
	 * Main-language post link for a translated post.
	 *
	 * @param int $post_id Translated post id.
	 * @return \WakaLang\Translation\TranslationLink|null
	 */
	private function main_post_link_for( $post_id ) {
		$link = $this->translations->find_for_object( 'post', (int) $post_id );
		if ( null === $link ) {
			return null;
		}

		$main = $this->translations->find_in_group_by_language( $link->group_id(), 'post', $this->main_language_code() );
		if ( null === $main || $main->object_id() === (int) $post_id ) {
			return null;
		}

		if (
			null !== $main->object_subtype()
			&& null !== $link->object_subtype()
			&& $main->object_subtype() !== $link->object_subtype()
		) {
			return null;
		}

		return $main;
	}

	/**
	 * Restore a translated post's category terms from the main-language post.
	 *
	 * @param int $post_id Translated post id.
	 * @return \WP_Error|null A category assignment error, when WordPress rejects the write.
	 */
	private function restore_categories_from_main_post( $post_id ) {
		$link = $this->translations->find_for_object( 'post', (int) $post_id );
		$main = $this->main_post_link_for( (int) $post_id );
		if ( null === $link || null === $main ) {
			return null;
		}

		$terms = wp_get_object_terms(
			$main->object_id(),
			'category',
			array(
				'fields' => 'ids',
			)
		);

		if ( is_wp_error( $terms ) ) {
			return null;
		}

		$mapped = array();
		foreach ( (array) $terms as $term_id ) {
			if ( $this->is_managed_category_term( (int) $term_id ) ) {
				$mapped[] = $this->term_id_for_post_language( (int) $term_id, $link->language_code() );
			}
		}

		$existing = wp_get_object_terms(
			(int) $post_id,
			'category',
			array(
				'fields' => 'ids',
			)
		);

		if ( is_wp_error( $existing ) ) {
			return null;
		}

		$preserved = array();
		foreach ( (array) $existing as $term_id ) {
			if ( ! $this->is_managed_category_term( (int) $term_id ) ) {
				$preserved[] = (int) $term_id;
			}
		}

		$result = wp_set_object_terms( (int) $post_id, array_values( array_unique( array_merge( $preserved, array_filter( array_map( 'intval', $mapped ) ) ) ) ), 'category', false );

		return is_wp_error( $result ) ? $result : null;
	}

	/**
	 * The language code of the edited post.
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	private function post_language_code( $post_id ) {
		$link = $this->translations->find_for_object( 'post', (int) $post_id );
		return null !== $link ? $link->language_code() : $this->languages->default_code();
	}

	/**
	 * Main language code for representative term labels.
	 *
	 * @return string
	 */
	private function main_language_code() {
		return $this->languages->main_code();
	}
}
