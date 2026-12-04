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
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only view filters.
		$status   = isset( $_GET['doctor_status'] ) && 'open' === $_GET['doctor_status'] ? 'open' : 'all';
		$severity = isset( $_GET['doctor_severity'] ) && is_string( $_GET['doctor_severity'] ) ? sanitize_key( wp_unslash( $_GET['doctor_severity'] ) ) : 'all';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $severity, array( 'all', Finding::CRITICAL, Finding::RECOMMENDED, Finding::GOOD ), true ) ) {
			$severity = 'all';
		}
		$visible   = array_filter(
			$findings,
			static function ( Finding $finding ) use ( $status, $severity ) {
				return ( 'all' === $status || Finding::GOOD !== $finding->severity() )
					&& ( 'all' === $severity || $severity === $finding->severity() );
			}
		);
		$rerun_url = add_query_arg(
			array(
				'page'            => 'wakalang-tools',
				'tab'             => 'doctor',
				'doctor_status'   => $status,
				'doctor_severity' => $severity,
			),
			admin_url( 'admin.php' )
		);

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

		<p>
		<?php
		echo esc_html(
			sprintf(
			/* translators: 1: unresolved count, 2: passed count. */
				__( '%1$d unresolved, %2$d passed.', 'wakalang' ),
				$summary['critical'] + $summary['recommended'],
				$summary['good']
			)
		);
		?>
		</p>
		<?php if ( 0 === $summary['critical'] + $summary['recommended'] ) : ?>
			<p><strong><?php esc_html_e( 'No unresolved issues found.', 'wakalang' ); ?></strong></p>
		<?php endif; ?>
		<p class="description">
		<?php
		echo esc_html(
			sprintf(
			/* translators: %s: diagnosis date and time in UTC. */
				__( 'Diagnosed at %s UTC. Results are a snapshot; run the diagnosis again after making changes.', 'wakalang' ),
				gmdate( 'Y-m-d H:i:s' )
			)
		);
		?>
		</p>
		<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
			<input type="hidden" name="page" value="wakalang-tools" />
			<input type="hidden" name="tab" value="doctor" />
			<label for="wakalang-doctor-status"><?php esc_html_e( 'Show findings', 'wakalang' ); ?></label>
			<select id="wakalang-doctor-status" name="doctor_status">
				<option value="all" <?php selected( $status, 'all' ); ?>><?php esc_html_e( 'All findings', 'wakalang' ); ?></option>
				<option value="open" <?php selected( $status, 'open' ); ?>><?php esc_html_e( 'Unresolved only', 'wakalang' ); ?></option>
			</select>
			<label for="wakalang-doctor-severity"><?php esc_html_e( 'Severity', 'wakalang' ); ?></label>
			<select id="wakalang-doctor-severity" name="doctor_severity">
				<option value="all" <?php selected( $severity, 'all' ); ?>><?php esc_html_e( 'All severities', 'wakalang' ); ?></option>
				<?php foreach ( array( Finding::CRITICAL, Finding::RECOMMENDED, Finding::GOOD ) as $level ) : ?>
					<option value="<?php echo esc_attr( $level ); ?>" <?php selected( $severity, $level ); ?>><?php echo esc_html( $this->severity_label( $level ) ); ?></option>
				<?php endforeach; ?>
			</select>
			<button type="submit" class="button"><?php esc_html_e( 'Apply filters', 'wakalang' ); ?></button>
			<a class="button" href="<?php echo esc_url( $rerun_url ); ?>"><?php esc_html_e( 'Run diagnosis again', 'wakalang' ); ?></a>
		</form>
		<p class="description"><?php esc_html_e( 'Use your browser Back button after following a fix link to return to these filters, then run the diagnosis again.', 'wakalang' ); ?></p>
		<p>
		<?php
		echo esc_html(
			sprintf(
			/* translators: 1: visible finding count, 2: total finding count. */
				__( 'Showing %1$d of %2$d findings.', 'wakalang' ),
				count( $visible ),
				$summary['total']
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
				<?php if ( empty( $visible ) ) : ?>
					<tr><td colspan="4"><?php esc_html_e( 'No findings match these filters.', 'wakalang' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $visible as $finding ) : ?>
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
