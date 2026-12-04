<?php
/**
 * Language registry repository.
 *
 * @package WakaLang
 */

namespace WakaLang\Language;

use WakaLang\Frontend\LocaleSwitcher;
use WakaLang\Infrastructure\Options;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the configured language registry (option-backed).
 */
class LanguageRepository {

	/**
	 * Object-cache group for the language registry.
	 *
	 * Aliased from {@see Options}, which owns the canonical cache identity (next
	 * to the option it mirrors) and the write-side purge.
	 */
	const CACHE_GROUP = Options::LANGUAGES_CACHE_GROUP;

	/**
	 * Object-cache key for the (single) registry entry.
	 */
	const CACHE_KEY = Options::LANGUAGES_CACHE_KEY;

	/**
	 * Options gateway.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * In-request cache of hydrated Language objects.
	 *
	 * @var Language[]|null
	 */
	private $cache = null;

	/**
	 * Constructor.
	 *
	 * @param Options $options Options gateway.
	 */
	public function __construct( Options $options ) {
		$this->options = $options;
	}

	/**
	 * All configured languages.
	 *
	 * @return Language[]
	 */
	public function all() {
		if ( null !== $this->cache ) {
			return $this->cache;
		}

		// Two cache tiers: a request-local hydrated list (above) over a persistent
		// object cache of the raw rows. The rows are cached (not the hydrated
		// objects) so the entry stays a plain array — cheap to serialise for an
		// external backend and trivially shared across requests/instances.
		$rows = wp_cache_get( self::CACHE_KEY, self::CACHE_GROUP );
		if ( ! is_array( $rows ) ) {
			$rows = $this->options->get_languages();
			wp_cache_set( self::CACHE_KEY, $rows, self::CACHE_GROUP );
		}

		$this->cache = array();
		foreach ( $rows as $row ) {
			if ( is_array( $row ) && ! empty( $row['code'] ) ) {
				$this->cache[] = Language::from_array( $row );
			}
		}

		return $this->cache;
	}

	/**
	 * Enabled languages only.
	 *
	 * @return Language[]
	 */
	public function enabled() {
		return array_values(
			array_filter(
				$this->all(),
				static function ( Language $language ) {
					return $language->is_enabled();
				}
			)
		);
	}

	/**
	 * Find a language by code.
	 *
	 * @param string $code Language code.
	 * @return Language|null
	 */
	public function get( $code ) {
		foreach ( $this->all() as $language ) {
			if ( $language->code() === $code ) {
				return $language;
			}
		}

		return null;
	}

	/**
	 * Find an enabled language by URL prefix.
	 *
	 * @param string $prefix URL prefix segment.
	 * @return Language|null
	 */
	public function get_by_prefix( $prefix ) {
		if ( '' === (string) $prefix ) {
			return null;
		}

		foreach ( $this->enabled() as $language ) {
			if ( in_array( (string) $prefix, LanguagePrefix::routable( $language->url_prefix(), $language->code() ), true ) ) {
				return $language;
			}
		}

		return null;
	}

	/**
	 * The default language (explicit flag, else first enabled).
	 *
	 * @return Language|null
	 */
	public function get_default() {
		$enabled = $this->enabled();

		foreach ( $enabled as $language ) {
			if ( $language->is_default() ) {
				return $language;
			}
		}

		return $enabled ? $enabled[0] : null;
	}

	/**
	 * The default language code, or '' when none configured.
	 *
	 * @return string
	 */
	public function default_code() {
		$default = $this->get_default();

		return $default ? $default->code() : '';
	}

	/**
	 * The WakaLang language matching the WordPress site locale.
	 *
	 * Falls back to the configured WakaLang default when the site locale is not
	 * represented in the enabled language registry.
	 *
	 * @return string
	 */
	public function main_code() {
		$default = $this->default_code();
		$needle  = $this->normalize_locale( $this->site_locale() );

		if ( '' === $needle ) {
			return $default;
		}

		foreach ( $this->enabled() as $language ) {
			if ( $this->normalize_locale( $language->locale() ) === $needle ) {
				return $language->code();
			}
		}

		$primary = $this->primary_subtag( $needle );
		foreach ( $this->enabled() as $language ) {
			$code            = $this->primary_subtag( $language->code() );
			$language_locale = $this->primary_subtag( $this->normalize_locale( $language->locale() ) );

			if ( $primary === $code || $primary === $language_locale ) {
				return $language->code();
			}
		}

		return $default;
	}

