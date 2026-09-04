<?php
/**
 * Backfills the source-language field on existing translation links.
 *
 * @package WakaLang
 */

namespace WakaLang\Application;

use WakaLang\Language\LanguageRepository;
use WakaLang\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Fills in `source_language_code` on links that predate issue #725's GUI fix
 * (manual links created before {@see \WakaLang\Admin\PostTranslationMetaBox}
 * and {@see \WakaLang\Admin\TermTranslationFields} started recording it) or
 * that were created some other way that left it unset.
 *
 * A row is backfillable when its group has a determinable default-language
 * member other than the row itself — the same rule
 * {@see \WakaLang\Translation\TranslationGroupResolver::resolve_source_language()}
 * applies at link time. A row whose group has no default-language member (or
 * whose own row *is* that member) is left alone rather than guessed at.
 *
 * Shared by the `wp wakalang translation backfill-source` command and the
 * Tools screen's "Translation records" consistency check, mirroring
 * {@see DefaultLanguageAssignmentService}'s preview()/apply()-with-a-limit
 * shape so a large backlog is a re-run away rather than needing a carried
 * cursor.
 */
class SourceLanguageBackfillService {

	/**
	 * Default maximum rows {@see backfill()} writes per call, for the same
	 * reason {@see DefaultLanguageAssignmentService::DEFAULT_LIMIT} exists: an
	 * unbounded run over a large table risks the request's own execution-time
	 * limit. Already-determined rows are skipped automatically on the next
	 * call.
	 */
	const DEFAULT_LIMIT = 1000;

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
	 * Count backfillable and undeterminable rows without writing anything.
	 *
	 * @return array{backfillable:int,undeterminable:int}
	 */
	public function preview() {
		list( $candidates, $undeterminable ) = $this->scan();

		return array(
			'backfillable'   => count( $candidates ),
			'undeterminable' => $undeterminable,
		);
	}

	/**
	 * Write the source language for up to $limit backfillable rows.
	 *
	 * @param int $limit Maximum rows to update in this call; excess candidates
	 *                    are reported under `remaining`. Defaults to {@see DEFAULT_LIMIT}.
	 * @return array{updated:int,undeterminable:int,remaining:int}
	 */
	public function backfill( $limit = self::DEFAULT_LIMIT ) {
		$limit = max( 0, (int) $limit );

		list( $candidates, $undeterminable ) = $this->scan();

		$result = array(
			'updated'        => 0,
			'undeterminable' => $undeterminable,
			'remaining'      => 0,
		);

		foreach ( $candidates as $candidate ) {
			if ( $result['updated'] >= $limit ) {
				++$result['remaining'];
				continue;
			}

			if ( $this->translations->update_source_language( $candidate['object_type'], $candidate['object_id'], $candidate['source_language_code'] ) ) {
				++$result['updated'];
			}
		}

		return $result;
	}

	/**
	 * Scan every link once, grouped by group id, and split rows missing a
	 * source language into backfillable candidates vs. undeterminable ones.
	 *
	 * A full-table scan (via {@see TranslationRepository::all_links()}), same
	 * as {@see \WakaLang\Translation\OrphanScanner}: this is a maintenance
	 * operation, not a hot path.
	 *
	 * @return array{0:array<int,array{object_type:string,object_id:int,source_language_code:string}>,1:int}
	 */
	private function scan() {
		$default_language = $this->languages->default_code();

		$by_group = array();
		foreach ( $this->translations->all_links() as $link ) {
			$by_group[ $link->group_id() ][] = $link;
		}

		$candidates     = array();
		$undeterminable = 0;

		foreach ( $by_group as $group_links ) {
			$default_member_by_type = array();
			foreach ( $group_links as $link ) {
				if ( $link->language_code() === $default_language ) {
					$default_member_by_type[ $link->object_type() ] = $link;
				}
			}

			foreach ( $group_links as $link ) {
				if ( null !== $link->source_language_code() || $link->language_code() === $default_language ) {
					continue;
				}

				$default_member = isset( $default_member_by_type[ $link->object_type() ] ) ? $default_member_by_type[ $link->object_type() ] : null;

				if ( null === $default_member || $default_member->object_id() === $link->object_id() ) {
					++$undeterminable;
					continue;
				}

				$candidates[] = array(
					'object_type'          => $link->object_type(),
					'object_id'            => $link->object_id(),
					'source_language_code' => $default_language,
				);
			}
		}

		return array( $candidates, $undeterminable );
	}
}
