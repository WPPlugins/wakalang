<?php
/**
 * Synchronize translated post terms from the main-language post.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Mirrors grouped taxonomy terms from the main-language post to its translations.
 *
 * This is the term-mirroring domain core, driven by the `set_object_terms` hook.
 * The REST transport stages live in {@see RestCategorySync} and the category
 * picker hiding in {@see CategoryPickerFilter}; both delegate back to this shared
 * instance, so the recursion guard ({@see $syncing}) is held in one place.
 */
class PostTermSync {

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
	 * Recursion guard while applying terms to translated posts.
	 *
	 * @var bool
	 */
	private $syncing = false;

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
	 * Hook into taxonomy assignment updates.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'set_object_terms', array( $this, 'handle_sync' ), 10, 6 );
	}

	/**
	 * Action callback wrapper that reports a failed sync without returning a
	 * value to WordPress's action dispatcher.
	 *
	 * @param int                       $object_id  Post id.
	 * @param array<int,int|string>|int $terms Terms passed to WordPress.
	 * @param array<int>                $tt_ids     Term-taxonomy ids.
	 * @param string                    $taxonomy   Taxonomy name.
	 * @param bool                      $append     Whether terms were appended.
	 * @param array<int>                $old_tt_ids Previous term-taxonomy ids.
	 * @return void
	 */
	public function handle_sync( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ) {
		$result = $this->sync( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids );
		if ( is_wp_error( $result ) ) {
			do_action( 'wakalang_term_sync_failed', $result, (int) $object_id, (string) $taxonomy );
		}
	}

	/**
	 * Synchronize terms from a main-language post to translated posts.
	 *
	 * @param int                       $object_id  Post id.
	 * @param array<int,int|string>|int $terms Terms passed to WordPress.
	 * @param array<int>                $tt_ids     Term-taxonomy ids.
	 * @param string                    $taxonomy   Taxonomy name.
	 * @param bool                      $append     Whether terms were appended.
	 * @param array<int>                $old_tt_ids Previous term-taxonomy ids.
	 * @return \WP_Error|null A sync error, when a target taxonomy assignment fails.
	 */
	public function sync( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ) {
		unset( $terms, $tt_ids, $append, $old_tt_ids );

		if ( $this->syncing ) {
			return null;
		}

		$post_id = (int) $object_id;
		if ( $post_id <= 0 || '' === (string) $taxonomy ) {
			return null;
		}

		$source_terms = $this->assigned_term_ids( $post_id, (string) $taxonomy );
		if ( null === $source_terms ) {
			return null;
		}

		return $this->sync_category_ids( $post_id, (string) $taxonomy, $source_terms );
	}

	/**
	 * Synchronize the supplied category ids for a source post.
	 *
	 * @internal Entry point for {@see RestCategorySync}; not a public extension point.
	 *
	 * @param int    $post_id      Source post id.
	 * @param string $taxonomy     Taxonomy name.
	 * @param int[]  $source_terms Source term ids.
	 * @return \WP_Error|null A sync error, when a target taxonomy assignment fails.
	 */
	public function sync_category_ids( $post_id, $taxonomy, array $source_terms ) {
		$source = $this->translations->find_for_object( 'post', (int) $post_id );
		if ( null === $source ) {
			return null;
		}

		if ( $source->language_code() !== $this->main_language_code() ) {
			return $this->restore_categories_from_main_post( $source, (string) $taxonomy );
		}

		$targets = $this->target_posts( $source );

		if ( ! empty( $targets ) ) {
			$this->syncing = true;
			try {
				foreach ( $targets as $target ) {
					$mapped = $this->translated_term_ids( $source_terms, (string) $taxonomy, $target->language_code() );
					$terms  = $this->target_term_ids( $target->object_id(), (string) $taxonomy, $mapped );

					if ( null !== $terms ) {
						$result = wp_set_object_terms( $target->object_id(), $terms, (string) $taxonomy, false );
						if ( is_wp_error( $result ) ) {
							return $result;
						}
					}
				}
			} finally {
				$this->syncing = false;
			}

			return null;
		}

		return null;
	}

	/**
	 * Backfill grouped categories from the main-language member in the group.
	 *
	 * @internal Entry point for {@see RestCategorySync}; not a public extension point.
	 *
	 * @param int $post_id Post id.
	 * @return \WP_Error|null A sync error, when the assignment fails.
	 */
	public function sync_group_categories_for_post( $post_id ) {
		$link = $this->translations->find_for_object( 'post', (int) $post_id );
		if ( null === $link ) {
			return null;
		}

		if ( $link->language_code() !== $this->main_language_code() ) {
			return $this->restore_categories_from_main_post( $link, 'category' );
		}

		$terms = $this->assigned_term_ids( (int) $post_id, 'category' );
		if ( null !== $terms ) {
			return $this->sync_category_ids( (int) $post_id, 'category', $terms );
		}

		return null;
	}

	/**
	 * Translated posts in the same group and post type as the source.
	 *
	 * @param TranslationLink $source Source post link.
	 * @return TranslationLink[]
	 */
	private function target_posts( TranslationLink $source ) {
		$targets = array();

		foreach ( $this->translations->translations_in_group( $source->group_id() ) as $member ) {
			if ( 'post' !== $member->object_type() ) {
				continue;
			}

			if ( $member->object_id() === $source->object_id() ) {
				continue;
			}

			if (
				null !== $member->object_subtype()
				&& null !== $source->object_subtype()
				&& $member->object_subtype() !== $source->object_subtype()
			) {
				continue;
			}

			$targets[] = $member;
		}

		return $targets;
	}

	/**
	 * Restore a translated post's grouped categories from the main-language post.
	 *
	 * @param TranslationLink $target   Translated post link.
	 * @param string          $taxonomy Taxonomy name.
	 * @return \WP_Error|null A sync error, when the assignment fails.
	 */
	private function restore_categories_from_main_post( TranslationLink $target, $taxonomy ) {
		if ( 'category' !== (string) $taxonomy ) {
			return null;
		}

		$main = $this->translations->find_in_group_by_language( $target->group_id(), 'post', $this->main_language_code() );
		if ( null === $main || 'post' !== $main->object_type() || $main->object_id() === $target->object_id() ) {
			return null;
		}

		if (
			null !== $main->object_subtype()
			&& null !== $target->object_subtype()
			&& $main->object_subtype() !== $target->object_subtype()
		) {
			return null;
		}

		$main_terms = $this->assigned_term_ids( $main->object_id(), (string) $taxonomy );
		if ( null === $main_terms ) {
			return null;
		}

		$mapped = $this->translated_term_ids( $main_terms, (string) $taxonomy, $target->language_code() );
		$terms  = $this->target_term_ids( $target->object_id(), (string) $taxonomy, $mapped );
		if ( null === $terms ) {
			return null;
		}

		$this->syncing = true;
		try {
			$result = wp_set_object_terms( $target->object_id(), $terms, (string) $taxonomy, false );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		} finally {
			$this->syncing = false;
		}

		return null;
	}

	/**
	 * Translate main-language term ids to term ids for a target language.
	 *
	 * @param int[]  $source_terms Source term ids.
	 * @param string $taxonomy     Taxonomy name.
	 * @param string $language     Target language code.
	 * @return int[]
	 */
	public function translated_term_ids( array $source_terms, $taxonomy, $language ) {
		$ids = array();

		foreach ( $source_terms as $source_term_id ) {
			$link = $this->translations->find_for_object( 'term', (int) $source_term_id );
			if ( null === $link ) {
				continue;
			}

			if ( $link->object_subtype() !== (string) $taxonomy ) {
				continue;
			}

			$target = $this->translations->find_in_group_by_language( $link->group_id(), 'term', (string) $language );
			if ( null === $target || $target->object_subtype() !== (string) $taxonomy ) {
				continue;
			}

			$ids[] = $target->object_id();
		}

		return array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
	}

	/**
	 * Existing target terms with WakaLang-managed translated terms replaced.
	 *
	 * @param int    $post_id    Target post id.
	 * @param string $taxonomy   Taxonomy name.
	 * @param int[]  $translated Translated term ids to apply.
	 * @return int[]|null
	 */
	private function target_term_ids( $post_id, $taxonomy, array $translated ) {
		$existing = $this->assigned_term_ids( (int) $post_id, (string) $taxonomy );
		if ( null === $existing ) {
			return null;
		}

		$preserved = array();
		foreach ( $existing as $term_id ) {
			if ( ! $this->is_managed_translated_term( (int) $term_id, (string) $taxonomy ) ) {
				$preserved[] = (int) $term_id;
			}
		}

		return array_values( array_unique( array_merge( $preserved, $translated ) ) );
	}

	/**
	 * Whether a term belongs to a group controlled by the main-language term.
	 *
	 * @param int    $term_id  Term id.
	 * @param string $taxonomy Taxonomy name.
	 * @return bool
	 */
	private function is_managed_translated_term( $term_id, $taxonomy ) {
		$link = $this->translations->find_for_object( 'term', (int) $term_id );
		if ( null === $link || $link->object_subtype() !== (string) $taxonomy ) {
			return false;
		}

		return null !== $this->translations->find_in_group_by_language( $link->group_id(), 'term', $this->main_language_code() );
	}

	/**
	 * Assigned term ids, or null when WordPress reports an error.
	 *
	 * @internal Shared with {@see RestCategorySync}; not a public extension point.
	 *
	 * @param int    $post_id  Post id.
	 * @param string $taxonomy Taxonomy name.
	 * @return int[]|null
	 */
	public function assigned_term_ids( $post_id, $taxonomy ) {
		$terms = wp_get_object_terms(
			(int) $post_id,
			(string) $taxonomy,
			array(
				'fields'          => 'ids',
				// This is an internal assignment read, not a picker query. The
				// CategoryPickerFilter hides non-main terms from REST/editor
				// selectors; applying that filter here would make an Ability-created
				// draft lose the source term before it can be mapped.
				'suppress_filter' => true,
			)
		);

		if ( is_wp_error( $terms ) ) {
			return null;
		}

		return array_values( array_unique( array_filter( array_map( 'intval', (array) $terms ) ) ) );
	}

	/**
	 * WakaLang language matching the WordPress site locale.
	 *
	 * @return string
	 */
	private function main_language_code() {
		return $this->languages->main_code();
	}
}
