<?php
/**
 * Activation routine.
 *
 * @package WakaLang
 */

namespace WakaLang;

use WakaLang\Infrastructure\Database;
use WakaLang\Infrastructure\Options;
use WakaLang\Infrastructure\RewriteRules;
use WakaLang\Integrations\WpmlCompatLayer;
use WakaLang\Language\LanguageRepository;
use WakaLang\Migration\MigrationPrepMode;
use WakaLang\Permissions\TranslationRoles;

defined( 'ABSPATH' ) || exit;

/**
 * Runs on plugin activation: seeds default languages and settings, creates the
 * custom translations table (current site only — no multisite network loop,
 * PRODUCT_SPEC §2.5), and flushes rewrite rules — except in migration
 * preparation mode (WPML active, W7), where the public URLs are left alone.
 */
class Activator {

	/**
	 * Activate the plugin.
	 *
	 * @return void
	 */
	public static function activate() {
		$options = new Options();

		if ( empty( $options->get_languages() ) ) {
			$options->update_languages( self::default_languages() );
		}

		$options->maybe_seed_settings();

		// Minimal translation permission model (Issue #304): the Translation
		// Contributor / Translation Editor roles. Idempotent — leaves an
		// already-existing role untouched.
		( new TranslationRoles() )->register();

		// Create the custom translations table (current site only).
		Database::install();

		// WPML's options may have changed while WakaLang was inactive, so the
		// cached footprint is read again on the next request (Issue #1083).
		WpmlCompatLayer::forget_footprint();

		// Migration preparation mode (W7): while WPML is active it owns the
		// public URLs, so WakaLang's prefixed rules are not baked in now. They
		// are flushed in on the first request after WPML is deactivated
		// (MigrationPrepMode::sync_rewrite_rules()).
		if ( MigrationPrepMode::is_active() ) {
			update_option( MigrationPrepMode::STATE_OPTION, '1', true );
			return;
		}

		update_option( MigrationPrepMode::STATE_OPTION, '0', true );

		// Register rewrite filters before flushing so prefixed rules are baked in.
		$repository = new LanguageRepository( $options );
		( new RewriteRules( $repository, $options ) )->register();
		flush_rewrite_rules();
	}

	/**
	 * The default language registry shipped on first activation.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function default_languages() {
		return array(
			array(
				'code'        => 'ja',
				'locale'      => 'ja',
				'name'        => 'Japanese',
				'native_name' => '日本語',
				'url_prefix'  => 'ja',
				'enabled'     => true,
				'is_default'  => true,
			),
			array(
				'code'        => 'en',
				'locale'      => 'en_US',
				'name'        => 'English',
				'native_name' => 'English',
				'url_prefix'  => 'en',
				'enabled'     => true,
				'is_default'  => false,
			),
		);
	}
}
