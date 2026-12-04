/** Shared local language preference and suggestion policy. */
( () => {
	'use strict';

	function readCookie( name ) {
		const parts = ( document.cookie || '' ).split( ';' );

		for ( let i = 0; i < parts.length; i++ ) {
			const pair = parts[ i ].trim();
			const eq = pair.indexOf( '=' );

			if ( -1 !== eq && pair.slice( 0, eq ) === name ) {
				try {
					return decodeURIComponent( pair.slice( eq + 1 ) );
				} catch {
					return '';
				}
			}
		}

		return '';
	}

	function writeCookie( name, value, config, session ) {
		if ( ! name ) {
			return;
		}
		const attributes = [
			name + '=' + encodeURIComponent( value ),
			'path=' + ( config.cookiePath || '/' ),
		];
		if ( config.cookieDomain ) {
			attributes.push( 'domain=' + config.cookieDomain );
		}
		const lifetime = parseInt( config.lifetime, 10 );
		if ( ! session && lifetime > 0 ) {
			attributes.push( 'max-age=' + lifetime );
		}
		if ( config.secure ) {
			attributes.push( 'secure' );
		}
		attributes.push( 'samesite=lax' );
		document.cookie = attributes.join( '; ' );
	}

	function persist( rawCode, config ) {
		const code = String( rawCode || '' ).toLowerCase();
		if (
			! config ||
			! config.cookieName ||
			! Array.isArray( config.codes ) ||
			! config.codes.some(
				( allowed ) => String( allowed ).toLowerCase() === code
			)
		) {
			return;
		}
		writeCookie( config.cookieName, code, config, false );
	}

	function dismiss( config ) {
		writeCookie( config.dismissCookie, '1', config, true );
	}

	function candidateLanguages( config ) {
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

	function findTarget( config ) {
		const candidates = candidateLanguages( config );

		for ( let i = 0; i < candidates.length; i++ ) {
			const code = String( candidates[ i ] )
				.toLowerCase()
				.split( '-' )[ 0 ];

			if ( code === config.current ) {
				continue;
			}

			if (
				Object.prototype.hasOwnProperty.call(
					config.translations,
					code
				)
			) {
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
					try {
						const url = new URL( href, window.location.href );
						if (
							url.origin === window.location.origin &&
							/^https?:$/.test( url.protocol )
						) {
							return url.href;
						}
					} catch {
						return '';
					}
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

	function buildMessage( config, target ) {
		const entry = config.translations[ target ];
		const template = String( config.message || '' );
		const message = element( 'p', 'wakalang-suggestion-banner__message' );
		const link = document.createElement( 'a' );

		link.href = findAlternateHref( target );
		link.className = 'wakalang-suggestion-banner__link';
		link.setAttribute( 'data-wakalang-language', target );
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

	function buildBanner( config, target, onDismiss ) {
		const banner = element( 'div', 'wakalang-suggestion-banner' );

		banner.setAttribute( 'role', 'region' );
		banner.setAttribute(
			'aria-label',
			config.labels.region || 'Language suggestion'
		);
		banner.setAttribute( 'data-wakalang-current-language', config.current );

		banner.appendChild( buildMessage( config, target ) );

		const close = element( 'button', 'wakalang-suggestion-banner__close' );

		close.type = 'button';
		close.setAttribute( 'aria-label', config.labels.close || 'Close' );
		close.addEventListener(
			'click',
			() => {
				onDismiss();
				banner.remove();
			},
			false
		);

		banner.appendChild( close );

		return banner;
	}

	function suggest( config, root, onDismiss ) {
		if (
			! config ||
			! config.current ||
			! config.translations ||
			readCookie( config.dismissCookie )
		) {
			return null;
		}
		const target = findTarget( config );
		if ( ! target || ! findAlternateHref( target ) ) {
			return null;
		}
		const banner = buildBanner(
			config,
			target,
			onDismiss || ( () => dismiss( config ) )
		);
		root.appendChild( banner );
		return banner;
	}

	window.wakalangLanguagePreferences = { persist, dismiss, suggest };
} )();
