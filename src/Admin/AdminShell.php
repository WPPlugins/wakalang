<?php
/**
 * Shared WakaLang admin-shell rendering helpers.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Renders shell markup that more than one screen needs.
 *
 * The left-sidebar section nav is the same markup contract on the Settings,
 * Guide, and Tools screens. Keeping it here gives the accessibility contract
 * (aria-current on the active item, the aria-hidden decorative icon, the
 * is-active weight/inline-start bar) a single source of truth instead of one
 * hand-copied loop per screen.
 *
 * This is also a **public shell API for add-ons** (see `docs/HOOKS.md`):
 * WakaLang Pro calls {@see render_layout()} to get the identical shell on its
 * own screen, paired with the `wakalang_admin_shell_pages` filter that opts its
 * page into the shared stylesheet. The `.wakalang-shell__*` classes are a
 * public CSS contract.
 */
class AdminShell {

	/**
	 * Render the shared left-sidebar section nav.
	 *
	 * Each item is a descriptor with:
	 * - `id`    (string) section id; also emitted as the `--{id}` modifier class.
	 * - `label` (string) plain text, escaped here.
	 * - `url`   (string) already-resolved href.
	 * - `icon`  (string, optional) dashicon suffix; omitted when empty.
	 * - `class` (string, optional) extra classes appended verbatim.
	 *
	 * @param array<int,array<string,string>> $items      Ordered nav items.
	 * @param string                          $active_id  Id of the active item.
	 * @param string                          $aria_label Nav landmark label (translated).
	 * @return void
	 */
	public static function render_nav( array $items, $active_id, $aria_label ) {
		?>
		<nav class="wakalang-shell__nav" aria-label="<?php echo esc_attr( $aria_label ); ?>">
			<ul>
				<?php foreach ( $items as $item ) : ?>
					<?php
					$id      = (string) $item['id'];
					$active  = ( $id === (string) $active_id );
					$classes = 'wakalang-shell__nav-item wakalang-shell__nav-item--' . $id;
					if ( $active ) {
						$classes .= ' is-active';
					}
					if ( ! empty( $item['class'] ) ) {
						$classes .= ' ' . $item['class'];
					}
					$icon = isset( $item['icon'] ) ? (string) $item['icon'] : '';
					?>
					<li>
						<a class="<?php echo esc_attr( $classes ); ?>" href="<?php echo esc_url( (string) $item['url'] ); ?>" <?php echo $active ? 'aria-current="page"' : ''; ?>>
							<?php if ( '' !== $icon ) : ?>
								<span class="dashicons dashicons-<?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span>
							<?php endif; ?>
							<span class="wakalang-shell__nav-label"><?php echo esc_html( (string) $item['label'] ); ?></span>
						</a>
					</li>
				<?php endforeach; ?>
			</ul>
		</nav>
		<?php
	}

	/**
	 * Render the full shared shell: the two-column layout wrapper, the left
	 * sidebar nav, and the content card holding the active section.
	 *
	 * This is the single entry point for a sidebar screen. An add-on (e.g.
	 * WakaLang Pro) can call it to get the exact WakaLang shell without
	 * hand-writing the `wakalang-shell__*` wrapper markup; pair it with the
	 * `wakalang_admin_shell_pages` filter so {@see AdminAssets} loads the shell
	 * stylesheet on the add-on's screen.
	 *
	 * @param array<int,array<string,string>> $items      Sidebar items (see {@see render_nav()}).
	 * @param string                          $active_id  Active item id.
	 * @param string                          $aria_label Nav landmark label (translated).
	 * @param callable                        $content    Prints the active section's content.
	 * @return void
	 */
	public static function render_layout( array $items, $active_id, $aria_label, callable $content ) {
		?>
		<div class="wakalang-shell__layout">
			<?php self::render_nav( $items, $active_id, $aria_label ); ?>
			<div class="wakalang-shell__content">
				<?php call_user_func( $content ); ?>
			</div>
		</div>
		<?php
	}
}
