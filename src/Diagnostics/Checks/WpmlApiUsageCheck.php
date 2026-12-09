<?php
/**
 * Reports site code that still calls WPML's API.
 *
 * @package WakaLang
 */

namespace WakaLang\Diagnostics\Checks;

use WakaLang\Diagnostics\AbstractCheck;
use WakaLang\Infrastructure\Options;
use WakaLang\Integrations\WpmlCompatLayer;
use WakaLang\Migration\MigrationPrepMode;
use WakaLang\Migration\WpmlApiUsageScanner;

defined( 'ABSPATH' ) || exit;

/**
 * Lists WPML API usages in site code (W16).
 *
 * Only sites that run or ran WPML are scanned (WPML active, or its settings
 * still stored); every other site gets a single "not applicable" result
 * without reading a file. A usage the compatibility layer does not keep
 * working is critical once WPML is inactive (it is broken now) and
 * recommended while WPML is still active (it breaks at deactivation).
 */
class WpmlApiUsageCheck extends AbstractCheck {

	/**
	 * Most usages listed in a finding's message.
	 */
	const MAX_LISTED = 10;

	/**
	 * Scanner.
	 *
	 * @var WpmlApiUsageScanner
	 */
	private $scanner;

	/**
	 * Settings.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Constructor.
	 *
	 * @param WpmlApiUsageScanner $scanner Scanner.
	 * @param Options             $options Settings.
	 */
	public function __construct( WpmlApiUsageScanner $scanner, Options $options ) {
		$this->scanner = $scanner;
		$this->options = $options;
	}

	/**
	 * Check id.
	 *
	 * @return string
	 */
	public function id() {
		return 'wpml_api_usage';
	}

	/**
	 * Check label.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'Site code using the WPML API', 'wakalang' );
	}

	/**
	 * Run the check.
	 *
	 * @return \WakaLang\Diagnostics\Finding[]
	 */
	public function run() {
		$wpml_active = MigrationPrepMode::is_wpml_active();

		if ( ! $wpml_active && ! WpmlCompatLayer::has_wpml_footprint() ) {
			return array( $this->good( 'not_applicable', $this->label(), __( 'This site shows no sign of WPML, so site code was not scanned for WPML API calls.', 'wakalang' ) ) );
		}

		$report = $this->scanner->scan( WpmlCompatLayer::is_enabled_by_setting( $this->options ) );
		$fix    = array(
			'label' => __( 'WakaLang → Settings → General → WPML compatibility', 'wakalang' ),
			'url'   => admin_url( 'admin.php?page=wakalang-settings' ),
		);

		if ( 0 === (int) $report['total'] ) {
			return array( $this->good( 'none', $this->label(), __( 'No WPML API calls were found in Code Snippets, the active theme, mu-plugins or stored options.', 'wakalang' ) ) );
		}

		$uncovered = array();
		foreach ( $report['usages'] as $usage ) {
			if ( empty( $usage['covered'] ) ) {
				$uncovered[] = $usage;
			}
		}

		if ( empty( $uncovered ) ) {
			return array(
				$this->good(
					'covered',
					$this->label(),
					sprintf(
						/* translators: 1: number of WPML API usages, 2: list of "location:line symbol → replacement". */
						__( '%1$d WPML API call(s) in site code are answered by the WPML compatibility layer. Replace them with WakaLang APIs when convenient: %2$s', 'wakalang' ),
						(int) $report['total'],
						self::describe( $report['usages'] )
					),
					null,
					$fix
				),
			);
		}

		$message = sprintf(
			$wpml_active
				/* translators: 1: number of WPML API usages that stop working without WPML, 2: list of "location:line symbol → replacement". */
				? __( '%1$d WPML API call(s) in site code will stop working when WPML is deactivated. Rewrite them, or enable the WPML compatibility layer where it supports them: %2$s', 'wakalang' )
				/* translators: 1: number of WPML API usages that do not work without WPML, 2: list of "location:line symbol → replacement". */
				: __( '%1$d WPML API call(s) in site code do not work without WPML. Rewrite them, or enable the WPML compatibility layer where it supports them: %2$s', 'wakalang' ),
			count( $uncovered ),
			self::describe( $uncovered )
		);

		if ( ! empty( $report['truncated'] ) ) {
			$message .= ' ' . __( 'The scan stopped at its size limit; more calls may exist.', 'wakalang' );
		}

		return array(
			$wpml_active
				? $this->recommended( 'uncovered', $this->label(), $message, null, $fix )
				: $this->critical( 'uncovered', $this->label(), $message, null, $fix ),
		);
	}

	/**
	 * One line per usage (capped): location:line symbol → replacement.
	 *
	 * @param array<int,array<string,mixed>> $usages Usages.
	 * @return string
	 */
	private static function describe( array $usages ) {
		$parts = array();
		foreach ( array_slice( $usages, 0, self::MAX_LISTED ) as $usage ) {
			$parts[] = sprintf( '%s:%d %s → %s', $usage['location'], (int) $usage['line'], $usage['symbol'], $usage['replacement'] );
		}

		$more = count( $usages ) - count( $parts );
		if ( $more > 0 ) {
			/* translators: %d: number of further usages not listed. */
			$parts[] = sprintf( __( 'and %d more', 'wakalang' ), $more );
		}

		return implode( '; ', $parts );
	}
}
