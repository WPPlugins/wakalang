<?php
/**
 * Imports another plugin's translation relationships into WakaLang.
 *
 * @package WakaLang
 */

namespace WakaLang\Migration;

use WakaLang\Language\LanguageRepository;
use WakaLang\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Reads a {@see MigrationSource} (Polylang / WPML) and imports its language
 * registry and translation groups into WakaLang — locally, with no external
 * communication. Only relationships and language assignment are imported; post
 * content and slugs are never moved (WakaLang treats the WordPress slug as the
 * source of truth, PRODUCT_SPEC §4.1).
 *
 * {@see plan()} previews the import (a dry run that writes nothing) and
 * {@see migrate()} performs it; both share one walk so their reported counts can
 * never drift. A per-run link limit guards against an agent-driven runaway on a
 * large site: the remaining importable links are reported so the run can be
 * repeated to continue.
 */
class Migrator {

	/**
	 * Default maximum number of translation links imported per run.
	 */
	const DEFAULT_LIMIT = 5000;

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
	 * Constructor.
	 *
	 * @param LanguageRepository    $languages    Language registry.
	 * @param TranslationRepository $translations Translation links repository.
	 */
	public function __construct( LanguageRepository $languages, TranslationRepository $translations ) {
		$this->languages    = $languages;
		$this->translations = $translations;
	}

	/**
	 * Preview the import without writing anything.
	 *
	 * @param MigrationSource     $source Source to read.
	 * @param array<string,mixed> $opts   Options (import_languages, limit).
	 * @return array<string,mixed>
	 */
	public function plan( MigrationSource $source, array $opts = array() ) {
		return $this->run( $source, $opts, false );
	}

	/**
	 * Perform the import.
	 *
	 * @param MigrationSource     $source Source to read.
	 * @param array<string,mixed> $opts   Options (import_languages, limit).
	 * @return array<string,mixed>
	 */
	public function migrate( MigrationSource $source, array $opts = array() ) {
		return $this->run( $source, $opts, true );
	}

	/**
	 * Walk the source once, projecting (dry run) or applying (execute) the import.
	 *
	 * @param MigrationSource     $source  Source to read.
	 * @param array<string,mixed> $opts    Options.
	 * @param bool                $execute Whether to write.
	 * @return array<string,mixed>
	 */
	private function run( MigrationSource $source, array $opts, $execute ) {
		$import_languages = ! isset( $opts['import_languages'] ) || (bool) $opts['import_languages'];
		$limit            = isset( $opts['limit'] ) ? max( 0, (int) $opts['limit'] ) : self::DEFAULT_LIMIT;

		$result = array(
			'source'    => $source->id(),
			'label'     => $source->label(),
			'available' => true,
			'executed'  => (bool) $execute,
			'limit'     => $limit,
			'languages' => array(
				'existing'  => array(),
				'imported'  => array(),
				'conflicts' => array(),
			),
			'groups'    => array(
				'total'    => 0,
				'imported' => 0,
			),
			'links'     => array(
				'total'            => 0,
				'imported'         => 0,
				'already_linked'   => 0,
				'unknown_language' => 0,
				'unsupported'      => 0,
				'failed'           => 0,
				'remaining'        => 0,
			),
		);

		if ( ! $source->is_available() ) {
			$result['available'] = false;
			return $result;
		}

		$known = $this->import_languages( $source, $import_languages, $execute, $result );
		$this->import_relationships( $source, $known, $limit, $execute, $result );

		return $result;
	}

	/**
	 * Reconcile the source languages against the WakaLang registry.
	 *
	 * @param MigrationSource     $source           Source.
	 * @param bool                $import_languages Whether to add missing languages.
	 * @param bool                $execute          Whether to write.
	 * @param array<string,mixed> $result           Result accumulator (by reference).
	 * @return array<string,bool> Codes known to WakaLang after this step.
	 */
	private function import_languages( MigrationSource $source, $import_languages, $execute, array &$result ) {
		$known = array();
		foreach ( $this->languages->all() as $language ) {
			$known[ $language->code() ] = true;
		}

		foreach ( $source->languages() as $language ) {
			$code = isset( $language['code'] ) ? (string) $language['code'] : '';
			if ( '' === $code ) {
				continue;
			}

			if ( isset( $known[ $code ] ) ) {
				$result['languages']['existing'][] = $code;
				continue;
			}

			if ( ! $import_languages ) {
				continue;
			}

			if ( $this->add_language( $language, $execute, $result ) ) {
				$known[ $code ]                    = true;
				$result['languages']['imported'][] = $code;
			}
		}

		return $known;
	}

