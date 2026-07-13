<?php
/**
 * Allow-list validation and safety rules for the content schema.
 *
 * @package WakaLang
 */

namespace WakaLang\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Transport-neutral gatekeeper shared by the registry and any surface that wants
 * to reason about schema declarations. Everything is allow-list based: only the
 * canonical actions and value types are honoured, and a best-effort deny-list of
 * secret/auth meta keys can never be marked copyable — the schema is a
 * convenience contract, not a place to trust untrusted input.
 */
class SchemaValidator {

	/**
	 * The only actions a rule may carry.
	 *
	 * @var string[]
	 */
	const ALLOWED_ACTIONS = array(
		FieldRule::ACTION_COPY,
		FieldRule::ACTION_TRANSLATE,
		FieldRule::ACTION_IGNORE,
	);

	/**
	 * The only top-level sections a raw schema may declare.
	 *
	 * @var string[]
	 */
	const ALLOWED_KINDS = array(
		FieldRule::KIND_META,
		FieldRule::KIND_BLOCK,
	);

	/**
	 * The optional value-type hints a rule may carry.
	 *
	 * @var string[]
	 */
	const ALLOWED_VALUE_TYPES = array(
		'string',
		'integer',
		'number',
		'boolean',
		'url',
		'reference',
	);

	/**
	 * Substrings that mark a meta key as secret/auth data (matched case-insensitively).
	 *
	 * @var string[]
	 */
	const SENSITIVE_SUBSTRINGS = array(
		'password',
		'passwd',
		'secret',
		'token',
		'api_key',
		'apikey',
		'private_key',
		'access_key',
		'auth_key',
		'credential',
		'_nonce',
		'session',
		'_salt',
	);

	/**
	 * Exact meta keys that are always sensitive (WordPress internal locks).
	 *
	 * @var string[]
	 */
	const SENSITIVE_EXACT = array(
		'_edit_lock',
		'_edit_last',
	);

	/**
	 * Whether an action is one of the canonical three.
	 *
	 * @param mixed $action Candidate action.
	 * @return bool
	 */
	public static function is_allowed_action( $action ) {
		return is_string( $action ) && in_array( $action, self::ALLOWED_ACTIONS, true );
	}

	/**
	 * Whether a top-level section name is supported.
	 *
	 * @param mixed $kind Candidate section name.
	 * @return bool
	 */
	public static function is_allowed_kind( $kind ) {
		return is_string( $kind ) && in_array( $kind, self::ALLOWED_KINDS, true );
	}

	/**
	 * Whether a value-type hint is allowed. Null (unspecified) is allowed.
	 *
	 * @param mixed $type Candidate value type.
	 * @return bool
	 */
	public static function is_allowed_value_type( $type ) {
		if ( null === $type ) {
			return true;
		}

		return is_string( $type ) && in_array( $type, self::ALLOWED_VALUE_TYPES, true );
	}

	/**
	 * Whether a meta key looks like secret/auth data that must never be copied.
	 *
	 * @param string $key Meta key.
	 * @return bool
	 */
	public static function is_sensitive_meta_key( $key ) {
		$key = (string) $key;
		if ( in_array( $key, self::SENSITIVE_EXACT, true ) ) {
			return true;
		}

		$lower = strtolower( $key );
		foreach ( self::SENSITIVE_SUBSTRINGS as $needle ) {
			if ( false !== strpos( $lower, $needle ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * How restrictive an action is (lower = safer). Unknown actions rank safest.
	 *
	 * @param string $action Action.
	 * @return int
	 */
	public static function restrictiveness( $action ) {
		switch ( $action ) {
			case FieldRule::ACTION_COPY:
				return 2;
			case FieldRule::ACTION_TRANSLATE:
				return 1;
			default:
				return 0;
		}
	}

	/**
	 * The most restrictive (safest) action among the given actions. Order-independent.
	 *
	 * @param string[] $actions Candidate actions.
	 * @return string
	 */
	public static function most_restrictive( array $actions ) {
		$winner = FieldRule::ACTION_COPY;
		foreach ( $actions as $action ) {
			if ( self::restrictiveness( $action ) < self::restrictiveness( $winner ) ) {
				$winner = $action;
			}
		}

		return $winner;
	}
}
