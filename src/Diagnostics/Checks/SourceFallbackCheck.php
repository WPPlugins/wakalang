<?php
/**
 * Reports source-display candidates, never measured visitor traffic.
 *
 * @package WakaLang
 */

namespace WakaLang\Diagnostics\Checks;

use WakaLang\Diagnostics\AbstractCheck;
use WakaLang\Infrastructure\Options;
use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/** Read-only aggregate of potentially untranslated source/language pairs. */
class SourceFallbackCheck extends AbstractCheck {
	/**
	 * Wpdb.
	 *
	 * @var \wpdb
	 */
	private $wpdb;
	/**
	 * Languages.
	 *
	 * @var LanguageRepository
	 */
	private $languages;
	/**
	 * Options.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Construct the diagnostic.
	 *
	 * @param \wpdb              $wpdb Database.
	 * @param LanguageRepository $languages Languages.
	 * @param Options            $options Settings.
	 */
	public function __construct( \wpdb $wpdb, LanguageRepository $languages, Options $options ) {
		$this->wpdb      = $wpdb;
		$this->languages = $languages;
		$this->options   = $options;
	}

	/**
	 * Diagnostic identifier or label.
	 *
	 * @return string
	 */
	public function id() {
		return 'source_fallback';
	}

	/**
	 * Diagnostic identifier or label.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'Untranslated source display', 'wakalang' );
	}

	/**
	 * Report candidate pairs.
	 *
	 * @return \WakaLang\Diagnostics\Finding[]
	 */
	public function run() {
		$settings = $this->options->get_settings();
		$mode     = $settings['missing_translation_mode'];
		if ( ! in_array( $mode, array( 'show_source', 'redirect_source' ), true ) ) {
			return array( $this->good( 'disabled', $this->label(), __( 'Source display is disabled; existing 404 behavior is preserved.', 'wakalang' ) ) );
		}
		$db    = $this->wpdb;
		$table = \WakaLang\Infrastructure\Database::table( $db );
		$total = 0;
		foreach ( $this->languages->enabled() as $language ) {
			if ( $language->code() === $this->languages->default_code() ) {
				continue;
			}
			// Each query is an aggregate, with no full post objects or URL probing.
			$total += (int) $db->get_var( $db->prepare( "SELECT COUNT(DISTINCT p.ID) FROM %i p INNER JOIN %i s ON s.object_id=p.ID AND s.object_type='post' WHERE s.language_code=%s AND p.post_type IN ('post','page') AND p.post_status='publish' AND p.post_password='' AND p.ID NOT IN (%d,%d) AND NOT EXISTS (SELECT 1 FROM %i t INNER JOIN %i tp ON tp.ID=t.object_id WHERE t.group_id=s.group_id AND t.object_type='post' AND t.language_code=%s AND tp.post_status='publish' AND tp.post_type=p.post_type)", $db->posts, $table, $this->languages->default_code(), (int) get_option( 'page_on_front' ), (int) get_option( 'page_for_posts' ), $table, $db->posts, $language->code() ) );
		}
		if ( 'redirect_source' === $mode ) {
			return array(
				$this->good(
					'candidates',
					$this->label(),
					sprintf(
						/* translators: %d: number of public source/target-language pairs. */
						__( '%d source/target-language pairs are candidates for a 301 redirect to the default-language page. Counts published, unprotected default-language posts and pages without a published target, excluding front/posts pages. Exact path routing and integration overrides may reduce this count. This is not a visitor count.', 'wakalang' ),
						$total
					)
				),
			);
		}
		return array(
			$this->good(
				'candidates',
				$this->label(),
				sprintf(
					/* translators: %d: number of public source/target-language pairs. */
					__( '%d source/target-language pairs are candidates for translation-in-progress display. Counts published, unprotected default-language posts and pages without a published target, excluding front/posts pages. Exact path routing and integration overrides may reduce this count. This is not a visitor count.', 'wakalang' ),
					$total
				)
			),
		);
	}
}
