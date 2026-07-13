<?php
/**
 * Applies the Safe Start wizard's confirmed answers.
 *
 * @package WakaLang
 */

namespace WakaLang\Onboarding;

use WakaLang\Infrastructure\Options;
use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * The wizard's only class with real side effects: writing languages and
 * settings. Runs once, from the confirm step's POST handler, after the user
 * has explicitly reviewed {@see WizardPlanner}'s preview.
 *
 * Every write is additive against the *live* registry at the moment of
 * confirmation (not the possibly-stale inspection snapshot the preview was
 * built from): new languages go through {@see LanguageRepository::create()},
 * which already rejects a duplicate code or URL prefix, and an existing
 * language is never removed or renamed. This is what keeps a confirm safe to
 * run against a site that gained an existing WakaLang configuration between
 * the scan and the confirm click (acceptance: "never silently reset existing
 * WakaLang settings").
 */
class WizardApplier {

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Options gateway.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Wizard progress state.
	 *
	 * @var WizardState
	 */
	private $state;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository $languages Language registry.
	 * @param Options            $options   Options gateway.
	 * @param WizardState        $state     Wizard progress state.
	 */
	public function __construct( LanguageRepository $languages, Options $options, WizardState $state ) {
		$this->languages = $languages;
		$this->options   = $options;
		$this->state     = $state;
	}

	/**
	 * Apply the confirmed answers.
	 *
	 * @param array{languages:array<int,array<string,mixed>>,default_code:string,url_mode:string} $answers Confirmed wizard answers.
	 * @return array{added_codes:array<int,string>,default_changed:bool,settings_changed:bool,flushed:bool}
	 */
	public function apply( array $answers ) {
		$added = $this->add_languages( $answers['languages'] );

		$default_code    = $answers['default_code'];
		$default_changed = '' !== $default_code && $this->languages->set_default( $default_code );

		$url_mode         = $answers['url_mode'];
		$settings_changed = '' !== $url_mode && $url_mode !== $this->options->url_mode();
		if ( $settings_changed ) {
			$this->options->patch_settings( array( 'url_mode' => $url_mode ) );
		}

		$flushed = ! empty( $added ) || $default_changed || $settings_changed;
		if ( $flushed ) {
			flush_rewrite_rules();
		}

		$this->state->mark_completed();

		return array(
			'added_codes'      => $added,
			'default_changed'  => $default_changed,
			'settings_changed' => $settings_changed,
			'flushed'          => $flushed,
		);
	}

	/**
	 * Create every answer language that does not already exist.
	 *
	 * @param array<int,array<string,mixed>> $rows Answer language rows.
	 * @return array<int,string> Codes actually added.
	 */
	private function add_languages( array $rows ) {
		$added = array();

		foreach ( $rows as $row ) {
			$code = isset( $row['code'] ) ? (string) $row['code'] : '';
			if ( '' === $code ) {
				continue;
			}

			$result = $this->languages->create(
				array(
					'code'        => $code,
					'locale'      => isset( $row['locale'] ) ? (string) $row['locale'] : '',
					'name'        => isset( $row['name'] ) ? (string) $row['name'] : '',
					'native_name' => isset( $row['native_name'] ) ? (string) $row['native_name'] : '',
					'url_prefix'  => isset( $row['url_prefix'] ) && '' !== $row['url_prefix'] ? (string) $row['url_prefix'] : $code,
					'enabled'     => true,
				)
			);

			if ( ! is_wp_error( $result ) ) {
				$added[] = $code;
			}
		}

		return $added;
	}
}