	/**
	 * The WordPress site locale, unaffected by the URL-language locale switch.
	 *
	 * @return string
	 */
	private function site_locale() {
		if ( ! function_exists( 'get_locale' ) ) {
			return '';
		}

		$previous                         = LocaleSwitcher::$site_locale_read;
		LocaleSwitcher::$site_locale_read = true;

		try {
			return (string) get_locale();
		} finally {
			LocaleSwitcher::$site_locale_read = $previous;
		}
	}

	/**
	 * Enabled language codes, filterable for add-ons.
	 *
	 * @return string[]
	 */
	public function codes() {
		$codes = array_map(
			static function ( Language $language ) {
				return $language->code();
			},
			$this->enabled()
		);

		/**
		 * Filter the list of supported (enabled) language codes.
		 *
		 * @since 0.1.0
		 *
		 * @param string[] $codes Enabled language codes.
		 */
		return (array) apply_filters( 'wakalang_supported_languages', $codes );
	}

	/**
	 * Enabled, non-empty URL prefixes.
	 *
	 * @return string[]
	 */
	public function enabled_prefixes() {
		$prefixes = array();

		foreach ( $this->enabled() as $language ) {
			foreach ( LanguagePrefix::routable( $language->url_prefix(), $language->code() ) as $prefix ) {
				$prefixes[ $prefix ] = $prefix;
			}
		}

		return array_values( $prefixes );
	}

	/**
	 * Whether a code matches a configured language.
	 *
	 * @param string $code Language code.
	 * @return bool
	 */
	public function is_valid_code( $code ) {
		return null !== $this->get( $code );
	}

