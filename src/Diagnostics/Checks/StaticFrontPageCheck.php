<?php
/**
 * Check: static front page / posts page language coverage.
 *
 * @package WakaLang
 */

namespace WakaLang\Diagnostics\Checks;

use WakaLang\Diagnostics\AbstractCheck;
use WakaLang\Diagnostics\Finding;
use WakaLang\Translation\StaticFrontPageCoverage;

defined( 'ABSPATH' ) || exit;

/**
 * "静的フロントページ/投稿ページの言語対応" (issue #286).
 *
 * On a static-front-page setup, a language without a translated front/posts page
 * shows the default-language page ({@see \WakaLang\Frontend\StaticPageFilter}).
 * Wraps the already-bounded {@see StaticFrontPageCoverage} (a couple of option
 * ids), turning each gap into a finding with a fix pointer.
 */
class StaticFrontPageCheck extends AbstractCheck {

	/**
	 * Static front/posts page coverage.
	 *
	 * @var StaticFrontPageCoverage
	 */
	private $coverage;

	/**
	 * Constructor.
	 *
	 * @param StaticFrontPageCoverage $coverage Static front/posts page coverage.
	 */
	public function __construct( StaticFrontPageCoverage $coverage ) {
		$this->coverage = $coverage;
	}

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function id() {
		return 'static_front_page';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'Static front page', 'wakalang' );
	}

	/**
	 * Run the check.
	 *
	 * @return Finding[]
	 */
	public function run() {
		$summary = $this->coverage->summary();

		if ( empty( $summary['enabled'] ) ) {
			return array(
				$this->good(
					'not_static',
					__( 'No static front page is configured', 'wakalang' ),
					__( 'The site shows the latest posts on the front page, so there is no front/posts page to translate.', 'wakalang' )
				),
			);
		}

		if ( empty( $summary['missing'] ) ) {
			return array(
				$this->good(
					'front_page_covered',
					__( 'The front and posts pages are translated', 'wakalang' ),
					__( 'Every enabled language has a translation of the static front page and posts page.', 'wakalang' )
				),
			);
		}

		$fix = array(
			'label' => __( 'Open the Translation Hub', 'wakalang' ),
			'url'   => admin_url( 'admin.php?page=wakalang-translation-hub' ),
		);

		$findings = array();
		foreach ( $summary['missing'] as $gap ) {
			$findings[] = $this->recommended(
				'front_page_untranslated',
				__( 'A front/posts page is untranslated', 'wakalang' ),
				sprintf(
					/* translators: 1: page role (page_on_front / page_for_posts), 2: language code. */
					__( 'The %1$s has no translation for language "%2$s", so that language shows the default-language page.', 'wakalang' ),
					$gap['role'],
					$gap['language']
				),
				array(
					'type'  => 'language',
					'value' => $gap['language'],
				),
				$fix
			);
		}

		return $findings;
	}
}
