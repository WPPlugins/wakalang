<?php
/**
 * Language switcher block registration.
 *
 * @package WakaLang
 */

namespace WakaLang\Blocks;

use WakaLang\Frontend\LanguageSwitcher;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the dynamic language switcher block.
 */
class LanguageSwitcherBlock {

	/**
	 * Front-end language switcher renderer.
	 *
	 * @var LanguageSwitcher
	 */
	private $switcher;

	/**
	 * Constructor.
	 *
	 * @param LanguageSwitcher $switcher Language switcher renderer.
	 */
	public function __construct( LanguageSwitcher $switcher ) {
		$this->switcher = $switcher;
	}

	/**
	 * Register the dynamic block.
	 *
	 * @return void
	 */
	public function register() {
		$metadata = dirname( __DIR__, 2 ) . '/assets/blocks/language-switcher/build';

		if ( ! is_readable( $metadata . '/block.json' ) ) {
			return;
		}

		$block_type = register_block_type(
			$metadata,
			array(
				'render_callback' => array( $this, 'render' ),
			)
		);

		// Load the editor script's bundled JS translations. WordPress does not
		// look in a plugin's own languages/ directory for block scripts, so the
		// path has to be passed explicitly. The JSON is named with an MD5 of the
		// editor script's plugin-relative path (see scripts/i18n-make-json.sh).
		if ( $block_type instanceof \WP_Block_Type ) {
			$languages = dirname( __DIR__, 2 ) . '/languages';

			foreach ( $block_type->editor_script_handles as $handle ) {
				wp_set_script_translations( $handle, 'wakalang', $languages );
			}
		}
	}

	/**
	 * Render callback for the dynamic block.
	 *
	 * @param array<string,mixed> $attributes Block attributes.
	 * @return string
	 */
	public function render( $attributes ) {
		$rendered = wp_kses(
			$this->switcher->render(
				array(
					'show'         => isset( $attributes['show'] ) ? $attributes['show'] : 'native',
					'hide_current' => ! empty( $attributes['hideCurrent'] ),
					'class'        => isset( $attributes['className'] ) ? $attributes['className'] : '',
					'flags'        => isset( $attributes['flags'] ) ? $attributes['flags'] : null,
					'style'        => isset( $attributes['style'] ) ? $attributes['style'] : null,
				)
			),
			LanguageSwitcher::allowed_html()
		);

		// Core style supports are emitted through the block wrapper. Keep the
		// fallback for older WordPress versions and the vendor-free test stubs.
		if ( ! function_exists( 'get_block_wrapper_attributes' ) ) {
			return $rendered;
		}

		$wrapper_attributes = (string) get_block_wrapper_attributes();
		if ( '' === $wrapper_attributes ) {
			return $rendered;
		}

		return '<div ' . $wrapper_attributes . '>' . $rendered . '</div>';
	}
}
