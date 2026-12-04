<?php
/**
 * "Languages" admin screen — manage the language registry.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Infrastructure\Database;
use WakaLang\Infrastructure\Options;
use WakaLang\Language\LanguagePresets;
use WakaLang\Language\LanguageRepository;
use WakaLang\Language\LanguageValidator;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the top-level WakaLang menu and the Languages CRUD screen.
 */
class LanguagesPage {

	// MENU_SLUG is a Free->Pro public contract: WakaLang Pro attaches its admin
	// submenus to this top-level slug (see docs/HOOKS.md). Changing the value
	// orphans the Pro menu, so treat it as a stable interface.
	const MENU_SLUG = 'wakalang';
	const NONCE     = 'wakalang_languages';

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $repository;

	/**
	 * Validated action awaiting confirmation in this request.
	 *
	 * @var string
	 */
	private $pending_action = '';

	/**
	 * Add form values, held only in this request.
	 *
	 * @var array<string,string>
	 */
	private $add_values = array();

	/**
	 * Add form field errors.
	 *
	 * @var array<string,string>
	 */
	private $add_errors = array();

	/**
	 * Constructor.
	 *
	 * @param LanguageRepository $repository Language registry.
	 */
	public function __construct( LanguageRepository $repository ) {
		$this->repository = $repository;
	}

