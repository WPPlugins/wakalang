<?php
/**
 * The qTranslate-XT post-splitting import (Issue #739).
 *
 * @package WakaLang
 */

namespace WakaLang\Migration;

use WakaLang\Application\TranslationDraftService;
use WakaLang\Infrastructure\TranslatablePostTypes;
use WakaLang\Language\LanguageRepository;
use WakaLang\Translation\PostsCacheInvalidator;
use WakaLang\Translation\TranslationRepository;
use WP_Error;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Splits qTranslate-XT's single multilingual post into one WordPress post per
 * language and links them as a WakaLang translation group.
 *
 * For every translatable post whose title, content or excerpt carries
 * qTranslate-XT tags ({@see QTranslateParser}):
 *
 * - The **original post stays** and becomes the qTranslate-XT default language
 *   (or, when the post has no block in that language, the first language it
 *   has). Its fields are rewritten to that language's text.
 * - Every other language gets a **new post**, created through WakaLang's own
 *   {@see TranslationDraftService} (meta, translated parent and translated terms
 *   copied, linked to the group), then given that language's text, the
 *   original's status, author and dates, and the slug `<original-slug>-<code>`.
 *   Terms that have no WakaLang language are shared, as qTranslate-XT shared them.
 * - The original raw fields are saved once in `_wakalang_qtranslate_original`
 *   (WordPress also keeps a revision), and each new post records its source in
 *   `_wakalang_qtranslate_source`.
 *
 * {@see plan()} is a dry run that writes nothing and reports the posts to split,
 * the posts to create, slug collisions and skips; {@see migrate()} performs it.
 * Both share one walk. A split post no longer carries tags, so a re-run is a
 * no-op for it; a run interrupted half-way reuses the posts it already created.
 * Languages are registered first through {@see Migrator} with its usual
 * conflict handling. A post with a language WakaLang does not (and will not)
 * know is skipped whole, so no language's text is ever dropped.
 *
 * Out of scope: qTranslate-XT term-name translations, menus, widgets, options
 * and custom fields; those keep their tagged values.
 */
class QTranslateImporter {

	/**
	 * Default maximum number of posts split per run.
	 */
	const DEFAULT_LIMIT = 200;

	/**
	 * Maximum candidates scanned per run (bounds a whole-site dry run).
	 */
	const MAX_SCAN = 10000;

	/**
	 * Maximum per-post detail rows in a report.
	 */
	const MAX_DETAILS = 50;

	/**
	 * Post meta holding the original tagged fields.
	 */
	const ORIGINAL_META = '_wakalang_qtranslate_original';

	/**
	 * Post meta on a created post, holding the original post id.
	 */
	const SOURCE_META = '_wakalang_qtranslate_source';

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Translation links repository.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Relationship importer (used for the language registry).
	 *
	 * @var Migrator
	 */
	private $migrator;

	/**
	 * Draft creator shared with the editor's "Create translation".
	 *
	 * @var TranslationDraftService
	 */
	private $drafts;

	/**
	 * Translatable post-type resolver.
	 *
	 * @var TranslatablePostTypes
	 */
	private $post_types;

	/**
	 * The qTranslate-XT language options.
	 *
	 * @var QTranslateLanguageSource
	 */
	private $source;

	/**
	 * Candidate / slug lookups.
	 *
	 * @var QTranslatePostStore
	 */
	private $store;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository            $languages    Language registry.
	 * @param TranslationRepository         $translations Translation links repository.
	 * @param Migrator                      $migrator     Relationship importer.
	 * @param TranslationDraftService       $drafts       Draft creator.
	 * @param TranslatablePostTypes         $post_types   Translatable post types.
	 * @param QTranslateLanguageSource|null $source       qTranslate-XT options; null builds the default.
	 * @param QTranslatePostStore|null      $store        Lookups; null builds the default.
	 */
	public function __construct(
		LanguageRepository $languages,
		TranslationRepository $translations,
		Migrator $migrator,
		TranslationDraftService $drafts,
		TranslatablePostTypes $post_types,
		?QTranslateLanguageSource $source = null,
		?QTranslatePostStore $store = null
	) {
		$this->languages    = $languages;
		$this->translations = $translations;
		$this->migrator     = $migrator;
		$this->drafts       = $drafts;
		$this->post_types   = $post_types;
		$this->source       = null !== $source ? $source : new QTranslateLanguageSource();
		$this->store        = null !== $store ? $store : new QTranslatePostStore();
	}

