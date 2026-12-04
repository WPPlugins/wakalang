<?php
/**
 * Translation Hub matrix orchestrator: rows of content x language-status cells.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Assembles one page of the Translation Hub table: a row per {@see TranslationHubQuery}
 * result, with one cell per enabled language showing that language's translation
 * status.
 *
 * A populated page issues exactly three queries regardless of row count: the anchor
 * row COUNT, the anchor row LIST, and one batched {@see TranslationRepository::find_for_groups()}
 * covering every row's group. Empty pages additionally probe for unassigned
 * published content for administrators, using a bounded existence query.
 * Every post referenced by the page — anchors and
 * siblings alike — is primed into WordPress's post object cache (and post meta,
 * so Issue #715's `_wakalang_structure_check` reads stay in that same batch) so
 * cell resolution here *and* the admin page's per-cell action links
 * (`get_edit_post_link()` / `get_permalink()`) resolve with no per-row query.
 */
class TranslationHubMatrix {

	/**
	 * Cell status: no link exists for this language in the row's group.
	 */
	const STATUS_UNTRANSLATED = 'untranslated';

	/**
	 * Cell status: a linked post exists but is not published.
	 */
	const STATUS_DRAFT = 'draft';

	/**
	 * Cell status: a linked post exists and is published.
	 */
	const STATUS_PUBLISHED = 'published';

	/**
	 * Row query.
	 *
	 * @var TranslationHubQuery
	 */
	private $query;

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
	 * Stored structure-check results (Issue #715).
	 *
	 * @var StructureCheckStore
	 */
	private $structure;

	/**
	 * Constructor.
	 *
	 * @param TranslationHubQuery      $query        Row query.
	 * @param TranslationRepository    $translations Translation links repository.
	 * @param LanguageRepository       $languages    Language registry.
	 * @param StructureCheckStore|null $structure    Stored structure-check results.
	 */
	public function __construct( TranslationHubQuery $query, TranslationRepository $translations, LanguageRepository $languages, ?StructureCheckStore $structure = null ) {
		$this->query        = $query;
		$this->translations = $translations;
		$this->languages    = $languages;
		$this->structure    = null !== $structure ? $structure : new StructureCheckStore();
	}

	/**
	 * One page of the matrix.
	 *
	 * @param array<string,mixed> $filters  Same shape as {@see TranslationHubQuery::count_query()}.
	 * @param int                 $page     1-based page number.
	 * @param int                 $per_page Page size.
	 * @return array{rows:array<int,array<string,mixed>>,total:int,page:int,per_page:int,languages:\WakaLang\Language\Language[]}
	 */
	public function fetch( array $filters, $page, $per_page ) {
		$page     = max( 1, (int) $page );
		$per_page = max( 1, (int) $per_page );
		$offset   = ( $page - 1 ) * $per_page;

		$total     = $this->query->count( $filters );
		$base_rows = $this->query->list( $filters, $per_page, $offset );

		$group_ids  = array();
		$anchor_ids = array();
		foreach ( $base_rows as $base_row ) {
			$group_id = isset( $base_row['wakalang_group_id'] ) ? (string) $base_row['wakalang_group_id'] : '';
			if ( '' !== $group_id ) {
				$group_ids[] = $group_id;
			}
			if ( isset( $base_row['ID'] ) ) {
				$anchor_ids[] = (int) $base_row['ID'];
			}
		}
		$group_ids = array_values( array_unique( $group_ids ) );

		$links_by_group = empty( $group_ids ) ? array() : $this->translations->find_for_groups( $group_ids );

		$this->prime_posts( $anchor_ids, $links_by_group );

		$enabled_languages = $this->languages->enabled();
		$rows              = array();

		foreach ( $base_rows as $base_row ) {
			$rows[] = $this->build_row( $base_row, $links_by_group, $enabled_languages );
		}

		return array(
			'rows'           => $rows,
			'total'          => $total,
			'page'           => $page,
			'per_page'       => $per_page,
			'languages'      => $enabled_languages,
			'has_unassigned' => empty( $rows ) && $this->query->has_unassigned_content(),
		);
	}

	/**
	 * Warm the post object cache for every post referenced by the page — anchors
	 * and siblings alike — in one batched call. Anchors are included because
	 * `TranslationHubQuery::list()` reads them via raw `$wpdb` rows, which never
	 * populates WordPress's own post cache; without priming, the admin page's
	 * per-cell `get_edit_post_link()` / `get_permalink()` calls would each
	 * re-query the anchor post individually.
	 *
	 * @param int[]                           $anchor_ids     This page's anchor post ids.
	 * @param array<string,TranslationLink[]> $links_by_group Batched group members.
	 * @return void
	 */
	private function prime_posts( array $anchor_ids, array $links_by_group ) {
		$anchor_lookup = array_flip( $anchor_ids );
		$post_ids      = $anchor_ids;

		foreach ( $links_by_group as $links ) {
			foreach ( $links as $link ) {
				$object_id = $link->object_id();
				if ( ! isset( $anchor_lookup[ $object_id ] ) ) {
					$post_ids[] = $object_id;
				}
			}
		}

		$post_ids = array_values( array_unique( $post_ids ) );

		if ( ! empty( $post_ids ) && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $post_ids, false, true );
		}
	}