	/**
	 * Whether any configured language uses the given URL prefix.
	 *
	 * Unlike {@see get_by_prefix()}, this scans all languages (enabled or not),
	 * which is the correct scope for write-time uniqueness checks.
	 *
	 * @param string $prefix URL prefix segment.
	 * @return bool
	 */
	public function has_prefix( $prefix ) {
		foreach ( $this->all() as $language ) {
			if ( $language->url_prefix() === (string) $prefix ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The registry as raw rows.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function rows() {
		return array_map(
			static function ( Language $language ) {
				return $language->to_array();
			},
			$this->all()
		);
	}

	/**
	 * Append a language row, enforcing registry invariants, and persist.
	 *
	 * Invariants: a site has exactly one default, the default is always enabled,
	 * and the first language added becomes the default. A row with no explicit
	 * `text_direction` (or an empty one) is stored with a default derived from
	 * {@see TextDirection::default_for_code()} (Issue #707) — a REST/CLI/ability
	 * caller that omits the field gets correct RTL behaviour for a known
	 * language without passing it. The Admin "Add language" form always submits
	 * an explicit direction preference or an empty value for the default,
	 * so this branch is never exercised through that path — but 'auto' resolves
	 * identically at render time via {@see TextDirection::resolve()}'s own
	 * heuristic fallback, so the stored outcome is the same either way.
	 *
	 * @param array<string,mixed> $row Raw language row.
	 * @return array<string,mixed> The stored row (with invariants applied).
	 */
	public function add( array $row ) {
		if ( empty( $row['text_direction'] ) ) {
			$row['text_direction'] = TextDirection::default_for_code( isset( $row['code'] ) ? $row['code'] : '' );
		}

		$rows = $this->rows();

		if ( ! empty( $row['is_default'] ) || empty( $rows ) ) {
			foreach ( $rows as $index => $existing ) {
				$rows[ $index ]['is_default'] = false;
			}

			$row['is_default'] = true;
			$row['enabled']    = true;
		}

		$rows[] = $row;

		$this->replace_all( $rows );

		return $row;
	}

	/**
	 * Create a language after enforcing registry uniqueness, then persist.
	 *
	 * The shared write entry point for every surface (REST, the `wakalang/add-language`
	 * ability, the `wp wakalang language add` command): it rejects a duplicate code or
	 * URL prefix with a `WP_Error` (carrying an HTTP 409 for REST callers; other callers
	 * ignore the status) and otherwise delegates to {@see add()} for the one-default /
	 * enabled-default / first-is-default invariants. Callers pass an already-sanitised
	 * `code` and `url_prefix`.
	 *
	 * @param array<string,mixed> $row Sanitised language row (needs code, url_prefix).
	 * @return array<string,mixed>|WP_Error The stored row, or an error on conflict.
	 */
	public function create( array $row ) {
		$code   = isset( $row['code'] ) ? (string) $row['code'] : '';
		$prefix = isset( $row['url_prefix'] ) ? (string) $row['url_prefix'] : '';

		if ( null !== $this->get( $code ) ) {
			return new WP_Error(
				'wakalang_language_exists',
				__( 'A language with this code already exists.', 'wakalang' ),
				array( 'status' => 409 )
			);
		}

		if ( $this->has_prefix( $prefix ) ) {
			return new WP_Error(
				'wakalang_prefix_exists',
				__( 'A language with this URL prefix already exists.', 'wakalang' ),
				array( 'status' => 409 )
			);
		}

		return $this->add( $row );
	}

	/**
	 * Make the given code the registry default, if it isn't already.
	 *
	 * Starts from the live rows and only flips the `is_default` flag (forcing
	 * the target enabled too), leaving every other field on every row
	 * untouched — the single home for the "exactly one default, default
	 * always enabled" invariant on an existing registry, shared by every
	 * write surface (the Languages admin screen, the Safe Start wizard, …)
	 * instead of each reimplementing the same rows-loop.
	 *
	 * @param string $code Target default language code.
	 * @return bool Whether the default actually changed.
	 */
	public function set_default( $code ) {
		if ( (string) $code === $this->default_code() ) {
			return false;
		}

		$rows       = $this->rows();
		$has_target = false;

		foreach ( $rows as $index => $row ) {
			$is_target                    = isset( $row['code'] ) && $row['code'] === $code;
			$rows[ $index ]['is_default'] = $is_target;
			if ( $is_target ) {
				$rows[ $index ]['enabled'] = true;
				$has_target                = true;
			}
		}

		if ( ! $has_target ) {
			return false;
		}

		$this->replace_all( $rows );

		return true;
	}

	/**
	 * Update the editable fields of an existing language and persist.
	 *
	 * Only `name`, `native_name`, `locale`, and `text_direction` are writable
	 * through this path — `code` and `url_prefix` are deliberately immutable
	 * here (PRODUCT_SPEC §9.2: changing either has site-wide URL/link
	 * consequences the Languages screen doesn't offer; remove-and-re-add
	 * remains the only way), and `enabled`/`is_default` have their own
	 * dedicated write paths ({@see set_enabled()}, {@see set_default()}) with
	 * their own invariants. Any other key in `$fields` (including those four)
	 * is silently ignored.
	 *
	 * @param string               $code   Existing language code.
	 * @param array<string,string> $fields Any of 'name', 'native_name', 'locale', 'text_direction'.
	 * @return bool Whether the language was found and updated.
	 */
	public function update( $code, array $fields ) {
		$rows  = $this->rows();
		$index = $this->find_index( $rows, $code );

		if ( null === $index ) {
			return false;
		}

		foreach ( array( 'name', 'native_name', 'locale', 'text_direction' ) as $key ) {
			if ( array_key_exists( $key, $fields ) ) {
				$rows[ $index ][ $key ] = $fields[ $key ];
			}
		}

		$this->replace_all( $rows );

		return true;
	}

	/**
	 * Enable or disable an existing language and persist.
	 *
	 * Refuses to disable the current default, since a default language is
	 * always enabled by construction ({@see add()}, {@see set_default()}) —
	 * this is the only Free write path that could otherwise break that
	 * invariant, so the guard lives here rather than in each caller.
	 *
	 * @param string $code    Existing language code.
	 * @param bool   $enabled Target enabled state.
	 * @return bool|WP_Error True when updated, false when the code is unknown,
	 *                       or a WP_Error when disabling the default is refused.
	 */
	public function set_enabled( $code, $enabled ) {
		$enabled = (bool) $enabled;

		if ( ! $enabled ) {
			$language = $this->get( $code );
			if ( $language && $language->is_default() ) {
				return new WP_Error(
					'wakalang_cannot_disable_default',
					__( 'The default language cannot be disabled.', 'wakalang' ),
					array( 'status' => 400 )
				);
			}
		}

		$rows  = $this->rows();
		$index = $this->find_index( $rows, $code );

		if ( null === $index ) {
			return false;
		}

		$rows[ $index ]['enabled'] = $enabled;

		$this->replace_all( $rows );

		return true;
	}

	/**
	 * Move a language one position earlier in display order.
	 *
	 * @param string $code Language code.
	 * @return bool Whether the language moved (false when unknown or already first).
	 */
	public function move_up( $code ) {
		return $this->move( $code, -1 );
	}

	/**
	 * Move a language one position later in display order.
	 *
	 * @param string $code Language code.
	 * @return bool Whether the language moved (false when unknown or already last).
	 */
	public function move_down( $code ) {
		return $this->move( $code, 1 );
	}

	/**
	 * Swap a row with its neighbour, enforcing display-order semantics.
	 *
	 * Display order is the registry's array order — the single ordering axis
	 * every listing surface shares (LanguageSwitcher, LanguagesController,
	 * LanguageCommand all consume {@see all()}/{@see enabled()} as-is), so
	 * reordering the raw rows is the entire feature; no separate "sort order"
	 * field exists.
	 *
	 * @param string $code  Language code.
	 * @param int    $delta -1 to move earlier, 1 to move later.
	 * @return bool Whether the swap happened.
	 */
	private function move( $code, $delta ) {
		$rows  = $this->rows();
		$index = $this->find_index( $rows, $code );

		if ( null === $index ) {
			return false;
		}

		$target = $index + $delta;
		if ( $target < 0 || $target >= count( $rows ) ) {
			return false;
		}

		$swap            = $rows[ $index ];
		$rows[ $index ]  = $rows[ $target ];
		$rows[ $target ] = $swap;

		$this->replace_all( $rows );

		return true;
	}

	/**
	 * The array index of the row for a given code, among raw registry rows.
	 *
	 * Shared by {@see update()}, {@see set_enabled()} and {@see move()} — every
	 * write path that mutates a single existing row rather than appending
	 * ({@see add()}) or sweeping every row ({@see set_default()}).
	 *
	 * @param array<int,array<string,mixed>> $rows Raw registry rows.
	 * @param string                         $code Language code.
	 * @return int|null
	 */
	private function find_index( array $rows, $code ) {
		foreach ( $rows as $index => $row ) {
			if ( isset( $row['code'] ) && $row['code'] === $code ) {
				return $index;
			}
		}

		return null;
	}

	/**
	 * Replace the entire registry.
	 *
	 * @param array<int,array<string,mixed>> $languages Raw language rows.
	 * @return void
	 */
	public function replace_all( array $languages ) {
		// update_languages() purges the persistent object cache; clear the
		// request-local hydrated list here so a re-read sees the new registry.
		$this->options->update_languages( $languages );
		$this->cache = null;
	}

	/**
	 * Normalize a locale or language tag for comparison.
	 *
	 * @param string $locale Locale.
	 * @return string
	 */
	private function normalize_locale( $locale ) {
		return strtolower( str_replace( '_', '-', (string) $locale ) );
	}

	/**
	 * Primary subtag for a locale or language tag.
	 *
	 * @param string $locale Locale.
	 * @return string
	 */
	private function primary_subtag( $locale ) {
		$parts = explode( '-', (string) $locale );

		return $parts[0];
	}
}
