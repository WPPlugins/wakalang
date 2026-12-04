<?php
/**
 * Publish-readiness diagnostics for a saved launch set (Issue #759).
 *
 * @package WakaLang
 */

namespace WakaLang\LaunchSet;

use WakaLang\Admin\PostTranslationMetaBox;
use WakaLang\Language\LanguageRepository;
use WakaLang\Permissions\TranslationPermissionService;
use WakaLang\Seo\SeoMetaRepository;
use WakaLang\Translation\StructureCheckStore;
use WakaLang\Translation\StructureComparator;
use WakaLang\Translation\TranslationLink;
use WakaLang\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Aggregates translation, freshness, structure/link and optional SEO gaps.
 */
class LaunchReadinessEvaluator {

	const SEVERITY_BLOCKING = 'blocking';

	const SEVERITY_RECOMMENDED = 'recommended';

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
	 * Stored structure-check reader.
	 *
	 * @var StructureCheckStore
	 */
	private $structure;

	/**
	 * SEO meta reader.
	 *
	 * @var SeoMetaRepository
	 */
	private $seo;

	/**
	 * Assigned-language permissions.
	 *
	 * @var TranslationPermissionService
	 */
	private $permissions;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository    $translations Translation links.
	 * @param LanguageRepository       $languages    Language registry.
	 * @param StructureCheckStore|null $structure    Structure meta reader.
	 * @param SeoMetaRepository|null   $seo          SEO meta reader.
	 */
	public function __construct( TranslationRepository $translations, LanguageRepository $languages, ?StructureCheckStore $structure = null, ?SeoMetaRepository $seo = null ) {
		$this->translations = $translations;
		$this->languages    = $languages;
		$this->structure    = null !== $structure ? $structure : new StructureCheckStore();
		$this->seo          = null !== $seo ? $seo : new SeoMetaRepository();
		$this->permissions  = new TranslationPermissionService( $translations, $languages );
	}

	/**
	 * Evaluate every page x language cell in a set.
	 *
	 * @param array<string,mixed> $set Saved launch set.
	 * @return array{ready:bool,cells:array<int,array<string,mixed>>}
	 */
	public function evaluate( array $set ) {
		$post_ids  = isset( $set['post_ids'] ) && is_array( $set['post_ids'] ) ? array_map( 'intval', $set['post_ids'] ) : array();
		$languages = isset( $set['languages'] ) && is_array( $set['languages'] ) ? array_map( 'sanitize_key', $set['languages'] ) : array();
		$checks    = isset( $set['checks'] ) && is_array( $set['checks'] ) ? $set['checks'] : LaunchSetStore::default_checks();

		$cells  = array();
		$ready  = true;
		$groups = $this->load_groups( $post_ids );

		foreach ( $post_ids as $anchor_id ) {
			$anchor_id = (int) $anchor_id;
			if ( $anchor_id < 1 || ! current_user_can( 'edit_post', $anchor_id ) ) {
				continue;
			}

			$post = get_post( $anchor_id );
			if ( ! $post ) {
				continue;
			}

			foreach ( $languages as $language ) {
				if ( ! $this->language_allowed( $language ) ) {
					continue;
				}

				$link = $this->target_link( $anchor_id, $language, $groups );
				if ( $link && ! current_user_can( 'edit_post', $link->object_id() ) ) {
					continue;
				}
				$findings = $this->build_findings( $anchor_id, $language, $link, $checks );

				/**
				 * Filter readiness findings for one launch-set cell.
				 *
				 * @since 0.6.0
				 *
				 * @param array<int,array<string,mixed>> $findings Finding list.
				 * @param int                            $anchor_id  Source post id.
				 * @param string                         $language   Target language code.
				 * @param TranslationLink|null         $link       Target link, if any.
				 * @param array<string,mixed>            $set        Launch set being evaluated.
				 */
				$findings = (array) apply_filters( 'wakalang_launch_set_readiness_findings', $findings, $anchor_id, $language, $link, $set );

				$cell_ready = empty(
					array_filter(
						$findings,
						static function ( $finding ) {
							return isset( $finding['severity'] ) && self::SEVERITY_BLOCKING === $finding['severity'];
						}
					)
				);

				if ( ! $cell_ready ) {
					$ready = false;
				}

				$cells[] = array(
					'anchor_id' => $anchor_id,
					'title'     => (string) $post->post_title,
					'language'  => $language,
					'ready'     => $cell_ready,
					'findings'  => $findings,
				);
			}
		}

		return array(
			'ready' => $ready && ! empty( $cells ) && count( $cells ) === count( $post_ids ) * count( $languages ),
			'cells' => $cells,
		);
	}

