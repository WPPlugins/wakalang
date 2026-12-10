<?php
/**
 * Edge (web server / CDN) rules for site-root language negotiation.
 *
 * @package WakaLang
 */

namespace WakaLang\Routing;

defined( 'ABSPATH' ) || exit;

/**
 * Renders Apache, nginx and Cloudflare snippets that answer the bare site root
 * `/` before WordPress runs (Issue #720), so `/` can be cached.
 *
 * The decision order mirrors {@see \WakaLang\Frontend\RedirectController}:
 * preferred-language cookie, then `Accept-Language`, then the default language.
 * `Accept-Language` matching mirrors {@see \WakaLang\Language\BrowserLanguageDetector}
 * (exact code/locale before primary subtag, `*` means the default, `q=0` is
 * dropped). Regex engines cannot sort by `q`, so the Apache/nginx rules take the
 * first acceptable item in header order; browsers send descending `q`. Only the
 * bare root without a query string is handled; everything else reaches WordPress.
 * The class only builds text: WakaLang writes no file and makes no request.
 */
class EdgeNegotiationRules {

	/**
	 * Preferred-language cookie name (same as RedirectController::COOKIE_NAME).
	 *
	 * @var string
	 */
	const COOKIE_NAME = 'wakalang_preferred_language';

	/**
	 * Accept-Language positions the Cloudflare rules inspect.
	 *
	 * @var int
	 */
	const CLOUDFLARE_DEPTH = 3;

	/**
	 * Token boundary.
	 *
	 * @var string
	 */
	const BOUNDARY = '(?=[[:space:];,]|$)';

	/**
	 * Enabled languages in registry order.
	 *
	 * @var array<int,array{code:string,locale:string,target:string,is_root:bool}>
	 */
	private $languages;

	/**
	 * Default language code.
	 *
	 * @var string
	 */
	private $default;

	/**
	 * Whether the preferred-language cookie is honoured.
	 *
	 * @var bool
	 */
	private $use_cookie;

	/**
	 * Path of the site root (e.g. "/" or "/blog/").
	 *
	 * @var string
	 */
	private $root_path;

	/**
	 * Constructor.
	 *
	 * @param array<int,array<string,mixed>> $languages    Rows with `code`, `locale`, `target` (absolute home URL) and `is_root` (target is the site root itself).
	 * @param string                         $default_code Default language code.
	 * @param bool                           $use_cookie   Honour the preferred-language cookie.
	 * @param string                         $root_path    Site root path.
	 */
	public function __construct( array $languages, $default_code, $use_cookie, $root_path = '/' ) {
		$this->languages = array();
		foreach ( $languages as $row ) {
			$this->languages[] = array(
				'code'    => self::clean( $row['code'] ),
				'locale'  => self::clean( str_replace( '_', '-', (string) $row['locale'] ) ),
				'target'  => (string) $row['target'],
				'is_root' => ! empty( $row['is_root'] ),
			);
		}
		$this->default    = self::clean( $default_code );
		$this->use_cookie = (bool) $use_cookie;
		$this->root_path  = '/' . trim( (string) $root_path, '/' );
		if ( '/' !== $this->root_path ) {
			$this->root_path .= '/';
		}
	}

	/**
	 * Whether there is anything to negotiate.
	 *
	 * @return bool
	 */
	public function is_available() {
		return count( $this->languages ) > 1 && null !== $this->language( $this->default );
	}

	/**
	 * Cookie regex (PCRE, case-insensitive) selecting a language.
	 *
	 * @param string $code Language code.
	 * @return string
	 */
	public function cookie_pattern( $code ) {
		return '(?:^|;[[:space:]]*)' . self::COOKIE_NAME . '=' . self::clean( $code ) . '[[:space:]]*(?:;|$)';
	}

	/**
	 * Accept-Language regex (PCRE, case-insensitive) selecting a language.
	 *
	 * Matches when the first acceptable item, in header order, resolves to the
	 * language.
	 *
	 * @param string $code Language code.
	 * @return string
	 */
	public function accept_pattern( $code ) {
		$skip = '(?!' . $this->item( $this->any_token() ) . ')[^,]*,';

		return '^(?:' . $skip . ')*' . $this->item( $this->token( self::clean( $code ) ) );
	}

