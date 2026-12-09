<?php
/**
 * "Menu sync" section for the Tools screen (Issue #716).
 *
 * @package WakaLang
 */

namespace WakaLang\Admin\Tools;

use WakaLang\Admin\ToolsPage;
use WakaLang\Application\MenuSyncService;
use WakaLang\Application\NavigationSyncService;
use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the menu-sync panel and handles its POST actions. Both engines —
 * classic nav menus and block-theme `wp_navigation` posts — share one sidebar
 * section: each has its own source selector, language checkboxes and
 * preview/apply buttons, and the last report (dry-run or apply) is stashed for
 * the redirected-to render pass (PRG, per-user, #285's dry-run convention).
 */
class MenuSyncPanel {

	const MENU_REPORT_KEY = 'wakalang_menu_sync_report_';
	const NAV_REPORT_KEY  = 'wakalang_nav_sync_report_';
	const REPORT_TTL      = 300;

	/**
	 * Classic menu sync service.
	 *
	 * @var MenuSyncService
	 */
	private $menus;

	/**
	 * Block navigation sync service.
	 *
	 * @var NavigationSyncService
	 */
	private $navigations;

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Constructor.
	 *
	 * @param MenuSyncService       $menus       Classic menu sync service.
	 * @param NavigationSyncService $navigations Block navigation sync service.
	 * @param LanguageRepository    $languages   Language registry.
	 */
	public function __construct( MenuSyncService $menus, NavigationSyncService $navigations, LanguageRepository $languages ) {
		$this->menus       = $menus;
		$this->navigations = $navigations;
		$this->languages   = $languages;
	}

	/**
	 * Render the menu-sync section: classic form, block form, last report.
	 *
	 * @param string $active_tab Active sidebar section id, for the hidden `tab` field.
	 * @return void
	 */
	public function render( $active_tab ) {
		$menus       = $this->menus->menus();
		$navigations = $this->navigations->navigations();
		?>
		<h2><?php esc_html_e( 'Menu sync', 'wakalang' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Generate a menu per language from a default-language menu: the same hierarchy, with each item re-pointed at its translation in that language (or the fallback policy when none exists). Labels are copied from the source; re-runs keep hand-edited labels and apply additions, deletions and reordering as a diff.', 'wakalang' ); ?>
		</p>

		<?php $this->render_menu_form( $menus, $active_tab ); ?>
		<?php $this->render_navigation_form( $navigations, $active_tab ); ?>
		<?php $this->render_menu_report(); ?>
		<?php $this->render_navigation_report(); ?>
		<?php
	}

	/**
	 * Render the classic-menu sync form.
	 *
	 * @param array<int,array<string,mixed>> $menus Candidate source menus.
	 * @param string                         $active_tab Active sidebar section id.
	 * @return void
	 */
	private function render_menu_form( array $menus, $active_tab ) {
		if ( empty( $menus ) ) {
			return;
		}
		?>
		<h3><?php esc_html_e( 'Nav menus', 'wakalang' ); ?></h3>
		<form method="post">
			<?php wp_nonce_field( ToolsPage::NONCE ); ?>
			<?php ToolsPage::render_tab_field( $active_tab ); ?>
			<p>
				<label for="wakalang-menu-sync-source"><?php esc_html_e( 'Source menu (default language)', 'wakalang' ); ?></label><br />
				<select id="wakalang-menu-sync-source" name="wakalang_menu_sync_source">
					<?php foreach ( $menus as $menu ) : ?>
						<option value="<?php echo esc_attr( (string) (int) $menu['id'] ); ?>">
							<?php echo esc_html( $menu['name'] . ' (' . (int) $menu['items'] . ')' ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			</p>
			<?php $this->render_language_checkboxes( 'wakalang_menu_sync_langs' ); ?>
			<p>
				<label>
					<input type="checkbox" name="wakalang_menu_sync_assign" value="1" />
					<?php esc_html_e( 'Also assign the generated or translated menus to the theme locations the source menu is assigned to.', 'wakalang' ); ?>
				</label>
			</p>
			<p class="submit">
				<button type="submit" class="button" name="<?php echo esc_attr( ToolsPage::ACTION ); ?>" value="menu_sync_preview">
					<?php esc_html_e( 'Preview changes', 'wakalang' ); ?>
				</button>
				<button type="submit" class="button button-primary" name="<?php echo esc_attr( ToolsPage::ACTION ); ?>" value="menu_sync_apply">
					<?php esc_html_e( 'Sync menus', 'wakalang' ); ?>
				</button>
			</p>
		</form>
		<?php
	}

	/**
	 * Render the block-navigation sync form.
	 *
	 * @param array<int,array<string,mixed>> $navigations Candidate source navigations.
	 * @param string                         $active_tab Active sidebar section id.
	 * @return void
	 */
	private function render_navigation_form( array $navigations, $active_tab ) {
		if ( empty( $navigations ) ) {
			return;
		}
		?>
		<h3><?php esc_html_e( 'Block navigations (block themes)', 'wakalang' ); ?></h3>
		<p class="description">
			<?php esc_html_e( 'Generates a wp_navigation per language with the same block tree and registers each generated navigation for the front-end language swap.', 'wakalang' ); ?>
		</p>
		<form method="post">
			<?php wp_nonce_field( ToolsPage::NONCE ); ?>
			<?php ToolsPage::render_tab_field( $active_tab ); ?>
			<p>
				<label for="wakalang-nav-sync-source"><?php esc_html_e( 'Source navigation', 'wakalang' ); ?></label><br />
				<select id="wakalang-nav-sync-source" name="wakalang_nav_sync_source">
					<?php foreach ( $navigations as $navigation ) : ?>
						<option value="<?php echo esc_attr( (string) (int) $navigation['id'] ); ?>">
							<?php echo esc_html( '' !== $navigation['title'] ? $navigation['title'] : ( '#' . (int) $navigation['id'] ) ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			</p>
			<?php $this->render_language_checkboxes( 'wakalang_nav_sync_langs' ); ?>
			<p class="submit">
				<button type="submit" class="button" name="<?php echo esc_attr( ToolsPage::ACTION ); ?>" value="nav_sync_preview">
					<?php esc_html_e( 'Preview changes', 'wakalang' ); ?>
				</button>
				<button type="submit" class="button button-primary" name="<?php echo esc_attr( ToolsPage::ACTION ); ?>" value="nav_sync_apply">
					<?php esc_html_e( 'Sync navigations', 'wakalang' ); ?>
				</button>
			</p>
		</form>
		<?php
	}

	/**
	 * Render one enabled, non-default language checkbox per target.
	 *
	 * @param string $field Checkbox group field name.
	 * @return void
	 */
	private function render_language_checkboxes( $field ) {
		$default = $this->languages->default_code();
		?>
		<fieldset>
			<legend class="description"><?php esc_html_e( 'Target languages', 'wakalang' ); ?></legend>
			<?php foreach ( $this->languages->enabled() as $language ) : ?>
				<?php
				$code = $language->code();

				if ( $code === $default ) {
					continue;
				}
				?>
				<label style="display:inline-block;margin-right:1em;">
					<input type="checkbox" name="<?php echo esc_attr( $field ); ?>[]" value="<?php echo esc_attr( $code ); ?>" />
					<?php echo esc_html( $code ); ?>
				</label>
			<?php endforeach; ?>
		</fieldset>
		<?php
	}

	/**
	 * Handle a classic menu sync POST (preview or apply).
	 *
	 * Nonce + capability are verified in {@see \WakaLang\Admin\ToolsPage::handle_actions()}
	 * before dispatching here.
	 *
	 * @param string $tab     Allowlisted `tab` value for the redirect.
	 * @param bool   $execute Whether to write (true) or only report (false).
	 * @return void
	 */
	public function handle_menu( $tab, $execute ) {
		$report = $this->bounded_report( $this->run_menu( $execute ), $execute );

		set_transient( self::MENU_REPORT_KEY . get_current_user_id(), $report, self::REPORT_TTL );

		ToolsPage::redirect_with_args(
			array(
				'wakalang_tools' => $execute ? 'menu_sync_applied' : 'menu_sync_previewed',
			),
			$tab
		);
	}

	/**
	 * Handle a block navigation sync POST (preview or apply).
	 *
	 * Nonce + capability are verified in {@see \WakaLang\Admin\ToolsPage::handle_actions()}
	 * before dispatching here.
	 *
	 * @param string $tab     Allowlisted `tab` value for the redirect.
	 * @param bool   $execute Whether to write (true) or only report (false).
	 * @return void
	 */
	public function handle_navigation( $tab, $execute ) {
		$report = $this->bounded_report( $this->run_navigation( $execute ), $execute );

		set_transient( self::NAV_REPORT_KEY . get_current_user_id(), $report, self::REPORT_TTL );

		ToolsPage::redirect_with_args(
			array(
				'wakalang_tools' => $execute ? 'nav_sync_applied' : 'nav_sync_previewed',
			),
			$tab
		);
	}

	/**
	 * Run the classic menu sync on the posted selection.
	 *
	 * @param bool $execute Whether to write.
	 * @return array<string,mixed> Report (an error report for invalid input).
	 */
	private function run_menu( $execute ) {
		$source = isset( $_POST['wakalang_menu_sync_source'] ) ? absint( wp_unslash( $_POST['wakalang_menu_sync_source'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in handle_actions().
		$langs  = isset( $_POST['wakalang_menu_sync_langs'] ) && is_array( $_POST['wakalang_menu_sync_langs'] ) ? array_map( 'strval', wp_unslash( $_POST['wakalang_menu_sync_langs'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- see above; wp_unslash then strval; every scalar is allowlisted in filter_target_codes().
		$assign = ! empty( $_POST['wakalang_menu_sync_assign'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- see above.

		if ( $source <= 0 || ! $this->menu_exists( $source ) || '' === implode( '', $this->allowed_codes( $langs ) ) ) {
			return array( 'error' => 'invalid_input' );
		}

		return $execute
			? $this->menus->execute( $source, $langs, $assign )
			: $this->menus->plan( $source, $langs );
	}

	/**
	 * Run the block navigation sync on the posted selection.
	 *
	 * @param bool $execute Whether to write.
	 * @return array<string,mixed> Report (an error report for invalid input).
	 */
	private function run_navigation( $execute ) {
		$source = isset( $_POST['wakalang_nav_sync_source'] ) ? absint( wp_unslash( $_POST['wakalang_nav_sync_source'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in handle_actions().
		$langs  = isset( $_POST['wakalang_nav_sync_langs'] ) && is_array( $_POST['wakalang_nav_sync_langs'] ) ? array_map( 'strval', wp_unslash( $_POST['wakalang_nav_sync_langs'] ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- see above; wp_unslash then strval; allowlisted in filter_target_codes().

		if ( $source <= 0 || ! $this->navigation_exists( $source ) || '' === implode( '', $this->allowed_codes( $langs ) ) ) {
			return array( 'error' => 'invalid_input' );
		}

		return $execute
			? $this->navigations->execute( $source, $langs )
			: $this->navigations->plan( $source, $langs );
	}

	/**
	 * The allowlisted subset of the requested language codes.
	 *
	 * @param array<int,string> $requested Raw codes.
	 * @return array<int,string>
	 */
	private function allowed_codes( array $requested ) {
		$default = $this->languages->default_code();

		$codes = array();
		foreach ( $requested as $code ) {
			$code = sanitize_key( $code );

			if ( '' === $code || $code === $default ) {
				continue;
			}

			$language = $this->languages->get( $code );

			if ( null === $language || ! $language->is_enabled() ) {
				continue;
			}

			$codes[] = $code;
		}

		return array_values( array_unique( $codes ) );
	}

	/**
	 * Whether the source id is a real nav menu.
	 *
	 * @param int $menu_id Menu id.
	 * @return bool
	 */
	private function menu_exists( $menu_id ) {
		foreach ( $this->menus->menus() as $menu ) {
			if ( (int) $menu['id'] === (int) $menu_id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether the source id is a real wp_navigation post.
	 *
	 * @param int $ref_id Navigation post id.
	 * @return bool
	 */
	private function navigation_exists( $ref_id ) {
		foreach ( $this->navigations->navigations() as $navigation ) {
			if ( (int) $navigation['id'] === (int) $ref_id ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Render the stashed classic-menu report, then forget it.
	 *
	 * @return void
	 */
	private function render_menu_report() {
		$report = get_transient( self::MENU_REPORT_KEY . get_current_user_id() );

		if ( ! is_array( $report ) ) {
			return;
		}

		delete_transient( self::MENU_REPORT_KEY . get_current_user_id() );

		if ( isset( $report['error'] ) && '' !== (string) $report['error'] ) {
			printf(
				'<div class="notice notice-error inline"><p>%s</p></div>',
				esc_html__( 'Menu sync failed: the requested source or languages are not available.', 'wakalang' )
			);

			return;
		}

		$executed = isset( $report['languages'][0]['applied'] ) && is_array( $report['languages'][0]['applied'] );
		?>
		<h3><?php esc_html_e( 'Last sync report', 'wakalang' ); ?></h3>
		<p>
			<?php
			echo esc_html(
				$executed
					? __( 'Sync complete.', 'wakalang' )
					: __( 'Preview complete. Nothing was written.', 'wakalang' )
			);
			?>
		</p>
		<?php
		$this->render_language_reports( isset( $report['languages'] ) ? (array) $report['languages'] : array(), $executed, 'menu' );
		$this->render_suggestions( isset( $report['suggestions'] ) ? (array) $report['suggestions'] : array() );
	}

	/**
	 * Render the stashed block-navigation report, then forget it.
	 *
	 * @return void
	 */
	private function render_navigation_report() {
		$report = get_transient( self::NAV_REPORT_KEY . get_current_user_id() );

		if ( ! is_array( $report ) ) {
			return;
		}

		delete_transient( self::NAV_REPORT_KEY . get_current_user_id() );

		if ( isset( $report['error'] ) && '' !== (string) $report['error'] ) {
			printf(
				'<div class="notice notice-error inline"><p>%s</p></div>',
				esc_html__( 'Navigation sync failed: the requested source or languages are not available.', 'wakalang' )
			);

			return;
		}

		$executed = isset( $report['languages'][0]['applied'] ) && is_array( $report['languages'][0]['applied'] );
		?>
		<h3><?php esc_html_e( 'Last navigation sync report', 'wakalang' ); ?></h3>
		<p>
			<?php
			echo esc_html(
				$executed
					? __( 'Sync complete.', 'wakalang' )
					: __( 'Preview complete. Nothing was written.', 'wakalang' )
			);
			?>
		</p>
		<?php
		$this->render_language_reports( isset( $report['languages'] ) ? (array) $report['languages'] : array(), $executed, 'navigation' );
	}

	/**
	 * Render one row per language with its plan / applied counts.
	 *
	 * @param array<int,mixed> $languages Per-language plans.
	 * @param bool             $executed  Whether the report is from an apply run.
	 * @param string           $mode      `menu` or `navigation`.
	 * @return void
	 */
	private function render_language_reports( array $languages, $executed, $mode ) {
		if ( empty( $languages ) ) {
			return;
		}

		$created_label = 'menu' === $mode ? __( 'menu created', 'wakalang' ) : __( 'navigation created', 'wakalang' );
		?>
		<table class="widefat striped">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Language', 'wakalang' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Target', 'wakalang' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Changes', 'wakalang' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $languages as $plan ) : ?>
					<tr>
						<td><?php echo esc_html( isset( $plan['code'] ) ? (string) $plan['code'] : '' ); ?></td>
						<td>
							<?php
							echo esc_html( isset( $plan['title'] ) && '' !== (string) $plan['title'] ? (string) $plan['title'] : ( isset( $plan['menu_name'] ) ? (string) $plan['menu_name'] : '' ) );

							if ( ! empty( $plan['created'] ) && $executed ) {
								echo ' — ' . esc_html( $created_label );
							}

							if ( isset( $plan['mode'] ) && 'linked' === (string) $plan['mode'] ) {
								echo ' — ' . esc_html__( 'existing translated menu (linked by its translation group; its items are not changed)', 'wakalang' );
							}
							?>
						</td>
						<td>
							<?php
							$this->render_language_changes( $plan, $executed );
							if ( ! $executed ) {
								$this->render_item_preview( $plan, $mode );
							}

							if ( isset( $plan['unresolved'] ) && (int) $plan['unresolved'] > 0 ) {
								printf(
									/* translators: %d: number of items without a translation in this language. */
									esc_html__( ' %d item(s) have no translation here and keep their default-language link (the fallback policy applies at render time).', 'wakalang' ),
									(int) $plan['unresolved']
								);
							}
							?>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Bound transient payloads while leaving service plans available to callers.
	 *
	 * @param array<string,mixed> $report Full report.
	 * @param bool                $executed Whether the report is applied.
	 * @return array<string,mixed>
	 */
	private function bounded_report( array $report, $executed ) {
		foreach ( isset( $report['languages'] ) ? $report['languages'] : array() as $index => $plan ) {
			$items                                       = isset( $plan['items'] ) ? (array) $plan['items'] : array();
			$report['languages'][ $index ]['item_total'] = count( $items );
			$report['languages'][ $index ]['items']      = $executed ? array() : array_slice( $items, 0, 100 );
		}
		return $report;
	}

	/**
	 * Bounded item-level dry-run detail for either synchronization engine.
	 *
	 * @param array<string,mixed> $plan Language plan.
	 * @param string              $mode Menu or navigation.
	 * @return void
	 */
	private function render_item_preview( array $plan, $mode ) {
		$items = isset( $plan['items'] ) && is_array( $plan['items'] ) ? $plan['items'] : array();
		if ( empty( $items ) ) {
			echo '<p>' . esc_html__( 'No items to preview.', 'wakalang' ) . '</p>';
			return;
		}
		echo '<details class="wakalang-sync-preview"><summary>';
		printf(
			/* translators: 1: displayed items, 2: total items. */
			esc_html__( 'Item details: showing %1$d of %2$d (maximum 100 per language)', 'wakalang' ),
			(int) min( 100, count( $items ) ),
			isset( $plan['item_total'] ) ? (int) $plan['item_total'] : count( $items )
		);
		echo '</summary>';
		if ( 'navigation' === $mode ) {
			echo '<p>' . esc_html__( 'Block navigation matches by source position and parent path. Occupied positions follow the source; unrecorded target-only trailing blocks are kept.', 'wakalang' ) . '</p>';
		}
		echo '<table class="widefat striped"><thead><tr><th scope="col">' . esc_html__( 'Item / operation', 'wakalang' ) . '</th><th scope="col">' . esc_html__( 'Before', 'wakalang' ) . '</th><th scope="col">' . esc_html__( 'After', 'wakalang' ) . '</th></tr></thead><tbody>';
		$labels = array(
			'add'       => __( 'Add', 'wakalang' ),
			'delete'    => __( 'Delete', 'wakalang' ),
			'update'    => __( 'Update', 'wakalang' ),
			'unchanged' => __( 'Unchanged', 'wakalang' ),
			'keep'      => __( 'Keep', 'wakalang' ),
		);
		foreach ( array_slice( $items, 0, 100 ) as $item ) {
			$action = isset( $item['action'] ) ? (string) $item['action'] : 'unchanged';
			$before = isset( $item['before'] ) ? (array) $item['before'] : array();
			$after  = isset( $item['after'] ) ? (array) $item['after'] : array();
			echo '<tr><td><strong>' . esc_html( isset( $item['title'] ) ? (string) $item['title'] : '' ) . '</strong><br>' . esc_html( isset( $labels[ $action ] ) ? $labels[ $action ] : $labels['unchanged'] );
			if ( isset( $item['source_item_id'] ) ) {
				printf( '<br>%s #%d', esc_html__( 'Source item:', 'wakalang' ), (int) $item['source_item_id'] );
			}
			if ( isset( $item['path'] ) ) {
				printf( '<br>%s %s', esc_html__( 'Source path:', 'wakalang' ), esc_html( (string) $item['path'] ) );
			}
			if ( ! empty( $item['order_changed'] ) ) {
				echo '<br>' . esc_html__( 'Order / parent changes', 'wakalang' );
				printf( '<br>%s %s', esc_html__( 'Previous path:', 'wakalang' ), esc_html( (string) $item['previous_path'] ) );
			}
			if ( 'update' === $action ) {
				if ( ( isset( $before['url'] ) ? $before['url'] : '' ) !== ( isset( $after['url'] ) ? $after['url'] : '' ) || ( isset( $before['object_id'] ) ? $before['object_id'] : 0 ) !== ( isset( $after['object_id'] ) ? $after['object_id'] : 0 ) ) {
					echo '<br>' . esc_html__( 'Link destination changes', 'wakalang' );
				}
				if ( ( isset( $before['position'] ) ? $before['position'] : '' ) !== ( isset( $after['position'] ) ? $after['position'] : '' ) || ( isset( $before['parent'] ) ? $before['parent'] : '' ) !== ( isset( $after['parent'] ) ? $after['parent'] : '' ) || ( isset( $before['kind'] ) ? $before['kind'] : '' ) !== ( isset( $after['kind'] ) ? $after['kind'] : '' ) ) {
					echo '<br>' . esc_html__( 'Order / parent changes', 'wakalang' );
				}
			}
			if ( isset( $item['resolved'] ) && false === $item['resolved'] ) {
				echo '<br>' . esc_html__( 'No translation: keeps the default-language link.', 'wakalang' );
			}
			if ( ! empty( $item['label_kept'] ) ) {
				echo '<br>' . esc_html__( 'Hand-edited label kept.', 'wakalang' );
			}
			if ( ! empty( $item['user_added'] ) ) {
				echo '<br>' . esc_html__( 'User-added item kept.', 'wakalang' );
			}
			echo '</td><td>';
			$this->render_item_state( $before );
			echo '</td><td>';
			$this->render_item_state( $after );
			echo '</td></tr>';
		}
		echo '</tbody></table></details>';
	}

	/**
	 * Render escaped link and hierarchy data, without opening stored URLs.
	 *
	 * @param array<string,mixed> $state Item state.
	 * @return void
	 */
	private function render_item_state( array $state ) {
		if ( empty( $state ) ) {
			echo '—';
			return;
		}
		foreach ( array(
			'label'     => __( 'Label:', 'wakalang' ),
			'url'       => __( 'Link:', 'wakalang' ),
			'object_id' => __( 'Object ID:', 'wakalang' ),
			'position'  => __( 'Position:', 'wakalang' ),
			'parent'    => __( 'Parent:', 'wakalang' ),
		) as $key => $label ) {
			if ( isset( $state[ $key ] ) ) {
				echo '<div>' . esc_html( $label ) . ' <span style="overflow-wrap:anywhere">' . esc_html( (string) $state[ $key ] ) . '</span></div>';
			}
		}
	}

	/**
	 * The change-count line for one language row.
	 *
	 * @param array<string,mixed> $plan     Per-language plan.
	 * @param bool                $executed Whether this is an applied report.
	 * @return void
	 */
	private function render_language_changes( array $plan, $executed ) {
		$counts  = isset( $plan['applied'] ) && is_array( $plan['applied'] ) ? (array) $plan['applied'] : array();
		$summary = array();

		if ( empty( $counts ) ) {
			$plan_counts = isset( $plan['counts'] ) && is_array( $plan['counts'] ) ? (array) $plan['counts'] : array();

			// Block-navigation plans count flat; classic plans report the
			// add/update/delete/unchanged buckets.
			if ( ! empty( $plan_counts ) ) {
				foreach ( $plan_counts as $kind => $count ) {
					$summary[] = esc_html( (string) $kind ) . ' ' . (int) $count;
				}
			} elseif ( isset( $plan['changes'] ) ) {
				$summary[] = (int) $plan['changes'];
			}
		} else {
			foreach ( $counts as $kind => $count ) {
				if ( 'error' === (string) $kind ) {
					continue;
				}

				$summary[] = esc_html( (string) $kind ) . ' ' . (int) $count;
			}
		}

		echo esc_html( implode( ', ', $summary ) );

		if ( isset( $plan['applied']['error'] ) ) {
			printf(
				'<div class="notice notice-error inline"><p>%s</p></div>',
				esc_html__( 'This language could not be written.', 'wakalang' )
			);
		}
	}

	/**
	 * Render the assignment suggestions (classic menus only).
	 *
	 * @param array<int,array<string,mixed>> $suggestions `{ location, code }` rows.
	 * @return void
	 */
	private function render_suggestions( array $suggestions ) {
		if ( empty( $suggestions ) ) {
			return;
		}
		?>
		<p class="description"><?php esc_html_e( 'Suggested assignments (the theme locations the source menu is assigned to, per language):', 'wakalang' ); ?></p>
		<ul>
			<?php foreach ( $suggestions as $suggestion ) : ?>
				<li>
					<?php
					if ( ! empty( $suggestion['linked'] ) ) {
						printf(
							/* translators: 1: theme location, 2: language code, 3: menu name. */
							esc_html__( 'Assign the translated %2$s menu "%3$s" to the "%1$s" location.', 'wakalang' ),
							esc_html( (string) $suggestion['location'] ),
							esc_html( (string) $suggestion['code'] ),
							esc_html( isset( $suggestion['menu_name'] ) ? (string) $suggestion['menu_name'] : '' )
						);
					} else {
						printf(
							/* translators: 1: theme location, 2: language code. */
							esc_html__( 'Assign the generated %2$s menu to the "%1$s" location.', 'wakalang' ),
							esc_html( (string) $suggestion['location'] ),
							esc_html( (string) $suggestion['code'] )
						);
					}
					?>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php
	}
}
