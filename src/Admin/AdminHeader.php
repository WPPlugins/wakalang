<?php
/**
 * Shared WakaLang admin header (app bar + top navigation).
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the branded header bar and horizontal section nav shown at the top of
 * every WakaLang admin screen (Languages / Translation Hub / Settings / Guide /
 * Tools), so the separate submenu pages read as one product. Each screen keeps
 * its own WordPress submenu; this bar is an additional, consistent way to move
 * between them. The Settings screen's own left sidebar is a second-level nav
 * below it.
 */
class AdminHeader {

	/**
	 * Admin page slugs that make up the WakaLang shell (for asset scoping).
	 *
	 * Kept as literals (not cross-class constant refs) to avoid load-order
	 * coupling; they mirror LanguagesPage::MENU_SLUG / TranslationHubPage::PAGE_SLUG /
	 * SettingsPage::PAGE_SLUG / GuidePage::PAGE_SLUG / ToolsPage::PAGE_SLUG.
	 */
	const PAGE_SLUGS = array( 'wakalang', 'wakalang-translation-hub', 'wakalang-settings', 'wakalang-guide', 'wakalang-tools' );

	/**
	 * Top-nav items, keyed left-to-right.
	 *
	 * Add-ons may append items via `wakalang_admin_nav_items`; WakaLang re-asserts
	 * its own four afterwards so an add-on cannot drop or relabel them.
	 *
	 * @return array<int, array<string,string>>
	 */
	public function nav_items() {
		$own = array(
			'wakalang'                 => array(
				'slug'  => 'wakalang',
				'label' => __( 'Languages', 'wakalang' ),
				'icon'  => 'translation',
			),
			'wakalang-translation-hub' => array(
				'slug'  => 'wakalang-translation-hub',
				'label' => __( 'Translation Hub', 'wakalang' ),
				'icon'  => 'grid-view',
			),
			'wakalang-settings'        => array(
				'slug'  => 'wakalang-settings',
				'label' => __( 'Settings', 'wakalang' ),
				'icon'  => 'admin-generic',
			),
			'wakalang-guide'           => array(
				'slug'  => 'wakalang-guide',
				'label' => __( 'Guide', 'wakalang' ),
				'icon'  => 'book',
			),
			'wakalang-tools'           => array(
				'slug'  => 'wakalang-tools',
				'label' => __( 'Tools', 'wakalang' ),
				'icon'  => 'admin-tools',
			),
		);

		/**
		 * Filter the WakaLang admin top-nav items.
		 *
		 * Add-ons APPEND `{ slug, label, icon?, url? }` descriptors and return the
		 * array. WakaLang re-asserts its own items afterwards.
		 *
		 * @param array<int|string, array<string,string>> $items Nav items.
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- literal 'wakalang_admin_nav_items'.
		$filtered = apply_filters( 'wakalang_admin_nav_items', array_values( $own ) );

		return $this->merge_nav_items( $filtered, $own );
	}

	/**
	 * Merge add-on nav items over WakaLang's own, re-asserting the free items.
	 *
	 * @param mixed                               $filtered Filter output (any value a filter returned).
	 * @param array<string, array<string,string>> $own      WakaLang's own items keyed by slug.
	 * @return array<int, array<string,string>>
	 */
	private function merge_nav_items( $filtered, array $own ) {
		$items = $own;

		if ( ! is_array( $filtered ) ) {
			return array_values( $items );
		}

		foreach ( $filtered as $item ) {
			if ( ! is_array( $item ) || empty( $item['slug'] ) || empty( $item['label'] ) ) {
				continue;
			}
			$slug = sanitize_key( (string) $item['slug'] );
			if ( '' === $slug || isset( $own[ $slug ] ) ) {
				continue;
			}
			$items[ $slug ] = array(
				'slug'  => $slug,
				'label' => (string) $item['label'],
				'icon'  => isset( $item['icon'] ) ? sanitize_html_class( (string) $item['icon'] ) : '',
				'url'   => isset( $item['url'] ) ? esc_url_raw( (string) $item['url'] ) : '',
			);
		}

		return array_values( $items );
	}

	/**
	 * Render the header bar and top nav.
	 *
	 * @param string $active_slug Slug of the current screen (its menu page slug).
	 * @return void
	 */
	public function render( $active_slug ) {
		?>
		<div class="wakalang-appbar">
			<div class="wakalang-appbar__brand">
				<span class="dashicons dashicons-translation" aria-hidden="true"></span>
				<span class="wakalang-appbar__title">WakaLang</span>
			</div>
			<nav class="wakalang-appbar__nav" aria-label="<?php esc_attr_e( 'WakaLang', 'wakalang' ); ?>">
				<?php foreach ( $this->nav_items() as $item ) : ?>
					<?php
					$slug   = (string) $item['slug'];
					$active = ( $slug === (string) $active_slug );
					$url    = ! empty( $item['url'] ) ? (string) $item['url'] : menu_page_url( $slug, false );
					$icon   = isset( $item['icon'] ) ? (string) $item['icon'] : '';
					$class  = 'wakalang-appbar__link' . ( $active ? ' is-active' : '' );
					?>
					<a class="<?php echo esc_attr( $class ); ?>" href="<?php echo esc_url( $url ); ?>" <?php echo $active ? 'aria-current="page"' : ''; ?>>
						<?php if ( '' !== $icon ) : ?>
							<span class="dashicons dashicons-<?php echo esc_attr( $icon ); ?>" aria-hidden="true"></span>
						<?php endif; ?>
						<?php echo esc_html( (string) $item['label'] ); ?>
					</a>
				<?php endforeach; ?>
			</nav>
		</div>
		<?php
	}
}
