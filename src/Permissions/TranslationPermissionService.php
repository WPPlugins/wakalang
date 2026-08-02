<?php
/**
 * Language allow-list enforcement for the minimal translation permission model.
 *
 * @package WakaLang
 */

namespace WakaLang\Permissions;

use WakaLang\Language\LanguageRepository;
use WakaLang\Language\LanguageValidator;
use WakaLang\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Narrows core post capabilities to a per-user assigned-language allow-list.
 *
 * Only users who hold the {@see CAP_MARKER} capability are restricted — never a
 * role by name — so a third-party role-management plugin that grants the marker
 * to its own role is honoured identically to the bundled Contributor/Editor
 * roles ({@see TranslationRoles}). A restricted user with no allow-list assigned
 * yet can access nothing (fail-closed), and a user who does not hold the marker
 * (e.g. an Administrator) is never affected, so this can never lock an
 * administrator out.
 *
 * Enforcement is a single `map_meta_cap` filter over the meta capabilities that
 * resolve access to one specific post ({@see GUARDED_META_CAPS}). Because every
 * WakaLang and WordPress core surface — the post editor, core's REST posts
 * controller, the Abilities `require_capability_for()` helper, and (once a CLI
 * command explicitly checks `edit_post`) WP-CLI — ultimately calls
 * `current_user_can()`/`user_can()` for one of these meta capabilities, this one
 * filter is the shared "permission service" the surfaces have in common; none of
 * them need their own copy of the allow-list logic.
 */
class TranslationPermissionService {

	/**
	 * Marker capability: presence (regardless of which role carries it) means
	 * this user's post access is scoped to their assigned-language allow-list.
	 */
	const CAP_MARKER = 'wakalang_translate';

	/**
	 * User meta key storing the assigned-language allow-list (array of codes).
	 */
	const META_ALLOWED_LANGUAGES = 'wakalang_allowed_languages';

	/**
	 * Meta capabilities that resolve access to a single post and are therefore
	 * narrowed by the allow-list. Shared by `edit_post`/`edit_page` (editor +
	 * REST + Abilities), `publish_post`/`publish_page` (the Publish button /
	 * REST status transitions), `delete_post`/`delete_page`, and `read_post`/
	 * `read_page` (private-post visibility — the "no leaked private URLs"
	 * requirement).
	 *
	 * Keyed (not a plain list) so {@see filter_map_meta_cap()} — registered
	 * unconditionally and therefore invoked for every `map_meta_cap` check
	 * site-wide, not only post-related ones — can reject with an O(1) `isset()`
	 * instead of scanning the list on every call.
	 *
	 * @var array<string,true>
	 */
	const GUARDED_META_CAPS = array(
		'edit_post'    => true,
		'edit_page'    => true,
		'publish_post' => true,
		'publish_page' => true,
		'delete_post'  => true,
		'delete_page'  => true,
		'read_post'    => true,
		'read_page'    => true,
	);

	/**
	 * Translation links repository (resolves an object's language).
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Language registry (validates allow-list codes).
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Per-request memo of {@see is_restricted_user()}, keyed by user id. A
	 * single request can re-check the same user many times (`map_meta_cap`
	 * fires per capability per object), and `user_can()` is not free — it
	 * recurses back through capability resolution.
	 *
	 * @var array<int,bool>
	 */
	private $restricted_cache = array();

	/**
	 * Per-request memo of {@see allowed_language_codes()}, keyed by user id.
	 * A stored allow-list cannot change mid-request other than through
	 * {@see set_allowed_languages()}, which keeps this in sync.
	 *
	 * @var array<int,string[]>
	 */
	private $allowed_codes_cache = array();

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository $translations Translation links repository.
	 * @param LanguageRepository    $languages    Language registry.
	 */
	public function __construct( TranslationRepository $translations, LanguageRepository $languages ) {
		$this->translations = $translations;
		$this->languages    = $languages;
	}

	/**
	 * Hook the `map_meta_cap` enforcement filter.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'map_meta_cap', array( $this, 'filter_map_meta_cap' ), 10, 4 );
	}

	/**
	 * Whether the user's post access is scoped to their language allow-list.
	 *
	 * @param int $user_id User id.
	 * @return bool
	 */
	public function is_restricted_user( $user_id ) {
		$user_id = (int) $user_id;

		if ( ! array_key_exists( $user_id, $this->restricted_cache ) ) {
			$this->restricted_cache[ $user_id ] = (bool) user_can( $user_id, self::CAP_MARKER );
		}

		return $this->restricted_cache[ $user_id ];
	}

