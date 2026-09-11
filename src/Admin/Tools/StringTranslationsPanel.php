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
 * Renders the per-language site "face" form (title / tagline / date & time
 * format / week start day / logo / site icon) and handles the
 * `save_string_translations` POST action (PRODUCT_SPEC §5.2 "wakalang_string_translations",
 * §9.6, §4.1 "サイト表層設定の言語別上書き", Issue #709). Split out of
 * {@see \WakaLang\Admin\ToolsPage}. Arbitrary theme-string translation is a Pro
 * concern (PRODUCT_SPEC §3.3); the free edition covers only the site's "face".
 */
class StringTranslationsPanel {

	/**
	 * Script handle for the logo/site-icon media picker.
	 */
	const MEDIA_SCRIPT_HANDLE = 'wakalang-site-face-media';

	/**
	 * Site "face" translation store.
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
	 * Enqueue the logo/site-icon media picker script.
	 *
	 * Called from {@see \WakaLang\Admin\ToolsPage::enqueue_assets()}, already
	 * scoped to the Tools screen's own hook suffix; `wp_enqueue_media()` pulls in
	 * the (sizable) media-modal scripts, so it is additionally scoped to the
	 * "strings" tab rather than loading on every Tools tab.
	 *
	 * @return void
	 */
	public function enqueue_assets() {
		wp_enqueue_media();

		wp_enqueue_script(
			self::MEDIA_SCRIPT_HANDLE,
			plugins_url( 'assets/admin/site-face-media.js', WAKALANG_PLUGIN_FILE ),
			array(),
			defined( 'WAKALANG_VERSION' ) ? WAKALANG_VERSION : false,
			true
		);
	}

	/**
	 * Render the "String translations" section (site "face" fields per language).
	 *
	 * Lists each enabled, non-default language with title/tagline, date/time
	 * format + week start day, and a logo/site-icon media picker.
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
		<p class="description">
			<?php esc_html_e( 'Also translate the date/time display, week start day, logo and site icon. The default language keeps the values from Settings → General and Appearance.', 'wakalang' ); ?>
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
						<?php $this->render_language_row( $language, isset( $stored[ $language->code() ] ) ? $stored[ $language->code() ] : array() ); ?>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php submit_button( __( 'Save string translations', 'wakalang' ), 'primary' ); ?>
		</form>
		<?php
	}

	/**
	 * Render one language's form-table row.
	 *
	 * @param \WakaLang\Language\Language $language Target language.
	 * @param array<string,string>        $values   This language's stored field values.
	 * @return void
	 */
	private function render_language_row( $language, array $values ) {
		$code = $language->code();
		?>
		<tr>
			<th scope="row"><?php echo esc_html( $language->display_name() ); ?></th>
			<td>
				<?php $this->render_text_field( $code, 'blogname', __( 'Site title', 'wakalang' ), $values ); ?>
				<?php $this->render_text_field( $code, 'blogdescription', __( 'Tagline', 'wakalang' ), $values ); ?>
				<?php
				$this->render_text_field(
					$code,
					'banner_message',
					__( 'Language suggestion banner', 'wakalang' ),
					$values,
					sprintf(
						/* translators: %s: literal "%s" placeholder. */
						__( 'Text of the "also available in another language" bar shown to visitors whose browser language differs. Use %s where the target language\'s name should appear.', 'wakalang' ),
						'%s'
					)
				);
				?>
				<?php $this->render_date_time_fields( $code, $values ); ?>
				<?php $this->render_media_field( $code, 'custom_logo', __( 'Logo', 'wakalang' ), $values ); ?>
				<?php $this->render_media_field( $code, 'site_icon', __( 'Site icon', 'wakalang' ), $values ); ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Render one plain-text field (site title / tagline / date / time format /
	 * banner message).
	 *
	 * @param string               $code        Language code.
	 * @param string               $field       One of StringTranslations::FIELDS.
	 * @param string               $label       Field label.
	 * @param array<string,string> $values      This language's stored field values.
	 * @param string               $description Optional help text shown beneath the input.
	 * @return void
	 */
	private function render_text_field( $code, $field, $label, array $values, $description = '' ) {
		$value = isset( $values[ $field ] ) ? $values[ $field ] : '';
		$id    = 'wakalang-string-' . $code . '-' . $field;
		?>
		<p>
			<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></label><br />
			<input
				type="text"
				class="regular-text"
				id="<?php echo esc_attr( $id ); ?>"
				name="wakalang_string_translations[<?php echo esc_attr( $code ); ?>][<?php echo esc_attr( $field ); ?>]"
				value="<?php echo esc_attr( $value ); ?>" />
		</p>
		<?php if ( '' !== $description ) : ?>
			<p class="description"><?php echo esc_html( $description ); ?></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Render the date format / time format / week start day fields.
	 *
	 * @param string               $code   Language code.
	 * @param array<string,string> $values This language's stored field values.
	 * @return void
	 */
	private function render_date_time_fields( $code, array $values ) {
		$this->render_text_field( $code, 'date_format', __( 'Date format', 'wakalang' ), $values );
		$this->render_text_field( $code, 'time_format', __( 'Time format', 'wakalang' ), $values );
		?>
		<p class="description">
			<?php
			printf(
				/* translators: %s: link to the WordPress.org date/time format documentation. */
				esc_html__( 'Uses PHP date() format characters. See the %s.', 'wakalang' ),
				'<a href="' . esc_url( 'https://wordpress.org/documentation/article/customize-date-and-time-format/' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'formatting documentation', 'wakalang' ) . '</a>'
			);
			?>
		</p>
		<?php
		$select_id = 'wakalang-string-' . $code . '-start_of_week';
		$current   = isset( $values['start_of_week'] ) ? $values['start_of_week'] : '';
		?>
		<p>
			<label for="<?php echo esc_attr( $select_id ); ?>"><?php esc_html_e( 'Week starts on', 'wakalang' ); ?></label><br />
			<select id="<?php echo esc_attr( $select_id ); ?>" name="wakalang_string_translations[<?php echo esc_attr( $code ); ?>][start_of_week]">
				<option value=""<?php selected( '', $current ); ?>><?php esc_html_e( '— Use the default language\'s setting —', 'wakalang' ); ?></option>
				<?php foreach ( $this->weekdays() as $day => $weekday_label ) : ?>
					<option value="<?php echo esc_attr( (string) $day ); ?>"<?php selected( (string) $day, $current ); ?>><?php echo esc_html( $weekday_label ); ?></option>
				<?php endforeach; ?>
			</select>
		</p>
		<?php
	}

	/**
	 * Render a logo/site-icon media picker field.
	 *
	 * The hidden input carries the attachment id that gets submitted;
	 * assets/admin/site-face-media.js wires the "Select image" / "Remove image"
	 * buttons to it via `data-wakalang-media-target`.
	 *
	 * @param string               $code   Language code.
	 * @param string               $field  'custom_logo' or 'site_icon'.
	 * @param string               $label  Field label.
	 * @param array<string,string> $values This language's stored field values.
	 * @return void
	 */
	private function render_media_field( $code, $field, $label, array $values ) {
		$attachment_id = isset( $values[ $field ] ) ? absint( $values[ $field ] ) : 0;
		$input_id      = 'wakalang-string-' . $code . '-' . $field;
		?>
		<p class="wakalang-site-face-media">
			<label for="<?php echo esc_attr( $input_id ); ?>"><?php echo esc_html( $label ); ?></label><br />
			<span class="wakalang-site-face-media__preview" data-wakalang-preview-for="<?php echo esc_attr( $input_id ); ?>">
				<?php if ( $attachment_id > 0 ) : ?>
					<?php echo wp_get_attachment_image( $attachment_id, array( 64, 64 ) ); ?>
				<?php endif; ?>
			</span>
			<input
				type="hidden"
				id="<?php echo esc_attr( $input_id ); ?>"
				name="wakalang_string_translations[<?php echo esc_attr( $code ); ?>][<?php echo esc_attr( $field ); ?>]"
				value="<?php echo esc_attr( $attachment_id > 0 ? (string) $attachment_id : '' ); ?>" />
			<button
				type="button"
				class="button wakalang-site-face-media__select"
				data-wakalang-media-target="<?php echo esc_attr( $input_id ); ?>"
				data-wakalang-media-title="<?php echo esc_attr( $label ); ?>"><?php esc_html_e( 'Select image', 'wakalang' ); ?></button>
			<button
				type="button"
				class="button wakalang-site-face-media__remove"
				data-wakalang-media-target="<?php echo esc_attr( $input_id ); ?>"
				<?php disabled( 0 === $attachment_id ); ?>><?php esc_html_e( 'Remove image', 'wakalang' ); ?></button>
		</p>
		<?php
	}

	/**
	 * Weekday labels for the "Week starts on" select, 0 (Sunday) through 6
	 * (Saturday) — matching WordPress core's own `start_of_week` convention
	 * (Settings → General → Week Starts On).
	 *
	 * Plain translatable strings rather than `$wp_locale->get_weekday()`: this
	 * option only ever needs the day *names*, not calendar/date-format locale
	 * data, so it does not need a `WP_Locale` dependency.
	 *
	 * @return array<int,string>
	 */
	private function weekdays() {
		return array(
			0 => __( 'Sunday', 'wakalang' ),
			1 => __( 'Monday', 'wakalang' ),
			2 => __( 'Tuesday', 'wakalang' ),
			3 => __( 'Wednesday', 'wakalang' ),
			4 => __( 'Thursday', 'wakalang' ),
			5 => __( 'Friday', 'wakalang' ),
			6 => __( 'Saturday', 'wakalang' ),
		);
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
