<?php
/**
 * "Languages" admin screen — manage the language registry.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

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

		if ( 'add' === $action ) {
			// Add goes through the shared LanguageRepository::create() so it enforces
			// the same code AND url_prefix uniqueness as the REST/CLI/ability paths
			// (the old hand-rolled add only checked the code, letting a duplicate URL
			// prefix through). create() persists on its own, so the add branch must
			// not also replace_all() below.
			$error = $this->apply_add();
			if ( '' !== $error ) {
				$this->redirect_error( $error );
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
	 * @return void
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

		$languages = $this->repository->all();
		?>
		<div class="wrap">
			<?php ( new AdminHeader() )->render( self::MENU_SLUG ); ?>
			<h1><?php esc_html_e( 'Languages', 'wakalang' ); ?></h1>

			<?php if ( isset( $_GET['updated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended ?>
				<div class="notice notice-success is-dismissible">
					<p><?php esc_html_e( 'Languages updated.', 'wakalang' ); ?></p>
				</div>
			<?php endif; ?>

			<?php
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only error code (GET), mapped to a fixed message below.
			$error_code = isset( $_GET['wakalang_error'] ) ? sanitize_key( wp_unslash( $_GET['wakalang_error'] ) ) : '';
			$error_text = $this->error_message( $error_code );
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
										__( 'Remove', 'wakalang' ),
										__( 'Remove this language? Its URL prefix and switcher entry disappear immediately and this cannot be undone here.', 'wakalang' )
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
				<form method="post" action="">
					<?php wp_nonce_field( self::NONCE ); ?>
					<input type="hidden" name="wakalang_action" value="add" />
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><label for="wakalang-code"><?php esc_html_e( 'Code', 'wakalang' ); ?></label></th>
							<td><input name="code" id="wakalang-code" type="text" class="regular-text" list="wakalang-code-presets" placeholder="fr" required /></td>
						</tr>
						<tr>
							<th scope="row"><label for="wakalang-locale"><?php esc_html_e( 'Locale', 'wakalang' ); ?></label></th>
							<td><input name="locale" id="wakalang-locale" type="text" class="regular-text" list="wakalang-locale-presets" placeholder="fr_FR" /></td>
						</tr>
						<tr>
							<th scope="row"><label for="wakalang-name"><?php esc_html_e( 'Name', 'wakalang' ); ?></label></th>
							<td><input name="name" id="wakalang-name" type="text" class="regular-text" list="wakalang-name-presets" placeholder="French" /></td>
						</tr>
						<tr>
							<th scope="row"><label for="wakalang-native"><?php esc_html_e( 'Native name', 'wakalang' ); ?></label></th>
							<td><input name="native_name" id="wakalang-native" type="text" class="regular-text" list="wakalang-native-presets" placeholder="Français" /></td>
						</tr>
						<tr>
							<th scope="row"><label for="wakalang-prefix"><?php esc_html_e( 'URL prefix', 'wakalang' ); ?></label></th>
							<td><input name="url_prefix" id="wakalang-prefix" type="text" class="regular-text" placeholder="fr" required /></td>
						</tr>
						<tr>
							<th scope="row"><label for="wakalang-direction"><?php esc_html_e( 'Text direction', 'wakalang' ); ?></label></th>
							<td>
								<?php $this->render_text_direction_select( 'wakalang-direction', 'auto' ); ?>
								<p class="description"><?php esc_html_e( '"Auto" derives the direction from the language code (e.g. Arabic and Hebrew resolve to RTL).', 'wakalang' ); ?></p>
							</td>
						</tr>
					</table>
					<?php submit_button( __( 'Add language', 'wakalang' ) ); ?>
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
	 * @param string $confirm Confirmation message for a destructive action, or ''
	 *                        to submit without asking (issue #444). Read by
	 *                        assets/admin/admin-actions.js.
	 * @return void
	 */
	private function action_button( $action, $code, $label, $confirm = '' ) {
		?>
		<form method="post" action="" style="display:inline">
			<?php wp_nonce_field( self::NONCE ); ?>
			<input type="hidden" name="wakalang_action" value="<?php echo esc_attr( $action ); ?>" />
			<input type="hidden" name="code" value="<?php echo esc_attr( $code ); ?>" />
			<button
				type="submit"
				class="button button-small"
				<?php echo '' !== $confirm ? 'data-wakalang-confirm="' . esc_attr( $confirm ) . '"' : ''; ?>
			><?php echo esc_html( $label ); ?></button>
		</form>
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
	 * REST / CLI / ability surfaces. Returns the conflict error code, or '' on
	 * success. An empty code stays a silent no-op (the form marks it required).
	 *
	 * @return string Error code from create(), or '' when added (or a no-op).
	 */
	private function apply_add() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified in handle_actions() before dispatching here.
		$code = isset( $_POST['code'] ) ? LanguageValidator::sanitize_code( wp_unslash( $_POST['code'] ) ) : '';

		if ( '' === $code ) {
			return '';
		}

		$prefix = isset( $_POST['url_prefix'] ) ? LanguageValidator::sanitize_prefix( wp_unslash( $_POST['url_prefix'] ) ) : '';

		$result = $this->repository->create(
			array(
				'code'           => $code,
				'locale'         => isset( $_POST['locale'] ) ? sanitize_text_field( wp_unslash( $_POST['locale'] ) ) : '',
				'name'           => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
				'native_name'    => isset( $_POST['native_name'] ) ? sanitize_text_field( wp_unslash( $_POST['native_name'] ) ) : '',
				'url_prefix'     => '' !== $prefix ? $prefix : $code,
				'enabled'        => true,
				'text_direction' => isset( $_POST['text_direction'] ) ? LanguageValidator::sanitize_text_direction( wp_unslash( $_POST['text_direction'] ) ) : '',
			)
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		return is_wp_error( $result ) ? $result->get_error_code() : '';
	}

	/**
	 * Map a create()/set_enabled() error code to a localized admin-notice message.
	 *
	 * @param string $code Error code (empty for no error).
	 * @return string Localized message, or '' when there is nothing to show.
	 */
	private function error_message( $code ) {
		$messages = array(
			'wakalang_language_exists'        => __( 'A language with this code already exists.', 'wakalang' ),
			'wakalang_prefix_exists'          => __( 'A language with this URL prefix already exists.', 'wakalang' ),
			'wakalang_language_not_found'     => __( 'The selected language could not be updated because it no longer exists.', 'wakalang' ),
			'wakalang_cannot_disable_default' => __( 'The default language cannot be disabled.', 'wakalang' ),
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
