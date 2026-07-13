<?php
/**
 * `wp wakalang content` commands.
 *
 * @package WakaLang
 */

namespace WakaLang\Cli;

use WakaLang\Application\DefaultLanguageAssignmentService;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Content-maintenance commands.
 */
class ContentCommand {

	/**
	 * Shared default-language assignment service.
	 *
	 * @var DefaultLanguageAssignmentService
	 */
	private $assignment;

	/**
	 * Constructor.
	 *
	 * @param DefaultLanguageAssignmentService $assignment Shared assignment service.
	 */
	public function __construct( DefaultLanguageAssignmentService $assignment ) {
		$this->assignment = $assignment;
	}

	/**
	 * Assign the default language to published content with no language row.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Preview counts without writing.
	 *
	 * [--format=<format>]
	 * : Output format. Accepts `table` (default) or `json`.
	 *
	 * @param array<int,string>    $args       Positional args (unused).
	 * @param array<string,string> $assoc_args Associative args.
	 * @return void
	 */
	public function assign_default_language( $args, $assoc_args ) {
		unset( $args );

		$format = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';
		$result = isset( $assoc_args['dry-run'] ) ? $this->assignment->preview() : $this->assignment->assign();

		CliOutput::map( $format, $result );

		if ( ! isset( $assoc_args['dry-run'] ) ) {
			WP_CLI::success(
				sprintf(
					'Assigned %d, skipped %d, failed %d.',
					(int) $result['assigned'],
					(int) $result['skipped'],
					(int) $result['failed']
				)
			);
		}
	}
}
