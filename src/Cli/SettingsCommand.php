<?php
/**
 * `wp wakalang settings` commands.
 *
 * @package WakaLang
 */

namespace WakaLang\Cli;

use WakaLang\Infrastructure\Options;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and updates WakaLang settings from the command line (config CLI, Free).
 *
 * `update` routes through {@see Options::patch_settings()} so a partial update
 * never silently resets the keys it does not mention.
 */
class SettingsCommand {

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
	 * Print the current settings, or a single setting with --field.
	 *
	 * ## OPTIONS
	 *
	 * [--field=<field>]
	 * : Print only this setting's value.
	 *
	 * [--format=<format>]
	 * : Output format. Accepts `table` (default) or `json`.
	 *
	 * @param array<int,string>    $args       Positional args (unused).
	 * @param array<string,string> $assoc_args Associative args.
	 * @return void
	 */
	public function get( $args, $assoc_args ) {
		unset( $args );

		$settings = $this->options->get_settings();

		if ( isset( $assoc_args['field'] ) ) {
			$field = (string) $assoc_args['field'];

			if ( ! array_key_exists( $field, $settings ) ) {
				/* translators: %s: setting key. */
				WP_CLI::error( sprintf( __( 'Unknown setting "%s".', 'wakalang' ), $field ) );
			}

			$value = $settings[ $field ];
			WP_CLI::line( is_bool( $value ) ? ( $value ? 'true' : 'false' ) : (string) $value );

			return;
		}

		CliOutput::map( isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table', $settings );
	}

	/**
	 * Change one or more settings; omitted keys keep their current values.
	 *
	 * ## OPTIONS
	 *
	 * [--<field>=<value>]
	 * : Any WakaLang setting key (see "wp wakalang settings get"). Booleans accept
	 * true/false/1/0/yes/no/on/off.
	 *
	 * @param array<int,string>    $args       Positional args (unused).
	 * @param array<string,string> $assoc_args Associative args.
	 * @return void
	 */
	public function update( $args, $assoc_args ) {
		unset( $args );

		$patch = array();
		foreach ( array_keys( Options::default_settings() ) as $key ) {
			if ( array_key_exists( $key, $assoc_args ) ) {
				$patch[ $key ] = $this->coerce( (string) $assoc_args[ $key ] );
			}
		}

		if ( empty( $patch ) ) {
			WP_CLI::error( __( 'No known settings provided. Use --<key>=<value> (see "wp wakalang settings get").', 'wakalang' ) );
		}

		$this->options->patch_settings( $patch );
		/* translators: %d: number of updated settings. */
		WP_CLI::success( sprintf( _n( 'Updated %d setting.', 'Updated %d settings.', count( $patch ), 'wakalang' ), count( $patch ) ) );
	}

	/**
	 * Coerce a CLI string into a bool when it reads as one (else keep the string).
	 *
	 * @param string $value Raw CLI value.
	 * @return bool|string
	 */
	private function coerce( $value ) {
		$lower = strtolower( $value );

		if ( in_array( $lower, array( 'true', '1', 'yes', 'on' ), true ) ) {
			return true;
		}

		if ( in_array( $lower, array( 'false', '0', 'no', 'off' ), true ) ) {
			return false;
		}

		return $value;
	}
}
