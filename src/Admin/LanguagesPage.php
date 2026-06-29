<?php
/**
 * "Languages" admin screen — manage the language registry.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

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
			$this->repository->replace_all( $this->apply_remove( $this->current_rows() ) );
		} elseif ( 'set_default' === $action ) {
			$this->repository->replace_all( $this->apply_set_default( $this->current_rows() ) );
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
			<h1><?php esc_html_e( 'WakaLang — Languages', 'wakalang' ); ?></h1>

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

			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Code', 'wakalang' ); ?></th>
						<th><?php esc_html_e( 'Locale', 'wakalang' ); ?></th>
						<th><?php esc_html_e( 'Name', 'wakalang' ); ?></th>
						<th><?php esc_html_e( 'URL prefix', 'wakalang' ); ?></th>
						<th><?php esc_html_e( 'Default', 'wakalang' ); ?></th>
						<th><?php esc_html_e( 'Actions', 'wakalang' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $languages ) ) : ?>
						<tr><td colspan="6"><?php esc_html_e( 'No languages configured yet.', 'wakalang' ); ?></td></tr>
					<?php endif; ?>
					<?php foreach ( $languages as $language ) : ?>
						<tr>
							<td><code><?php echo esc_html( $language->code() ); ?></code></td>
							<td><?php echo esc_html( $language->locale() ); ?></td>
							<td><?php echo esc_html( $language->native_name() ? $language->native_name() : $language->name() ); ?></td>
							<td><code>/<?php echo esc_html( $language->url_prefix() ); ?>/</code></td>
							<td><?php echo $language->is_default() ? esc_html__( 'Yes', 'wakalang' ) : ''; ?></td>
							<td>
								<?php if ( ! $language->is_default() ) : ?>
									<?php $this->action_button( 'set_default', $language->code(), __( 'Make default', 'wakalang' ) ); ?>
									<?php $this->action_button( 'remove', $language->code(), __( 'Remove', 'wakalang' ) ); ?>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<h2><?php esc_html_e( 'Add language', 'wakalang' ); ?></h2>
			<form method="post" action="">
				<?php wp_nonce_field( self::NONCE ); ?>
				<input type="hidden" name="wakalang_action" value="add" />
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="wakalang-code"><?php esc_html_e( 'Code', 'wakalang' ); ?></label></th>
						<td><input name="code" id="wakalang-code" type="text" class="regular-text" placeholder="fr" required /></td>
					</tr>
					<tr>
						<th scope="row"><label for="wakalang-locale"><?php esc_html_e( 'Locale', 'wakalang' ); ?></label></th>
						<td><input name="locale" id="wakalang-locale" type="text" class="regular-text" placeholder="fr_FR" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="wakalang-name"><?php esc_html_e( 'Name', 'wakalang' ); ?></label></th>
						<td><input name="name" id="wakalang-name" type="text" class="regular-text" placeholder="French" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="wakalang-native"><?php esc_html_e( 'Native name', 'wakalang' ); ?></label></th>
						<td><input name="native_name" id="wakalang-native" type="text" class="regular-text" placeholder="Français" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="wakalang-prefix"><?php esc_html_e( 'URL prefix', 'wakalang' ); ?></label></th>
						<td><input name="url_prefix" id="wakalang-prefix" type="text" class="regular-text" placeholder="fr" required /></td>
					</tr>
				</table>
				<?php submit_button( __( 'Add language', 'wakalang' ) ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Render a small POST action button.
	 *
	 * @param string $action Action key.
	 * @param string $code   Target language code.
	 * @param string $label  Button label.
	 * @return void
	 */
	private function action_button( $action, $code, $label ) {
		?>
		<form method="post" action="" style="display:inline">
			<?php wp_nonce_field( self::NONCE ); ?>
			<input type="hidden" name="wakalang_action" value="<?php echo esc_attr( $action ); ?>" />
			<input type="hidden" name="code" value="<?php echo esc_attr( $code ); ?>" />
			<button type="submit" class="button button-small"><?php echo esc_html( $label ); ?></button>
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
				'code'        => $code,
				'locale'      => isset( $_POST['locale'] ) ? sanitize_text_field( wp_unslash( $_POST['locale'] ) ) : '',
				'name'        => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
				'native_name' => isset( $_POST['native_name'] ) ? sanitize_text_field( wp_unslash( $_POST['native_name'] ) ) : '',
				'url_prefix'  => '' !== $prefix ? $prefix : $code,
				'enabled'     => true,
			)
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		return is_wp_error( $result ) ? $result->get_error_code() : '';
	}

	/**
	 * Map a create() conflict error code to a localized admin-notice message.
	 *
	 * @param string $code Error code (empty for no error).
	 * @return string Localized message, or '' when there is nothing to show.
	 */
	private function error_message( $code ) {
		$messages = array(
			'wakalang_language_exists' => __( 'A language with this code already exists.', 'wakalang' ),
			'wakalang_prefix_exists'   => __( 'A language with this URL prefix already exists.', 'wakalang' ),
		);

		return isset( $messages[ $code ] ) ? $messages[ $code ] : '';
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

	/**
	 * Mark a language as the site default.
	 *
	 * @param array<int,array<string,mixed>> $languages Current rows.
	 * @return array<int,array<string,mixed>>
	 */
	private function apply_set_default( array $languages ) {
		$code = isset( $_POST['code'] ) ? sanitize_key( wp_unslash( $_POST['code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in handle_actions() before dispatching here.

		foreach ( $languages as $index => $row ) {
			$is_target                         = isset( $row['code'] ) && $row['code'] === $code;
			$languages[ $index ]['is_default'] = $is_target;

			if ( $is_target ) {
				$languages[ $index ]['enabled'] = true;
			}
		}

		return $languages;
	}
}