	/**
	 * Apache `.htaccess` snippet.
	 *
	 * @return string
	 */
	public function apache() {
		$out   = array();
		$out[] = '# BEGIN WakaLang edge negotiation (place above the WordPress block)';
		$out[] = '<IfModule mod_rewrite.c>';
		$out[] = 'RewriteEngine On';

		foreach ( $this->steps() as $step ) {
			$out[] = 'RewriteCond %{QUERY_STRING} ^$';
			$out[] = 'RewriteCond %{ENV:WAKALANG_EDGE_DONE} !=1';
			if ( 'cookie' === $step['kind'] ) {
				$out[] = 'RewriteCond %{HTTP_COOKIE} "' . $this->cookie_pattern( $step['code'] ) . '" [NC]';
			} elseif ( 'accept' === $step['kind'] ) {
				$out[] = 'RewriteCond %{HTTP:Accept-Language} "' . $this->accept_pattern( $step['code'] ) . '" [NC]';
			}
			if ( $step['is_root'] ) {
				$out[] = 'RewriteRule ^$ - [E=WAKALANG_EDGE_DONE:1]';
			} else {
				$out[] = 'RewriteRule ^$ ' . $step['target'] . ' [R=302,L,E=WAKALANG_EDGE_REDIRECT:1]';
			}
		}

		$out[] = '</IfModule>';
		$out[] = '<IfModule mod_headers.c>';
		$out[] = 'Header always merge Vary "Accept-Language, Cookie" env=WAKALANG_EDGE_REDIRECT';
		$out[] = 'Header always set Cache-Control "private, no-store" env=WAKALANG_EDGE_REDIRECT';
		$out[] = '</IfModule>';
		$out[] = '# END WakaLang edge negotiation';

		return implode( "\n", $out ) . "\n";
	}

	/**
	 * Nginx snippet (`http` level maps plus `server` level directives).
	 *
	 * @return string
	 */
	public function nginx() {
		$cookie = array();
		$accept = array();
		foreach ( $this->steps() as $step ) {
			$value = $step['is_root'] ? '-' : $step['target'];
			if ( 'cookie' === $step['kind'] ) {
				$cookie[] = '    "~*' . $this->cookie_pattern( $step['code'] ) . '" "' . $value . '";';
			} elseif ( 'accept' === $step['kind'] ) {
				$accept[] = '    "~*' . $this->accept_pattern( $step['code'] ) . '" "' . $value . '";';
			}
		}
		$fallback = $this->default_step();

		$out   = array();
		$out[] = '# BEGIN WakaLang edge negotiation';
		$out[] = '# In the http {} block:';
		$out[] = 'map $http_cookie $wakalang_cookie_target {';
		$out[] = '    default "";';
		$out   = array_merge( $out, $cookie );
		$out[] = '}';
		$out[] = 'map $http_accept_language $wakalang_accept_target {';
		$out[] = '    default "";';
		$out   = array_merge( $out, $accept );
		$out[] = '}';
		$out[] = '';
		$out[] = '# In the server {} block, before the location blocks:';
		$out[] = 'set $wakalang_target $wakalang_cookie_target;';
		$out[] = 'if ($wakalang_target = "") { set $wakalang_target $wakalang_accept_target; }';
		$out[] = 'if ($wakalang_target = "") { set $wakalang_target "' . ( $fallback['is_root'] ? '-' : $fallback['target'] ) . '"; }';
		$out[] = 'if ($request_uri != "' . $this->root_path . '") { set $wakalang_target "-"; }';
		$out[] = 'if ($wakalang_target != "-") {';
		$out[] = '    add_header Vary "Accept-Language, Cookie" always;';
		$out[] = '    add_header Cache-Control "private, no-store" always;';
		$out[] = '    return 302 $wakalang_target;';
		$out[] = '}';
		$out[] = '# END WakaLang edge negotiation';

		return implode( "\n", $out ) . "\n";
	}

