<?php
/**
 * Store and sanitiser for the Content Schema management UI (issue #717).
 *
 * @package WakaLang
 */

namespace WakaLang\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * The `wakalang_content_schema` option — the UI-declared slice of the content
 * schema that the Settings "Content schema" screen writes.
 *
 * The option carries the same raw shape the `wakalang_content_schema` filter
 * uses (`post_meta` / `block_attribute` maps of allowed actions), but it is a
 * sibling source, not a shortcut into the registry: every declaration flows
 * through the same allow-list validation, sensitive-key guarding and
 * most-restrictive conflict resolution as the filter and `wpml-config.xml`
 * sources (see docs/HOOKS.md). The option is deliberately **not autoloaded** —
 * only the admin screen, the Abilities/CLI write paths and the lazy schema
 * build ever read it.
 */
class UiSchemaOption {

	/**
	 * Option name.
	 *
	 * @var string
	 */
	const OPTION = 'wakalang_content_schema';

	/**
	 * Upper bound on meta rules stored per section, so a pathological UI/CLI
	 * payload can never bloat the option beyond usefulness.
	 *
	 * @var int
	 */
	const MAX_RULES_PER_SECTION = 300;

	/**
	 * Read the stored UI declarations, sanitised to the canonical shape.
	 *
	 * No request-surviving memo: the registry memoises its own build, and the
	 * admin/Abilities surfaces read per-request.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function read() {
		if ( ! function_exists( 'get_option' ) ) {
			return array();
		}

		$raw = get_option( self::OPTION, array() );

		return is_array( $raw ) ? self::sanitize( $raw ) : array();
	}

	/**
	 * Sanitise a raw declaration map to the canonical stored shape.
	 *
	 * Only the two supported sections survive; every key/action pair must pass
	 * {@see SchemaValidator}, an invalid pair is dropped, and a secret/auth meta
	 * key can never hold anything but `ignore` (defence in depth — the registry
	 * forces it again at resolve time).
	 *
	 * @param array<string,mixed> $raw Raw declarations.
	 * @return array<string,array<string,mixed>>
	 */
	public static function sanitize( array $raw ) {
		$clean = array();

		$meta = array();
		if ( isset( $raw[ FieldRule::KIND_META ] ) && is_array( $raw[ FieldRule::KIND_META ] ) ) {
			foreach ( $raw[ FieldRule::KIND_META ] as $key => $value ) {
				if ( count( $meta ) >= self::MAX_RULES_PER_SECTION ) {
					break;
				}

				$allowed = self::sanitize_entry( $value );
				if ( null === $allowed ) {
					continue;
				}

				$key = self::sanitize_meta_key( $key );
				if ( '' === $key ) {
					continue;
				}

				// Secret/auth keys are locked to ignore from the UI too.
				if ( SchemaValidator::is_sensitive_meta_key( $key ) ) {
					$allowed = FieldRule::ACTION_IGNORE;
				}

				$meta[ $key ] = $allowed;
			}
		}
		if ( ! empty( $meta ) ) {
			$clean[ FieldRule::KIND_META ] = $meta;
		}

		$blocks = array();
		if ( isset( $raw[ FieldRule::KIND_BLOCK ] ) && is_array( $raw[ FieldRule::KIND_BLOCK ] ) ) {
			foreach ( $raw[ FieldRule::KIND_BLOCK ] as $block => $attributes ) {
				if ( count( $blocks ) >= self::MAX_RULES_PER_SECTION ) {
					break;
				}

				$block = self::sanitize_identifier( $block );
				if ( '' === $block || ! is_array( $attributes ) ) {
					continue;
				}

				foreach ( $attributes as $attribute => $value ) {
					if ( isset( $blocks[ $block ][ $attribute ] ) ) {
						continue;
					}

					$allowed = self::sanitize_entry( $value );
					if ( null === $allowed ) {
						continue;
					}

					$attribute = self::sanitize_identifier( $attribute );
					if ( '' === $attribute ) {
						continue;
					}

					$blocks[ $block ][ $attribute ] = $allowed;
				}
			}
		}
		if ( ! empty( $blocks ) ) {
			$clean[ FieldRule::KIND_BLOCK ] = $blocks;
		}

		return $clean;
	}

	/**
	 * Sanitise and persist the UI declarations (non-autoload).
	 *
	 * @param array<string,mixed> $raw Raw declarations.
	 * @return array<string,array<string,mixed>> The stored, sanitised value.
	 */
	public static function update( array $raw ) {
		$clean = self::sanitize( $raw );

		if ( function_exists( 'update_option' ) ) {
			update_option( self::OPTION, $clean, false );
		}

		return $clean;
	}

	/**
	 * The declared action of one raw entry (a bare action string or an
	 * `array( 'action' => … )` pair), or null when not allow-listed.
	 *
	 * @param mixed $entry Raw declaration.
	 * @return string|null
	 */
	private static function sanitize_entry( $entry ) {
		$action = is_array( $entry ) && isset( $entry['action'] ) ? $entry['action'] : $entry;

		return SchemaValidator::is_allowed_action( $action ) ? (string) $action : null;
	}

	/**
	 * Sanitise a post-meta key.
	 *
	 * Meta keys are identifiers, not free text: lowercase them like
	 * `sanitize_key` would accept (`a-zA-Z0-9_-`, dots tolerated for
	 * third-party keys such as classic SEO plugins) and cap the length.
	 *
	 * @param mixed $key Raw key.
	 * @return string
	 */
	private static function sanitize_meta_key( $key ) {
		$key = preg_replace( '/[^a-zA-Z0-9_.\-]/', '', (string) $key );
		$key = trim( (string) $key );

		return '' !== $key ? substr( $key, 0, 190 ) : '';
	}

	/**
	 * Sanitise a block name / attribute identifier (a bounded text field; block
	 * names carry a `/` and attributes are frequently camelCase).
	 *
	 * @param mixed $id Raw identifier.
	 * @return string
	 */
	private static function sanitize_identifier( $id ) {
		$id = trim( sanitize_text_field( (string) $id ) );
		if ( '' === $id ) {
			return '';
		}

		return mb_substr( $id, 0, 190, 'UTF-8' );
	}

	/**
	 * The Abilities/REST JSON Schema for the `content_schema` settings key.
	 *
	 * @return array<string,mixed>
	 */
	public static function json_schema() {
		$actions = array(
			'type' => 'string',
			'enum' => SchemaValidator::ALLOWED_ACTIONS,
		);

		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				FieldRule::KIND_META  => array(
					'type'                 => 'object',
					'additionalProperties' => $actions,
				),
				FieldRule::KIND_BLOCK => array(
					'type'                 => 'object',
					'additionalProperties' => array(
						'type'                 => 'object',
						'additionalProperties' => $actions,
					),
				),
			),
		);
	}
}