	/**
	 * Source id, as used by `wp wakalang migrate qtranslate`.
	 *
	 * @return string
	 */
	public function id() {
		return $this->source->id();
	}

	/**
	 * Whether qTranslate-XT options or tagged posts exist on this site.
	 *
	 * @return bool
	 */
	public function is_available() {
		return $this->source->is_available() || ! empty( $this->store->candidate_ids( $this->post_types->all(), 1 ) );
	}

	/**
	 * Preview the split without writing anything.
	 *
	 * @param array<string,mixed> $opts Options (import_languages, limit).
	 * @return array<string,mixed>
	 */
	public function plan( array $opts = array() ) {
		return $this->run( $opts, false );
	}

	/**
	 * Perform the split.
	 *
	 * @param array<string,mixed> $opts Options (import_languages, limit).
	 * @return array<string,mixed>
	 */
	public function migrate( array $opts = array() ) {
		return $this->run( $opts, true );
	}

	/**
	 * Shared walk.
	 *
	 * @param array<string,mixed> $opts    Options.
	 * @param bool                $execute Whether to write.
	 * @return array<string,mixed>
	 */
	private function run( array $opts, $execute ) {
		return PostsCacheInvalidator::defer(
			function () use ( $opts, $execute ) {
				return $this->run_deferred( $opts, (bool) $execute );
			}
		);
	}

	/**
	 * The walk itself.
	 *
	 * @param array<string,mixed> $opts    Options.
	 * @param bool                $execute Whether to write.
	 * @return array<string,mixed>
	 */
	private function run_deferred( array $opts, $execute ) {
		$limit  = isset( $opts['limit'] ) ? max( 0, (int) $opts['limit'] ) : self::DEFAULT_LIMIT;
		$result = array(
			'source'           => $this->source->id(),
			'label'            => $this->source->label(),
			'available'        => true,
			'executed'         => $execute,
			'limit'            => $limit,
			'default_language' => '',
			'languages'        => array(
				'existing'  => array(),
				'imported'  => array(),
				'conflicts' => array(),
			),
			'posts'            => array(
				'total'          => 0,
				'split'          => 0,
				'created'        => 0,
				'skipped'        => 0,
				'failed'         => 0,
				'remaining'      => 0,
				'slug_conflicts' => 0,
				'skip_reasons'   => array(),
			),
			'details'          => array(),
		);

		$post_types = $this->post_types->all();
		$candidates = $this->store->candidate_ids( $post_types, self::MAX_SCAN );

		if ( ! $this->source->is_available() && empty( $candidates ) ) {
			$result['available'] = false;
			return $result;
		}

		$language_opts = array(
			'import_languages' => ! isset( $opts['import_languages'] ) || (bool) $opts['import_languages'],
		);
		$languages     = $execute ? $this->migrator->migrate( $this->source, $language_opts ) : $this->migrator->plan( $this->source, $language_opts );

		$result['languages'] = $languages['languages'];

		$known = array();
		foreach ( $this->languages->all() as $language ) {
			$known[ $language->code() ] = true;
		}
		foreach ( (array) $languages['languages']['imported'] as $code ) {
			$known[ (string) $code ] = true;
		}

		$default = $this->source->default_code();
		if ( '' === $default ) {
			$default = $this->languages->default_code();
		}
		$result['default_language'] = $default;

		// The split re-saves text that is already in the database. KSES (active
		// for a WP-CLI run without --user) would otherwise strip markup the site
		// stored on purpose, so it is suspended for the run and restored after.
		$kses = $execute && false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' ) && function_exists( 'kses_remove_filters' );
		if ( $kses ) {
			kses_remove_filters();
		}

		try {
			foreach ( $candidates as $post_id ) {
				$this->walk_post( (int) $post_id, $default, $known, $limit, $execute, $result );
			}
		} finally {
			if ( $kses ) {
				kses_init_filters();
			}
		}

		return $result;
	}

