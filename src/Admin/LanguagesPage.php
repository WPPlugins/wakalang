<?php
/**
 * "Languages" admin screen — manage the language registry.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Language\LanguageRepository;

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
		add_menu_page(
			__( 'WakaLang', 'wakalang' ),
			__( 'WakaLang', 'wakalang' ),
			'manage_options',
			self::MENU_SLUG,
			array( $this, 'render' ),
			'dashicons-translation',
			75
		);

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

		$action    = sanitize_key( wp_unslash( $_POST['wakalang_action'] ) );
		$languages = $this->current_rows();

		if ( 'add' === $action ) {
			$languages = $this->apply_add( $languages );
		} elseif ( 'remove' === $action ) {
			$languages = $this->apply_remove( $languages );
		} elseif ( 'set_default' === $action ) {
			$languages = $this->apply_set_default( $languages );
		}

		$this->repository->replace_all( $languages );

		// Language prefixes changed — refresh rewrite rules.
		flush_rewrite_rules();

		wp_safe_redirect( add_query_arg( 'updated', '1', menu_page_url( self::MENU_SLUG, false ) ) );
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
	 * Add a language from the submitted form.
	 *
	 * @param array<int,array<string,mixed>> $languages Current rows.
	 * @return array<int,array<string,mixed>>
	 */
	private function apply_add( array $languages ) {
		$code = isset( $_POST['code'] ) ? sanitize_key( wp_unslash( $_POST['code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in handle_actions() before dispatching here.

		if ( '' === $code ) {
			return $languages;
		}

		foreach ( $languages as $row ) {
			if ( isset( $row['code'] ) && $row['code'] === $code ) {
				return $languages;
			}
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified in handle_actions() before dispatching here.
		$languages[] = array(
			'code'        => $code,
			'locale'      => isset( $_POST['locale'] ) ? sanitize_text_field( wp_unslash( $_POST['locale'] ) ) : '',
			'name'        => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
			'native_name' => isset( $_POST['native_name'] ) ? sanitize_text_field( wp_unslash( $_POST['native_name'] ) ) : '',
			'url_prefix'  => isset( $_POST['url_prefix'] ) ? sanitize_title( wp_unslash( $_POST['url_prefix'] ) ) : $code,
			'enabled'     => true,
			'is_default'  => empty( $languages ),
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		return $languages;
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
