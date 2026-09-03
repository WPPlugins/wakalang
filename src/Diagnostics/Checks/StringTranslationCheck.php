<?php
/**
 * Check: theme/plugin interface strings vs WakaLang's translation scope.
 *
 * @package WakaLang
 */

namespace WakaLang\Diagnostics\Checks;

use WakaLang\Diagnostics\AbstractCheck;
use WakaLang\Diagnostics\Finding;
use WakaLang\Diagnostics\StringTranslationEnvironment;

defined( 'ABSPATH' ) || exit;

/**
 * Informational guidance (issue #290): where do theme/plugin interface strings
 * get translated?
 *
 * WakaLang translates content, URLs and the site's core "face" fields (title,
 * tagline, date/time display, logo, site icon; Issue #709). It deliberately
 * does not scan gettext strings from themes and
 * plugins ({@see \WakaLang\Frontend\LocaleSwitcher} shows those through the
 * language pack for each locale). This is not a fault to fix, so it is emitted
 * as a non-problem "good" finding — the Doctor's informational lane — that
 * points users at WordPress language packs and, if they need to hand-edit
 * strings, a dedicated tool such as Loco Translate. When Loco Translate is
 * already active the copy reframes to role separation, not a duplicate feature.
 * Bounded and read-only: it inspects only the environment seam, no per-post work.
 */
class StringTranslationCheck extends AbstractCheck {

	/**
	 * Environment seam (Loco Translate detection).
	 *
	 * @var StringTranslationEnvironment
	 */
	private $env;

	/**
	 * Constructor.
	 *
	 * @param StringTranslationEnvironment $env Environment seam.
	 */
	public function __construct( StringTranslationEnvironment $env ) {
		$this->env = $env;
	}

	/**
	 * Slug.
	 *
	 * @return string
	 */
	public function id() {
		return 'string_translation';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'Interface string translation', 'wakalang' );
	}

	/**
	 * Run the check.
	 *
	 * @return Finding[]
	 */
	public function run() {
		// Literal slug on purpose: checks never import the Admin page classes.
		$guide = array(
			'label' => __( 'Open the Guide', 'wakalang' ),
			'url'   => admin_url( 'admin.php?page=wakalang-guide&tab=usage' ),
		);

		if ( $this->env->loco_translate_active() ) {
			$id      = 'loco_role_separation';
			$label   = __( 'Loco Translate handles interface strings', 'wakalang' );
			$message = __( 'Loco Translate is active. It and WakaLang do complementary work, not the same job: Loco Translate edits theme and plugin gettext strings, while WakaLang handles your content, URLs, and the site\'s core "face" fields (title, tagline, date/time display, logo, site icon). There is nothing to fix.', 'wakalang' );
		} else {
			$id      = 'string_scope';
			$label   = __( 'Theme and plugin text uses WordPress language packs', 'wakalang' );
			$message = __( 'WakaLang translates your content, URLs, and the site\'s core "face" fields (title, tagline, date/time display, logo, site icon), but not the interface text that comes from your theme and plugins (buttons, widget labels, form messages). Those gettext strings are supplied by each language pack; to hand-edit ones without an official translation, use a dedicated tool such as Loco Translate. See the Guide for neutral, external links.', 'wakalang' );
		}

		return array( $this->good( $id, $label, $message, null, $guide ) );
	}
}