	/**
	 * The user's assigned-language allow-list (validated against the configured
	 * language registry; unknown/removed codes are dropped defensively).
	 *
	 * @param int $user_id User id.
	 * @return string[]
	 */
	public function allowed_language_codes( $user_id ) {
		$user_id = (int) $user_id;

		if ( ! array_key_exists( $user_id, $this->allowed_codes_cache ) ) {
			$stored                                = get_user_meta( $user_id, self::META_ALLOWED_LANGUAGES, true );
			$this->allowed_codes_cache[ $user_id ] = $this->sanitize_codes( is_array( $stored ) ? $stored : array() );
		}

		return $this->allowed_codes_cache[ $user_id ];
	}

	/**
	 * Persist a user's assigned-language allow-list.
	 *
	 * @param int      $user_id User id.
	 * @param string[] $codes   Language codes.
	 * @return bool Whether the assignment was persisted.
	 */
	public function set_allowed_languages( $user_id, array $codes ) {
		$user_id   = (int) $user_id;
		$sanitized = $this->sanitize_codes( $codes );

		$updated = update_user_meta( $user_id, self::META_ALLOWED_LANGUAGES, $sanitized );
		if ( false === $updated ) {
			return false;
		}

		$this->allowed_codes_cache[ $user_id ] = $sanitized;

		return true;
	}

	/**
	 * Whether the user may access content in the given language.
	 *
	 * Always true for an unrestricted user. A restricted user with no allow-list
	 * assigned yet can access nothing.
	 *
	 * @param int    $user_id       User id.
	 * @param string $language_code Language code.
	 * @return bool
	 */
	public function can_access_language( $user_id, $language_code ) {
		if ( ! $this->is_restricted_user( $user_id ) ) {
			return true;
		}

		return in_array( (string) $language_code, $this->allowed_language_codes( $user_id ), true );
	}

	/**
	 * The language of a translation-tracked object, or null when untagged.
	 *
	 * @param string $object_type Object type (e.g. `post`).
	 * @param int    $object_id   Object id.
	 * @return string|null
	 */
	public function object_language_code( $object_type, $object_id ) {
		$link = $this->translations->find_for_object( $object_type, (int) $object_id );

		return $link ? $link->language_code() : null;
	}

	/**
	 * Whether the user may access a specific translation-tracked object.
	 *
	 * An untagged object (no translation link yet) is denied to a restricted
	 * user — its language cannot be verified, so access fails closed rather than
	 * defaulting to allowed.
	 *
	 * @param int    $user_id     User id.
	 * @param string $object_type Object type (e.g. `post`).
	 * @param int    $object_id   Object id.
	 * @return bool
	 */
	public function can_access_object( $user_id, $object_type, $object_id ) {
		if ( ! $this->is_restricted_user( $user_id ) ) {
			return true;
		}

		$language_code = $this->object_language_code( $object_type, $object_id );

		return null !== $language_code && $this->can_access_language( $user_id, $language_code );
	}

	/**
	 * `map_meta_cap` filter: narrow a guarded meta capability to the acting
	 * user's assigned-language allow-list.
	 *
	 * @param string[]         $caps    Capabilities core has already resolved.
	 * @param string           $cap     The meta capability being checked.
	 * @param int              $user_id Acting user id.
	 * @param array<int,mixed> $args Meta-cap args; `$args[0]` is the post id for every
	 *                          capability in {@see GUARDED_META_CAPS}.
	 * @return string[]
	 */
	public function filter_map_meta_cap( array $caps, $cap, $user_id, array $args ) {
		if ( ! isset( self::GUARDED_META_CAPS[ $cap ] ) || in_array( 'do_not_allow', $caps, true ) ) {
			return $caps;
		}

		$post_id = isset( $args[0] ) ? (int) $args[0] : 0;
		if ( $post_id <= 0 || ! $this->is_restricted_user( $user_id ) ) {
			return $caps;
		}

		return $this->can_access_object( $user_id, 'post', $post_id ) ? $caps : array( 'do_not_allow' );
	}

	/**
	 * Sanitize and validate a raw language-code list: {@see LanguageValidator::sanitize_code()},
	 * drop anything not in the configured language registry, dedupe.
	 *
	 * @param array<int,mixed> $codes Raw codes.
	 * @return string[]
	 */
	private function sanitize_codes( array $codes ) {
		$sanitized = array();

		foreach ( $codes as $code ) {
			$code = LanguageValidator::sanitize_code( $code );
			if ( '' !== $code && $this->languages->is_valid_code( $code ) && ! in_array( $code, $sanitized, true ) ) {
				$sanitized[] = $code;
			}
		}

		return $sanitized;
	}
}
