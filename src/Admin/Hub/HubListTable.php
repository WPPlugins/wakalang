<?php
/**
 * Translation Hub matrix list table (WP_List_Table).
 *
 * @package WakaLang
 */

namespace WakaLang\Admin\Hub;

use WakaLang\Admin\PostTranslationMetaBox;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php'; // @phpstan-ignore-line -- runtime WordPress path.
}

/**
 * Renders the content × language matrix using core list-table markup for
 * sortable headers, screen-reader captions, and table semantics (issue #722).
 */
class HubListTable extends \WP_List_Table {

	/**
	 * Current filter/sort state.
	 *
	 * @var array<string,mixed>
	 */
	private $filters;

	/**
	 * Matrix fetch result.
	 *
	 * @var array<string,mixed>
	 */
	private $result;

	/**
	 * URL builder.
	 *
	 * @var HubUrlBuilder
	 */
	private $urls;

	/**
	 * Memoized status labels.
	 *
	 * @var array<string,string>|null
	 */
	private $status_choices_cache;

	/**
	 * Constructor.
	 *
	 * @param array<string,mixed> $filters Current filter/sort state.
	 * @param array<string,mixed> $result  Matrix fetch result.
	 * @param HubUrlBuilder       $urls    URL builder.
	 */
	public function __construct( array $filters, array $result, HubUrlBuilder $urls ) {
		$this->filters = $filters;
		$this->result  = $result;
		$this->urls    = $urls;

		parent::__construct(
			array(
				'plural'   => 'wakalang-hub-rows',
				'singular' => 'wakalang-hub-row',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Only render the table body — pagination stays outside the POST form.
	 *
	 * @return void
	 */
	public function display_table() {
		echo '<table class="wp-list-table widefat fixed striped">';
		echo '<caption class="screen-reader-text">' . esc_html__( 'Translation status by language', 'wakalang' ) . '</caption>';
		$this->print_column_headers();
		$this->display_rows_or_placeholder();
		echo '</table>';
	}

	/**
	 * Language columns are dynamic; never hide them via Screen Options.
	 *
	 * @return string[]
	 */
	protected function get_hidden_columns() {
		return array();
	}

	/**
	 * Hub columns are computed per request; do not rely on screen meta alone.
	 *
	 * @return array{0:array<string,string>,1:array<int,string>,2:array<string,array<int,mixed>>,3:string}
	 */
	public function get_column_info() {
		$columns = $this->get_columns();

		return array( $columns, array(), $this->get_sortable_columns(), 'title' );
	}

	/**
	 * Internal helper.
	 *
	 * @return array<string,string>
	 */
	public function get_columns() {
		$columns = array(
			'title' => __( 'Content', 'wakalang' ),
		);

		foreach ( $this->result['languages'] as $language ) {
			$columns[ 'lang_' . $language->code() ] = $language->display_name();
		}

		$columns['updated'] = __( 'Updated', 'wakalang' );

		return $columns;
	}

	/**
	 * Internal helper.
	 *
	 * @return array<string,array<int,bool|string>>
	 */
	protected function get_sortable_columns() {
		return array(
			'title'   => array( 'title', false ),
			'updated' => array( 'updated', false ),
		);
	}

	/**
	 * Internal helper.
	 *
	 * @return void
	 */
	public function prepare_items() {
		$this->items = isset( $this->result['rows'] ) ? $this->result['rows'] : array();
	}

	/**
	 * Custom sortable headers preserving the historical CSS hooks tests rely on.
	 *
	 * @param bool $with_id Whether to print an id on the `<thead>`.
	 * @return void
	 */
	public function print_column_headers( $with_id = true ) {
		list( $columns, $hidden, $sortable, $primary ) = $this->get_column_info();

		if ( $with_id ) {
			echo '<thead id="wakalang-hub-list-head">';
		} else {
			echo '<thead>';
		}

		echo '<tr>';
		foreach ( $columns as $column_key => $column_display_name ) {
			if ( in_array( $column_key, $hidden, true ) ) {
				continue;
			}

			if ( 'title' === $column_key || 'updated' === $column_key ) {
				$this->print_sortable_header( $column_key, $column_display_name );
				continue;
			}

			$scope = ( 'title' === $primary ) ? 'col' : 'col';
			printf( '<th scope="%1$s" class="manage-column column-%2$s">%3$s</th>', esc_attr( $scope ), esc_attr( $column_key ), esc_html( $column_display_name ) );
		}
		echo '</tr></thead>';
	}

	/**
	 * Internal helper.
	 *
	 * @param string $column Column key.
	 * @param string $label  Column label.
	 * @return void
	 */
	private function print_sortable_header( $column, $label ) {
		$is_active = $this->filters['orderby'] === $column;
		$classes   = 'wakalang-hub-sortable';
		if ( $is_active ) {
			$classes .= ' wakalang-hub-sortable--' . ( 'ASC' === $this->filters['order'] ? 'asc' : 'desc' );
		}
		?>
		<th scope="col" class="<?php echo esc_attr( $classes ); ?>">
			<a href="<?php echo esc_url( $this->urls->sort_url( $this->filters, $column ) ); ?>">
				<span><?php echo esc_html( $label ); ?></span>
				<?php if ( $is_active ) : ?>
					<span class="screen-reader-text">
						<?php echo 'ASC' === $this->filters['order'] ? esc_html__( 'Sorted ascending.', 'wakalang' ) : esc_html__( 'Sorted descending.', 'wakalang' ); ?>
					</span>
					<span aria-hidden="true"><?php echo 'ASC' === $this->filters['order'] ? '&#9650;' : '&#9660;'; ?></span>
				<?php endif; ?>
			</a>
		</th>
		<?php
	}

	/**
	 * Internal helper.
	 *
	 * @param array<string,mixed> $item Row data.
	 * @return void
	 */
	public function column_title( $item ) {
		echo '<strong>' . esc_html( isset( $item['title'] ) ? (string) $item['title'] : '' ) . '</strong>';
		echo '<div class="wakalang-hub-cell-actions">' . esc_html( isset( $item['post_type'] ) ? (string) $item['post_type'] : '' ) . '</div>';
	}

	/**
	 * Internal helper.
	 *
	 * @param array<string,mixed> $item Row data.
	 * @return void
	 */
	public function column_updated( $item ) {
		echo esc_html( $this->format_updated( isset( $item['updated'] ) ? $item['updated'] : '' ) );
	}

	/**
	 * Internal helper.
	 *
	 * @param array<string,mixed> $item        Row data.
	 * @param string              $column_name Column key.
	 * @return string
	 */
	protected function column_default( $item, $column_name ) {
		if ( 0 !== strpos( $column_name, 'lang_' ) ) {
			return '';
		}

		$code = substr( $column_name, 5 );
		$cell = isset( $item['cells'][ $code ] ) ? $item['cells'][ $code ] : null;
		if ( null === $cell ) {
			return '';
		}

		$anchor_id       = (int) $item['id'];
		$can_edit_anchor = current_user_can( 'edit_post', $anchor_id );

		ob_start();
		$this->render_cell( $cell, $anchor_id, $can_edit_anchor );
		return (string) ob_get_clean();
	}

	/**
	 * Internal helper.
	 *
	 * @return void
	 */
	public function no_items() {
		foreach ( array( 'post_type', 'language', 'status', 'search', 'updated_since', 'updated_until' ) as $key ) {
			if ( ! empty( $this->filters[ $key ] ) || ( isset( $this->filters['paged'] ) && $this->filters['paged'] > 1 ) ) {
				esc_html_e( 'No content matches the current filters.', 'wakalang' );
				echo '<p><a class="button" href="' . esc_url( $this->urls->filtered_url( array(), array(), array() ) ) . '">' . esc_html__( 'Clear filters', 'wakalang' ) . '</a></p>';
				return;
			}
		}

		if ( ! empty( $this->result['has_unassigned'] ) && current_user_can( 'manage_options' ) ) {
			esc_html_e( 'Assign a language to existing content to start translating it here.', 'wakalang' );
			echo '<p><a class="button" href="' . esc_url( admin_url( 'admin.php?page=wakalang-tools&tab=assign' ) ) . '">' . esc_html__( 'Assign languages', 'wakalang' ) . '</a></p>';
			return;
		}

		esc_html_e( 'No source content is available in Translation Hub yet. The Hub lists content assigned to the default language.', 'wakalang' );
		foreach ( ( new \WakaLang\Infrastructure\TranslatablePostTypes( new \WakaLang\Infrastructure\Options() ) )->all() as $type ) {
			$object = get_post_type_object( $type );
			if ( $object && isset( $object->cap->create_posts ) && current_user_can( $object->cap->create_posts ) ) {
				echo '<p><a class="button" href="' . esc_url( add_query_arg( 'post_type', $type, admin_url( 'post-new.php' ) ) ) . '">' . esc_html__( 'Create content', 'wakalang' ) . '</a></p>';
				break;
			}
		}
	}

	/**
	 * Internal helper.
	 *
	 * @param array<string,mixed> $cell            Cell data.
	 * @param int                 $anchor_id       Anchor post id.
	 * @param bool                $can_edit_anchor Whether the user may edit the anchor.
	 * @return void
	 */
	private function render_cell( array $cell, $anchor_id, $can_edit_anchor ) {
		$status_class = 'wakalang-hub-status--' . sanitize_html_class( $cell['status'] );
		$origin       = $this->origin_label( isset( $cell['translation_status'] ) ? $cell['translation_status'] : null );
		?>
		<span class="wakalang-hub-status <?php echo esc_attr( $status_class ); ?>"><?php echo esc_html( $this->status_label( $cell['status'] ) ); ?></span>
		<?php if ( ! empty( $cell['needs_update'] ) ) : ?>
			<span class="wakalang-hub-status wakalang-hub-status--needs-update"><?php esc_html_e( 'Needs update', 'wakalang' ); ?></span>
		<?php endif; ?>
		<?php if ( ! empty( $cell['structure_mismatch'] ) ) : ?>
			<span class="wakalang-hub-status wakalang-hub-status--structure-mismatch"><?php esc_html_e( 'Structure mismatch', 'wakalang' ); ?></span>
			<?php foreach ( $this->structure_finding_labels( $cell ) as $finding ) : ?>
				<span class="wakalang-hub-structure-finding"><?php echo esc_html( $finding ); ?></span>
			<?php endforeach; ?>
		<?php endif; ?>
		<?php if ( '' !== $origin ) : ?>
			<span class="wakalang-hub-status wakalang-hub-status--origin-<?php echo esc_attr( sanitize_html_class( (string) $cell['translation_status'] ) ); ?>"><?php echo esc_html( $origin ); ?></span>
		<?php endif; ?>
		<div class="wakalang-hub-cell-actions">
			<?php $this->render_action_descriptors( $this->cell_actions( $cell, $anchor_id, $can_edit_anchor ) ); ?>
		</div>
		<?php
	}

	/**
	 * Internal helper.
	 *
	 * @param array<string,mixed> $cell            Cell data.
	 * @param int                 $anchor_id       Anchor id.
	 * @param bool                $can_edit_anchor Edit cap on anchor.
	 * @return array<int,array<string,mixed>>
	 */
	private function cell_actions( array $cell, $anchor_id, $can_edit_anchor ) {
		$actions = array();

		if ( ! empty( $cell['post_id'] ) ) {
			$actions[] = array(
				'type'  => 'link',
				'label' => __( 'Edit', 'wakalang' ),
				'url'   => (string) get_edit_post_link( (int) $cell['post_id'], 'url' ),
			);

			$permalink = 'published' === $cell['status'] ? get_permalink( (int) $cell['post_id'] ) : false;
			if ( $permalink ) {
				$actions[] = array(
					'type'   => 'link',
					'label'  => __( 'View', 'wakalang' ),
					'url'    => (string) $permalink,
					'target' => '_blank',
				);
			}
		} elseif ( 'untranslated' === $cell['status'] ) {
			if ( $can_edit_anchor ) {
				$actions[] = array(
					'type'  => 'checkbox',
					'label' => __( 'Select', 'wakalang' ),
					'name'  => HubController::SELECTION_FIELD . '[]',
					'value' => $anchor_id . ':' . $cell['language'],
					'class' => 'wakalang-hub-select',
				);
			}

			$actions[] = array(
				'type'  => 'link',
				'label' => __( 'Create translation', 'wakalang' ),
				'url'   => PostTranslationMetaBox::create_translation_url( $anchor_id, (string) $cell['language'] ),
				'class' => 'button button-small',
			);
		}

		/**
		 * Filters the safely rendered action descriptors for one Translation Hub cell.
		 *
		 * @since 0.6.22
		 *
		 * @param array<int,array<string,mixed>> $actions   Free action descriptors.
		 * @param array<string,mixed>            $cell      Cell data.
		 * @param int                            $anchor_id Default-language anchor post id.
		 */
		return (array) apply_filters( 'wakalang_translation_hub_cell_actions', $actions, $cell, (int) $anchor_id );
	}

	/**
	 * Internal helper.
	 *
	 * @param array<int,mixed> $actions Action descriptors.
	 * @return void
	 */
	public function render_action_descriptors( array $actions ) {
		$previous_type = '';

		foreach ( $actions as $action ) {
			if ( ! is_array( $action ) || empty( $action['type'] ) || empty( $action['label'] ) ) {
				continue;
			}

			$type  = sanitize_key( (string) $action['type'] );
			$label = (string) $action['label'];
			$class = isset( $action['class'] ) ? (string) $action['class'] : '';

			if ( 'link' === $type && ! empty( $action['url'] ) ) {
				if ( 'link' === $previous_type ) {
					echo ' | ';
				} elseif ( '' !== $previous_type ) {
					echo ' ';
				}

				if ( isset( $action['target'] ) && '_blank' === $action['target'] ) {
					printf(
						'<a href="%1$s" class="%2$s" target="_blank" rel="noopener noreferrer">%3$s</a>',
						esc_url( (string) $action['url'] ),
						esc_attr( $class ),
						esc_html( $label )
					);
				} else {
					printf(
						'<a href="%1$s" class="%2$s">%3$s</a>',
						esc_url( (string) $action['url'] ),
						esc_attr( $class ),
						esc_html( $label )
					);
				}
				$previous_type = $type;
				continue;
			}

			if ( 'button' === $type && ! empty( $action['name'] ) ) {
				if ( '' !== $previous_type ) {
					echo ' ';
				}

				printf( '<button type="submit" name="%1$s" value="%2$s" class="%3$s">%4$s</button>', esc_attr( (string) $action['name'] ), esc_attr( isset( $action['value'] ) ? (string) $action['value'] : '1' ), esc_attr( $class ), esc_html( $label ) );
				$previous_type = $type;
				continue;
			}

			if ( 'checkbox' === $type && ! empty( $action['name'] ) ) {
				if ( '' !== $previous_type ) {
					echo ' ';
				}

				printf( '<label class="%1$s"><input type="checkbox" name="%2$s" value="%3$s"%4$s /> %5$s</label>', esc_attr( $class ), esc_attr( (string) $action['name'] ), esc_attr( isset( $action['value'] ) ? (string) $action['value'] : '1' ), ! empty( $action['checked'] ) ? ' checked="checked"' : '', esc_html( $label ) );
				$previous_type = $type;
			}
		}
	}

	/**
	 * Render bulk toolbar controls (inside the matrix POST form).
	 *
	 * @return void
	 */
	public function render_bulk_actions() {
		$actions = array(
			array(
				'type'  => 'button',
				'label' => __( 'Create translations for selected', 'wakalang' ),
				'name'  => HubController::BULK_CREATE_FIELD,
				'value' => '1',
				'class' => 'button button-primary',
			),
		);

		/**
		 * Filters the safely rendered controls below the Translation Hub matrix.
		 *
		 * @since 0.6.22
		 *
		 * @param array<int,array<string,mixed>> $actions Free bulk controls.
		 */
		$actions = (array) apply_filters( 'wakalang_translation_hub_bulk_actions', $actions );

		echo '<div class="wakalang-hub-bulk-actions">';
		$this->render_action_descriptors( $actions );
		echo '</div>';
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
	 * @param string|null $translation_status Provenance.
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
	 * @param mixed $value Updated timestamp.
	 * @return string
	 */
	private function format_updated( $value ) {
		$value = (string) $value;

		return '' !== $value ? substr( $value, 0, 16 ) : '';
	}
}