	/**
	 * Hook into the admin.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'handle_actions' ) );
	}

	/**
	 * Register the top-level menu and the Languages screen.
	 *
	 * @return void
	 */
	public function register_menu() {
		$hook = add_menu_page(
			__( 'WakaLang', 'wakalang' ),
			__( 'WakaLang', 'wakalang' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render' ),
			'dashicons-translation',
			75
		);

		( new HelpTabs() )->register( $hook );

		add_submenu_page(
			self::MENU_SLUG,
			__( 'Languages', 'wakalang' ),
			__( 'Languages', 'wakalang' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Handle add / remove / set-default POST actions.
	 *
	 * @return void
	 */
	public function handle_actions() {
		if ( ! isset( $_POST['wakalang_action'] ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		check_admin_referer( self::NONCE );

		$action = sanitize_key( wp_unslash( $_POST['wakalang_action'] ) );

		if ( in_array( $action, array( 'disable', 'remove', 'set_default' ), true ) ) {
			$language = $this->repository->get( $this->posted_code() );
			if ( null === $language ) {
				$this->redirect_error( 'wakalang_language_not_found' );
			}
			if ( $language->is_default() && 'set_default' !== $action ) {
				$this->redirect_error( 'disable' === $action ? 'wakalang_cannot_disable_default' : 'wakalang_cannot_remove_default' );
			}
			if ( ! isset( $_POST['wakalang_confirm'] ) ) {
				$this->pending_action = $action;
				return;
			}
			$snapshot = isset( $_POST['wakalang_snapshot'] ) ? sanitize_text_field( wp_unslash( $_POST['wakalang_snapshot'] ) ) : '';
			check_admin_referer( self::NONCE . ':' . $action . ':' . $language->code() . ':' . $snapshot, 'wakalang_confirmation_nonce' );
			if ( ! hash_equals( $this->impact_snapshot(), $snapshot ) ) {
				$this->redirect_error( 'wakalang_language_impact_changed' );
			}
		}

		if ( 'add' === $action ) {
			$this->read_add_values();
			if ( isset( $_POST['wakalang_fill_preset'] ) ) {
				$this->fill_preset();
				return;
			}
			// Add goes through the shared LanguageRepository::create() so it enforces
			// the same code AND url_prefix uniqueness as the REST/CLI/ability paths
			// (the old hand-rolled add only checked the code, letting a duplicate URL
			// prefix through). create() persists on its own, so the add branch must
			// not also replace_all() below.
			$error = $this->apply_add();
			if ( '' !== $error ) {
				return;
			}
		} elseif ( 'remove' === $action ) {
			$rows = $this->current_rows();
			$next = $this->apply_remove( $rows );
			if ( $next === $rows ) {
				$this->redirect_error( 'wakalang_language_not_found' );
			}
			$this->repository->replace_all( $next );
		} elseif ( 'set_default' === $action ) {
			if ( null === $this->repository->get( $this->posted_code() ) ) {
				$this->redirect_error( 'wakalang_language_not_found' );
			}
			$this->repository->set_default( $this->posted_code() );
		} elseif ( 'edit' === $action ) {
			$this->apply_edit();
		} elseif ( 'enable' === $action || 'disable' === $action ) {
			$result = $this->repository->set_enabled( $this->posted_code(), 'enable' === $action );
			if ( is_wp_error( $result ) ) {
				$this->redirect_error( $result->get_error_code() );
			}
		} elseif ( 'move_up' === $action ) {
			$this->repository->move_up( $this->posted_code() );
		} elseif ( 'move_down' === $action ) {
			$this->repository->move_down( $this->posted_code() );
		}

		// Language prefixes changed — refresh rewrite rules.
		flush_rewrite_rules();

		wp_safe_redirect( add_query_arg( 'updated', '1', menu_page_url( self::MENU_SLUG, false ) ) );
		exit;
	}

	/**
	 * Redirect back to the Languages screen with an error code (and exit).
	 *
	 * Only the stable error code travels in the URL; {@see render()} maps it to a
	 * localized message, so no untrusted text is reflected.
	 *
	 * @param string $code Error code from {@see LanguageRepository::create()}.
	 * @return never
	 */
	private function redirect_error( $code ) {
		wp_safe_redirect(
			add_query_arg( 'wakalang_error', rawurlencode( $code ), menu_page_url( self::MENU_SLUG, false ) )
		);
		exit;
	}

	/**
	 * Render the Languages screen.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( '' !== $this->pending_action ) {
			$this->render_confirmation();
			return;
		}

		$languages = $this->repository->all();
		?>
		<div class="wrap">
			<?php ( new AdminHeader() )->render( self::MENU_SLUG ); ?>
			<h1><?php esc_html_e( 'Languages', 'wakalang' ); ?></h1>

			<?php if ( ! $this->add_values && isset( $_GET['updated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-success is-dismissible">
					<p><?php esc_html_e( 'Languages updated.', 'wakalang' ); ?></p>
				</div>
			<?php endif; ?>

			<?php
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only error code (GET), mapped to a fixed message below.
			$error_code = isset( $_GET['wakalang_error'] ) ? sanitize_key( wp_unslash( $_GET['wakalang_error'] ) ) : '';
			$error_text = $this->add_errors ? __( 'Please correct the highlighted fields. Your entries have been kept.', 'wakalang' ) : $this->error_message( $error_code );
			?>
			<?php if ( '' !== $error_text ) : ?>
				<div class="notice notice-error is-dismissible">
					<p><?php echo esc_html( $error_text ); ?></p>
				</div>
			<?php endif; ?>

			<hr class="wp-header-end" />

			<div class="wakalang-shell__content">

			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Code', 'wakalang' ); ?></th>
						<th><?php esc_html_e( 'Locale', 'wakalang' ); ?></th>
						<th><?php esc_html_e( 'Name', 'wakalang' ); ?></th>
						<th><?php esc_html_e( 'URL prefix', 'wakalang' ); ?></th>
						<th><?php esc_html_e( 'Default', 'wakalang' ); ?></th>
						<th><?php esc_html_e( 'Enabled', 'wakalang' ); ?></th>
						<th><?php esc_html_e( 'Actions', 'wakalang' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $languages ) ) : ?>
						<tr><td colspan="7"><?php esc_html_e( 'No languages configured yet.', 'wakalang' ); ?></td></tr>
					<?php endif; ?>
					<?php
					$last_index = count( $languages ) - 1;
					foreach ( $languages as $index => $language ) :
						?>
						<tr>
							<td><code><?php echo esc_html( $language->code() ); ?></code></td>
							<td><?php echo esc_html( $language->locale() ); ?></td>
							<td><?php echo esc_html( $language->native_name() ? $language->native_name() : $language->name() ); ?></td>
							<td><code>/<?php echo esc_html( $language->url_prefix() ); ?>/</code></td>
							<td><?php echo $language->is_default() ? esc_html__( 'Yes', 'wakalang' ) : ''; ?></td>
							<td><?php echo $language->is_enabled() ? esc_html__( 'Yes', 'wakalang' ) : esc_html__( 'No', 'wakalang' ); ?></td>
							<td>
								<?php echo $this->edit_link( $language->code() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- edit_link() returns escaped HTML. ?>
								<?php if ( $language->is_enabled() && ! $language->is_default() ) : ?>
									<?php $this->action_button( 'disable', $language->code(), __( 'Disable', 'wakalang' ) ); ?>
								<?php elseif ( ! $language->is_enabled() ) : ?>
									<?php $this->action_button( 'enable', $language->code(), __( 'Enable', 'wakalang' ) ); ?>
								<?php endif; ?>
								<?php if ( $index > 0 ) : ?>
									<?php $this->action_button( 'move_up', $language->code(), __( 'Move up', 'wakalang' ) ); ?>
								<?php endif; ?>
								<?php if ( $index < $last_index ) : ?>
									<?php $this->action_button( 'move_down', $language->code(), __( 'Move down', 'wakalang' ) ); ?>
								<?php endif; ?>
								<?php if ( ! $language->is_default() ) : ?>
									<?php $this->action_button( 'set_default', $language->code(), __( 'Make default', 'wakalang' ) ); ?>
									<?php
									$this->action_button(
										'remove',
										$language->code(),
										__( 'Remove', 'wakalang' )
									);
									?>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<?php
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen switch (GET), resolved against the registry below.
			$editing_code = isset( $_GET['edit'] ) ? sanitize_key( wp_unslash( $_GET['edit'] ) ) : '';
			$editing      = '' !== $editing_code ? $this->repository->get( $editing_code ) : null;
			?>

			<?php if ( $editing ) : ?>
				<h2>
					<?php
					printf(
						/* translators: %s: language code being edited. */
						esc_html__( 'Edit language: %s', 'wakalang' ),
						esc_html( $editing->code() )
					);
					?>
				</h2>
				<form method="post" action="">
					<?php wp_nonce_field( self::NONCE ); ?>
					<input type="hidden" name="wakalang_action" value="edit" />
					<input type="hidden" name="code" value="<?php echo esc_attr( $editing->code() ); ?>" />
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Code', 'wakalang' ); ?></th>
							<td>
								<code><?php echo esc_html( $editing->code() ); ?></code>
								<p class="description"><?php esc_html_e( 'The language code cannot be changed here. Remove and re-add the language to change it.', 'wakalang' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'URL prefix', 'wakalang' ); ?></th>
							<td>
								<code>/<?php echo esc_html( $editing->url_prefix() ); ?>/</code>
								<p class="description"><?php esc_html_e( 'The URL prefix cannot be changed here. Remove and re-add the language to change it.', 'wakalang' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><label for="wakalang-edit-locale"><?php esc_html_e( 'Locale', 'wakalang' ); ?></label></th>
							<td><input name="locale" id="wakalang-edit-locale" type="text" class="regular-text" list="wakalang-locale-presets" value="<?php echo esc_attr( $editing->locale() ); ?>" /></td>
						</tr>
						<tr>
							<th scope="row"><label for="wakalang-edit-name"><?php esc_html_e( 'Name', 'wakalang' ); ?></label></th>
							<td><input name="name" id="wakalang-edit-name" type="text" class="regular-text" list="wakalang-name-presets" value="<?php echo esc_attr( $editing->name() ); ?>" /></td>
						</tr>
						<tr>
							<th scope="row"><label for="wakalang-edit-native"><?php esc_html_e( 'Native name', 'wakalang' ); ?></label></th>
							<td><input name="native_name" id="wakalang-edit-native" type="text" class="regular-text" list="wakalang-native-presets" value="<?php echo esc_attr( $editing->native_name() ); ?>" /></td>
						</tr>
						<tr>
							<th scope="row"><label for="wakalang-edit-direction"><?php esc_html_e( 'Text direction', 'wakalang' ); ?></label></th>
							<td>
								<?php $this->render_text_direction_select( 'wakalang-edit-direction', $editing->text_direction() ); ?>
								<p class="description"><?php esc_html_e( '"Auto" derives the direction from the language code (e.g. Arabic and Hebrew resolve to RTL).', 'wakalang' ); ?></p>
							</td>
						</tr>
					</table>
					<?php submit_button( __( 'Save changes', 'wakalang' ) ); ?>
					<a class="button" href="<?php echo esc_url( menu_page_url( self::MENU_SLUG, false ) ); ?>"><?php esc_html_e( 'Cancel', 'wakalang' ); ?></a>
				</form>
			<?php else : ?>
				<h2><?php esc_html_e( 'Add language', 'wakalang' ); ?></h2>
				<form method="post" action="<?php echo esc_url( menu_page_url( self::MENU_SLUG, false ) ); ?>" id="wakalang-add-language">
					<?php wp_nonce_field( self::NONCE ); ?>
					<input type="hidden" name="wakalang_action" value="add" />
					<p>
						<label for="wakalang-preset"><?php esc_html_e( 'Language preset', 'wakalang' ); ?></label>
						<select id="wakalang-preset" name="wakalang_preset" aria-describedby="wakalang-preset-help">
							<option value=""><?php esc_html_e( 'Choose a preset (optional)', 'wakalang' ); ?></option>
							<?php foreach ( LanguagePresets::all() as $preset ) : ?>
								<?php $preset['url_prefix'] = $preset['code']; ?>
								<option value="<?php echo esc_attr( $preset['code'] ); ?>" data-preset="<?php echo esc_attr( (string) wp_json_encode( $preset ) ); ?>" <?php selected( $this->add_value( 'wakalang_preset' ), $preset['code'] ); ?>><?php echo esc_html( $preset['name'] . ' / ' . $preset['native_name'] . ' (' . $preset['code'] . ')' ); ?></option>
							<?php endforeach; ?>
						</select>
					</p>
					<p id="wakalang-preset-help" class="description"><?php esc_html_e( 'Presets fill empty fields only. Clear a field to use a different preset value, or enter any language manually.', 'wakalang' ); ?></p>
					<table class="form-table" role="presentation">
						<?php
						$fields = array(
							'code'        => array( __( 'Code', 'wakalang' ), 'fr' ),
							'locale'      => array( __( 'Locale', 'wakalang' ), 'fr_FR' ),
							'name'        => array( __( 'Name', 'wakalang' ), 'French' ),
							'native_name' => array( __( 'Native name', 'wakalang' ), 'Français' ),
							'url_prefix'  => array( __( 'URL prefix', 'wakalang' ), 'fr' ),
						);
						foreach ( $fields as $field => $details ) :
							$id = 'wakalang-' . str_replace( array( 'native_name', 'url_prefix' ), array( 'native', 'prefix' ), $field );
							?>
							<tr>
								<th scope="row"><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $details[0] ); ?></label></th>
								<td>
									<input name="<?php echo esc_attr( $field ); ?>" id="<?php echo esc_attr( $id ); ?>" type="text" class="regular-text" value="<?php echo esc_attr( $this->add_value( $field ) ); ?>" placeholder="<?php echo esc_attr( $details[1] ); ?>"
									<?php
									if ( 'code' === $field || 'url_prefix' === $field ) :
										?>
										required<?php endif; ?>
										<?php
										if ( isset( $this->add_errors[ $field ] ) ) :
											?>
										aria-invalid="true" aria-describedby="<?php echo esc_attr( $id . '-error' ); ?>"<?php endif; ?> />
									<?php if ( isset( $this->add_errors[ $field ] ) ) : ?>
										<p id="<?php echo esc_attr( $id . '-error' ); ?>" role="alert"><?php echo esc_html( $this->add_errors[ $field ] ); ?></p>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
						<tr>
							<th scope="row"><label for="wakalang-direction"><?php esc_html_e( 'Text direction', 'wakalang' ); ?></label></th>
							<td><?php $this->render_text_direction_select( 'wakalang-direction', $this->add_value( 'text_direction' ) ); ?></td>
						</tr>
					</table>
					<?php submit_button( __( 'Add language', 'wakalang' ) ); ?>
						<button type="submit" class="button" name="wakalang_fill_preset" value="1" formnovalidate><?php esc_html_e( 'Fill empty fields', 'wakalang' ); ?></button>
				</form>
			<?php endif; ?>

			<?php $this->render_preset_datalists(); ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the `text_direction` `<select>` shared by the Add and Edit forms
	 * (Issue #707).
	 *
	 * @param string $id       Element id/name.
	 * @param string $selected Currently selected value ('auto', 'ltr', or 'rtl').
	 * @return void
	 */
	private function render_text_direction_select( $id, $selected ) {
		$options = array(
			'auto' => __( 'Auto', 'wakalang' ),
			'ltr'  => __( 'Left to right (LTR)', 'wakalang' ),
			'rtl'  => __( 'Right to left (RTL)', 'wakalang' ),
		);
		?>
		<select name="text_direction" id="<?php echo esc_attr( $id ); ?>">
			<?php if ( 'wakalang-direction' === $id ) : ?>
				<option value="" <?php selected( $selected, '' ); ?>><?php esc_html_e( 'Use preset or language default', 'wakalang' ); ?></option>
			<?php endif; ?>
			<?php foreach ( $options as $value => $label ) : ?>
				<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $selected, $value ); ?>><?php echo esc_html( $label ); ?></option>
			<?php endforeach; ?>
		</select>
		<?php
	}

	/**
	 * Render the `<datalist>` elements backing the Code/Locale/Name/Native name
	 * autocomplete on both the Add and Edit forms above (PRODUCT_SPEC §9.2,
	 * Issue #440's "language presets" gap).
	 *
	 * @return void
	 */
	private function render_preset_datalists() {
		$presets = LanguagePresets::all();
		?>
		<datalist id="wakalang-code-presets">
			<?php foreach ( $presets as $preset ) : ?>
				<option value="<?php echo esc_attr( $preset['code'] ); ?>"><?php echo esc_html( $preset['name'] ); ?></option>
			<?php endforeach; ?>
		</datalist>
		<datalist id="wakalang-locale-presets">
			<?php foreach ( $presets as $preset ) : ?>
				<option value="<?php echo esc_attr( $preset['locale'] ); ?>"><?php echo esc_html( $preset['name'] ); ?></option>
			<?php endforeach; ?>
		</datalist>
		<datalist id="wakalang-name-presets">
			<?php foreach ( $presets as $preset ) : ?>
				<option value="<?php echo esc_attr( $preset['name'] ); ?>"></option>
			<?php endforeach; ?>
		</datalist>
		<datalist id="wakalang-native-presets">
			<?php foreach ( $presets as $preset ) : ?>
				<option value="<?php echo esc_attr( $preset['native_name'] ); ?>"><?php echo esc_html( $preset['name'] ); ?></option>
			<?php endforeach; ?>
		</datalist>
		<?php
	}

	/**
	 * A GET link to open a language for editing (switches the bottom form on
	 * this same screen into edit mode via `?edit=<code>`).
	 *
	 * @param string $code Target language code.
	 * @return string Escaped HTML.
	 */
	private function edit_link( $code ) {
		$url = add_query_arg( 'edit', rawurlencode( $code ), menu_page_url( self::MENU_SLUG, false ) );

		return sprintf(
			'<a class="button button-small" href="%1$s">%2$s</a>',
			esc_url( $url ),
			esc_html__( 'Edit', 'wakalang' )
		);
	}

	/**
	 * Render a small POST action button.
	 *
	 * @param string $action  Action key.
	 * @param string $code    Target language code.
	 * @param string $label   Button label.
	 * @return void
	 */
	private function action_button( $action, $code, $label ) {
		?>
		<form method="post" action="" style="display:inline">
			<?php wp_nonce_field( self::NONCE ); ?>
			<input type="hidden" name="wakalang_action" value="<?php echo esc_attr( $action ); ?>" />
			<input type="hidden" name="code" value="<?php echo esc_attr( $code ); ?>" />
			<button
				type="submit"
				class="button button-small"
			><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	/**
	 * Bind confirmation to the registry and URL mode that were reviewed.
	 *
	 * @return string
	 */
	private function impact_snapshot() {
		return hash( 'sha256', (string) wp_json_encode( array( $this->current_rows(), ( new Options() )->url_mode() ) ) );
	}

	/**
	 * Aggregate existing assigned objects without loading content or per-row queries.
	 * Only called after manage_options and nonce checks on the preview request.
	 *
	 * @param string $code Target language code.
	 * @return array<string,int>|null Counts, or null on a database error.
	 */
	private function impact_counts( $code ) {
		global $wpdb;

		$table = Database::table( $wpdb );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one fresh aggregate, trusted table identifiers; language is prepared.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(p.ID) AS posts, COUNT(tm.term_id) AS terms
				FROM {$table} t
				LEFT JOIN {$wpdb->posts} p ON t.object_type = 'post' AND t.object_id = p.ID
				LEFT JOIN {$wpdb->terms} tm ON t.object_type = 'term' AND t.object_id = tm.term_id
				WHERE t.language_code = %s",
				$code
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		return is_array( $row ) ? array(
			'posts' => (int) $row['posts'],
			'terms' => (int) $row['terms'],
		) : null;
	}

	/**
	 * Show the impact before any registry write, with a separate signed POST.
	 *
	 * @return void
	 */
	private function render_confirmation() {
		$action   = $this->pending_action;
		$language = $this->repository->get( $this->posted_code() );
		if ( null === $language ) {
			return;
		}
		$counts   = $this->impact_counts( $language->code() );
		$snapshot = $this->impact_snapshot();
		$labels   = array(
			'disable'     => __( 'Disable language', 'wakalang' ),
			'remove'      => __( 'Remove language', 'wakalang' ),
			'set_default' => __( 'Change default language', 'wakalang' ),
		);
		?>
		<div class="wrap">
			<?php ( new AdminHeader() )->render( self::MENU_SLUG ); ?>
			<h1><?php echo esc_html( $labels[ $action ] ); ?></h1>
			<hr class="wp-header-end" />
			<div class="wakalang-shell__content">
				<h2><?php esc_html_e( 'Review language impact', 'wakalang' ); ?></h2>
				<p><strong><?php echo esc_html( $language->name() ); ?></strong> (<code><?php echo esc_html( $language->code() ); ?></code>) &mdash; <code>/<?php echo esc_html( $language->url_prefix() ); ?>/</code></p>
				<?php if ( null === $counts ) : ?>
					<p role="alert"><?php esc_html_e( 'Content counts could not be loaded. Cancel and try again before making this change.', 'wakalang' ); ?></p>
				<?php else : ?>
					<ul>
						<li><?php printf( /* translators: %d: assigned post count, including pages and custom post types. */ esc_html__( 'Assigned posts and pages (all statuses, including trash): %d', 'wakalang' ), (int) $counts['posts'] ); ?></li>
						<li><?php printf( /* translators: %d: assigned taxonomy term count. */ esc_html__( 'Assigned taxonomy terms: %d', 'wakalang' ), (int) $counts['terms'] ); ?></li>
					</ul>
				<?php endif; ?>
				<p><?php esc_html_e( 'Posts, pages, terms and translation relationships are kept. This action does not delete or reassign content.', 'wakalang' ); ?></p>
				<?php if ( 'set_default' === $action ) : ?>
					<p><?php printf( /* translators: %s: current default language code. */ esc_html__( 'Current default language: %s. The selected language becomes the default and is enabled if necessary.', 'wakalang' ), esc_html( $this->repository->default_code() ) ); ?></p>
					<?php if ( 'hide_default_prefix' === ( new Options() )->url_mode() ) : ?>
						<p><?php esc_html_e( 'URL mode: hide default prefix. The selected language loses its prefix; the previous default gains its prefix. Existing public links for both languages may change. Review internal links, bookmarks and redirects.', 'wakalang' ); ?></p>
					<?php else : ?>
						<p><?php esc_html_e( 'URL mode: prefix all languages. Language prefixes remain unchanged. Root visits and content without a language assignment use the new default.', 'wakalang' ); ?></p>
					<?php endif; ?>
					<p><?php esc_html_e( 'Enabled languages remain in the switcher. If the selected language was disabled, it returns to the switcher and routing. Root language detection and fallback behavior may use the new default.', 'wakalang' ); ?></p>
				<?php else : ?>
					<p><?php esc_html_e( 'The language is excluded from routing, the language switcher and hreflang. Its prefixed public URLs may stop resolving; existing content remains in WordPress.', 'wakalang' ); ?></p>
					<?php if ( 'disable' === $action ) : ?>
						<p><?php esc_html_e( 'Disabling keeps the language definition. Enable it again here to restore its prefix and switcher entry.', 'wakalang' ); ?></p>
					<?php else : ?>
						<p><?php esc_html_e( 'Removing deletes the language definition, unlike disabling. There is no undo button here. To restore the language, add it again with the same code and URL prefix; its existing translation relationships remain stored.', 'wakalang' ); ?></p>
					<?php endif; ?>
				<?php endif; ?>
				<?php if ( null !== $counts ) : ?>
					<form method="post" action="<?php echo esc_url( menu_page_url( self::MENU_SLUG, false ) ); ?>">
						<?php wp_nonce_field( self::NONCE ); ?>
						<?php wp_nonce_field( self::NONCE . ':' . $action . ':' . $language->code() . ':' . $snapshot, 'wakalang_confirmation_nonce' ); ?>
						<input type="hidden" name="wakalang_action" value="<?php echo esc_attr( $action ); ?>" />
						<input type="hidden" name="code" value="<?php echo esc_attr( $language->code() ); ?>" />
						<input type="hidden" name="wakalang_snapshot" value="<?php echo esc_attr( $snapshot ); ?>" />
						<?php submit_button( $labels[ $action ], 'primary', 'wakalang_confirm' ); ?>
					</form>
				<?php endif; ?>
				<a class="button" href="<?php echo esc_url( menu_page_url( self::MENU_SLUG, false ) ); ?>"><?php esc_html_e( 'Cancel', 'wakalang' ); ?></a>
			</div>
		</div>
		<?php
	}

	/**
	 * The current registry as raw rows.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function current_rows() {
		return $this->repository->rows();
	}

	/**
	 * The `code` field of the current POST action, sanitized.
	 *
	 * Shared by every branch of {@see handle_actions()} that targets a single
	 * existing language by code (set_default/enable/disable/move_up/move_down),
	 * plus {@see apply_edit()} — all of them are only ever reached after
	 * {@see handle_actions()} has already verified the nonce.
	 *
	 * @return string
	 */
	private function posted_code() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in handle_actions() before dispatching here.
		return isset( $_POST['code'] ) ? sanitize_key( wp_unslash( $_POST['code'] ) ) : '';
	}

	/**
	 * Add a language from the submitted form via the shared create() path.
	 *
	 * Routes through {@see LanguageRepository::create()} (which persists on its own)
	 * so the admin screen enforces the same code + URL-prefix uniqueness as the
	 * REST / CLI / ability surfaces. Invalid or conflicting values remain in
	 * this request with field errors, without persisting a shared draft.
	 *
	 * @return string Error code, or '' when added.
	 */
	private function apply_add() {
		$row               = $this->add_values;
		$row['code']       = LanguageValidator::sanitize_code( $row['code'] );
		$row['url_prefix'] = LanguageValidator::sanitize_prefix( $row['url_prefix'] );
		foreach ( array( 'code', 'url_prefix' ) as $field ) {
			$valid = 'code' === $field ? LanguageValidator::validate_code( $row[ $field ] ) : LanguageValidator::validate_prefix( $row[ $field ] );
			if ( is_wp_error( $valid ) ) {
				$this->add_errors[ $field ] = $valid->get_error_message();
			}
		}
		if ( $this->add_errors ) {
			return 'invalid';
		}
		unset( $row['wakalang_preset'] );
		$row['enabled'] = true;
		$result         = $this->repository->create( $row );
		if ( is_wp_error( $result ) ) {
			$field                      = 'wakalang_prefix_exists' === $result->get_error_code() ? 'url_prefix' : 'code';
			$this->add_errors[ $field ] = $result->get_error_message();
			return $result->get_error_code();
		}
		return '';
	}

	/** Read only nonce-verified POST input; never persist drafts across requests.
	 *
	 * @return void
	 */
	private function read_add_values() {
		foreach ( array( 'code', 'locale', 'name', 'native_name', 'url_prefix', 'text_direction', 'wakalang_preset' ) as $field ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in handle_actions().
			$this->add_values[ $field ] = isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) ? sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) : '';
		}
	}

	/** Fill blank fields from the existing local preset catalog.
	 *
	 * @return void
	 */
	private function fill_preset() {
		foreach ( LanguagePresets::all() as $preset ) {
			if ( $preset['code'] !== $this->add_value( 'wakalang_preset' ) ) {
				continue;
			}
			$preset['url_prefix'] = $preset['code'];
			foreach ( $preset as $field => $value ) {
				if ( '' === $this->add_value( $field ) ) {
					$this->add_values[ $field ] = $value;
				}
			}
			break;
		}
	}

	/** Read a request-local add value.
	 *
	 * @param string $field Field name.
	 * @return string
	 */
	private function add_value( $field ) {
		return isset( $this->add_values[ $field ] ) ? $this->add_values[ $field ] : '';
	}

	/**
	 * Map a create()/set_enabled() error code to a localized admin-notice message.
	 *
	 * @param string $code Error code (empty for no error).
	 * @return string Localized message, or '' when there is nothing to show.
	 */
	private function error_message( $code ) {
		$messages = array(
			'wakalang_cannot_remove_default'   => __( 'The default language cannot be removed.', 'wakalang' ),
			'wakalang_language_impact_changed' => __( 'Language settings changed while you were reviewing. Review the impact again before continuing.', 'wakalang' ),
			'wakalang_language_exists'         => __( 'A language with this code already exists.', 'wakalang' ),
			'wakalang_prefix_exists'           => __( 'A language with this URL prefix already exists.', 'wakalang' ),
			'wakalang_language_not_found'      => __( 'The selected language could not be updated because it no longer exists.', 'wakalang' ),
			'wakalang_cannot_disable_default'  => __( 'The default language cannot be disabled.', 'wakalang' ),
		);

		return isset( $messages[ $code ] ) ? $messages[ $code ] : '';
	}

	/**
	 * Update a language's editable fields (name / native name / locale / text
	 * direction) from the submitted form via the shared update() path.
	 *
	 * The code and URL prefix are never read from this form — {@see update()}
	 * only ever writes those four fields, so there is nothing to guard here
	 * even if a tampered request included them.
	 *
	 * @return void
	 */
	private function apply_edit() {
		$code = $this->posted_code();

		if ( '' === $code ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified in handle_actions() before dispatching here.
		$this->repository->update(
			$code,
			array(
				'name'           => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
				'native_name'    => isset( $_POST['native_name'] ) ? sanitize_text_field( wp_unslash( $_POST['native_name'] ) ) : '',
				'locale'         => isset( $_POST['locale'] ) ? sanitize_text_field( wp_unslash( $_POST['locale'] ) ) : '',
				'text_direction' => LanguageValidator::sanitize_text_direction( isset( $_POST['text_direction'] ) ? wp_unslash( $_POST['text_direction'] ) : '' ),
			)
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Remove a (non-default) language.
	 *
	 * @param array<int,array<string,mixed>> $languages Current rows.
	 * @return array<int,array<string,mixed>>
	 */
	private function apply_remove( array $languages ) {
		$code = isset( $_POST['code'] ) ? sanitize_key( wp_unslash( $_POST['code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in handle_actions() before dispatching here.

		return array_values(
			array_filter(
				$languages,
				static function ( $row ) use ( $code ) {
					$is_target  = isset( $row['code'] ) && $row['code'] === $code;
					$is_default = ! empty( $row['is_default'] );

					return ! ( $is_target && ! $is_default );
				}
			)
		);
	}
}
