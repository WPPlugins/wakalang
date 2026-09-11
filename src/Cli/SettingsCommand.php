<?php
/**
 * `wp wakalang settings` commands.
 *
 * @package WakaLang
 */

namespace WakaLang\Cli;

use WakaLang\Infrastructure\Options;
use WakaLang\Schema\UiSchemaOption;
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

		$settings = $this->settings_for_read();

		if ( isset( $assoc_args['field'] ) ) {
			$field = (string) $assoc_args['field'];

			if ( ! array_key_exists( $field, $settings ) ) {
				/* translators: %s: setting key. */
				WP_CLI::error( sprintf( __( 'Unknown setting "%s".', 'wakalang' ), $field ) );
			}

			$value = $settings[ $field ];
			WP_CLI::line( is_bool( $value ) ? ( $value ? 'true' : 'false' ) : ( is_array( $value ) ? (string) wp_json_encode( $value ) : (string) $value ) );

			return;
		}

		CliOutput::map( isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table', $settings );
	}

	/**
	 * The settings map a `get` call reports: the scalar settings plus the
	 * Content schema declarations (`content_schema`, issue #717).
	 *
	 * @return array<string,mixed>
	 */
	private function settings_for_read() {
		$settings                   = $this->options->get_settings();
		$settings['content_schema'] = UiSchemaOption::read();

		return $settings;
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
	 * [--content_schema=<json>]
	 * : The Content schema field policies as a JSON object of the same shape the
	 * `content_schema` key of "wp wakalang settings get --format=json" reports:
	 * `{"post_meta":{"key":"copy"},"block_attribute":{"block::attr":"translate-manually"}}`.
	 * Secret/authorisation keys are always forced to ignore.
	 *
	 * @param array<int,string>    $args       Positional args (unused).
	 * @param array<string,string> $assoc_args Associative args.
	 * @return void
	 */
	public function update( $args, $assoc_args ) {
		unset( $args );

		$updated = 0;

		if ( array_key_exists( 'content_schema', $assoc_args ) ) {
			$declaration = json_decode( (string) $assoc_args['content_schema'], true );

			if ( null === $declaration && 'null' !== strtolower( trim( (string) $assoc_args['content_schema'] ) ) ) {
				WP_CLI::error( __( 'The --content_schema value is not valid JSON.', 'wakalang' ) );
			}

			if ( ! is_array( $declaration ) ) {
				WP_CLI::error( __( 'The --content_schema value must be a JSON object.', 'wakalang' ) );
			}

			UiSchemaOption::update( $declaration );
			++$updated;
		}

		$patch = array();
		foreach ( array_keys( Options::default_settings() ) as $key ) {
			if ( array_key_exists( $key, $assoc_args ) ) {
				$patch[ $key ] = $this->coerce( (string) $assoc_args[ $key ] );
			}
		}

		$updated += count( $patch );

		if ( 0 === $updated ) {
			WP_CLI::error( __( 'No known settings provided. Use --<key>=<value> (see "wp wakalang settings get").', 'wakalang' ) );
		}

		$this->options->patch_settings( $patch );
		/* translators: %d: number of updated settings. */
		WP_CLI::success( sprintf( _n( 'Updated %d setting.', 'Updated %d settings.', $updated, 'wakalang' ), $updated ) );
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
