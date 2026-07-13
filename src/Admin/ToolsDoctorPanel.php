<?php
/**
 * "Multilingual Doctor" panel for the Tools screen.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Diagnostics\Finding;
use WakaLang\Diagnostics\MultilingualDoctor;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the Multilingual Doctor findings on the Tools screen (issue #286).
 *
 * A self-contained, read-only (GET-driven) view over {@see MultilingualDoctor}:
 * a severity summary followed by a per-finding table with evidence and a fix
 * link. No POST handling — the diagnosis is read-only. The same doctor instance
 * feeds WP-CLI, the ability and Site Health, so the four surfaces never drift.
 */
class ToolsDoctorPanel {

	/**
	 * The shared multilingual doctor.
	 *
	 * @var MultilingualDoctor
	 */
	private $doctor;

	/**
	 * Constructor.
	 *
	 * @param MultilingualDoctor $doctor Shared multilingual doctor.
	 */
	public function __construct( MultilingualDoctor $doctor ) {
		$this->doctor = $doctor;
	}

	/**
	 * Render the "Multilingual Doctor" section.
	 *
	 * @return void
	 */
	public function render() {
		$findings = $this->doctor->run();
		$summary  = $this->doctor->summary();

		?>
		<h2><?php esc_html_e( 'Multilingual Doctor', 'wakalang' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Read-only checks of the multilingual setup: hreflang, canonical, indexing, sitemaps, menus, the front page, translation links, root redirects and locales. Critical and recommended items also appear on Tools → Site Health.', 'wakalang' ); ?>
		</p>
		<p>
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: critical count, 2: recommended count, 3: passed count. */
					__( '%1$d critical, %2$d recommended, %3$d passed.', 'wakalang' ),
					(int) $summary['critical'],
					(int) $summary['recommended'],
					(int) $summary['good']
				)
			);
			?>
		</p>

		<table class="widefat striped">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Severity', 'wakalang' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Check', 'wakalang' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Finding', 'wakalang' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Fix', 'wakalang' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $findings as $finding ) : ?>
					<?php $data = $finding->to_array(); ?>
					<tr>
						<td><?php echo esc_html( $this->severity_label( $finding->severity() ) ); ?></td>
						<td><?php echo esc_html( $finding->check_label() ); ?></td>
						<td>
							<strong><?php echo esc_html( $finding->label() ); ?></strong><br />
							<span class="description"><?php echo esc_html( $data['message'] ); ?></span>
						</td>
						<td>
							<?php if ( ! empty( $data['fix']['url'] ) ) : ?>
								<a href="<?php echo esc_url( $data['fix']['url'] ); ?>"><?php echo esc_html( $data['fix']['label'] ); ?></a>
							<?php else : ?>
								<span aria-hidden="true">—</span>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Human-readable severity label.
	 *
	 * @param string $severity Severity constant.
	 * @return string
	 */
	private function severity_label( $severity ) {
		switch ( $severity ) {
			case Finding::CRITICAL:
				return __( 'Critical', 'wakalang' );
			case Finding::GOOD:
				return __( 'Passed', 'wakalang' );
			default:
				return __( 'Recommended', 'wakalang' );
		}
	}
}
