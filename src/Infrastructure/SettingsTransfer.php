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
	 * Both settings and languages are reduced to their **canonical WakaLang keys**
	 * via the same Options chokepoints that sanitise them on save, so the payload
	 * can never carry foreign keys (e.g. a Pro add-on, or some other plugin, having
	 * written extra keys into the shared options) into a portable file.
	 *
	 * @return array<string,mixed>
	 */
	public function export() {
		return array(
			'format'    => self::FORMAT,
			'version'   => defined( 'WAKALANG_VERSION' ) ? WAKALANG_VERSION : '',
			// Intersect drops foreign setting keys; sanitize_languages() rebuilds each
			// language from only its known keys — both reuse the persistence contract.
			'settings'  => array_intersect_key( $this->options->get_settings(), Options::default_settings() ),
			'languages' => $this->options->sanitize_languages( $this->options->get_languages() ),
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

		return is_array( $data ) ? $this->import_array( $data ) : false;
	}

	/**
	 * Restore settings and languages from a decoded export payload.
	 *
	 * Shared by {@see import_json()} and the structured Abilities/CLI surfaces.
	 * Every value is re-sanitised by Options before it is persisted, so a
	 * hand-edited or hostile payload can only write the shapes the admin UI could.
	 *
	 * @param array<string,mixed> $data Decoded export payload.
	 * @return bool True when a valid WakaLang export was applied; false otherwise.
	 */
	public function import_array( array $data ) {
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