	/**
	 * Cloudflare Redirect Rules as text (one block per rule, in order).
	 *
	 * Rules are mutually exclusive, so their order does not matter. Verify the
	 * `http.request.accepted_languages` field in the dashboard's expression
	 * preview before deploying.
	 *
	 * @return string
	 */
	public function cloudflare() {
		$root   = '(http.request.uri.path eq "' . $this->root_path . '" and http.request.uri.query eq "")';
		$cookie = $this->cloudflare_cookie_any();
		$accept = $this->cloudflare_accept_any();
		$blocks = array();
		$n      = 0;

		foreach ( $this->languages as $language ) {
			if ( $language['is_root'] ) {
				continue;
			}
			$parts = array();
			if ( $this->use_cookie ) {
				$parts[] = $this->cloudflare_cookie( $language['code'] );
			}
			$accept_i = '(not ' . $cookie . ' and (' . $this->cloudflare_accept_for( $language['code'] ) . '))';
			if ( ! $this->use_cookie ) {
				$accept_i = '(' . $this->cloudflare_accept_for( $language['code'] ) . ')';
			}
			$parts[] = $accept_i;

			$blocks[] = $this->cloudflare_block( ++$n, $language['code'], $root . ' and (' . implode( ' or ', $parts ) . ')', $language['target'] );
		}

		$fallback = $this->default_step();
		if ( ! $fallback['is_root'] ) {
			$none = 'not ' . $accept;
			if ( $this->use_cookie ) {
				$none = 'not ' . $cookie . ' and ' . $none;
			}
			$blocks[] = $this->cloudflare_block( ++$n, $this->default . ' (default)', $root . ' and ' . $none, $fallback['target'] );
		}

		return implode( "\n\n", $blocks ) . "\n";
	}

	/**
	 * Ordered decision steps shared by Apache and nginx.
	 *
	 * @return array<int,array{kind:string,code:string,target:string,is_root:bool}>
	 */
	private function steps() {
		$steps = array();
		if ( $this->use_cookie ) {
			foreach ( $this->languages as $language ) {
				$steps[] = array(
					'kind'    => 'cookie',
					'code'    => $language['code'],
					'target'  => $language['target'],
					'is_root' => $language['is_root'],
				);
			}
		}
		foreach ( $this->languages as $language ) {
			$steps[] = array(
				'kind'    => 'accept',
				'code'    => $language['code'],
				'target'  => $language['target'],
				'is_root' => $language['is_root'],
			);
		}

		$fallback = $this->default_step();
		if ( ! $fallback['is_root'] ) {
			$fallback['kind'] = 'default';
			$steps[]          = $fallback;
		}

		return $steps;
	}

	/**
	 * The default-language step.
	 *
	 * @return array{code:string,target:string,is_root:bool}
	 */
	private function default_step() {
		$language = $this->language( $this->default );

		return array(
			'code'    => $this->default,
			'target'  => null !== $language ? $language['target'] : '',
			'is_root' => null === $language || $language['is_root'],
		);
	}

	/**
	 * Language row by code.
	 *
	 * @param string $code Code.
	 * @return array<string,mixed>|null
	 */
	private function language( $code ) {
		foreach ( $this->languages as $language ) {
			if ( $language['code'] === $code ) {
				return $language;
			}
		}

		return null;
	}

	/**
	 * Strings that exactly identify a language, first language wins.
	 *
	 * @return array<string,string> tag => code
	 */
	private function exact_owners() {
		$owners = array();
		foreach ( $this->languages as $language ) {
			foreach ( array( $language['code'], $language['locale'] ) as $tag ) {
				if ( '' !== $tag && ! isset( $owners[ $tag ] ) ) {
					$owners[ $tag ] = $language['code'];
				}
			}
		}

		return $owners;
	}

	/**
	 * Primary subtags that identify a language, first language wins.
	 *
	 * @return array<string,string> primary => code
	 */
	private function primary_owners() {
		$owners = array();
		foreach ( $this->languages as $language ) {
			$locale_primary = explode( '-', $language['locale'] );
			foreach ( array( $language['code'], $locale_primary[0] ) as $tag ) {
				if ( '' !== $tag && ! isset( $owners[ $tag ] ) ) {
					$owners[ $tag ] = $language['code'];
				}
			}
		}

		return $owners;
	}

