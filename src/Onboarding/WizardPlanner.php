<?php
/**
 * Builds the Safe Start wizard's preview plan from a site inspection + answers.
 *
 * @package WakaLang
 */

namespace WakaLang\Onboarding;

defined( 'ABSPATH' ) || exit;

/**
 * Pure, side-effect-free: turns the wizard's collected answers plus a
 * {@see SiteInspector::inspect()} snapshot into "what would be written" and a
 * list of warnings, for the confirm step to render before anything is saved.
 *
 * Never calls a WordPress write API. The actual write happens only in
 * {@see WizardApplier}, and only after the user explicitly confirms.
 */
class WizardPlanner {

	/**
	 * Build the plan.
	 *
	 * @param array{languages:array<int,array<string,mixed>>,default_code:string,url_mode:string} $answers    Wizard answers.
	 * @param array<string,mixed>                                                                 $inspection A {@see SiteInspector::inspect()} snapshot.
	 * @return array{
	 *     languages_to_add:array<int,array<string,mixed>>,
	 *     default_code:string,
	 *     settings_patch:array<string,mixed>,
	 *     will_flush_rewrite:bool,
	 *     warnings:array<int,array{code:string,message:string,context:array<string,mixed>}>
	 * }
	 */
	public function build( array $answers, array $inspection ) {
		$existing_codes    = array_column( $inspection['existing_languages'], 'code' );
		$existing_prefixes = array_column( $inspection['existing_languages'], 'url_prefix', 'code' );

		$languages_to_add = array();
		foreach ( $answers['languages'] as $language ) {
			if ( ! in_array( $language['code'], $existing_codes, true ) ) {
				$languages_to_add[] = $language;
			}
		}

		$settings_patch = array();
		$url_mode       = $answers['url_mode'];
		if ( '' !== $url_mode && $url_mode !== $inspection['current_url_mode'] ) {
			$settings_patch['url_mode'] = $url_mode;
		}

		return array(
			'languages_to_add'   => $languages_to_add,
			'default_code'       => $answers['default_code'],
			'settings_patch'     => $settings_patch,
			'will_flush_rewrite' => ! empty( $languages_to_add ) || ! empty( $settings_patch ),
			'warnings'           => $this->warnings( $answers, $inspection, $existing_prefixes ),
		);
	}

	/**
	 * Build the warning list.
	 *
	 * @param array<string,mixed>  $answers           Wizard answers.
	 * @param array<string,mixed>  $inspection         Site inspection snapshot.
	 * @param array<string,string> $existing_prefixes Existing language code => url_prefix.
	 * @return array<int,array{code:string,message:string,context:array<string,mixed>}>
	 */
	private function warnings( array $answers, array $inspection, array $existing_prefixes ) {
		$warnings = array();

		if ( ! empty( $inspection['has_existing_settings'] ) ) {
			$warnings[] = array(
				'code'    => 'existing_settings',
				'message' => __( 'This site already has WakaLang settings. Confirming will add to them, not replace them.', 'wakalang' ),
				'context' => array(),
			);
		}

		$submitted_prefixes = array();
		foreach ( (array) ( $answers['languages'] ?? array() ) as $language ) {
			$code   = (string) $language['code'];
			$prefix = (string) $language['url_prefix'];

			if ( isset( $existing_prefixes[ $code ] ) ) {
				// Re-submitting a language's own existing prefix is a no-op, not a conflict.
				continue;
			}

			// $code is guaranteed absent from $existing_prefixes here (the guard
			// above continues past it), so any match below is necessarily a
			// different language's prefix.
			if ( in_array( $prefix, $existing_prefixes, true ) ) {
				$warnings[] = array(
					'code'    => 'prefix_conflict',
					/* translators: %s: URL prefix segment. */
					'message' => sprintf( __( 'The URL prefix "%s" is already used by another language.', 'wakalang' ), $prefix ),
					'context' => array(
						'prefix' => $prefix,
						'code'   => $code,
					),
				);
			}

			if ( isset( $submitted_prefixes[ $prefix ] ) ) {
				$warnings[] = array(
					'code'    => 'duplicate_prefix_in_answers',
					/* translators: %s: URL prefix segment. */
					'message' => sprintf( __( 'The URL prefix "%s" is used by more than one language you selected.', 'wakalang' ), $prefix ),
					'context' => array( 'prefix' => $prefix ),
				);
			}
			$submitted_prefixes[ $prefix ] = true;
		}

		foreach ( (array) ( $inspection['conflicting_plugins'] ?? array() ) as $plugin ) {
			$warnings[] = array(
				'code'    => 'conflicting_plugin',
				/* translators: %s: other plugin's name. */
				'message' => sprintf( __( '%s is active and may already manage multilingual URLs on this site.', 'wakalang' ), $plugin['label'] ),
				'context' => $plugin,
			);
		}

		return $warnings;
	}
}
