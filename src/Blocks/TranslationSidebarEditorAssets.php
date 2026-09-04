<?php
/**
 * Enqueues the Gutenberg translation sidebar.
 *
 * @package WakaLang
 */

namespace WakaLang\Blocks;

use WakaLang\Infrastructure\TranslatablePostTypes;
use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Loads the editor-only translation sidebar bundle (Issue #713).
 *
 * The bundle is a progressive enhancement. On WordPress 6.4–6.8 the core
 * Abilities REST route does not exist, so the script is harmlessly absent from
 * the editor and the classic PHP meta box remains available.
 */
class TranslationSidebarEditorAssets {

	/**
	 * Script handle.
	 */
	const HANDLE = 'wakalang-translation-sidebar';

	/**
	 * Object name for the localized editor configuration.
	 */
	const CONFIG = 'wakalangTranslationSidebarSettings';

	/**
	 * Translatable post-type resolver.
	 *
	 * @var TranslatablePostTypes
	 */
	private $post_types;

	/**
	 * Language registry used to localize the editor choices.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Whether the core Abilities REST surface is available.
	 *
	 * @var bool
	 */
	private $abilities_available;

	/**
	 * Constructor.
	 *
	 * @param TranslatablePostTypes $post_types Supported post types.
	 * @param LanguageRepository    $languages  Language registry.
	 * @param bool|null             $abilities_available Whether Abilities REST is available.
	 */
	public function __construct( TranslatablePostTypes $post_types, LanguageRepository $languages, ?bool $abilities_available = null ) {
		$this->post_types          = $post_types;
		$this->languages           = $languages;
		$this->abilities_available = null !== $abilities_available ? $abilities_available : function_exists( 'wp_get_ability' );
	}

	/**
	 * Hook the editor asset enqueue.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue' ) );
	}

	/**
	 * Enqueue the built translation sidebar when it is present.
	 *
	 * @return void
	 */
	public function enqueue() {
		if ( ! $this->abilities_available ) {
			return;
		}

		$dir        = dirname( __DIR__, 2 ) . '/assets/editor/translation-sidebar/build';
		$asset_file = $dir . '/index.asset.php';

		if ( ! is_readable( $asset_file ) || ! is_readable( $dir . '/index.js' ) ) {
			return;
		}

		$asset = include $asset_file;

		wp_enqueue_script(
			self::HANDLE,
			plugins_url( 'assets/editor/translation-sidebar/build/index.js', WAKALANG_PLUGIN_FILE ),
			isset( $asset['dependencies'] ) ? $asset['dependencies'] : array(),
			isset( $asset['version'] ) ? $asset['version'] : false,
			true
		);

		wp_localize_script(
			self::HANDLE,
			self::CONFIG,
			array(
				'postTypes'       => array_values( $this->post_types->all() ),
				'languages'       => array_map(
					static function ( \WakaLang\Language\Language $language ) {
						return array(
							'code'  => $language->code(),
							'label' => $language->display_name(),
						);
					},
					$this->languages->enabled()
				),
				'defaultLanguage' => $this->languages->default_code(),
				'adminEditUrl'    => admin_url( 'post.php' ),
				'abilityRoute'    => '/wp-abilities/v1/abilities/',
				'slotName'        => 'wakalang.TranslationSidebarAfterLinking',
			)
		);

		wp_set_script_translations( self::HANDLE, 'wakalang', dirname( __DIR__, 2 ) . '/languages' );
	}
}