	/**
	 * Tags owned by a language.
	 *
	 * @param array<string,string> $owners Tag => language code.
	 * @param string               $code   Language code.
	 * @return string[]
	 */
	private function owned_by( array $owners, $code ) {
		$tags = array();
		foreach ( $owners as $tag => $owner ) {
			if ( $owner === $code ) {
				$tags[] = (string) $tag;
			}
		}

		return $tags;
	}

	/**
	 * Token regex for one language.
	 *
	 * @param string $code Language code.
	 * @return string
	 */
	private function token( $code ) {
		$alts  = array();
		$exact = $this->owned_by( $this->exact_owners(), $code );
		if ( $exact ) {
			$alts[] = '(?:' . implode( '|', $exact ) . ')' . self::BOUNDARY;
		}

		$primary = $this->owned_by( $this->primary_owners(), $code );
		if ( $primary ) {
			$alts[] = '(?!' . $this->exact_any() . ')(?:' . implode( '|', $primary ) . ')(?:-[^,;[:space:]]*)?' . self::BOUNDARY;
		}

		if ( $code === $this->default ) {
			$alts[] = '[*]' . self::BOUNDARY;
		}

		return '(?:' . implode( '|', $alts ) . ')';
	}

	/**
	 * Token regex matching any acceptable tag.
	 *
	 * @return string
	 */
	private function any_token() {
		$alts = array();
		foreach ( $this->languages as $language ) {
			$alts[] = $this->token( $language['code'] );
		}

		return '(?:' . implode( '|', $alts ) . ')';
	}

	/**
	 * Regex matching a tag that exactly names some language.
	 *
	 * @return string
	 */
	private function exact_any() {
		return '(?:' . implode( '|', array_keys( $this->exact_owners() ) ) . ')' . self::BOUNDARY;
	}

	/**
	 * One list item whose tag matches `$token` with a non-zero quality.
	 *
	 * @param string $token Token regex.
	 * @return string
	 */
	private function item( $token ) {
		return '[[:space:]]*' . $token
			. '(?:[[:space:]]*;[[:space:]]*q[[:space:]]*=[[:space:]]*(?!0(?:[.]0*)?[[:space:]]*(?:,|$))[^,]*)?'
			. '[[:space:]]*(?:,|$)';
	}

	/**
	 * Cloudflare expression: the preferred-language cookie selects `$code`.
	 *
	 * The cookie must start the header or follow `;` (with or without one
	 * space), like `cookie_pattern()`, so `x_wakalang_preferred_language=...`
	 * does not match. The Rules language has no regex on all plans, hence the
	 * explicit start/middle/end forms.
	 *
	 * @param string $code Language code.
	 * @return string
	 */
	private function cloudflare_cookie( $code ) {
		$needle = self::COOKIE_NAME . '=' . $code;
		$cookie = 'lower(http.cookie)';

		return '(' . $cookie . ' eq "' . $needle . '"'
			. ' or starts_with(' . $cookie . ', "' . $needle . ';")'
			. ' or ' . $cookie . ' contains ";' . $needle . ';"'
			. ' or ' . $cookie . ' contains "; ' . $needle . ';"'
			. ' or ends_with(' . $cookie . ', ";' . $needle . '")'
			. ' or ends_with(' . $cookie . ', "; ' . $needle . '"))';
	}

	/**
	 * Cloudflare expression: any enabled language is selected by the cookie.
	 *
	 * @return string
	 */
	private function cloudflare_cookie_any() {
		$parts = array();
		foreach ( $this->languages as $language ) {
			$parts[] = $this->cloudflare_cookie( $language['code'] );
		}

		return '(' . implode( ' or ', $parts ) . ')';
	}

