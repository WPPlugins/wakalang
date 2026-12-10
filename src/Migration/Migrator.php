<?php
/**
 * Imports another plugin's translation relationships into WakaLang.
 *
 * @package WakaLang
 */

namespace WakaLang\Migration;

use WakaLang\Infrastructure\Options;
use WakaLang\Integrations\WpmlSwitcherSettings;
use WakaLang\Language\LanguageRepository;
use WakaLang\Translation\PostsCacheInvalidator;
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
	 * Maximum number of skipped / conflicting members listed individually in a
	 * report. The per-reason counts stay exhaustive; only the detail list is
	 * capped so a whole-site mismatch cannot blow up the report.
	 */
	const MAX_DETAILS = 50;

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
	 * Options gateway, or null when url_mode carry-over is not wired.
	 *
	 * @var Options|null
	 */
	private $options;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository    $languages    Language registry.
	 * @param TranslationRepository $translations Translation links repository.
	 * @param Options|null          $options      Options gateway; enables the url_mode carry-over (Issue W9).
	 */
	public function __construct( LanguageRepository $languages, TranslationRepository $translations, ?Options $options = null ) {
		$this->languages    = $languages;
		$this->translations = $translations;
		$this->options      = $options;
	}

	/**
	 * Preview the import without writing anything.
	 *
	 * @param MigrationSource     $source Source to read.
	 * @param array<string,mixed> $opts   Options (import_languages, limit, apply_url_mode, apply_language_order, apply_switcher).
	 * @return array<string,mixed>
	 */
	public function plan( MigrationSource $source, array $opts = array() ) {
		return $this->run( $source, $opts, false );
	}

	/**
	 * Perform the import.
	 *
	 * @param MigrationSource     $source Source to read.
	 * @param array<string,mixed> $opts   Options (import_languages, limit, apply_url_mode, apply_language_order, apply_switcher).
	 * @return array<string,mixed>
	 */
	public function migrate( MigrationSource $source, array $opts = array() ) {
		return $this->run( $source, $opts, true );
	}

	/**
	 * Walk the source once, projecting (dry run) or applying (execute) the import.
	 *
	 * The write path (used by both a direct `migrate()` call and, via
	 * {@see \WakaLang\Migration\RelationshipTransfer}, a relationship import)
	 * can link many objects in one run; invalidation for the whole run is
	 * deferred to a single bump ({@see PostsCacheInvalidator::defer()}) instead
	 * of one per linked object (issue #434). A dry run performs no writes, so
	 * deferring it is a harmless no-op.
	 *
	 * @param MigrationSource     $source  Source to read.
	 * @param array<string,mixed> $opts    Options.
	 * @param bool                $execute Whether to write.
	 * @return array<string,mixed>
	 */
	private function run( MigrationSource $source, array $opts, $execute ) {
		return PostsCacheInvalidator::defer(
			function () use ( $source, $opts, $execute ) {
				return $this->run_deferred( $source, $opts, $execute );
			}
		);
	}

	/**
	 * The actual walk behind {@see run()}, split out so the deferred-invalidation
	 * wrapper stays a thin, single-purpose scope.
	 *
	 * @param MigrationSource     $source  Source to read.
	 * @param array<string,mixed> $opts    Options.
	 * @param bool                $execute Whether to write.
	 * @return array<string,mixed>
	 */
	private function run_deferred( MigrationSource $source, array $opts, $execute ) {
		$import_languages = ! isset( $opts['import_languages'] ) || (bool) $opts['import_languages'];
		$limit            = isset( $opts['limit'] ) ? max( 0, (int) $opts['limit'] ) : self::DEFAULT_LIMIT;

		$result = array(
			'source'                     => $source->id(),
			'label'                      => $source->label(),
			'available'                  => true,
			'executed'                   => (bool) $execute,
			'limit'                      => $limit,
			'languages'                  => array(
				'existing'  => array(),
				'imported'  => array(),
				'conflicts' => array(),
			),
			'groups'                     => array(
				'total'    => 0,
				'imported' => 0,
			),
			'links'                      => array(
				'total'            => 0,
				'imported'         => 0,
				'already_linked'   => 0,
				'unknown_language' => 0,
				'unsupported'      => 0,
				'skipped'          => 0,
				'conflicts'        => 0,
				'failed'           => 0,
				'remaining'        => 0,
				'skip_reasons'     => array(),
				'details'          => array(),
			),
			'url_mode'                   => array(
				'status'   => 'not_applicable',
				'current'  => null === $this->options ? '' : $this->options->url_mode(),
				'proposed' => '',
				'reason'   => '',
			),
			'translation_alias_redirect' => array(
				'status'   => 'not_applicable',
				'current'  => null === $this->options ? '' : $this->translation_alias_redirect(),
				'proposed' => '',
			),
			'language_order'             => array(
				'status'   => 'not_applicable',
				'current'  => array(),
				'proposed' => array(),
			),
			'switcher'                   => array(
				'status'   => 'not_applicable',
				'current'  => array(),
				'proposed' => array(),
			),
		);

		if ( ! $source->is_available() ) {
			$result['available'] = false;
			return $result;
		}

		$known = $this->import_languages( $source, $import_languages, $execute, $result );
		$this->import_relationships( $source, $known, $limit, $execute, $result );

		$apply_url_mode = ! isset( $opts['apply_url_mode'] ) || (bool) $opts['apply_url_mode'];
		$this->carry_over_url_mode( $source, $apply_url_mode, $execute, $result );

		$apply_redirect = ! isset( $opts['apply_translation_redirect'] ) || (bool) $opts['apply_translation_redirect'];
		$this->carry_over_translation_redirect( $source, $apply_redirect, $execute, $result );

		$apply_order = ! isset( $opts['apply_language_order'] ) || (bool) $opts['apply_language_order'];
		$this->carry_over_language_order( $source, $apply_order, $execute, $result );

		$apply_switcher = ! isset( $opts['apply_switcher'] ) || (bool) $opts['apply_switcher'];
		$this->carry_over_switcher( $source, $apply_switcher, $execute, $result );

		return $result;
	}

	/**
	 * Carry the source's language order over to the WakaLang registry (W22).
	 *
	 * Languages the source lists come first, in its order; any other WakaLang
	 * language keeps its relative place after them. The dry run projects the
	 * order with the languages this run would register. Statuses mirror
	 * {@see carry_over_url_mode()}: `not_applicable`, `skipped`, `unchanged`,
	 * `would_change` (dry run) and `changed`. Only `changed` writes anything,
	 * and it only reorders: no language is added, removed or edited.
	 *
	 * @param MigrationSource     $source  Source.
	 * @param bool                $apply   Whether the caller allows the change.
	 * @param bool                $execute Whether to write.
	 * @param array<string,mixed> $result  Result accumulator (by reference).
	 * @return void
	 */
	private function carry_over_language_order( MigrationSource $source, $apply, $execute, array &$result ) {
		if ( ! $source instanceof SwitcherHintSource ) {
			return;
		}

		$hint = $source->language_order_hint();
		if ( array() === $hint ) {
			return;
		}

		$current = array();
		foreach ( $this->languages->all() as $language ) {
			$current[] = $language->code();
		}

		if ( ! $execute ) {
			foreach ( $result['languages']['imported'] as $code ) {
				if ( ! in_array( $code, $current, true ) ) {
					$current[] = (string) $code;
				}
			}
		}

		$proposed = self::ordered_codes( $current, $hint );

		$result['language_order']['current']  = $current;
		$result['language_order']['proposed'] = $proposed;

		if ( ! $apply ) {
			$result['language_order']['status'] = 'skipped';
			return;
		}

		if ( $proposed === $current ) {
			$result['language_order']['status'] = 'unchanged';
			return;
		}

		if ( ! $execute ) {
			$result['language_order']['status'] = 'would_change';
			return;
		}

		$rows = array();
		foreach ( $this->languages->rows() as $row ) {
			$rows[ (string) $row['code'] ] = $row;
		}

		$sorted = array();
		foreach ( $proposed as $code ) {
			if ( isset( $rows[ $code ] ) ) {
				$sorted[] = $rows[ $code ];
			}
		}

		$this->languages->replace_all( $sorted );
		$result['language_order']['status'] = 'changed';
	}

	/**
	 * Codes sorted by a hint: hinted codes first in the hint's order, then the
	 * rest in their current order.
	 *
	 * @param array<int,string> $codes Current codes.
	 * @param array<int,string> $hint  Source order.
	 * @return array<int,string>
	 */
	public static function ordered_codes( array $codes, array $hint ) {
		$ordered = array();
		foreach ( $hint as $code ) {
			if ( in_array( $code, $codes, true ) && ! in_array( $code, $ordered, true ) ) {
				$ordered[] = $code;
			}
		}

		foreach ( $codes as $code ) {
			if ( ! in_array( $code, $ordered, true ) ) {
				$ordered[] = $code;
			}
		}

		return $ordered;
	}

	/**
	 * Keep the source's language switcher look for its own switcher calls (W22).
	 *
	 * Stores the mapped arguments ({@see WpmlSwitcherSettings}) that the WPML
	 * compatibility layer renders `[wpml_language_selector_widget]` with, so
	 * the switcher looks the same once the source's options are deleted.
	 * WPML's flag choice goes to the "Display mode" setting
	 * (`switcher_display_mode`), so the administrator can switch between
	 * flags only, flags with names and names afterwards; it applies to every
	 * switcher that does not set `flags` itself. When WPML showed flags, they
	 * were images with the United Kingdom flag for English, so the flag style
	 * (`switcher_flag_style`) becomes `image` and the English flag
	 * (`switcher_flag_english`) `gb`; both stay editable. Statuses mirror
	 * {@see carry_over_url_mode()}.
	 *
	 * @param MigrationSource     $source  Source.
	 * @param bool                $apply   Whether the caller allows the change.
	 * @param bool                $execute Whether to write.
	 * @param array<string,mixed> $result  Result accumulator (by reference).
	 * @return void
	 */
	private function carry_over_switcher( MigrationSource $source, $apply, $execute, array &$result ) {
		if ( ! $source instanceof SwitcherHintSource ) {
			return;
		}

		$hint = WpmlSwitcherSettings::sanitize( $source->switcher_hint() );
		if ( null === $hint ) {
			return;
		}

		$current      = WpmlSwitcherSettings::stored();
		$display_mode = null === $this->options ? '' : $this->options->switcher_display_mode();

		$result['switcher']['current']              = null === $current ? array() : $current;
		$result['switcher']['proposed']             = $hint;
		$result['switcher']['display_mode_current'] = $display_mode;

		$flag_patch = $this->switcher_flag_patch( $hint );

		$result['switcher']['flag_settings'] = $flag_patch;

		if ( ! $apply ) {
			$result['switcher']['status'] = 'skipped';
			return;
		}

		$mode_changes = null !== $this->options && $hint['flags'] !== $display_mode;
		if ( $hint === $current && ! $mode_changes && array() === $flag_patch ) {
			$result['switcher']['status'] = 'unchanged';
			return;
		}

		if ( ! $execute ) {
			$result['switcher']['status'] = 'would_change';
			return;
		}

		WpmlSwitcherSettings::save( $hint );
		$patch = $flag_patch;
		if ( $mode_changes ) {
			// Flags follow the editable "Display mode" setting (W22).
			$patch['switcher_display_mode'] = $hint['flags'];
		}
		if ( null !== $this->options && array() !== $patch ) {
			$this->options->patch_settings( $patch );
		}
		$result['switcher']['status'] = 'changed';
	}

	/**
	 * The flag settings that make the switcher look like WPML's image flags.
	 *
	 * Only when the source switcher showed flags, and only the settings whose
	 * current value differs.
	 *
	 * @param array<string,mixed> $hint Sanitized switcher hint.
	 * @return array<string,string> Setting key => new value.
	 */
	private function switcher_flag_patch( array $hint ) {
		if ( null === $this->options || 'name' === $hint['flags'] ) {
			return array();
		}

		$patch = array();
		if ( 'image' !== $this->options->switcher_flag_style() ) {
			$patch['switcher_flag_style'] = 'image';
		}
		if ( 'gb' !== $this->options->switcher_flag_english() ) {
			$patch['switcher_flag_english'] = 'gb';
		}

		return $patch;
	}

	/**
	 * Make old-slug aliases of a migrated site redirect permanently (Issue W17).
	 *
	 * A source that published language-prefixed URLs (one with a URL format
	 * hint, today WPML) leaves visitors and search engines holding the source
	 * plugin's URLs. A language-prefixed default-language slug that WakaLang
	 * sends to the published translation is then a stable old URL, so the
	 * redirect must be a 301 to pass ranking on. Statuses mirror
	 * {@see carry_over_url_mode()}: `not_applicable`, `skipped`, `unchanged`,
	 * `would_change` (dry run) and `changed`. Only `changed` writes anything.
	 *
	 * @param MigrationSource     $source  Source.
	 * @param bool                $apply   Whether the caller allows the change.
	 * @param bool                $execute Whether to write.
	 * @param array<string,mixed> $result  Result accumulator (by reference).
	 * @return void
	 */
	private function carry_over_translation_redirect( MigrationSource $source, $apply, $execute, array &$result ) {
		if ( null === $this->options || ! $source instanceof UrlModeHintSource || null === $source->url_mode_hint() ) {
			return;
		}

		$result['translation_alias_redirect']['proposed'] = 'permanent';

		if ( ! $apply ) {
			$result['translation_alias_redirect']['status'] = 'skipped';
			return;
		}

		if ( 'permanent' === $result['translation_alias_redirect']['current'] ) {
			$result['translation_alias_redirect']['status'] = 'unchanged';
			return;
		}

		if ( ! $execute ) {
			$result['translation_alias_redirect']['status'] = 'would_change';
			return;
		}

		$this->options->patch_settings( array( 'translation_alias_redirect' => 'permanent' ) );
		$result['translation_alias_redirect']['status'] = 'changed';
	}

	/**
	 * The stored translation-alias redirect setting.
	 *
	 * @return string `temporary` or `permanent`.
	 */
	private function translation_alias_redirect() {
		return null !== $this->options && 301 === $this->options->translation_alias_redirect_status() ? 'permanent' : 'temporary';
	}

	/**
	 * Carry the source's URL format over to WakaLang's url_mode (Issue W9).
	 *
	 * Statuses: `not_applicable` (the source has no URL settings, or no options
	 * gateway is wired), `skipped` (the caller opted out), `unsupported` (the
	 * source uses domains or a query parameter), `default_language_mismatch`
	 * (hiding the default prefix would hide a different language than the source
	 * did), `unchanged`, `would_change` (dry run) and `changed` (written, with the
	 * rewrite rules flushed). Only `changed` writes anything.
	 *
	 * @param MigrationSource     $source  Source.
	 * @param bool                $apply   Whether the caller allows the change.
	 * @param bool                $execute Whether to write.
	 * @param array<string,mixed> $result  Result accumulator (by reference).
	 * @return void
	 */
	private function carry_over_url_mode( MigrationSource $source, $apply, $execute, array &$result ) {
		if ( null === $this->options || ! $source instanceof UrlModeHintSource ) {
			return;
		}

		$hint = $source->url_mode_hint();
		if ( null === $hint ) {
			return;
		}

		$mode                           = (string) $hint['mode'];
		$result['url_mode']['proposed'] = $mode;
		$result['url_mode']['reason']   = (string) $hint['reason'];

		if ( ! $apply ) {
			$result['url_mode']['status'] = 'skipped';
			return;
		}

		if ( '' === $mode ) {
			$result['url_mode']['status'] = 'unsupported';
			return;
		}

		$source_default = (string) $hint['default_language'];
		if ( 'hide_default_prefix' === $mode && '' !== $source_default && $source_default !== $this->languages->default_code() ) {
			$result['url_mode']['status'] = 'default_language_mismatch';
			return;
		}

		if ( $mode === $result['url_mode']['current'] ) {
			$result['url_mode']['status'] = 'unchanged';
			return;
		}

		if ( ! $execute ) {
			$result['url_mode']['status'] = 'would_change';
			return;
		}

		$this->options->patch_settings( array( 'url_mode' => $mode ) );
		flush_rewrite_rules();
		$result['url_mode']['status'] = 'changed';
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
			// Resolved up front, not while walking: a member that is already linked
			// here may appear anywhere in the group, and the group it belongs to has
			// to be known before the first new member is written.
			$group_id      = $this->existing_group_id( $group );
			$group_touched = false;
			$occupied      = $this->occupied_languages( $group_id );

			foreach ( $group as $member ) {
				++$result['links']['total'];

				$type     = isset( $member['object_type'] ) ? (string) $member['object_type'] : '';
				$id       = isset( $member['object_id'] ) ? (int) $member['object_id'] : 0;
				$language = isset( $member['language_code'] ) ? (string) $member['language_code'] : '';

				// A reader that could not resolve a member says why (e.g. a WPML term
				// row whose term_taxonomy_id points at nothing). Never a silent success.
				if ( ! empty( $member['skip_reason'] ) ) {
					$this->record_skip( $result, (string) $member['skip_reason'], $member );
					continue;
				}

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

				// group_language_unique: the group already holds another object for this
				// language. Projected here so a dry run reports the same outcome the
				// write would hit, instead of counting it importable and then failing.
				if ( isset( $occupied[ $language ] ) && $occupied[ $language ] !== $id ) {
					++$result['links']['conflicts'];
					$this->add_detail( $result, 'duplicate_language', $member );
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

				$seen[ $key ]          = true;
				$occupied[ $language ] = $id;
				++$result['links']['imported'];
				$group_touched = true;
			}

			if ( $group_touched ) {
				++$result['groups']['imported'];
			}
		}
	}

	/**
	 * Languages already held by members of an existing WakaLang group.
	 *
	 * @param string|null $group_id Existing group id.
	 * @return array<string,int> Language code => object id.
	 */
	private function occupied_languages( $group_id ) {
		$occupied = array();

		if ( null === $group_id ) {
			return $occupied;
		}

		foreach ( $this->translations->translations_in_group( $group_id ) as $link ) {
			$occupied[ $link->language_code() ] = $link->object_id();
		}

		return $occupied;
	}

	/**
	 * Count a member the reader could not resolve, with the reason.
	 *
	 * @param array<string,mixed> $result Result accumulator (by reference).
	 * @param string              $reason Reason code.
	 * @param array<string,mixed> $member Source member.
	 * @return void
	 */
	private function record_skip( array &$result, $reason, array $member ) {
		++$result['links']['skipped'];
		$result['links']['skip_reasons'][ $reason ] = ( isset( $result['links']['skip_reasons'][ $reason ] ) ? $result['links']['skip_reasons'][ $reason ] : 0 ) + 1;
		$this->add_detail( $result, $reason, $member );
	}

	/**
	 * Append a capped, content-free detail row to the report.
	 *
	 * @param array<string,mixed> $result Result accumulator (by reference).
	 * @param string              $reason Reason code.
	 * @param array<string,mixed> $member Source member.
	 * @return void
	 */
	private function add_detail( array &$result, $reason, array $member ) {
		if ( count( $result['links']['details'] ) >= self::MAX_DETAILS ) {
			return;
		}

		$detail = array(
			'reason'         => $reason,
			'object_type'    => isset( $member['object_type'] ) ? (string) $member['object_type'] : '',
			'object_subtype' => isset( $member['object_subtype'] ) ? (string) $member['object_subtype'] : '',
			'language_code'  => isset( $member['language_code'] ) ? (string) $member['language_code'] : '',
		);

		foreach ( array( 'source_element_id', 'actual_taxonomy', 'object_id' ) as $key ) {
			if ( isset( $member[ $key ] ) ) {
				$detail[ $key ] = $member[ $key ];
			}
		}

		$result['links']['details'][] = $detail;
	}

	/**
	 * The WakaLang group a source group's members already belong to, if any.
	 *
	 * Lets the members that are not linked yet join that existing group instead of
	 * forming a second, split one — which is what makes a repeated import a no-op
	 * rather than a reshuffle, whatever order the source lists its members in. The
	 * lookups are batched per object type and prime the same per-object cache the
	 * walk itself reads.
	 *
	 * @param array<int,array<string,mixed>> $group Source group members.
	 * @return string|null Existing group id, or null when no member is linked yet.
	 */
	private function existing_group_id( array $group ) {
		$ids_by_type = array();

		foreach ( $group as $row ) {
			$member = MigrationMember::from_row( $row );

			if ( $member->is_identifiable() ) {
				$ids_by_type[ $member->object_type ][] = $member->object_id;
			}
		}

		foreach ( $ids_by_type as $type => $ids ) {
			// One query per object type, which also primes the per-object cache the
			// walk below reads — cheaper than a lookup per member, twice.
			foreach ( $this->translations->find_for_objects( $type, $ids ) as $link ) {
				return $link->group_id();
			}
		}

		return null;
	}
}
