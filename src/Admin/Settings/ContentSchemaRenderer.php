<?php
/**
 * The Content Schema matrix on the Settings "Content schema" section.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin\Settings;

use WakaLang\Infrastructure\TranslatablePostTypes;
use WakaLang\Schema\ContentSchemaProvider;
use WakaLang\Schema\ContentSchemaRegistry;
use WakaLang\Schema\FieldRule;
use WakaLang\Schema\SchemaValidator;
use WakaLang\Schema\UiSchemaOption;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the per-post-type meta-key and block-attribute policy matrix
 * (issue #717): every detected post meta key of the translatable post types
 * and every string-typed attribute of the registered block types gets the
 * three-action select, with secret/auth keys locked to `ignore`.
 *
 * Detection is bounded (a capped query per post type, a capped block list) so
 * the screen stays cheap on large sites. Policies feed the non-autoload
 * `wakalang_content_schema` option — the sibling source that {@see
 * \WakaLang\Schema\ContentSchemaRegistry} resolves like every other source.
 */
class ContentSchemaRenderer {

	/**
	 * Translatable post-type resolver.
	 *
	 * @var TranslatablePostTypes
	 */
	private $post_types;

	/**
	 * The live, resolved content schema (for the shown origin labels).
	 *
	 * @var ContentSchemaProvider
	 */
	private $schema;

	/**
	 * Read-only choice previews, built once per render.
	 *
	 * @var array<string,\WakaLang\Schema\ContentSchema>
	 */
	private $previews = array();

	/**
	 * Upper bound on the meta keys rendered per post type.
	 *
	 * @var int
	 */
	const MAX_META_KEYS_PER_TYPE = 50;

	/**
	 * Upper bound on the block-attribute rows rendered.
	 *
	 * @var int
	 */
	const MAX_BLOCK_ROWS = 50;

	/**
	 * The origin label the schema uses for its built-in scaffold rules.
	 *
	 * @var string
	 */
	const ORIGIN_BUILT_IN = 'built-in';

	/**
	 * Constructor.
	 *
	 * @param TranslatablePostTypes $post_types Translatable post-type resolver.
	 * @param ContentSchemaProvider $schema     Live resolved-schema provider.
	 */
	public function __construct( TranslatablePostTypes $post_types, ContentSchemaProvider $schema ) {
		$this->post_types = $post_types;
		$this->schema     = $schema;
	}

	/**
	 * Render the section intro (the Settings API section callback).
	 *
	 * @return void
	 */
	public function render_intro() {
		?>
		<p>
			<?php esc_html_e( 'For every translatable post type, choose how the detected custom fields (post meta) are treated when a translation draft is created: copied verbatim, seeded for manual translation, or left out entirely.', 'wakalang' ); ?>
		</p>
		<p>
			<?php esc_html_e( 'Declarations made in code (the wakalang_content_schema filter or a theme\'s wpml-config.xml) are never overruled by this screen: when sources conflict, the most restrictive action wins. Secret/authorisation fields cannot be set to anything but ignore.', 'wakalang' ); ?>
		</p>
		<?php
	}

	/**
	 * Render the policy matrix (the Settings API field callback).
	 *
	 * @return void
	 */
	public function render_definitions_field() {
		$stored = UiSchemaOption::read();
		$this->prepare_previews( $stored );
		$ui_meta   = isset( $stored[ FieldRule::KIND_META ] ) ? $stored[ FieldRule::KIND_META ] : array();
		$ui_blocks = isset( $stored[ FieldRule::KIND_BLOCK ] ) ? $stored[ FieldRule::KIND_BLOCK ] : array();

		?>
		<div class="wakalang-schema-matrix">
			<?php
			foreach ( $this->post_types->all() as $post_type ) {
				$this->render_post_type_table( (string) $post_type, $ui_meta );
			}

			$this->render_declared_but_undetected( $ui_meta );

			$this->render_add_meta_rows();

			$this->render_block_table( $ui_blocks );

			$this->render_add_block_rows();
			?>
		</div>
		<?php
	}