	/**
	 * Plan (and, when executing, perform) one post's split.
	 *
	 * @param int                 $post_id Post id.
	 * @param string              $default_code Default language code.
	 * @param array<string,bool>  $known        Languages WakaLang knows (or will know).
	 * @param int                 $limit        Posts split per run.
	 * @param bool                $execute      Whether to write.
	 * @param array<string,mixed> $result       Report, updated in place.
	 * @return void
	 */
	private function walk_post( $post_id, $default_code, array $known, $limit, $execute, array &$result ) {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post ) {
			return;
		}

		$fields = array(
			'post_title'   => (string) $post->post_title,
			'post_content' => (string) $post->post_content,
			'post_excerpt' => (string) $post->post_excerpt,
		);

		$present = array();
		foreach ( $fields as $value ) {
			foreach ( QTranslateParser::languages( $value ) as $code ) {
				if ( ! in_array( $code, $present, true ) ) {
					$present[] = $code;
				}
			}
		}

		// The LIKE prefilter is loose: "[:" in prose is not a tag.
		if ( empty( $present ) ) {
			return;
		}

		++$result['posts']['total'];
		$post_type = (string) $post->post_type;

		foreach ( $present as $code ) {
			if ( ! isset( $known[ $code ] ) ) {
				$this->skip( $result, 'unknown_language', $post_id, $post_type );
				return;
			}
		}

		$link = $this->translations->find_for_object( 'post', $post_id );
		if ( null !== $link && $this->has_other_members( $link->group_id(), $post_id ) ) {
			$this->skip( $result, 'already_linked', $post_id, $post_type );
			return;
		}

		$original = in_array( $default_code, $present, true ) ? $default_code : $present[0];
		$others   = array_values( array_diff( $present, array( $original ) ) );

		$base      = (string) $post->post_name;
		$slugs     = array();
		$conflicts = array();
		foreach ( $others as $code ) {
			$slugs[ $code ] = '' !== $base ? $base . '-' . $code : '';
			if ( '' !== $slugs[ $code ] && $this->store->slug_taken( $slugs[ $code ], $post_type ) && ! $this->is_own_split( $slugs[ $code ], $post_type, $post_id ) ) {
				$conflicts[] = $code;
				++$result['posts']['slug_conflicts'];
			}
		}

		if ( $result['posts']['split'] >= $limit ) {
			++$result['posts']['remaining'];
			return;
		}

		$split = array();
		foreach ( $fields as $field => $value ) {
			$split[ $field ] = QTranslateParser::split( $value, $present );
		}

		if ( $execute ) {
			$done = $this->split_post( $post, $split, $original, $others, $slugs );
			if ( is_wp_error( $done ) ) {
				++$result['posts']['failed'];
				$this->detail( $result, $post_id, $post_type, $original, $slugs, $conflicts, (string) $done->get_error_code() );
				return;
			}
		}

