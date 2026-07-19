<?php
/**
 * Editor-only script for the Query Loop language-scope inspector control.
 *
 * @package WakaLang
 */

namespace WakaLang\Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * Enqueues the `core/query` inspector-control script (Issue #291). Unlike
 * {@see LanguageSwitcherBlock} this registers no block of its own — it only
 * extends the editor UI of the core Query Loop block — so it is enqueued
 * directly via `enqueue_block_editor_assets` rather than `register_block_type`.
 */
class QueryLoopLanguageScopeEditorAssets {

	/**
	 * Script handle.
	 */
	const HANDLE = 'wakalang-query-language-scope';

	/**
	 * Enqueue the editor script (front-end/no-op elsewhere).
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue' ) );
	}

	/**
	 * Enqueue the built script, if the block asset build has been run.
	 *
	 * @return void
	 */
	public function enqueue() {
		$dir        = dirname( __DIR__, 2 ) . '/assets/blocks/query-language-scope/build';
		$asset_file = $dir . '/index.asset.php';

		if ( ! is_readable( $asset_file ) || ! is_readable( $dir . '/index.js' ) ) {
			return;
		}

		$asset = include $asset_file;

		wp_enqueue_script(
			self::HANDLE,
			plugins_url( 'assets/blocks/query-language-scope/build/index.js', WAKALANG_PLUGIN_FILE ),
			isset( $asset['dependencies'] ) ? $asset['dependencies'] : array(),
			isset( $asset['version'] ) ? $asset['version'] : false,
			true
		);

		// WordPress does not look in a plugin's own languages/ directory for
		// enqueued scripts, so the path is passed explicitly (mirrors
		// LanguageSwitcherBlock's editor-script translation loading).
		wp_set_script_translations( self::HANDLE, 'wakalang', dirname( __DIR__, 2 ) . '/languages' );
	}
}
