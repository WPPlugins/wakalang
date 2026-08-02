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
	 * [--limit=<n>]
	 * : Maximum published items to assign in this run. Re-run the command to
	 * continue a backlog larger than the limit (already-assigned items are
	 * skipped automatically).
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

		if ( isset( $assoc_args['dry-run'] ) ) {
			$result = $this->assignment->preview();
		} elseif ( isset( $assoc_args['limit'] ) ) {
			$result = $this->assignment->assign( (int) $assoc_args['limit'] );
		} else {
			$result = $this->assignment->assign();
		}

		CliOutput::map( $format, $result );

		if ( ! isset( $assoc_args['dry-run'] ) ) {
			WP_CLI::success(
				sprintf(
					'Assigned %d, skipped %d, failed %d.%s',
					(int) $result['assigned'],
					(int) $result['skipped'],
					(int) $result['failed'],
					(int) $result['remaining'] > 0
						? sprintf( ' %d item(s) remaining — re-run to continue.', (int) $result['remaining'] )
						: ''
				)
			);
		}
	}
}