		++$result['posts']['split'];
		$result['posts']['created'] += count( $others );
		$this->detail( $result, $post_id, $post_type, $original, $slugs, $conflicts, '' );
	}

	/**
	 * Write one post's split.
	 *
	 * @param WP_Post                            $post     Original post.
	 * @param array<string,array<string,string>> $split    Field => language => text.
	 * @param string                             $original Language kept by the original post.
	 * @param string[]                           $others   Languages to create.
	 * @param array<string,string>               $slugs    Language => planned slug.
	 * @return true|WP_Error
	 */
	private function split_post( WP_Post $post, array $split, $original, array $others, array $slugs ) {
		$post_id   = (int) $post->ID;
		$post_type = (string) $post->post_type;

		if ( '' === get_post_meta( $post_id, self::ORIGINAL_META, true ) ) {
			update_post_meta(
				$post_id,
				self::ORIGINAL_META,
				wp_slash(
					array(
						'post_title'   => (string) $post->post_title,
						'post_content' => (string) $post->post_content,
						'post_excerpt' => (string) $post->post_excerpt,
					)
				)
			);
		}

		$existing = $this->translations->find_for_object( 'post', $post_id );
		$group_id = $this->translations->link( 'post', $post_id, $original, null !== $existing ? $existing->group_id() : null, $post_type );
		if ( null === $group_id ) {
			return new WP_Error( 'wakalang_qtranslate_link_failed' );
		}

		foreach ( $others as $code ) {
			$target = $this->target_post( $group_id, $post_id, $code );
			if ( is_wp_error( $target ) ) {
				return $target;
			}

			$update = array(
				'ID'           => $target,
				'post_title'   => $split['post_title'][ $code ],
				'post_content' => $split['post_content'][ $code ],
				'post_excerpt' => $split['post_excerpt'][ $code ],
				'post_status'  => (string) $post->post_status,
			);
			if ( (int) $post->post_author > 0 ) {
				$update['post_author'] = (int) $post->post_author;
			}
			foreach ( array( 'post_date', 'post_date_gmt', 'comment_status', 'ping_status' ) as $field ) {
				$value = (string) $post->$field;
				if ( '' !== $value ) {
					$update[ $field ] = $value;
				}
			}
			if ( '' !== $slugs[ $code ] ) {
				$update['post_name'] = $slugs[ $code ];
			}

			$updated = wp_update_post( wp_slash( $update ), true );
			if ( is_wp_error( $updated ) ) {
				return new WP_Error( 'wakalang_qtranslate_update_failed' );
			}

			$this->share_unlinked_terms( $post_id, $target, $post_type );
		}

		$updated = wp_update_post(
			wp_slash(
				array(
					'ID'           => $post_id,
					'post_title'   => $split['post_title'][ $original ],
					'post_content' => $split['post_content'][ $original ],
					'post_excerpt' => $split['post_excerpt'][ $original ],
				)
			),
			true
		);

		if ( is_wp_error( $updated ) ) {
			return new WP_Error( 'wakalang_qtranslate_update_failed' );
		}

		return true;
	}

	/**
	 * The post that will hold one language: the one an interrupted run already
	 * created for this original, or a new draft.
	 *
	 * @param string $group_id Group id.
	 * @param int    $post_id  Original post id.
	 * @param string $code     Language code.
	 * @return int|WP_Error
	 */
	private function target_post( $group_id, $post_id, $code ) {
		$slot = $this->translations->find_in_group_by_language( $group_id, 'post', $code );
		if ( null !== $slot ) {
			if ( (int) get_post_meta( $slot->object_id(), self::SOURCE_META, true ) === (int) $post_id ) {
				return $slot->object_id();
			}

			return new WP_Error( 'wakalang_translation_exists' );
		}

		$created = $this->drafts->create_draft( $post_id, $code );
		if ( is_wp_error( $created ) ) {
			return $created;
		}

		update_post_meta( (int) $created, self::SOURCE_META, (int) $post_id );

		return (int) $created;
	}

	/**
	 * Give the new post the original's terms that have no WakaLang language.
	 * {@see TranslationDraftService} only copies translated terms; qTranslate-XT
	 * shared one term across languages, so those stay shared.
	 *
	 * @param int    $source_id Original post id.
	 * @param int    $target_id New post id.
	 * @param string $post_type Post type.
	 * @return void
	 */
	private function share_unlinked_terms( $source_id, $target_id, $post_type ) {
		if ( ! function_exists( 'get_object_taxonomies' ) ) {
			return;
		}

		foreach ( (array) get_object_taxonomies( (string) $post_type, 'names' ) as $taxonomy ) {
			$source = wp_get_object_terms( (int) $source_id, (string) $taxonomy, array( 'fields' => 'ids' ) );
			if ( ! is_array( $source ) || empty( $source ) ) {
				continue;
			}

			$shared = array();
			foreach ( $source as $term_id ) {
				if ( null === $this->translations->find_for_object( 'term', (int) $term_id ) ) {
					$shared[] = (int) $term_id;
				}
			}

			if ( empty( $shared ) ) {
				continue;
			}

			// Keep the translated terms the draft service set; drop anything
			// else (such as the default category WordPress assigns to a post
			// left without one) in favour of the shared source terms.
			$kept   = array();
			$target = wp_get_object_terms( (int) $target_id, (string) $taxonomy, array( 'fields' => 'ids' ) );
			foreach ( is_array( $target ) ? $target : array() as $term_id ) {
				if ( null !== $this->translations->find_for_object( 'term', (int) $term_id ) ) {
					$kept[] = (int) $term_id;
				}
			}

			wp_set_object_terms( (int) $target_id, array_values( array_unique( array_merge( $kept, $shared ) ) ), (string) $taxonomy, false );
		}
	}

	/**
	 * Whether the post's group already holds another post that this importer
	 * did not create (the post was linked by hand or by another import), in
	 * which case splitting it could clash with that group.
	 *
	 * @param string $group_id Group id.
	 * @param int    $post_id  Post id.
	 * @return bool
	 */
	private function has_other_members( $group_id, $post_id ) {
		foreach ( $this->translations->translations_in_group( $group_id ) as $member ) {
			if ( (int) $member->object_id() === (int) $post_id ) {
				continue;
			}

			// A member an interrupted run created is ours to reuse.
			if ( (int) get_post_meta( $member->object_id(), self::SOURCE_META, true ) === (int) $post_id ) {
				continue;
			}

			return true;
		}

		return false;
	}

	/**
	 * Whether a taken slug belongs to this original's own (interrupted) split.
	 *
	 * @param string $slug      Slug.
	 * @param string $post_type Post type.
	 * @param int    $post_id   Original post id.
	 * @return bool
	 */
	private function is_own_split( $slug, $post_type, $post_id ) {
		$found = get_page_by_path( (string) $slug, OBJECT, (string) $post_type );

		return is_object( $found ) && (int) get_post_meta( (int) $found->ID, self::SOURCE_META, true ) === (int) $post_id;
	}

	/**
	 * Count a skipped post.
	 *
	 * @param array<string,mixed> $result    Report.
	 * @param string              $reason    Reason code.
	 * @param int                 $post_id   Post id.
	 * @param string              $post_type Post type.
	 * @return void
	 */
	private function skip( array &$result, $reason, $post_id, $post_type ) {
		++$result['posts']['skipped'];
		$result['posts']['skip_reasons'][ $reason ] = ( isset( $result['posts']['skip_reasons'][ $reason ] ) ? $result['posts']['skip_reasons'][ $reason ] : 0 ) + 1;
		$this->detail( $result, $post_id, $post_type, '', array(), array(), $reason );
	}

	/**
	 * Add a capped per-post detail row.
	 *
	 * @param array<string,mixed>  $result    Report.
	 * @param int                  $post_id   Post id.
	 * @param string               $post_type Post type.
	 * @param string               $original  Language kept by the original.
	 * @param array<string,string> $slugs     Language => planned slug.
	 * @param string[]             $conflicts Languages whose planned slug is taken.
	 * @param string               $reason    Skip / failure reason ('' when split).
	 * @return void
	 */
	private function detail( array &$result, $post_id, $post_type, $original, array $slugs, array $conflicts, $reason ) {
		if ( count( $result['details'] ) >= self::MAX_DETAILS ) {
			return;
		}

		$result['details'][] = array(
			'post_id'        => (int) $post_id,
			'post_type'      => (string) $post_type,
			'language'       => (string) $original,
			'create'         => $slugs,
			'slug_conflicts' => array_values( $conflicts ),
			'reason'         => (string) $reason,
		);
	}
}