	/**
	 * Build one matrix row from an anchor post and its group's members.
	 *
	 * @param array<string,mixed>             $base_row          Anchor row.
	 * @param array<string,TranslationLink[]> $links_by_group    Batched group members.
	 * @param \WakaLang\Language\Language[]   $enabled_languages Enabled languages.
	 * @return array<string,mixed>
	 */
	private function build_row( array $base_row, array $links_by_group, array $enabled_languages ) {
		$group_id = isset( $base_row['wakalang_group_id'] ) ? (string) $base_row['wakalang_group_id'] : '';
		$links    = isset( $links_by_group[ $group_id ] ) ? $links_by_group[ $group_id ] : array();

		$links_by_language = array();
		foreach ( $links as $link ) {
			$links_by_language[ $link->language_code() ] = $link;
		}

		$anchor_id     = isset( $base_row['ID'] ) ? (int) $base_row['ID'] : 0;
		$anchor_status = isset( $base_row['post_status'] ) ? (string) $base_row['post_status'] : '';
		$cells         = array();

		foreach ( $enabled_languages as $language ) {
			$code           = $language->code();
			$link           = isset( $links_by_language[ $code ] ) ? $links_by_language[ $code ] : null;
			$cells[ $code ] = $this->build_cell( $code, $anchor_id, $anchor_status, $link );
		}

		return array(
			'id'        => $anchor_id,
			'title'     => isset( $base_row['post_title'] ) ? (string) $base_row['post_title'] : '',
			'post_type' => isset( $base_row['post_type'] ) ? (string) $base_row['post_type'] : '',
			'updated'   => isset( $base_row['post_modified_gmt'] ) ? (string) $base_row['post_modified_gmt'] : '',
			'group_id'  => $group_id,
			'cells'     => $cells,
		);
	}

	/**
	 * Resolve one (row, language) cell.
	 *
	 * @param string               $language_code Column language code.
	 * @param int                  $anchor_id     The row's anchor post id.
	 * @param string               $anchor_status The anchor post's own post_status (used when the link points at the anchor itself).
	 * @param TranslationLink|null $link          The cell's link, or null when untranslated.
	 * @return array<string,mixed>
	 */
	private function build_cell( $language_code, $anchor_id, $anchor_status, $link ) {
		$structure_mismatch = false;
		$structure_findings = array();

		if ( null === $link ) {
			$status             = self::STATUS_UNTRANSLATED;
			$post_id            = null;
			$needs_update       = false;
			$translation_status = null;
		} else {
			$post_id            = $link->object_id();
			$post_status        = ( $post_id === $anchor_id ) ? $anchor_status : $this->post_status_for( $post_id );
			$status             = ( 'publish' === $post_status ) ? self::STATUS_PUBLISHED : self::STATUS_DRAFT;
			$needs_update       = $link->needs_update();
			$translation_status = $link->translation_status();
			$structure          = $this->structure_for( $post_id, $anchor_id );
			$structure_mismatch = $structure['mismatch'];
			$structure_findings = $structure['findings'];
		}

		/**
		 * Filter a Translation Hub cell's displayed status.
		 *
		 * Lets an add-on surface its own state (e.g. WakaLang Pro's translation
		 * review workflow reporting "pending_review") without this class knowing
		 * anything about it. Free only ever produces untranslated/draft/published.
		 *
		 * @since 0.5.0
		 *
		 * @param string               $status        Computed status.
		 * @param int                  $anchor_id     The row's anchor (default-language) post id.
		 * @param string               $language_code Column language code.
		 * @param TranslationLink|null $link          The cell's link, or null when untranslated.
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- literal 'wakalang_translation_hub_cell_status'.
		$status = (string) apply_filters( 'wakalang_translation_hub_cell_status', $status, $anchor_id, $language_code, $link );

		return array(
			'language'           => $language_code,
			'status'             => $status,
			'needs_update'       => $needs_update,
			'post_id'            => $post_id,
			'translation_status' => $translation_status,
			'structure_mismatch' => $structure_mismatch,
			'structure_findings' => $structure_findings,
		);
	}

	/**
	 * Stored structure-check labels for a translation cell.
	 *
	 * The default-language anchor is never compared to itself. Missing meta
	 * means "not yet computed", not a mismatch — this method never recalculates.
	 *
	 * @param int $post_id   Linked post id.
	 * @param int $anchor_id Default-language anchor id.
	 * @return array{mismatch:bool,findings:array<int,string>}
	 */
	private function structure_for( $post_id, $anchor_id ) {
		$empty = array(
			'mismatch' => false,
			'findings' => array(),
		);

		if ( (int) $post_id === (int) $anchor_id ) {
			return $empty;
		}

		$stored = $this->structure->get( (int) $post_id );
		if ( null === $stored || empty( $stored['mismatch'] ) ) {
			return $empty;
		}

		return array(
			'mismatch' => true,
			'findings' => StructureCheckStore::labels( $stored['findings'] ),
		);
	}

	/**
	 * A sibling post's status, or '' when it cannot be found.
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	private function post_status_for( $post_id ) {
		$post = get_post( $post_id );

		return $post ? (string) $post->post_status : '';
	}
}
