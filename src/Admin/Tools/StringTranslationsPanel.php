<?php
/**
 * "String translations" section for the Tools screen.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin\Tools;

use WakaLang\Admin\ToolsPage;
use WakaLang\Infrastructure\StringTranslations;
use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the per-language site title / tagline form and handles the
 * `save_string_translations` POST action (PRODUCT_SPEC §5.2 "wakalang_string_translations",
 * §9.6). Split out of {@see \WakaLang\Admin\ToolsPage}. Arbitrary theme-string
 * translation is a Pro concern (PRODUCT_SPEC §3.3); the free edition covers
 * only the site's "face".
 */
class StringTranslationsPanel {

	/**
	 * Site title / tagline translation store.
	 *
	 * @var StringTranslations
	 */
	private $strings;

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $repository;

	/**
	 * Constructor.
	 *
	 * @param StringTranslations $strings    Site title / tagline translation store.
	 * @param LanguageRepository $repository Language registry.
	 */
	public function __construct( StringTranslations $strings, LanguageRepository $repository ) {
		$this->strings    = $strings;
		$this->repository = $repository;
	}

	/**
	 * Render the "String translations" section (site title / tagline per language).
	 *
	 * Lists each enabled, non-default language with two inputs (title + tagline).
	 *
	 * @param string $active_tab Active sidebar section id, for the hidden `tab` field.
	 * @return void
	 */
	public function render( $active_tab ) {
		$languages = $this->translatable_languages();

		?>
		<h2><?php esc_html_e( 'String translations', 'wakalang' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Translate the site title and tagline for each language. The default language keeps the values from Settings → General.', 'wakalang' ); ?>
		</p>
		<?php

		if ( empty( $languages ) ) {
			?>
			<p class="description">
				<?php esc_html_e( 'Add an enabled, non-default language to translate these strings.', 'wakalang' ); ?>
			</p>
			<?php
			return;
		}

		$stored = $this->strings->get_all();
		?>
		<form method="post">
			<?php ToolsPage::render_form_action_fields( 'save_string_translations' ); ?>
			<?php ToolsPage::render_tab_field( $active_tab ); ?>
			<table class="form-table" role="presentation">
				<tbody>
					<?php foreach ( $languages as $language ) : ?>
						<?php
						$code     = $language->code();
						$blogname = isset( $stored[ $code ]['blogname'] ) ? $stored[ $code ]['blogname'] : '';
						$tagline  = isset( $stored[ $code ]['blogdescription'] ) ? $stored[ $code ]['blogdescription'] : '';
						$name_id  = 'wakalang-string-' . $code . '-blogname';
						$desc_id  = 'wakalang-string-' . $code . '-blogdescription';
						?>
						<tr>
							<th scope="row"><?php echo esc_html( $language->display_name() ); ?></th>
							<td>
								<p>
									<label for="<?php echo esc_attr( $name_id ); ?>"><?php esc_html_e( 'Site title', 'wakalang' ); ?></label><br />
									<input
										type="text"
										class="regular-text"
										id="<?php echo esc_attr( $name_id ); ?>"
										name="wakalang_string_translations[<?php echo esc_attr( $code ); ?>][blogname]"
										value="<?php echo esc_attr( $blogname ); ?>" />
								</p>
								<p>
									<label for="<?php echo esc_attr( $desc_id ); ?>"><?php esc_html_e( 'Tagline', 'wakalang' ); ?></label><br />
									<input
										type="text"
										class="regular-text"
										id="<?php echo esc_attr( $desc_id ); ?>"
										name="wakalang_string_translations[<?php echo esc_attr( $code ); ?>][blogdescription]"
										value="<?php echo esc_attr( $tagline ); ?>" />
								</p>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php submit_button( __( 'Save string translations', 'wakalang' ), 'primary' ); ?>
		</form>
		<?php
	}

	/**
	 * Persist the submitted site title / tagline translations, and redirect back
	 * to the Tools screen with a status notice.
	 *
	 * Only enabled, non-default languages are accepted; every value is sanitised
	 * by {@see StringTranslations::sanitize()}. Nonce + capability are verified
	 * in {@see \WakaLang\Admin\ToolsPage::handle_actions()} before dispatching here.
	 *
	 * @param string $tab Allowlisted `tab` value to carry through the redirect.
	 * @return void
	 */
	public function handle( $tab ) {
		// Per-value sanitisation happens inside StringTranslations::update(); only
		// unslash the raw nested array here.
		$raw = isset( $_POST['wakalang_string_translations'] ) && is_array( $_POST['wakalang_string_translations'] )
			? wp_unslash( $_POST['wakalang_string_translations'] ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitised per-value by StringTranslations::sanitize().
			: array();

		$allowed = array();
		foreach ( $this->translatable_languages() as $language ) {
			$allowed[] = $language->code();
		}

		$this->strings->update( (array) $raw, $allowed );

		ToolsPage::redirect_with_args( array( 'wakalang_tools' => 'strings_saved' ), $tab );
	}

	/**
	 * The enabled, non-default {@see \WakaLang\Language\Language} objects.
	 *
	 * @return array<int,\WakaLang\Language\Language>
	 */
	private function translatable_languages() {
		$default   = $this->repository->default_code();
		$languages = array();

		foreach ( $this->repository->enabled() as $language ) {
			if ( $language->code() !== $default ) {
				$languages[] = $language;
			}
		}

		return $languages;
	}
}
