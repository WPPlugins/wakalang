<?php
/**
 * Export and import of WakaLang settings + the language registry as JSON.
 *
 * @package WakaLang
 */

namespace WakaLang\Infrastructure;

defined( 'ABSPATH' ) || exit;

/**
 * Serialises the multilingual configuration (settings + languages) to JSON and
 * restores it from a previously exported payload (PRODUCT_SPEC §9.5).
 *
 * Imports are never trusted: every decoded value is re-run through the Options
 * sanitisers before it is persisted, so a hand-edited or hostile file can only
 * write the same shapes the admin UI could.
 */
class SettingsTransfer {

	/**
	 * Marker identifying a WakaLang export (guards against importing a foreign
	 * or unrelated JSON file).
	 */
	const FORMAT = 'wakalang_settings_export';

	/**
	 * Options gateway.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Constructor.
	 *
	 * @param Options $options Options gateway.
	 */
	public function __construct( Options $options ) {
		$this->options = $options;
	}

	/**
	 * The exportable configuration as a structured array.
	 *
	 * @return array<string,mixed>
	 */
	public function export() {
		return array(
			'format'    => self::FORMAT,
			'version'   => defined( 'WAKALANG_VERSION' ) ? WAKALANG_VERSION : '',
			'settings'  => $this->options->get_settings(),
			'languages' => $this->options->get_languages(),
		);
	}

	/**
	 * The exportable configuration as a pretty-printed JSON string.
	 *
	 * @return string
	 */
	public function export_json() {
		return (string) wp_json_encode(
			$this->export(),
			JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
		);
	}

	/**
	 * Restore settings and languages from an exported JSON string.
	 *
	 * @param string $json Exported JSON.
	 * @return bool True when a valid WakaLang export was applied; false otherwise.
	 */
	public function import_json( $json ) {
		$data = json_decode( (string) $json, true );

		if ( ! is_array( $data ) ) {
			return false;
		}

		if ( ! isset( $data['format'] ) || self::FORMAT !== $data['format'] ) {
			return false;
		}

		if ( isset( $data['settings'] ) && is_array( $data['settings'] ) ) {
			// update_settings() sanitises before persisting.
			$this->options->update_settings( $data['settings'] );
		}

		if ( isset( $data['languages'] ) && is_array( $data['languages'] ) ) {
			// update_languages() sanitises before persisting.
			$this->options->update_languages( $data['languages'] );
		}

		return true;
	}
}