	/**
	 * Batch-load translation group members for anchor posts.
	 *
	 * @param int[] $post_ids Anchor ids.
	 * @return array<string,TranslationLink[]>
	 */
	private function load_groups( array $post_ids ) {
		$group_ids = array();
		foreach ( $post_ids as $id ) {
			$link = $this->translations->find_for_object( 'post', (int) $id );
			if ( $link ) {
				$group_ids[] = $link->group_id();
			}
		}

		$group_ids = array_values( array_unique( array_filter( $group_ids ) ) );
		if ( empty( $group_ids ) ) {
			return array();
		}

		return $this->translations->find_for_groups( $group_ids );
	}

	/**
	 * Resolve the target-language link for one anchor post.
	 *
	 * @param int                             $anchor_id Anchor post id.
	 * @param string                          $language  Target language code.
	 * @param array<string,TranslationLink[]> $groups    Batched group members.
	 * @return TranslationLink|null
	 */
	private function target_link( $anchor_id, $language, array $groups ) {
		$source = $this->translations->find_for_object( 'post', (int) $anchor_id );
		if ( ! $source ) {
			return null;
		}

		$members = isset( $groups[ $source->group_id() ] ) ? $groups[ $source->group_id() ] : array();
		foreach ( $members as $link ) {
			if ( $link->language_code() === $language ) {
				return $link;
			}
		}

		return null;
	}

	/**
	 * Whether a language may appear as a launch target.
	 *
	 * @param string $language Language code.
	 * @return bool
	 */
	private function language_allowed( $language ) {
		if ( $language === $this->languages->default_code() ) {
			return false;
		}

		$object = $this->languages->get( $language );

		return null !== $object && $object->is_enabled()
			&& $this->permissions->can_access_language( get_current_user_id(), $language );
	}

	/**
	 * Build the finding list for one matrix cell.
	 *
	 * @param int                  $anchor_id Source post id.
	 * @param string               $language  Target language.
	 * @param TranslationLink|null $link      Target link.
	 * @param array<string,bool>   $checks    Enabled checks.
	 * @return array<int,array<string,mixed>>
	 */
	private function build_findings( $anchor_id, $language, $link, array $checks ) {
		$findings = array();

		if ( ! empty( $checks['translation'] ) && null === $link ) {
			$findings[] = $this->finding(
				'untranslated',
				self::SEVERITY_BLOCKING,
				__( 'No translation exists yet.', 'wakalang' ),
				PostTranslationMetaBox::create_translation_url( $anchor_id, $language )
			);

			return $findings;
		}

		if ( null === $link ) {
			return $findings;
		}

		$target_id = $link->object_id();

		if ( ! empty( $checks['publish_status'] ) ) {
			$status = get_post_status( $target_id );
			if ( 'publish' !== $status ) {
				$findings[] = $this->finding(
					'not_published',
					self::SEVERITY_BLOCKING,
					__( 'Translation is not published yet.', 'wakalang' ),
					get_edit_post_link( $target_id, 'raw' )
				);
			}
		}

		if ( ! empty( $checks['source_freshness'] ) && $link->needs_update() ) {
			$findings[] = $this->finding(
				'needs_update',
				self::SEVERITY_BLOCKING,
				__( 'Source changed since this translation was marked current.', 'wakalang' ),
				get_edit_post_link( $target_id, 'raw' )
			);
		}

		if ( (int) $target_id !== (int) $anchor_id ) {
			$this->append_structure_findings( $findings, $target_id, $checks );
		}

		if ( ! empty( $checks['seo'] ) ) {
			$this->append_seo_findings( $findings, $anchor_id, $target_id );
		}

		return $findings;
	}

