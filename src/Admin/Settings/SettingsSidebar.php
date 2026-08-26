<?php
/**
 * Add-on sidebar-entry normalisation for the Settings screen.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Applies the `wakalang_settings_tabs_list` filter and defensively normalises
 * whatever an add-on returned into safe sidebar entries. Split out of
 * {@see \WakaLang\Admin\SettingsPage}: the Free-owned section registry
 * ({@see \WakaLang\Admin\SettingsPage::sections()}) is the schema and stays on
 * the page itself; this class only owns the add-on extension seam
 * (PRODUCT_SPEC §9.5, docs/HOOKS.md).
 */
class SettingsSidebar {

	/**
	 * Apply the sidebar filter and normalise the result.
	 *
	 * WakaLang's own entries ($free) are re-asserted afterwards so an add-on can
	 * neither relabel, reorder over, nor attach a renderer to them.
	 *
	 * @param string                             $filter_name Filter hook name to apply.
	 * @param array<string, array<string,mixed>> $free        Free-owned entries keyed by id.
	 * @return array<string, array<string,mixed>>
	 */
	public function normalize( $filter_name, array $free ) {
		/**
		 * Filter the settings-screen sidebar sections.
		 *
		 * Historically declared for "settings tabs"; the screen is now a left
		 * sidebar, so an entry is a section. Add-ons APPEND their own descriptors
		 * (see docs/HOOKS.md for the shape and rules). WakaLang re-asserts its own
		 * sections afterwards, so an add-on cannot override them.
		 *
		 * @param array<int, array<string,mixed>> $free Free-owned sidebar entries.
		 */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- $filter_name is always the wakalang_-prefixed literal SettingsPage::SECTIONS_FILTER.
		$filtered = apply_filters( $filter_name, array_values( $free ) );

		return $this->normalize_entries( $filtered, $free );
	}

	/**
	 * Normalise the filtered sidebar entries.
	 *
	 * WakaLang's own sections are re-asserted from $free so an add-on cannot
	 * relabel, reorder over, or attach a renderer to them. Add-on entries (any
	 * id WakaLang does not own) are accepted only after defensive validation: a
	 * sanitised id, a plain-text label kept raw for output-time escaping, an
	 * exclusive render callback OR a same-host url, and sanitised classes.
	 *
	 * @param mixed                              $filtered Filter output (any value a misbehaving filter returned).
	 * @param array<string, array<string,mixed>> $free     Free-owned entries keyed by id.
	 * @return array<string, array<string,mixed>>
	 */
	private function normalize_entries( $filtered, array $free ) {
		$entries = $free;

		if ( ! is_array( $filtered ) ) {
			return $entries;
		}

		foreach ( $filtered as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['id'] ) ) {
				continue;
			}

			$id = sanitize_key( (string) $entry['id'] );
			if ( '' === $id || isset( $free[ $id ] ) ) {
				// Empty, or an attempt to override a Free section — ignore.
				continue;
			}

			$render = ( isset( $entry['render'] ) && is_callable( $entry['render'] ) ) ? $entry['render'] : null;

			$url = '';
			if ( null === $render && isset( $entry['url'] ) ) {
				$candidate = esc_url_raw( (string) $entry['url'] );
				if ( '' !== $candidate && $this->is_same_host_url( $candidate ) ) {
					$url = $candidate;
				}
			}

			// An entry with neither a renderer nor a valid link is not useful.
			if ( null === $render && '' === $url ) {
				continue;
			}

			$class = '';
			if ( isset( $entry['class'] ) ) {
				$parts = preg_split( '/\s+/', (string) $entry['class'], -1, PREG_SPLIT_NO_EMPTY );
				$class = implode( ' ', array_map( 'sanitize_html_class', (array) $parts ) );
			}

			$entries[ $id ] = array(
				'id'       => $id,
				'label'    => isset( $entry['label'] ) ? (string) $entry['label'] : $id,
				'icon'     => isset( $entry['icon'] ) ? sanitize_html_class( (string) $entry['icon'] ) : '',
				'position' => isset( $entry['position'] ) ? (int) $entry['position'] : 999,
				'render'   => $render,
				'url'      => $url,
				'class'    => $class,
			);
		}

		uasort(
			$entries,
			static function ( $a, $b ) {
				return $a['position'] <=> $b['position'];
			}
		);

		return $entries;
	}

	/**
	 * Whether a URL points at the current site host (sidebar link guard).
	 *
	 * @param string $url Candidate URL.
	 * @return bool
	 */
	private function is_same_host_url( $url ) {
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( null === $host || '' === $host ) {
			// Relative URL — same host by definition.
			return true;
		}

		$home = wp_parse_url( home_url(), PHP_URL_HOST );

		return is_string( $home ) && strtolower( (string) $host ) === strtolower( $home );
	}
}
