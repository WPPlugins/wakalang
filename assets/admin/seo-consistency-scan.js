/**
 * Refreshes the multilingual SEO consistency observation (issue #436).
 *
 * WakaLang emits no canonical / Open Graph / Twitter / Schema tags itself, so
 * the diagnostic can only be built from a real front-end render. This fetches
 * each stale language's home page same-origin from the administrator's own
 * browser, cuts the response at `</head>` and posts that fragment back to
 * `SeoConsistencyScanController`, which parses and records it.
 *
 * That keeps the observation authentic while leaving visitor front-end requests
 * completely untouched — they no longer capture, parse or write anything.
 *
 * Enqueued only on screens that display the diagnostic (WakaLang → Tools and
 * Site Health), only for administrators, and only when at least one language is
 * actually due. The result appears on the next load of the screen; nothing on
 * the current page depends on it, so failures are silent by design.
 */
( function () {
	'use strict';

	const config = window.wakalangSeoConsistencyScan;

	if (
		! config ||
		! Array.isArray( config.targets ) ||
		! config.targets.length
	) {
		return;
	}

	// Bound what is posted back when a response carries no recognisable
	// `</head>`: without it the whole body would travel to admin-ajax only to be
	// rejected as oversized, leaving that language stale forever.
	const MAX_HEAD_CHARS = 200000;

	function headOf( html ) {
		const end = html.search( /<\/head\s*>/i );

		return html.slice( 0, end === -1 ? MAX_HEAD_CHARS : end );
	}

	// The URL a language's home page is expected to stay on. A redirect to a
	// different path means we did not get that language's page — with
	// `hide_default_prefix` the default language's home is the site root, which
	// the root language negotiation may 302 to another language's home. Recording
	// that head would attribute another language's canonical to this one and
	// invent a critical finding.
	function samePage( requested, finalUrl ) {
		try {
			const want = new window.URL( requested, window.location.href );
			const got = new window.URL( finalUrl, window.location.href );

			return (
				want.pathname.replace( /\/+$/, '' ) ===
				got.pathname.replace( /\/+$/, '' )
			);
		} catch {
			// An unparsable URL is not evidence that we reached the right page.
			return false;
		}
	}

	function record( language, head ) {
		const body = new window.FormData();
		body.append( 'action', config.action );
		body.append( 'nonce', config.nonce );
		body.append( 'language', language );
		body.append( 'head', head );

		return window.fetch( config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body,
		} );
	}

	function observe( target ) {
		return window
			.fetch( target.url, {
				credentials: 'same-origin',
				// Never analyse a browser-cached copy as "the current output".
				cache: 'no-store',
				headers: { Accept: 'text/html' },
			} )
			.then( function ( response ) {
				if ( ! response.ok || ! samePage( target.url, response.url ) ) {
					return null;
				}

				return response.text();
			} )
			.then( function ( html ) {
				return html === null
					? null
					: record( target.language, headOf( html ) );
			} )
			.catch( function () {
				// A language that could not be fetched simply stays stale; the
				// next visit to this screen tries again.
				return null;
			} );
	}

	// Sequential: one extra front-end render at a time, never a burst.
	config.targets.reduce( function ( chain, target ) {
		return chain.then( function () {
			return observe( target );
		} );
	}, window.Promise.resolve() );
} )();
