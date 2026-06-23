<?php
/**
 * `wp wakalang language` commands.
 *
 * @package WakaLang
 */

namespace WakaLang\Cli;

use WakaLang\Language\LanguageRepository;
use WakaLang\Language\LanguageValidator;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Lists and adds languages from the command line (config CLI, Free).
 *
 * Thin wrapper over {@see LanguageRepository}; `add` reuses the same sanitisers,
 * validators and conflict-checked {@see LanguageRepository::create()} write path
 * as the REST controller and the abilities (DRY across every surface).
 */
class LanguageCommand {

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository $languages Language registry.
	 */
	public function __construct( LanguageRepository $languages ) {
		$this->languages = $languages;
	}

	/**
	 * List the configured languages.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format. Accepts `table` (default) or `json`.
	 *
	 * @param array<int,string>    $args       Positional args (unused).
	 * @param array<string,string> $assoc_args Associative args.
	 * @return void
	 */
	public function list_items( $args, $assoc_args ) {
		unset( $args );

		$rows = array();
		foreach ( $this->languages->all() as $language ) {
			$rows[] = array(
				'code'        => $language->code(),
				'url_prefix'  => $language->url_prefix(),
				'locale'      => $language->locale(),
				'native_name' => $language->native_name(),
				'enabled'     => $language->is_enabled() ? 'yes' : 'no',
				'default'     => $language->is_default() ? 'yes' : 'no',
			);
		}

		CliOutput::rows( isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table', $rows );
	}

	/**
	 * Register a new language.
	 *
	 * ## OPTIONS
	 *
	 * --code=<code>
	 * : Language code (e.g. "ja", "en", "pt-BR").
	 *
	 * --url_prefix=<prefix>
	 * : URL prefix segment (e.g. "ja", "en").
	 *
	 * [--locale=<locale>]
	 * : WordPress locale (e.g. "en_US").
	 *
	 * [--name=<name>]
	 * : English display name.
	 *
	 * [--native_name=<native_name>]
	 * : Native display name.
	 *
	 * [--default]
	 * : Make this the site default language.
	 *
	 * @param array<int,string>    $args       Positional args (unused).
	 * @param array<string,string> $assoc_args Associative args.
	 * @return void
	 */
	public function add( $args, $assoc_args ) {
		unset( $args );

		$code   = LanguageValidator::sanitize_code( isset( $assoc_args['code'] ) ? $assoc_args['code'] : '' );
		$prefix = LanguageValidator::sanitize_prefix( isset( $assoc_args['url_prefix'] ) ? $assoc_args['url_prefix'] : '' );

		$code_valid = LanguageValidator::validate_code( $code );
		if ( is_wp_error( $code_valid ) ) {
			WP_CLI::error( $code_valid->get_error_message() );
		}

		$prefix_valid = LanguageValidator::validate_prefix( $prefix );
		if ( is_wp_error( $prefix_valid ) ) {
			WP_CLI::error( $prefix_valid->get_error_message() );
		}

		$stored = $this->languages->create(
			array(
				'code'        => $code,
				'locale'      => isset( $assoc_args['locale'] ) ? sanitize_text_field( (string) $assoc_args['locale'] ) : '',
				'name'        => isset( $assoc_args['name'] ) ? sanitize_text_field( (string) $assoc_args['name'] ) : '',
				'native_name' => isset( $assoc_args['native_name'] ) ? sanitize_text_field( (string) $assoc_args['native_name'] ) : '',
				'url_prefix'  => $prefix,
				'enabled'     => true,
				'is_default'  => ! empty( $assoc_args['default'] ),
			)
		);

		if ( is_wp_error( $stored ) ) {
			WP_CLI::error( $stored->get_error_message() );
		}

		WP_CLI::success( sprintf( 'Added language "%s" at /%s/.', $stored['code'], $stored['url_prefix'] ) );
	}
}
