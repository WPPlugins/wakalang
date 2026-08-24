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

	const config = window.wakalangSwitcherCookie || {};
	const codes = config.codes || [];
	const allowed = {};

	for ( let i = 0; i < codes.length; i++ ) {
		allowed[ String( codes[ i ] ).toLowerCase() ] = true;
	}

	function persist( rawCode ) {
		const code = String( rawCode || '' ).toLowerCase();

		if ( ! config.cookieName || ! allowed[ code ] ) {
			return;
		}

		const attributes = [
			config.cookieName + '=' + encodeURIComponent( code ),
			'path=' + ( config.cookiePath || '/' ),
		];

		if ( config.cookieDomain ) {
			attributes.push( 'domain=' + config.cookieDomain );
		}

		const lifetime = parseInt( config.lifetime, 10 );
		if ( lifetime > 0 ) {
			attributes.push( 'max-age=' + lifetime );
		}

		if ( config.secure ) {
			attributes.push( 'secure' );
		}

		attributes.push( 'samesite=lax' );

		document.cookie = attributes.join( '; ' );
	}

	document.addEventListener(
		'click',
		( event ) => {
			const target = event.target;

			if ( ! target || typeof target.closest !== 'function' ) {
				return;
			}

			const link = target.closest(
				'.wakalang-switcher a[data-wakalang-language]'
			);

			if ( link ) {
				persist( link.getAttribute( 'data-wakalang-language' ) );
			}
		},
		false
	);
} )();
