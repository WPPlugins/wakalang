/**
 * WakaLang switcher cookie persistence (Issue #633).
 *
 * Switcher links point at the clean translation URLs — the same URLs as the
 * hreflang alternates. This script keeps the preferred-language behaviour:
 * clicking a switcher link writes the `wakalang_preferred_language` cookie
 * directly, so no `?wakalang_switch_language=` redirect hop is needed. The
 * value is validated against the enabled languages configured by the server;
 * the read path re-validates it again, so a stale or forged value is inert.
 */
( () => {
	'use strict';

	document.addEventListener(
		'click',
		( event ) => {
			const target = event.target;

			if ( ! target || typeof target.closest !== 'function' ) {
				return;
			}

			const link = target.closest(
				'.wakalang-switcher a[data-wakalang-language], .wakalang-suggestion-banner a[data-wakalang-language]'
			);

			if ( link ) {
				window.wakalangLanguagePreferences.persist(
					link.getAttribute( 'data-wakalang-language' ),
					window.wakalangSwitcherCookie
				);
			}
		},
		false
	);
} )();
