/**
 * WakaLang language suggestion banner (Issue #710).
 *
 * The server hands this script the page's translation availability (pages
 * whose published translation actually exists) and per-language message
 * templates — all invariant for the URL, so the page stays fully cacheable.
 * Everything visitor-dependent happens here: the candidate language is picked
 * from the preferred-language cookie and navigator.languages, the target URL
 * is read from the hreflang alternates already in the document head (no extra
 * requests), and a dismissal is persisted in a session cookie.
 *
 * Nothing is rendered unless a candidate differs from the page language AND a
 * published translation of this page exists for it AND the document carries
 * the hreflang alternate for it. With JavaScript disabled nothing is rendered
 * at all.
 */
( () => {
	'use strict';

	const config = window.wakalangSuggestionBanner;

	if ( ! config || ! config.current || ! config.translations ) {
		return;
	}

	function readCookie( name ) {
		const parts = ( document.cookie || '' ).split( ';' );

		for ( let i = 0; i < parts.length; i++ ) {
			const pair = parts[ i ].trim();
			const eq = pair.indexOf( '=' );

			if ( -1 !== eq && pair.slice( 0, eq ) === name ) {
				return decodeURIComponent( pair.slice( eq + 1 ) );
			}
		}

		return '';
	}

	function writeSessionCookie( name, value ) {
		const attributes = [
			name + '=' + encodeURIComponent( value ),
			'path=' + ( config.cookiePath || '/' ),
		];

		if ( config.cookieDomain ) {
			attributes.push( 'domain=' + config.cookieDomain );
		}

		if ( config.secure ) {
			attributes.push( 'secure' );
		}

		attributes.push( 'samesite=lax' );

		document.cookie = attributes.join( '; ' );
	}

	function candidateLanguages() {
		const candidates = [];
		const preferred = readCookie( config.preferredCookie );

		if ( preferred ) {
			candidates.push( preferred );
		}

		if ( navigator.languages && navigator.languages.length ) {
			candidates.push.apply( candidates, navigator.languages );
		} else if ( navigator.language ) {
			candidates.push( navigator.language );
		}

		return candidates;
	}

	function findTarget() {
		const candidates = candidateLanguages();

		for ( let i = 0; i < candidates.length; i++ ) {
			const code = String( candidates[ i ] )
				.toLowerCase()
				.split( '-' )[ 0 ];

			if ( code === config.current ) {
				continue;
			}

			if ( config.translations[ code ] ) {
				return code;
			}
		}

		return '';
	}

	function findAlternateHref( code ) {
		const alternates = document.head
			? document.head.querySelectorAll(
					'link[rel="alternate"][hreflang]'
			  )
			: [];

		for ( let i = 0; i < alternates.length; i++ ) {
			const hreflang = String(
				alternates[ i ].getAttribute( 'hreflang' ) || ''
			);

			if ( ! hreflang || 'x-default' === hreflang.toLowerCase() ) {
				continue;
			}

			if ( hreflang.toLowerCase().split( '-' )[ 0 ] === code ) {
				const href = alternates[ i ].getAttribute( 'href' );

				if ( href ) {
					return href;
				}
			}
		}

		return '';
	}

	function element( tag, className, text ) {
		const node = document.createElement( tag );

		if ( className ) {
			node.className = className;
		}

		if ( null !== text && undefined !== text ) {
			node.textContent = text;
		}

		return node;
	}

	function buildMessage( target ) {
		const entry = config.translations[ target ];
		const template = String( config.message || '' );
		const message = element( 'p', 'wakalang-suggestion-banner__message' );
		const link = document.createElement( 'a' );

		link.href = findAlternateHref( target );
		link.className = 'wakalang-suggestion-banner__link';
		link.setAttribute( 'hreflang', entry.tag );
		link.setAttribute( 'lang', entry.tag );
		link.textContent = entry.name;

		const placeholderIndex = template.indexOf( '%s' );

		if ( -1 !== placeholderIndex ) {
			message.appendChild(
				element( 'span', null, template.slice( 0, placeholderIndex ) )
			);
			message.appendChild( link );
			message.appendChild(
				element( 'span', null, template.slice( placeholderIndex + 2 ) )
			);
		} else {
			message.appendChild( element( 'span', null, template ) );
			message.appendChild( link );
		}

		return message;
	}

	function buildBanner( target ) {
		const banner = element( 'div', 'wakalang-suggestion-banner' );

		banner.setAttribute( 'role', 'region' );
		banner.setAttribute(
			'aria-label',
			config.labels.region || 'Language suggestion'
		);
		banner.setAttribute( 'data-wakalang-current-language', config.current );

		banner.appendChild( buildMessage( target ) );

		const close = element( 'button', 'wakalang-suggestion-banner__close' );

		close.type = 'button';
		close.setAttribute( 'aria-label', config.labels.close || 'Close' );
		close.addEventListener(
			'click',
			() => {
				writeSessionCookie( config.dismissCookie, '1' );
				banner.remove();
			},
			false
		);

		banner.appendChild( close );

		return banner;
	}

	const dismissed = readCookie( config.dismissCookie );

	if ( dismissed ) {
		return;
	}

	const target = findTarget();

	if ( ! target ) {
		return;
	}

	if ( ! findAlternateHref( target ) ) {
		return;
	}

	const banner = buildBanner( target );

	document.body.appendChild( banner );
} )();