	/**
	 * Render one post type's detected meta-key policy table.
	 *
	 * @param string               $post_type Post type slug.
	 * @param array<string,string> $ui_meta   Stored UI meta declarations.
	 * @return void
	 */
	private function render_post_type_table( $post_type, array $ui_meta ) {
		$keys = $this->detected_meta_keys( $post_type );
		if ( empty( $keys ) && empty( $ui_meta ) ) {
			return;
		}

		$label = $this->post_types->label( $post_type );
		if ( '' === $label ) {
			$label = $post_type;
		}
		?>
		<table class="wakalang-schema-table widefat striped">
			<caption>
				<?php
				/* translators: %s: post type name. */
				echo esc_html( sprintf( __( 'Custom fields for %s', 'wakalang' ), $label ) );
				?>
			</caption>
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Meta key', 'wakalang' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Chosen declaration (translation draft)', 'wakalang' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php
				foreach ( $keys as $key ) {
					$this->render_meta_row( $key, $ui_meta );
				}
				?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Render one meta-key row: an action select (or a pinned-ignore row for
	 * secret/auth keys).
	 *
	 * @param string               $key      Meta key.
	 * @param array<string,string> $ui_meta  Stored UI meta declarations.
	 * @param string               $name_key Form-field key (defaults to the meta key).
	 * @return void
	 */
	private function render_meta_row( $key, array $ui_meta, $name_key = null ) {
		$name_key = null !== $name_key ? $name_key : $key;

		$sensitive = SchemaValidator::is_sensitive_meta_key( $key );
		$declared  = isset( $ui_meta[ $name_key ] ) ? (string) $ui_meta[ $name_key ] : '';
		$origin    = $this->resolved_origin( FieldRule::KIND_META, $key );

		if ( $sensitive ) {
			$this->render_locked_ignore_row( $key, 'sensitive-guard' );
			return;
		}

		// Chosen action in the UI: an explicit UI declaration, else the
		// resolved action (which is `ignore` for anything undeclared).
		$effective = '' !== $declared
			? $declared
			: $this->resolved_action( FieldRule::KIND_META, $key );

		?>
		<tr>
			<td>
				<code><?php echo esc_html( $key ); ?></code>
				<?php $this->render_origin_note( $origin ); ?>
			</td>
			<td>
				<?php $this->render_action_select( sprintf( '%s[%s][%s]', UiSchemaOption::OPTION, FieldRule::KIND_META, $name_key ), $effective, false ); ?>
				<?php if ( '' === $declared ) : ?>
					<p><?php esc_html_e( 'No saved UI declaration. The selection starts with the current rule.', 'wakalang' ); ?></p>
				<?php endif; ?>
				<?php $this->render_effective_rule( FieldRule::KIND_META, $key ); ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Compute all displayed choices through the existing resolver in three builds.
	 *
	 * Rules resolve independently per identifier; changing all displayed identifiers
	 * together yields the same per-row result without repeated config-file reads.
	 *
	 * @param array<string,mixed> $stored Stored declarations.
	 * @return void
	 */
	private function prepare_previews( array $stored ) {
		if ( ! ( $this->schema instanceof ContentSchemaRegistry ) ) {
			return;
		}
		$keys = $this->detected_key_index();
		foreach ( array_keys( $stored[ FieldRule::KIND_META ] ?? array() ) as $key ) {
			$keys[ $key ] = true;
		}
		$blocks = $this->detected_block_rows();
		foreach ( $stored[ FieldRule::KIND_BLOCK ] ?? array() as $block => $attributes ) {
			foreach ( $attributes as $attribute => $action ) {
				$blocks[ $block . '::' . $attribute ] = array( $block, $attribute );
			}
		}
		foreach ( array_keys( $this->action_choices() ) as $choice ) {
			$ui = $stored;
			foreach ( array_keys( $keys ) as $key ) {
				$ui[ FieldRule::KIND_META ][ $key ] = $choice;
			}
			foreach ( $blocks as $pair ) {
				$ui[ FieldRule::KIND_BLOCK ][ $pair[0] ][ $pair[1] ] = $choice;
			}
			$this->previews[ $choice ] = $this->schema->build( $ui );
		}
	}

	/**
	 * Show the live rule and read-only outcomes using the runtime resolver.
	 *
	 * @param string      $kind Kind of declaration.
	 * @param string      $key Key or block name.
	 * @param string|null $attribute Block attribute.
	 * @return void
	 */
	private function render_effective_rule( $kind, $key, $attribute = null ) {
		$choices = $this->action_choices();
		$action  = $this->resolved_action( $kind, $key, $attribute );
		$origin  = $this->resolved_origin( $kind, $key, $attribute );
		?>
		<p><strong><?php esc_html_e( 'Current effective rule:', 'wakalang' ); ?></strong>
			<?php echo esc_html( $choices[ $action ] ); ?>
			<?php echo esc_html( '' !== $origin ? '(' . $origin . ')' : __( '(default)', 'wakalang' ) ); ?>
		</p>
		<?php
		if ( ! ( $this->schema instanceof ContentSchemaRegistry ) ) {
			return;
		}
		?>
		<details><summary><?php esc_html_e( 'Before saving: effective rule for each choice', 'wakalang' ); ?></summary>
		<p><?php esc_html_e( 'The most restrictive declaration wins. These outcomes do not save your changes.', 'wakalang' ); ?></p>
		<ul>
		<?php
		foreach ( $choices as $choice => $label ) {
			$preview = $this->previews[ $choice ];
			$result  = FieldRule::KIND_META === $kind ? $preview->meta_action( $key ) : $preview->block_attribute_action( $key, (string) $attribute );
			$view    = $preview->to_array();
			$id      = FieldRule::KIND_META === $kind ? $key : $key . '::' . $attribute;
			$source  = isset( $view[ $kind ][ $id ]['origin'] ) ? $view[ $kind ][ $id ]['origin'] : '';
			?>
			<li><?php echo esc_html( $label . ' → ' . $choices[ $result ] . ' (' . $source . ')' ); ?></li>
			<?php
		}
		?>
		</ul></details>
		<?php
	}

	/**
	 * Render a locked row for a secret/auth key.
	 *
	 * @param string $key    Meta key.
	 * @param string $origin Resolved origin label ('' when plain ignore).
	 * @return void
	 */
	private function render_locked_ignore_row( $key, $origin ) {
		?>
		<tr class="wakalang-schema-locked">
			<td>
				<code><?php echo esc_html( $key ); ?></code>
				<?php $this->render_origin_note( $origin ); ?>
			</td>
			<td>
				<select disabled aria-disabled="true">
					<option selected><?php esc_html_e( 'Ignore (secret/auth field)', 'wakalang' ); ?></option>
				</select>
			</td>
		</tr>
		<?php
	}

	/**
	 * Render an origin/locked note next to a key.
	 *
	 * @param string $origin Resolved declaring source ('' when undeclared).
	 * @return void
	 */
	private function render_origin_note( $origin ) {
		if ( 'sensitive-guard' === $origin ) {
			?>
			<span class="wakalang-schema-origin">
				<?php esc_html_e( 'Locked: secret/authorisation fields are always ignored.', 'wakalang' ); ?>
			</span>
			<?php
			return;
		}

		if ( 'ui' === $origin ) {
			return;
		}

		if ( '' !== $origin && self::ORIGIN_BUILT_IN !== $origin ) {
			?>
			<span class="wakalang-schema-origin">
				<?php esc_html_e( 'Declared in code — the most restrictive action wins.', 'wakalang' ); ?>
			</span>
			<?php
			return;
		}

		if ( self::ORIGIN_BUILT_IN === $origin ) {
			?>
			<span class="wakalang-schema-origin">
				<?php esc_html_e( 'Built-in scaffold field.', 'wakalang' ); ?>
			</span>
			<?php
		}
	}

	/**
	 * Render the free-text "add a meta key" rows.
	 *
	 * @return void
	 */
	private function render_add_meta_rows() {
		?>
		<table class="wakalang-schema-table widefat striped">
			<caption><?php esc_html_e( 'Add a custom field (post meta key or block name::attribute)', 'wakalang' ); ?></caption>
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Meta key', 'wakalang' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Chosen declaration (translation draft)', 'wakalang' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php for ( $i = 0; $i < 3; $i++ ) : ?>
				<tr>
					<td>
						<input type="text" name="<?php echo esc_attr( sprintf( '%s[add_meta][]', UiSchemaOption::OPTION ) ); ?>" class="regular-text" placeholder="<?php esc_attr_e( 'e.g. hero_title', 'wakalang' ); ?>" />
					</td>
					<td>
						<?php $this->render_action_select( sprintf( '%s[add_meta_action][]', UiSchemaOption::OPTION ), FieldRule::ACTION_IGNORE ); ?>
					</td>
				</tr>
				<?php endfor; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Render the detected block-attribute policy table.
	 *
	 * @param array<string,array<string,string>> $ui_blocks Stored UI block declarations.
	 * @return void
	 */
	private function render_block_table( array $ui_blocks ) {
		$rows = $this->detected_block_rows();
		if ( empty( $rows ) && empty( $ui_blocks ) ) {
			return;
		}

		?>
		<table class="wakalang-schema-table widefat striped">
			<caption><?php esc_html_e( 'Block attributes', 'wakalang' ); ?></caption>
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Block name :: attribute', 'wakalang' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Translation policy (applies when block-aware translation ships)', 'wakalang' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php
				// Stored-but-undetected declarations keep their rows so a save
				// can never silently drop them.
				foreach ( $ui_blocks as $block => $attributes ) {
					foreach ( $attributes as $attribute => $action ) {
						$id = sprintf( '%s::%s', $block, $attribute );
						if ( ! isset( $rows[ $id ] ) ) {
							$rows[ $id ] = array( (string) $block, (string) $attribute );
						}
					}
				}

				ksort( $rows );
				foreach ( $rows as $id ) {
					$block     = $id[0];
					$attribute = $id[1];
					$declared  = isset( $ui_blocks[ $block ][ $attribute ] ) ? (string) $ui_blocks[ $block ][ $attribute ] : '';
					$effective = '' !== $declared
						? $declared
						: $this->resolved_action( FieldRule::KIND_BLOCK, $block, $attribute );
					?>
					<tr>
						<td>
							<code><?php echo esc_html( sprintf( '%s::%s', $block, $attribute ) ); ?></code>
							<?php $this->render_origin_note( $this->resolved_origin( FieldRule::KIND_BLOCK, $block, $attribute ) ); ?>
						</td>
						<td>
							<?php $this->render_action_select( sprintf( '%s[%s][%s][%s]', UiSchemaOption::OPTION, FieldRule::KIND_BLOCK, $block, $attribute ), $effective, false ); ?>
							<?php $this->render_effective_rule( FieldRule::KIND_BLOCK, $block, $attribute ); ?>
						</td>
					</tr>
					<?php
				}
				?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Render the free-text "add a block::attribute" rows.
	 *
	 * @return void
	 */
	private function render_add_block_rows() {
		?>
		<table class="wakalang-schema-table widefat striped">
			<caption><?php esc_html_e( 'Add a block::attribute', 'wakalang' ); ?></caption>
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Block name :: attribute', 'wakalang' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Chosen declaration (translation draft)', 'wakalang' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php for ( $i = 0; $i < 3; $i++ ) : ?>
				<tr>
					<td>
						<input type="text" name="<?php echo esc_attr( sprintf( '%s[add_block][]', UiSchemaOption::OPTION ) ); ?>" class="regular-text" placeholder="<?php esc_attr_e( 'e.g. my-plugin/card::heading', 'wakalang' ); ?>" />
					</td>
					<td>
						<?php $this->render_action_select( sprintf( '%s[add_block_action][]', UiSchemaOption::OPTION ), FieldRule::ACTION_IGNORE ); ?>
					</td>
				</tr>
				<?php endfor; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Render the common three-action select.
	 *
	 * @param string $name      Form-field name.
	 * @param string $effective Effective action.
	 * @param bool   $locked    Whether the select is pinned to ignore.
	 * @return void
	 */
	private function render_action_select( $name, $effective, $locked = false ) {
		?>
		<select name="<?php echo esc_attr( $name ); ?>" <?php echo $locked ? 'disabled aria-disabled="true"' : ''; ?>>
			<?php foreach ( $this->action_choices() as $value => $label ) : ?>
				<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $effective, $value ); ?>><?php echo esc_html( $label ); ?></option>
			<?php endforeach; ?>
		</select>
		<?php
	}

	/**
	 * The three action choices for the matrix selects.
	 *
	 * @return array<string,string>
	 */
	private function action_choices() {
		return array(
			FieldRule::ACTION_COPY      => __( 'Copy', 'wakalang' ),
			FieldRule::ACTION_TRANSLATE => __( 'Translate manually', 'wakalang' ),
			FieldRule::ACTION_IGNORE    => __( 'Ignore', 'wakalang' ),
		);
	}

	/**
	 * Render the "declared here but no longer detected" meta keys.
	 *
	 * @param array<string,string> $ui_meta Stored UI meta declarations.
	 * @return void
	 */
	private function render_declared_but_undetected( array $ui_meta ) {
		$declared_now = $this->detected_key_index();
		$extra        = array();

		foreach ( array_keys( $ui_meta ) as $key ) {
			if ( ! isset( $declared_now[ $key ] ) ) {
				$extra[] = (string) $key;
			}
		}

		if ( empty( $extra ) ) {
			return;
		}
		?>
		<table class="wakalang-schema-table widefat striped">
			<caption><?php esc_html_e( 'Declared here, not currently detected', 'wakalang' ); ?></caption>
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Meta key', 'wakalang' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Chosen declaration (translation draft)', 'wakalang' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php
				foreach ( $extra as $key ) {
					$this->render_meta_row( $key, $ui_meta );
				}
				?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * The detected keys across all translatable post types, indexed for lookups.
	 *
	 * @return array<string,bool>
	 */
	private function detected_key_index() {
		$all = array();

		foreach ( $this->post_types->all() as $type ) {
			foreach ( $this->detected_meta_keys( (string) $type ) as $key ) {
				$all[ $key ] = true;
			}
		}

		return $all;
	}

	/**
	 * The meta keys of a translatable post type: registered keys plus the keys
	 * actually observed in the database (bounded query), sorted and capped.
	 *
	 * @param string $post_type Post type slug.
	 * @return string[]
	 */
	private function detected_meta_keys( $post_type ) {
		$keys = array();

		if ( function_exists( 'get_registered_meta_keys' ) ) {
			foreach ( array_keys( (array) get_registered_meta_keys( 'post', $post_type ) ) as $key ) {
				$keys[ (string) $key ] = true;
			}
		}

		foreach ( $this->observed_meta_keys( $post_type ) as $key ) {
			$keys[ (string) $key ] = true;
		}

		$sorted = array_keys( $keys );
		natcasesort( $sorted );
		$sorted = array_values( $sorted );

		return array_slice( $sorted, 0, self::MAX_META_KEYS_PER_TYPE );
	}

	/**
	 * The meta keys actually present on posts of the given type (bounded query).
	 *
	 * @param string $post_type Post type slug.
	 * @return string[]
	 */
	private function observed_meta_keys( $post_type ) {
		global $wpdb;

		if ( ! ( $wpdb instanceof \wpdb ) || ! function_exists( 'esc_sql' ) ) {
			return array();
		}

		// Table/alias names are trusted class-owned identifiers; the user-facing
		// post type goes through prepare().
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- admin-only discovery query against the meta table (DISTINCT on trimmed keys).
		$rows = (array) $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT pm.meta_key FROM ' . $wpdb->postmeta . ' AS pm INNER JOIN ' . $wpdb->posts . ' AS p ON pm.post_id = p.ID WHERE p.post_type = %s LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are trusted identifiers, the values are prepared.
				$post_type,
				self::MAX_META_KEYS_PER_TYPE
			)
		);

		$clean = array();
		foreach ( $rows as $key ) {
			$key = (string) $key;
			if ( '' === $key || self::has_array_marker( $key ) ) {
				continue;
			}

			$clean[] = $key;
		}

		return $clean;
	}

	/**
	 * Whether a raw meta key carries an array marker (unusable as a form-field
	 * name; rare third-party keys).
	 *
	 * @param string $key Meta key.
	 * @return bool
	 */
	private static function has_array_marker( $key ) {
		return false !== strpos( $key, '[' ) || false !== strpos( $key, ']' );
	}

	/**
	 * The detection rows for registered block types: string-typed attributes of
	 * registered block types, keyed "block::attribute", capped.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	private function detected_block_rows() {
		$rows = array();

		if ( ! class_exists( \WP_Block_Type_Registry::class ) ) {
			return $rows;
		}

		$block_types = \WP_Block_Type_Registry::get_instance()->get_all_registered();

		foreach ( $block_types as $name => $type ) {
			if ( count( $rows ) >= self::MAX_BLOCK_ROWS ) {
				break;
			}

			foreach ( (array) $type->get_attributes() as $attribute => $schema ) {
				$id = (string) $name . '::' . (string) $attribute;

				if ( isset( $rows[ $id ] ) || ! self::is_block_attribute_candidate( $schema ) ) {
					continue;
				}

				$rows[ $id ] = array( (string) $name, (string) $attribute );

				if ( count( $rows ) >= self::MAX_BLOCK_ROWS ) {
					break;
				}
			}
		}

		return $rows;
	}

	/**
	 * Whether a registered block-attribute schema marks a translatable text
	 * attribute candidate (a string-routed attribute).
	 *
	 * @param mixed $schema Attribute schema.
	 * @return bool
	 */
	private static function is_block_attribute_candidate( $schema ) {
		if ( ! is_array( $schema ) ) {
			return false;
		}

		$type = isset( $schema['type'] ) ? $schema['type'] : '';

		return is_string( $type ) && 'string' === strtolower( $type );
	}

	/**
	 * The resolved action for a target in the live schema.
	 *
	 * @param string      $kind  FieldRule kind (post_meta | block_attribute).
	 * @param string      $key_a Meta key, or the block name.
	 * @param string|null $key_b Attribute name (block rule).
	 * @return string
	 */
	private function resolved_action( $kind, $key_a, $key_b = null ) {
		$schema = $this->schema->content_schema();

		if ( FieldRule::KIND_META === $kind ) {
			return $schema->meta_action( (string) $key_a );
		}

		return $schema->block_attribute_action( (string) $key_a, (string) $key_b );
	}

	/**
	 * The resolved declaring source for a target in the live schema ('' when
	 * the target carries no rule beyond the plain default).
	 *
	 * @param string      $kind  FieldRule kind (post_meta | block_attribute).
	 * @param string      $key_a Meta key, or the block name.
	 * @param string|null $key_b Attribute name (block rule).
	 * @return string
	 */
	private function resolved_origin( $kind, $key_a, $key_b = null ) {
		$view = $this->schema->content_schema()->to_array();

		if ( FieldRule::KIND_META === $kind ) {
			$rule = isset( $view[ FieldRule::KIND_META ][ (string) $key_a ] ) ? $view[ FieldRule::KIND_META ][ (string) $key_a ] : null;
		} else {
			$rule = isset( $view[ FieldRule::KIND_BLOCK ][ (string) $key_a . '::' . (string) $key_b ] ) ? $view[ FieldRule::KIND_BLOCK ][ (string) $key_a . '::' . (string) $key_b ] : null;
		}

		if ( null === $rule ) {
			return '';
		}

		return isset( $rule['origin'] ) ? (string) $rule['origin'] : '';
	}
}