	/**
	 * Cloudflare expression for "accepted_languages[$k] is acceptable".
	 *
	 * @param int $k Position.
	 * @return string
	 */
	private function cloudflare_acceptable( $k ) {
		$t     = $this->cloudflare_tag( $k );
		$exact = array_keys( $this->exact_owners() );
		$parts = array( $t . ' in ' . $this->cloudflare_set( array_merge( $exact, array_keys( $this->primary_owners() ), array( '*' ) ) ) );
		foreach ( array_keys( $this->primary_owners() ) as $primary ) {
			$parts[] = 'starts_with(' . $t . ', "' . $primary . '-")';
		}

		return '(' . implode( ' or ', $parts ) . ')';
	}

	/**
	 * Cloudflare expression for "accepted_languages[$k] resolves to $code".
	 *
	 * @param int    $k    Position.
	 * @param string $code Language code.
	 * @return string
	 */
	private function cloudflare_match( $k, $code ) {
		$t     = $this->cloudflare_tag( $k );
		$parts = array();

		$exact = $this->owned_by( $this->exact_owners(), $code );
		if ( $exact ) {
			$parts[] = $t . ' in ' . $this->cloudflare_set( $exact );
		}

		$primary = $this->owned_by( $this->primary_owners(), $code );
		if ( $primary ) {
			$prefixes = array( $t . ' in ' . $this->cloudflare_set( $primary ) );
			foreach ( $primary as $p ) {
				$prefixes[] = 'starts_with(' . $t . ', "' . $p . '-")';
			}
			$parts[] = '(not (' . $t . ' in ' . $this->cloudflare_set( array_keys( $this->exact_owners() ) ) . ') and (' . implode( ' or ', $prefixes ) . '))';
		}

		if ( $code === $this->default ) {
			$parts[] = $t . ' eq "*"';
		}

		return '(' . implode( ' or ', $parts ) . ')';
	}

	/**
	 * Cloudflare expression: the first acceptable tag resolves to `$code`.
	 *
	 * @param string $code Language code.
	 * @return string
	 */
	private function cloudflare_accept_for( $code ) {
		$clauses = array();
		for ( $k = 0; $k < self::CLOUDFLARE_DEPTH; $k++ ) {
			$clause = array();
			for ( $j = 0; $j < $k; $j++ ) {
				$clause[] = 'not ' . $this->cloudflare_acceptable( $j );
			}
			$clause[]  = $this->cloudflare_match( $k, $code );
			$clauses[] = '(' . implode( ' and ', $clause ) . ')';
		}

		return implode( ' or ', $clauses );
	}

	/**
	 * Cloudflare expression: some tag within the depth resolves to a language.
	 *
	 * @return string
	 */
	private function cloudflare_accept_any() {
		$parts = array();
		for ( $k = 0; $k < self::CLOUDFLARE_DEPTH; $k++ ) {
			$parts[] = $this->cloudflare_acceptable( $k );
		}

		return '(' . implode( ' or ', $parts ) . ')';
	}

	/**
	 * Lower-cased accepted-language tag at a position.
	 *
	 * @param int $k Position.
	 * @return string
	 */
	private function cloudflare_tag( $k ) {
		return 'lower(http.request.accepted_languages[' . (int) $k . '])';
	}

	/**
	 * Cloudflare string set literal.
	 *
	 * @param string[] $values Values.
	 * @return string
	 */
	private function cloudflare_set( array $values ) {
		return '{"' . implode( '" "', array_values( array_unique( $values ) ) ) . '"}';
	}

	/**
	 * One Cloudflare rule block.
	 *
	 * @param int    $n          Rule number.
	 * @param string $label      Label.
	 * @param string $expression Expression.
	 * @param string $target     Target URL.
	 * @return string
	 */
	private function cloudflare_block( $n, $label, $expression, $target ) {
		return 'Rule ' . $n . ': WakaLang root -> ' . $label . "\n"
			. 'When incoming requests match (Custom filter expression):' . "\n"
			. $expression . "\n"
			. 'Then: Static redirect, URL ' . $target . ', status 302, preserve query string off';
	}

	/**
	 * Keep only characters valid in language codes and locales.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private static function clean( $value ) {
		return (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) );
	}
}
