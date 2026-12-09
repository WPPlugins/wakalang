<?php
/**
 * Resolves Contact Form 7 shortcodes to the current language's form.
 *
 * @package WakaLang
 */

namespace WakaLang\Integrations;

use WakaLang\Frontend\FrontRequestGuard;
use WakaLang\Language\LanguageContext;
use WakaLang\Translation\TranslationResolver;

defined( 'ABSPATH' ) || exit;

/**
 * Makes `[contact-form-7 id="…"]` render the form of the URL's language.
 *
 * Contact Form 7 stores each form as a `wpcf7_contact_form` post. A site that
 * translated its forms (for example with WPML's CF7 Multilingual, imported by
 * `wp wakalang migrate wpml`) has one form per language linked in a WakaLang
 * translation group, but pages keep the default language's id in their
 * shortcode. Without this integration every language showed that form.
 *
 * CF7 passes the shortcode attributes through `shortcode_atts( …, 'wpcf7' )`,
 * so the `shortcode_atts_wpcf7` filter swaps `id` for the translation in the
 * current language (taken from the URL prefix). Both the numeric id and the
 * 7-character hash CF7 5.8+ writes are recognised. The block editor's form
 * block saves the same shortcode, so blocks follow the same path. Submission
 * needs no extra hook: the rendered form's hidden `_wpcf7` field already
 * carries the translated form's id, so CF7 uses that form's mail settings.
 *
 * Fail-open: no translation, an unlinked form, a target that is not a CF7 form,
 * or a `title`-only shortcode leaves the attributes untouched. Front-end
 * requests only; no settings, no external communication (Issue W12).
 */
class ContactForm7Integration {

	use FrontRequestGuard;

	/**
	 * CF7's contact form post type.
	 */
	const POST_TYPE = 'wpcf7_contact_form';

	/**
	 * Translation resolver.
	 *
	 * @var TranslationResolver
	 */
	private $resolver;

	/**
	 * Current language context.
	 *
	 * @var LanguageContext
	 */
	private $context;

	/**
	 * Constructor.
	 *
	 * @param TranslationResolver $resolver Translation resolver.
	 * @param LanguageContext     $context  Current language context.
	 */
	public function __construct( TranslationResolver $resolver, LanguageContext $context ) {
		$this->resolver = $resolver;
		$this->context  = $context;
	}

	/**
	 * Register on front-end requests while Contact Form 7 is active.
	 *
	 * @return void
	 */
	public function register() {
		if ( ! $this->is_front_request() || ! $this->is_cf7_active() ) {
			return;
		}

		add_filter( 'shortcode_atts_wpcf7', array( $this, 'filter_shortcode_atts' ), 10, 1 );
	}

	/**
	 * Swap the shortcode's form id for the current language's translation.
	 *
	 * @param array<string,mixed>|mixed $out Combined shortcode attributes.
	 * @return array<string,mixed>|mixed
	 */
	public function filter_shortcode_atts( $out ) {
		if ( ! is_array( $out ) || ! isset( $out['id'] ) || ! is_scalar( $out['id'] ) ) {
			return $out;
		}

		$form_id = $this->form_id( trim( (string) $out['id'] ) );
		if ( $form_id <= 0 ) {
			return $out;
		}

		$target = $this->resolver->resolve_object_id( 'post', $form_id, $this->context->get_current_language() );
		if ( null === $target || $target <= 0 || $target === $form_id ) {
			return $out;
		}

		if ( self::POST_TYPE !== $this->post_type_of( $target ) ) {
			return $out;
		}

		$out['id'] = (string) $target;

		return $out;
	}

	/**
	 * The form's post id from a shortcode `id` (numeric id or CF7 hash).
	 *
	 * @param string $id Raw shortcode id.
	 * @return int 0 when it names no form.
	 */
	private function form_id( $id ) {
		if ( '' === $id ) {
			return 0;
		}

		// CF7 tries the hash first, then the numeric id; mirror that order.
		$by_hash = $this->form_id_by_hash( $id );
		if ( $by_hash > 0 ) {
			return $by_hash;
		}

		if ( ! ctype_digit( $id ) ) {
			return 0;
		}

		$form_id = (int) $id;

		return self::POST_TYPE === $this->post_type_of( $form_id ) ? $form_id : 0;
	}

	/**
	 * Whether Contact Form 7 is loaded (overridable for tests).
	 *
	 * @return bool
	 */
	protected function is_cf7_active() {
		return defined( 'WPCF7_VERSION' ) || class_exists( 'WPCF7_ContactForm' );
	}

	/**
	 * The form id behind a CF7 5.8+ hash, or 0 (overridable for tests).
	 *
	 * @param string $hash Shortcode id that may be a hash.
	 * @return int
	 */
	protected function form_id_by_hash( $hash ) {
		if ( ! function_exists( 'wpcf7_get_contact_form_by_hash' ) ) {
			return 0;
		}

		$form = wpcf7_get_contact_form_by_hash( $hash );

		return is_object( $form ) && method_exists( $form, 'id' ) ? (int) $form->id() : 0;
	}

	/**
	 * A post's type (overridable for tests).
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	protected function post_type_of( $post_id ) {
		$type = get_post_type( (int) $post_id );

		return is_string( $type ) ? $type : '';
	}
}
