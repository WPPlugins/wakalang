<?php
/**
 * Gathers, validates and conflict-resolves content-schema declarations into one
 * immutable {@see ContentSchema}.
 *
 * @package WakaLang
 */

namespace WakaLang\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Assembles the live content schema from four sources — the built-in scaffold
 * defaults, the `wakalang_content_schema` filter (first-party extension contract),
 * any discovered `wpml-config.xml`, and the Settings UI's `wakalang_content_schema`
 * option (issue #717) — then validates every declaration against
 * {@see SchemaValidator}, resolves cross-source conflicts deterministically to the
 * most restrictive action, and forces secret/auth meta to `ignore`. Building is
 * lazy and memoized so the filter is read only when the schema is first needed.
 */
class ContentSchemaRegistry implements ContentSchemaProvider {

	/**
	 * The wpml-config adapter.
	 *
	 * @var WpmlConfigReader
	 */
	private $wpml;

	/**
	 * Memoized build result.
	 *
	 * @var ContentSchema|null
	 */
	private $built;

	/**
	 * Constructor.
	 *
	 * @param WpmlConfigReader|null $wpml wpml-config adapter (defaults to a new one).
	 */
	public function __construct( ?WpmlConfigReader $wpml = null ) {
		$this->wpml = null !== $wpml ? $wpml : new WpmlConfigReader();
	}

	/**
	 * {@inheritDoc}
	 */
	public function content_schema() {
		if ( null === $this->built ) {
			$this->built = $this->build();
		}

		return $this->built;
	}

	/**
	 * Gather, validate and resolve every source into a fresh schema.
	 *
	 * @param array<string,mixed>|null $ui Replacement UI declarations for read-only preview.
	 * @return ContentSchema
	 */
	public function build( ?array $ui = null ) {
		$warnings = array();

		$rules = ContentSchema::built_in_rules();
		$rules = array_merge( $rules, $this->normalize( $this->filter_raw(), 'filter', $warnings ) );
		$rules = array_merge( $rules, $this->wpml_rules( $warnings ) );
		// The Settings UI source (issue #717) is deliberately merged last: it sits
		// below the filter and wpml-config.xml in priority, and conflicts still
		// resolve to the most restrictive action regardless of source order.
		$rules = array_merge( $rules, $this->normalize( null !== $ui ? $ui : $this->stored_schema_raw(), 'ui', $warnings ) );

		$resolved = $this->resolve( $rules, $warnings );
		$resolved = $this->guard_sensitive( $resolved, $warnings );

		return new ContentSchema( array_values( $resolved ), $warnings );
	}

	/**
	 * The raw schema the Content Schema management UI stored.
	 *
	 * Same raw shape as {@see filter_raw()} so {@see normalize()} treats both
	 * sources identically. Overridable seam so the option read can be inlined
	 * under a test runner.
	 *
	 * @return array<string,mixed>
	 */
	protected function stored_schema_raw() {
		if ( ! function_exists( 'get_option' ) ) {
			return array();
		}

		$stored = get_option( UiSchemaOption::OPTION, array() );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * The raw schema declared through the extension filter.
	 *
	 * @return array<string,mixed>
	 */
	protected function filter_raw() {
		/**
		 * Filter the declarative content schema. Extensions declare how their post
		 * meta and block attributes are handled when a translation draft is created.
		 *
		 * @since 0.5.0
		 *
		 * @param array<string,mixed> $schema `array( 'post_meta' => array( key => 'copy'|'translate-manually'|'ignore' ), 'block_attribute' => array( block => array( attr => action ) ) )`.
		 */
		return (array) apply_filters( 'wakalang_content_schema', array() );
	}

	/**
	 * FieldRule[] read from every discovered wpml-config document, appending a
	 * warning for any document that could not be read safely.
	 *
	 * @param array<int,array<string,string>> $warnings Warning accumulator (by reference).
	 * @return FieldRule[]
	 */
	private function wpml_rules( array &$warnings ) {
		$rules = array();
		foreach ( $this->wpml_config_contents() as $content ) {
			$raw = $this->wpml->read( $content );
			if ( is_wp_error( $raw ) ) {
				$warnings[] = array(
					'code'    => (string) $raw->get_error_code(),
					'message' => (string) $raw->get_error_message(),
					'target'  => 'wpml-config',
				);
				continue;
			}

			$rules = array_merge( $rules, $this->normalize( $raw, 'wpml-config', $warnings ) );
		}

		return $rules;
	}

	/**
	 * The contents of every wpml-config document to consider.
	 *
	 * Overridable seam (mirrors WpmlReader's fetch seams) so the gathering can be
	 * unit-tested without the filesystem. The default reads a bounded, filterable
	 * set of paths (the active + parent theme's `wpml-config.xml`).
	 *
	 * @return string[]
	 */
	protected function wpml_config_contents() {
		$contents = array();
		foreach ( $this->wpml_config_paths() as $path ) {
			if ( is_string( $path ) && '' !== $path && is_readable( $path ) ) {
				$data = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local config file, not a remote request.
				if ( false !== $data ) {
					$contents[] = $data;
				}
			}
		}

		return $contents;
	}

	/**
	 * The bounded, filterable set of wpml-config paths to read.
	 *
	 * The value type is left loose: the `wakalang_content_schema_wpml_config_paths`
	 * filter is third-party and could return non-strings, which the caller guards.
	 *
	 * @return array<int,mixed>
	 */
	protected function wpml_config_paths() {
		$paths = array();
		if ( function_exists( 'get_stylesheet_directory' ) ) {
			$paths[] = get_stylesheet_directory() . '/wpml-config.xml';
		}
		if ( function_exists( 'get_template_directory' ) ) {
			$paths[] = get_template_directory() . '/wpml-config.xml';
		}
		$paths = array_values( array_unique( $paths ) );

		/**
		 * Filter the list of `wpml-config.xml` paths WakaLang reads for content-schema
		 * declarations. Defaults to the active and parent theme directories.
		 *
		 * @since 0.5.0
		 *
		 * @param string[] $paths Absolute file paths.
		 */
		return (array) apply_filters( 'wakalang_content_schema_wpml_config_paths', $paths );
	}

	/**
	 * Validate a raw schema array into FieldRule[], recording a warning for every
	 * dropped declaration.
	 *
	 * @param array<string,mixed>             $raw      Raw schema.
	 * @param string                          $origin   Declaring source.
	 * @param array<int,array<string,string>> $warnings Warning accumulator (by reference).
	 * @return FieldRule[]
	 */
	private function normalize( array $raw, $origin, array &$warnings ) {
		$rules = array();
		foreach ( $raw as $section => $entries ) {
			if ( ! SchemaValidator::is_allowed_kind( $section ) ) {
				$warnings[] = $this->warning( 'wakalang_content_schema_unknown_section', $origin, (string) $section, sprintf( 'Unsupported schema section "%s" ignored.', (string) $section ) );
				continue;
			}

			if ( ! is_array( $entries ) ) {
				continue;
			}

			if ( FieldRule::KIND_META === $section ) {
				$rules = array_merge( $rules, $this->normalize_meta( $entries, $origin, $warnings ) );
			} else {
				$rules = array_merge( $rules, $this->normalize_blocks( $entries, $origin, $warnings ) );
			}
		}

		return $rules;
	}

	/**
	 * Validate the `post_meta` section.
	 *
	 * @param array<string,mixed>             $entries  Meta declarations.
	 * @param string                          $origin   Declaring source.
	 * @param array<int,array<string,string>> $warnings Warning accumulator (by reference).
	 * @return FieldRule[]
	 */
	private function normalize_meta( array $entries, $origin, array &$warnings ) {
		$rules = array();
		foreach ( $entries as $key => $declaration ) {
			$key = trim( (string) $key );
			if ( '' === $key ) {
				continue;
			}

			list( $action, $type ) = $this->parse_declaration( $declaration, $origin, 'post_meta:' . $key, $warnings );
			if ( null === $action ) {
				continue;
			}

			$rules[] = FieldRule::for_meta( $key, $action, $origin, $type );
		}

		return $rules;
	}

	/**
	 * Validate the `block_attribute` section.
	 *
	 * @param array<string,mixed>             $entries  Block declarations.
	 * @param string                          $origin   Declaring source.
	 * @param array<int,array<string,string>> $warnings Warning accumulator (by reference).
	 * @return FieldRule[]
	 */
	private function normalize_blocks( array $entries, $origin, array &$warnings ) {
		$rules = array();
		foreach ( $entries as $block => $attributes ) {
			$block = trim( (string) $block );
			if ( '' === $block || ! is_array( $attributes ) ) {
				continue;
			}

			foreach ( $attributes as $attribute => $declaration ) {
				$attribute = trim( (string) $attribute );
				if ( '' === $attribute ) {
					continue;
				}

				$target                = 'block_attribute:' . $block . '::' . $attribute;
				list( $action, $type ) = $this->parse_declaration( $declaration, $origin, $target, $warnings );
				if ( null === $action ) {
					continue;
				}

				$rules[] = FieldRule::for_block_attribute( $block, $attribute, $action, $origin, $type );
			}
		}

		return $rules;
	}

	/**
	 * Parse one declaration (a bare action string or an `array( action, type )`)
	 * into a validated `[action, type]`, or `[null, null]` when the action is not
	 * allow-listed.
	 *
	 * @param mixed                           $declaration Raw declaration.
	 * @param string                          $origin      Declaring source.
	 * @param string                          $target      Identifier for diagnostics.
	 * @param array<int,array<string,string>> $warnings    Warning accumulator (by reference).
	 * @return array{0:string|null,1:string|null}
	 */
	private function parse_declaration( $declaration, $origin, $target, array &$warnings ) {
		if ( is_array( $declaration ) ) {
			$action = isset( $declaration['action'] ) ? $declaration['action'] : '';
			$type   = isset( $declaration['type'] ) ? $declaration['type'] : null;
		} else {
			$action = $declaration;
			$type   = null;
		}

		if ( ! SchemaValidator::is_allowed_action( $action ) ) {
			$warnings[] = $this->warning( 'wakalang_content_schema_unknown_action', $origin, $target, sprintf( 'Unsupported action "%s" for %s ignored.', is_string( $action ) ? $action : gettype( $action ), $target ) );
			return array( null, null );
		}

		if ( ! SchemaValidator::is_allowed_value_type( $type ) ) {
			$warnings[] = $this->warning( 'wakalang_content_schema_unknown_value_type', $origin, $target, sprintf( 'Unsupported value type for %s ignored.', $target ) );
			$type       = null;
		}

		return array( (string) $action, null !== $type ? (string) $type : null );
	}

	/**
	 * Collapse rules that share an identifier to a single rule, choosing the most
	 * restrictive action and warning on any disagreement.
	 *
	 * @param FieldRule[]                     $rules    All rules across sources.
	 * @param array<int,array<string,string>> $warnings Warning accumulator (by reference).
	 * @return array<string,FieldRule> Keyed by identifier.
	 */
	private function resolve( array $rules, array &$warnings ) {
		$grouped = array();
		foreach ( $rules as $rule ) {
			$grouped[ $rule->identifier() ][] = $rule;
		}

		$resolved = array();
		foreach ( $grouped as $identifier => $group ) {
			$actions = array();
			foreach ( $group as $rule ) {
				$actions[] = $rule->action();
			}
			$distinct = array_values( array_unique( $actions ) );

			$representative = $group[0];
			if ( count( $distinct ) === 1 ) {
				$resolved[ $identifier ] = $representative;
				continue;
			}

			$winner  = SchemaValidator::most_restrictive( $distinct );
			$origins = array();
			foreach ( $group as $rule ) {
				$origins[] = $rule->origin();
			}
			$origin_label            = implode( '+', array_values( array_unique( $origins ) ) );
			$resolved[ $identifier ] = $representative->with_action( $winner, $origin_label );

			$warnings[] = $this->warning(
				'wakalang_content_schema_conflict',
				$origin_label,
				$identifier,
				sprintf( 'Conflicting declarations for %s (%s); resolved to "%s".', $identifier, implode( ', ', $distinct ), $winner )
			);
		}

		return $resolved;
	}

	/**
	 * Force any copyable rule on a secret/auth meta key back to `ignore`.
	 *
	 * @param array<string,FieldRule>         $resolved Resolved rules keyed by identifier.
	 * @param array<int,array<string,string>> $warnings Warning accumulator (by reference).
	 * @return array<string,FieldRule>
	 */
	private function guard_sensitive( array $resolved, array &$warnings ) {
		foreach ( $resolved as $identifier => $rule ) {
			if ( FieldRule::KIND_META !== $rule->kind() || FieldRule::ACTION_IGNORE === $rule->action() ) {
				continue;
			}

			if ( SchemaValidator::is_sensitive_meta_key( (string) $rule->meta_key() ) ) {
				$resolved[ $identifier ] = $rule->with_action( FieldRule::ACTION_IGNORE, 'sensitive-guard' );
				$warnings[]              = $this->warning(
					'wakalang_content_schema_sensitive',
					$rule->origin(),
					$identifier,
					sprintf( 'Secret/auth meta key "%s" is never copied; forced to ignore.', (string) $rule->meta_key() )
				);
			}
		}

		return $resolved;
	}

	/**
	 * Build a warning record.
	 *
	 * @param string $code    Machine code.
	 * @param string $origin  Declaring source.
	 * @param string $target  Affected identifier.
	 * @param string $message Human-readable message.
	 * @return array<string,string>
	 */
	private function warning( $code, $origin, $target, $message ) {
		return array(
			'code'    => (string) $code,
			'origin'  => (string) $origin,
			'target'  => (string) $target,
			'message' => (string) $message,
		);
	}
}
