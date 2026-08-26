<?php
/**
 * Cross-tab preservation of settings values not visible on the active section.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin\Settings;

use WakaLang\Infrastructure\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Renders every `wakalang_settings` key not on the active sidebar section as a
 * hidden input, so a partial `options.php` submit never resets a value that
 * simply lives on another tab. Split out of {@see \WakaLang\Admin\SettingsPage}.
 */
class HiddenFieldPreserver {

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
	 * Preserve settings stored in the same option but hidden on another section.
	 *
	 * @param string[] $visible_keys Keys rendered as normal fields.
	 * @return void
	 */
	public function render( array $visible_keys ) {
		$settings = $this->options->get_settings();

		foreach ( Options::default_settings() as $key => $default ) {
			if ( in_array( $key, $visible_keys, true ) ) {
				continue;
			}

			$value = isset( $settings[ $key ] ) ? $settings[ $key ] : $default;
			if ( is_bool( $default ) ) {
				$value = ! empty( $value ) ? '1' : '0';
				?>
				<input type="hidden" name="<?php echo esc_attr( Options::SETTINGS . '[' . $key . ']' ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" />
				<?php
			} elseif ( is_array( $default ) ) {
				$values = is_array( $value ) ? $value : $default;
				foreach ( $values as $entry ) {
					if ( ! is_scalar( $entry ) ) {
						continue;
					}
					?>
					<input type="hidden" name="<?php echo esc_attr( Options::SETTINGS . '[' . $key . '][]' ); ?>" value="<?php echo esc_attr( (string) $entry ); ?>" />
					<?php
				}
			} else {
				?>
				<input type="hidden" name="<?php echo esc_attr( Options::SETTINGS . '[' . $key . ']' ); ?>" value="<?php echo esc_attr( (string) $value ); ?>" />
				<?php
			}
		}
	}
}
