<?php
/**
 * Translation Hub CSV export (issue #443).
 *
 * @package WakaLang
 */

namespace WakaLang\Admin\Hub;

defined( 'ABSPATH' ) || exit;

/**
 * Builds and streams CSV rows for the filtered Hub result set.
 */
class HubCsvExporter {

	/**
	 * Memoized status filter labels.
	 *
	 * @var array<string,string>|null
	 */
	private $status_choices_cache;

	/**
	 * Stream a CSV export when the export query flag is present.
	 *
	 * @param array<string,mixed> $get   Raw `$_GET`.
	 * @param HubRequestState     $state Scoped matrix fetch.
	 * @return void
	 */
	public function maybe_export( array $get, HubRequestState $state ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only export; capability + allow-list scoped in scoped_result().
		if ( ! isset( $get[ HubController::EXPORT_VAR ] ) || 'csv' !== sanitize_key( wp_unslash( $get[ HubController::EXPORT_VAR ] ) ) ) {
			return;
		}

		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}

		$scoped = $state->scoped_result( $get, HubController::CSV_EXPORT_LIMIT, 1 );

		$this->send_csv( $this->csv_rows( $scoped['result'] ) );
	}

	/**
	 * Build CSV rows (header first) for a matrix result.
	 *
	 * @param array<string,mixed> $result {@see TranslationHubMatrix::fetch()} result.
	 * @return array<int,array<int,string>>
	 */
	public function csv_rows( array $result ) {
		$languages = $result['languages'];

		$header = array(
			__( 'Content', 'wakalang' ),
			__( 'Content type', 'wakalang' ),
			__( 'Updated', 'wakalang' ),
		);
		foreach ( $languages as $language ) {
			$header[] = $language->display_name();
		}
		foreach ( $languages as $language ) {
			/* translators: %s: language display name. */
			$header[] = sprintf( __( '%s origin', 'wakalang' ), $language->display_name() );
		}
		foreach ( $languages as $language ) {
			/* translators: %s: language display name. */
			$header[] = sprintf( __( '%s structure', 'wakalang' ), $language->display_name() );
		}

		$rows = array( $header );

		foreach ( $result['rows'] as $row ) {
			$line = array(
				isset( $row['title'] ) ? (string) $row['title'] : '',
				isset( $row['post_type'] ) ? (string) $row['post_type'] : '',
				$this->format_updated( isset( $row['updated'] ) ? $row['updated'] : '' ),
			);

			$cells = array();
			foreach ( $languages as $language ) {
				$cells[ $language->code() ] = isset( $row['cells'][ $language->code() ] ) ? $row['cells'][ $language->code() ] : null;
				$line[]                     = $this->csv_cell_label( $cells[ $language->code() ] );
			}
			foreach ( $languages as $language ) {
				$line[] = $this->csv_cell_origin( $cells[ $language->code() ] );
			}
			foreach ( $languages as $language ) {
				$line[] = $this->csv_cell_structure( $cells[ $language->code() ] );
			}

			$rows[] = $line;
		}

		return $rows;
	}

	/**
	 * Stream the CSV rows as a file download and stop.
	 *
	 * @codeCoverageIgnore
	 *
	 * @param array<int,array<int,string>> $rows CSV rows (header first).
	 * @return void
	 */
	protected function send_csv( array $rows ) {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="translation-hub.csv"' );

		$handle = fopen( 'php://output', 'w' );
		foreach ( $rows as $row ) {
			fputcsv( $handle, $row );
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- php://output stream.

		exit;
	}

	/**
	 * Internal helper.
	 *
	 * @param array<string,mixed>|null $cell Cell data.
	 * @return string
	 */
	private function csv_cell_label( $cell ) {
		if ( null === $cell ) {
			return '';
		}

		$label = $this->status_label( $cell['status'] );
		if ( ! empty( $cell['needs_update'] ) ) {
			$label .= ' (' . __( 'Needs update', 'wakalang' ) . ')';
		}

		return $label;
	}

	/**
	 * Internal helper.
	 *
	 * @param array<string,mixed>|null $cell Cell data.
	 * @return string
	 */
	private function csv_cell_origin( $cell ) {
		if ( null === $cell ) {
			return '';
		}

		return $this->origin_label( isset( $cell['translation_status'] ) ? $cell['translation_status'] : null );
	}

	/**
	 * Internal helper.
	 *
	 * @param array<string,mixed>|null $cell Cell data.
	 * @return string
	 */
	private function csv_cell_structure( $cell ) {
		if ( null === $cell || empty( $cell['structure_mismatch'] ) ) {
			return '';
		}

		return implode( '; ', $this->structure_finding_labels( $cell ) );
	}

	/**
	 * Internal helper.
	 *
	 * @param array<string,mixed> $cell Cell data.
	 * @return array<int,string>
	 */
	private function structure_finding_labels( array $cell ) {
		if ( empty( $cell['structure_findings'] ) || ! is_array( $cell['structure_findings'] ) ) {
			return array();
		}

		$labels = array();
		foreach ( $cell['structure_findings'] as $finding ) {
			if ( is_string( $finding ) && '' !== $finding ) {
				$labels[] = $finding;
			}
		}

		return $labels;
	}

	/**
	 * Internal helper.
	 *
	 * @return array<string,string>
	 */
	private function status_choices() {
		if ( null === $this->status_choices_cache ) {
			$this->status_choices_cache = array(
				'untranslated' => __( 'Untranslated', 'wakalang' ),
				'draft'        => __( 'Draft', 'wakalang' ),
				'published'    => __( 'Published', 'wakalang' ),
				'needs_update' => __( 'Needs update', 'wakalang' ),
			);
		}

		return $this->status_choices_cache;
	}

	/**
	 * Internal helper.
	 *
	 * @param string $status Status value.
	 * @return string
	 */
	private function status_label( $status ) {
		$labels = $this->status_choices();

		return isset( $labels[ $status ] ) ? $labels[ $status ] : ucwords( str_replace( '_', ' ', (string) $status ) );
	}

	/**
	 * Internal helper.
	 *
	 * @param string|null $translation_status Provenance value.
	 * @return string
	 */
	private function origin_label( $translation_status ) {
		$labels = array(
			'ai'          => __( 'AI', 'wakalang' ),
			'ai_reviewed' => __( 'AI (reviewed)', 'wakalang' ),
			'imported'    => __( 'Imported', 'wakalang' ),
		);

		return isset( $labels[ $translation_status ] ) ? $labels[ $translation_status ] : '';
	}

	/**
	 * Internal helper.
	 *
	 * @param mixed $value Raw `updated` row value.
	 * @return string
	 */
	private function format_updated( $value ) {
		$value = (string) $value;

		return '' !== $value ? substr( $value, 0, 16 ) : '';
	}
}