	/**
	 * Append structure/link findings from stored meta.
	 *
	 * @param array<int,array<string,mixed>> $findings Mutable list.
	 * @param int                            $target_id Translation post id.
	 * @param array<string,bool>             $checks    Check toggles.
	 * @return void
	 */
	private function append_structure_findings( array &$findings, $target_id, array $checks ) {
		$stored = $this->structure->get( (int) $target_id );
		if ( null === $stored || empty( $stored['mismatch'] ) || empty( $stored['findings'] ) ) {
			return;
		}

		$link_codes = array(
			StructureComparator::CODE_MISSING_LINKS,
			StructureComparator::CODE_EXTRA_LINKS,
			StructureComparator::CODE_LINK_TARGETS,
		);

		foreach ( $stored['findings'] as $row ) {
			$code = isset( $row['code'] ) ? sanitize_key( (string) $row['code'] ) : '';
			if ( '' === $code ) {
				continue;
			}

			$is_link = in_array( $code, $link_codes, true );
			if ( $is_link && empty( $checks['links'] ) ) {
				continue;
			}
			if ( ! $is_link && empty( $checks['structure'] ) ) {
				continue;
			}

			$labels = StructureCheckStore::labels( array( $row ) );
			$label  = isset( $labels[0] ) ? (string) $labels[0] : $code;

			$findings[] = $this->finding(
				$is_link ? 'links_' . $code : 'structure_' . $code,
				self::SEVERITY_RECOMMENDED,
				$label,
				get_edit_post_link( (int) $target_id, 'raw' )
			);
		}
	}

	/**
	 * Append optional SEO completeness findings.
	 *
	 * @param array<int,array<string,mixed>> $findings  Mutable list.
	 * @param int                            $anchor_id Source post id.
	 * @param int                            $target_id Translation post id.
	 * @return void
	 */
	private function append_seo_findings( array &$findings, $anchor_id, $target_id ) {
		$source_title = $this->seo->title( (int) $anchor_id );
		$source_desc  = $this->seo->description( (int) $anchor_id );
		if ( '' === $source_title && '' === $source_desc ) {
			return;
		}

		$missing = array();
		if ( '' !== $source_title && '' === $this->seo->title( (int) $target_id ) ) {
			$missing[] = __( 'SEO title', 'wakalang' );
		}
		if ( '' !== $source_desc && '' === $this->seo->description( (int) $target_id ) ) {
			$missing[] = __( 'meta description', 'wakalang' );
		}

		if ( empty( $missing ) ) {
			return;
		}

		$findings[] = $this->finding(
			'seo_incomplete',
			self::SEVERITY_RECOMMENDED,
			sprintf(
				/* translators: %s: comma-separated field names. */
				__( 'Missing translated %s.', 'wakalang' ),
				implode( ', ', $missing )
			),
			get_edit_post_link( (int) $target_id, 'raw' )
		);
	}

	/**
	 * Build one readiness finding value object.
	 *
	 * @param string      $code     Stable code.
	 * @param string      $severity blocking|recommended.
	 * @param string      $message  Admin-facing text.
	 * @param string|null $edit_url Fix target.
	 * @return array<string,mixed>
	 */
	private function finding( $code, $severity, $message, $edit_url ) {
		return array(
			'code'     => sanitize_key( (string) $code ),
			'severity' => $severity,
			'message'  => (string) $message,
			'edit_url' => is_string( $edit_url ) ? $edit_url : '',
		);
	}
}
