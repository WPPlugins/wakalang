<?php
/**
 * Export and import of translation relationships as site-portable JSON.
 *
 * @package WakaLang
 */

namespace WakaLang\Migration;

use WakaLang\Language\LanguageRepository;
use WakaLang\Translation\RelationshipIdentityResolver;
use WakaLang\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Moves the `wakalang_translations` table between sites (issue #347).
 *
 * Lives beside the {@see Migrator} it orchestrates rather than in `Translation\`,
 * so the dependency between the two namespaces stays one-way (Migration reads
 * Translation, never the reverse).
 *
 * Translation links live in a custom table, so a standard WXR export carries the
 * posts and terms but drops every language assignment and translation group. This
 * service is the missing half: {@see export()} writes the relationships out keyed
 * by {@see RelationshipIdentityResolver}'s site-portable identity (post type +
 * path, taxonomy + slug — never a site-local id), and {@see import()} resolves
 * those identities against the receiving site and rebuilds the groups.
 *
 * The import is a dry run by default ({@see preview()}) and shares one walk with
 * the real write, so the reported counts can never drift. Rebuilding the groups
 * is delegated to the {@see Migrator} the Polylang / WPML importers use, so an
 * object that is already linked here keeps its existing group (the rest of the
 * imported group joins it) — a re-import is a no-op rather than a reshuffle.
 */
class RelationshipTransfer {

	/**
	 * Marker identifying a WakaLang relationship export.
	 */
	const FORMAT = 'wakalang_translation_relations_export';

	/**
	 * Source id reported by the import's internal migration source.
	 */
	const SOURCE_ID = 'wakalang_relations';

	/**
	 * Maximum number of unmatched members listed individually in a report. The
	 * per-reason counts stay exhaustive; only the detail list is capped, so a
	 * whole-site mismatch cannot blow up the report it is stored in.
	 */
	const MAX_UNMATCHED_DETAILS = 50;

	/**
	 * Translation links repository.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Portable object identity resolver.
	 *
	 * @var RelationshipIdentityResolver
	 */
	private $identities;

	/**
	 * Relationship importer (shared with the Polylang / WPML migration).
	 *
	 * @var Migrator
	 */
	private $migrator;

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository        $translations Translation links repository.
	 * @param RelationshipIdentityResolver $identities   Portable object identity resolver.
	 * @param Migrator                     $migrator     Relationship importer.
	 * @param LanguageRepository           $languages    Language registry.
	 */
	public function __construct( TranslationRepository $translations, RelationshipIdentityResolver $identities, Migrator $migrator, LanguageRepository $languages ) {
		$this->translations = $translations;
		$this->identities   = $identities;
		$this->migrator     = $migrator;
		$this->languages    = $languages;
	}

	/**
	 * The exportable relationships as a structured array.
	 *
	 * Links whose post or term no longer exists cannot be described portably and
	 * are dropped; their count is reported as `skipped` so the admin can see that
	 * the export is not a complete picture (the Tools screen's orphan cleanup is
	 * the fix).
	 *
	 * @return array<string,mixed>
	 */
	public function export() {
		$groups  = array();
		$skipped = 0;

		foreach ( $this->translations->all_links() as $link ) {
			$member = $this->identities->identify( $link );

			if ( null === $member ) {
				++$skipped;
				continue;
			}

			$groups[ $link->group_id() ][] = $member;
		}

		$encoded = array();
		foreach ( $groups as $members ) {
			$encoded[] = array( 'members' => $members );
		}

		return array(
			'format'    => self::FORMAT,
			'version'   => defined( 'WAKALANG_VERSION' ) ? WAKALANG_VERSION : '',
			'languages' => $this->languages->codes(),
			'skipped'   => $skipped,
			'groups'    => $encoded,
		);
	}

	/**
	 * The exportable relationships as a pretty-printed JSON string.
	 *
	 * @return string
	 */
	public function export_json() {
		return self::encode( $this->export() );
	}

	/**
	 * Encode an export payload the way the download and the on-screen copy do.
	 *
	 * Lets a caller that already holds the structured export (to report its counts)
	 * render the same JSON without walking the table a second time.
	 *
	 * @param array<string,mixed> $export Structured export payload.
	 * @return string
	 */
	public static function encode( array $export ) {
		return (string) wp_json_encode(
			$export,
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
	}

	/**
	 * Report what an import would do, without writing anything.
	 *
	 * @param string $json Exported JSON.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function preview( $json ) {
		return $this->run( $json, false );
	}

	/**
	 * Rebuild the translation groups described by an export.
	 *
	 * @param string $json Exported JSON.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function import( $json ) {
		return $this->run( $json, true );
	}

	/**
	 * Resolve every member once, then project (dry run) or apply the import.
	 *
	 * @param string $json    Exported JSON.
	 * @param bool   $execute Whether to write.
	 * @return array<string,mixed>|\WP_Error
	 */
	private function run( $json, $execute ) {
		$data = json_decode( (string) $json, true );

		if ( ! is_array( $data ) || ! isset( $data['format'] ) || self::FORMAT !== $data['format'] || ! isset( $data['groups'] ) || ! is_array( $data['groups'] ) ) {
			return new \WP_Error(
				'wakalang_invalid_relations_export',
				__( 'The pasted text is not a WakaLang translation relationship export.', 'wakalang' )
			);
		}

		$known     = $this->languages->codes();
		$total     = 0;
		$unmatched = array();
		$resolved  = array();

		// Pre-seeded so the report always carries every resolution reason, even at
		// zero — one stable shape for the screen and the tests to read.
		$reasons = array(
			RelationshipIdentityResolver::REASON_NOT_FOUND => 0,
			RelationshipIdentityResolver::REASON_UNSUPPORTED => 0,
			'unknown_language'                             => 0,
		);

		foreach ( $data['groups'] as $group ) {
			$members       = isset( $group['members'] ) && is_array( $group['members'] ) ? $group['members'] : array();
			$group_members = array();

			foreach ( $members as $member ) {
				if ( ! is_array( $member ) ) {
					continue;
				}

				++$total;
				$reason = $this->resolve_member( $member, $known, $group_members );

				if ( '' === $reason ) {
					continue;
				}

				$reasons[ $reason ] = isset( $reasons[ $reason ] ) ? $reasons[ $reason ] + 1 : 1;

				if ( count( $unmatched ) < self::MAX_UNMATCHED_DETAILS ) {
					$unmatched[] = $this->describe_unmatched( $member, $reason );
				}
			}

			$resolved[] = $group_members;
		}

		$source = new ArrayMigrationSource( self::SOURCE_ID, __( 'WakaLang translation relationships', 'wakalang' ), $resolved );
		$result = $execute
			? $this->migrator->migrate( $source, array( 'import_languages' => false ) )
			: $this->migrator->plan( $source, array( 'import_languages' => false ) );

		return $this->report( $result, $execute, $total, $reasons, $unmatched );
	}

	/**
	 * Resolve one exported member, appending it to the group when it matches.
	 *
	 * @param array<string,mixed>            $member        Portable member.
	 * @param string[]                       $known         Registered language codes.
	 * @param array<int,array<string,mixed>> $group_members Resolved members (by reference).
	 * @return string Unmatched reason, or '' when the member resolved.
	 */
	private function resolve_member( array $member, array $known, array &$group_members ) {
		$language = isset( $member['language_code'] ) ? (string) $member['language_code'] : '';

		// Checked here rather than left to the Migrator so the reason can be
		// reported against this member's own identity.
		if ( ! in_array( $language, $known, true ) ) {
			return 'unknown_language';
		}

		$resolution = $this->identities->resolve( $member );

		if ( '' !== $resolution['reason'] ) {
			return $resolution['reason'];
		}

		$group_members[] = array(
			'object_type'          => (string) $member['object_type'],
			'object_subtype'       => (string) $member['object_subtype'],
			'object_id'            => $resolution['object_id'],
			'language_code'        => $language,
			'source_language_code' => isset( $member['source_language_code'] ) ? (string) $member['source_language_code'] : '',
		);

		return '';
	}

	/**
	 * Describe an unmatched member for the report (identity only — no content).
	 *
	 * @param array<string,mixed> $member Portable member.
	 * @param string              $reason Reason code.
	 * @return array<string,string>
	 */
	private function describe_unmatched( array $member, $reason ) {
		$read = static function ( $key ) use ( $member ) {
			return isset( $member[ $key ] ) ? (string) $member[ $key ] : '';
		};

		return array(
			'reason'         => $reason,
			'object_type'    => $read( 'object_type' ),
			'object_subtype' => $read( 'object_subtype' ),
			'language_code'  => $read( 'language_code' ),
			'slug'           => $read( 'slug' ),
			'title'          => $read( 'title' ),
		);
	}

	/**
	 * Merge the resolution pass and the Migrator run into one report.
	 *
	 * @param array<string,mixed>             $result    Migrator result.
	 * @param bool                            $execute   Whether this was a real import.
	 * @param int                             $total     Members in the payload.
	 * @param array<string,int>               $reasons   Unmatched counts by reason.
	 * @param array<int,array<string,string>> $unmatched Capped unmatched detail rows.
	 * @return array<string,mixed>
	 */
	private function report( array $result, $execute, $total, array $reasons, array $unmatched ) {
		$imported = (int) $result['links']['imported'];
		// Every member either resolved or carries exactly one reason, so the matched
		// count is derived rather than tracked alongside the reason counters.
		$unresolved = array_sum( $reasons );

		// The Migrator's own outcomes for members that did resolve, folded into the
		// same per-reason breakdown so the screen has one table to render.
		$reasons['already_linked'] = (int) $result['links']['already_linked'];
		$reasons['failed']         = (int) $result['links']['failed'];
		$reasons['limit_reached']  = (int) $result['links']['remaining'];

		return array(
			'executed'            => (bool) $execute,
			'groups'              => array(
				'total'    => (int) $result['groups']['total'],
				'imported' => (int) $result['groups']['imported'],
			),
			'links'               => array(
				'total'    => (int) $total,
				'matched'  => (int) $total - $unresolved,
				'imported' => $imported,
				'skipped'  => (int) $total - $imported,
			),
			'reasons'             => $reasons,
			'unmatched'           => $unmatched,
			'unmatched_truncated' => $unresolved > count( $unmatched ),
		);
	}
}
