<?php
/**
 * "Existing content language assignment" section for the Tools screen.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin\Tools;

use WakaLang\Admin\ToolsPage;
use WakaLang\Application\DefaultLanguageAssignmentService;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the bulk default-language assignment preview/action and handles the
 * `assign_default_language` POST action (PRODUCT_SPEC §9.6, issue #434). Split
 * out of {@see \WakaLang\Admin\ToolsPage}.
 */
class DefaultLanguageAssignmentPanel {

	/**
	 * Existing-content default-language assignment service.
	 *
	 * @var DefaultLanguageAssignmentService
	 */
	private $assignment;

	/**
	 * Constructor.
	 *
	 * @param DefaultLanguageAssignmentService $assignment Existing-content default-language assignment service.
	 */
	public function __construct( DefaultLanguageAssignmentService $assignment ) {
		$this->assignment = $assignment;
	}

	/**
	 * Render the default-language assignment preview and action.
	 *
	 * @param string $active_tab Active sidebar section id, for the hidden `tab` field.
	 * @return void
	 */
	public function render( $active_tab ) {
		$preview = $this->assignment->preview();
		?>
		<h2><?php esc_html_e( 'Existing content language assignment', 'wakalang' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Assign the default language to published content that has no WakaLang language row yet. This tags existing content; it does not translate content.', 'wakalang' ); ?>
		</p>
		<p>
			<?php
			printf(
				/* translators: 1: unassigned content count, 2: default language code. */
				esc_html__( '%1$d published item(s) are unassigned and can be tagged as %2$s.', 'wakalang' ),
				(int) $preview['total'],
				esc_html( $preview['default_language'] )
			);
			?>
		</p>
		<?php if ( ! empty( $preview['post_types'] ) ) : ?>
			<ul>
				<?php foreach ( $preview['post_types'] as $row ) : ?>
					<li>
						<?php
						printf(
							/* translators: 1: post type slug, 2: unassigned content count. */
							esc_html__( '%1$s: %2$d', 'wakalang' ),
							esc_html( $row['post_type'] ),
							(int) $row['count']
						);
						?>
					</li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
		<?php if ( (int) $preview['total'] > DefaultLanguageAssignmentService::DEFAULT_LIMIT ) : ?>
			<p class="description">
				<?php
				printf(
					/* translators: %d: maximum items assigned per click. */
					esc_html__( 'This assigns up to %d item(s) per click; run it again to work through the rest of a larger backlog.', 'wakalang' ),
					(int) DefaultLanguageAssignmentService::DEFAULT_LIMIT
				);
				?>
			</p>
		<?php endif; ?>
		<?php
		ToolsPage::render_action_form( 'assign_default_language', __( 'Assign default language', 'wakalang' ), 'primary', '', $active_tab );
	}

	/**
	 * Assign the default language to published content with no language row,
	 * and redirect back to the Tools screen with a status notice.
	 *
	 * Nonce + capability are verified in {@see \WakaLang\Admin\ToolsPage::handle_actions()}
	 * before dispatching here.
	 *
	 * @param string $tab Allowlisted `tab` value to carry through the redirect.
	 * @return void
	 */
	public function handle( $tab ) {
		$result = $this->assignment->assign();

		ToolsPage::redirect_with_args(
			array(
				'wakalang_tools' => 'default_language_assigned',
				'assigned'       => (int) $result['assigned'],
				'skipped'        => (int) $result['skipped'],
				'failed'         => (int) $result['failed'],
				'remaining'      => (int) $result['remaining'],
			),
			$tab
		);
	}
}