	/**
	 * Add (or project adding) a single source language.
	 *
	 * @param array<string,mixed> $language Source language row.
	 * @param bool                $execute  Whether to write.
	 * @param array<string,mixed> $result   Result accumulator (by reference).
	 * @return bool Whether the language is now (or would be) registered.
	 */
	private function add_language( array $language, $execute, array &$result ) {
		$code   = (string) $language['code'];
		$prefix = isset( $language['url_prefix'] ) ? (string) $language['url_prefix'] : $code;

		if ( $execute ) {
			$stored = $this->languages->create(
				array(
					'code'        => $code,
					'locale'      => isset( $language['locale'] ) ? (string) $language['locale'] : '',
					'name'        => isset( $language['name'] ) ? (string) $language['name'] : '',
					'native_name' => isset( $language['native_name'] ) ? (string) $language['native_name'] : '',
					'url_prefix'  => $prefix,
					'enabled'     => true,
					'is_default'  => false,
				)
			);

			if ( is_wp_error( $stored ) ) {
				$result['languages']['conflicts'][] = array(
					'code'   => $code,
					'reason' => $stored->get_error_code(),
				);
				return false;
			}

			return true;
		}

		// Dry run: project the same conflict the create() write would hit.
		if ( $this->languages->has_prefix( $prefix ) ) {
			$result['languages']['conflicts'][] = array(
				'code'   => $code,
				'reason' => 'wakalang_prefix_exists',
			);
			return false;
		}

		return true;
	}

	/**
	 * Import (or project) the source's translation groups.
	 *
	 * @param MigrationSource     $source  Source.
	 * @param array<string,bool>  $known   Codes known to WakaLang after language import.
	 * @param int                 $limit   Maximum links to import this run.
	 * @param bool                $execute Whether to write.
	 * @param array<string,mixed> $result  Result accumulator (by reference).
	 * @return void
	 */
	private function import_relationships( MigrationSource $source, array $known, $limit, $execute, array &$result ) {
		$seen = array();

		foreach ( $source->relationships() as $group ) {
			++$result['groups']['total'];
			$group_id      = null;
			$group_touched = false;

			foreach ( $group as $member ) {
				++$result['links']['total'];

				$type     = isset( $member['object_type'] ) ? (string) $member['object_type'] : '';
				$id       = isset( $member['object_id'] ) ? (int) $member['object_id'] : 0;
				$language = isset( $member['language_code'] ) ? (string) $member['language_code'] : '';

				if ( '' === $type || $id <= 0 ) {
					++$result['links']['unsupported'];
					continue;
				}

				if ( ! isset( $known[ $language ] ) ) {
					++$result['links']['unknown_language'];
					continue;
				}

				$key = $type . ':' . $id;
				if ( isset( $seen[ $key ] ) || null !== $this->translations->find_for_object( $type, $id ) ) {
					++$result['links']['already_linked'];
					continue;
				}

				if ( $result['links']['imported'] >= $limit ) {
					++$result['links']['remaining'];
					continue;
				}

				if ( $execute ) {
					$linked = $this->translations->link(
						$type,
						$id,
						$language,
						$group_id,
						isset( $member['object_subtype'] ) ? (string) $member['object_subtype'] : null,
						isset( $member['source_language_code'] ) && '' !== $member['source_language_code']
							? (string) $member['source_language_code']
							: null
					);

					if ( null === $linked ) {
						++$result['links']['failed'];
						continue;
					}

					$group_id = $linked;
				}

				$seen[ $key ] = true;
				++$result['links']['imported'];
				$group_touched = true;
			}

			if ( $group_touched ) {
				++$result['groups']['imported'];
			}
		}
	}
}
