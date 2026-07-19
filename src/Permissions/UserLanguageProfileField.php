<?php
/**
 * WordPress user-profile screen field for the assigned-language allow-list.
 *
 * @package WakaLang
 */

namespace WakaLang\Permissions;

use WakaLang\Language\LanguageRepository;
use WakaLang\Language\LanguageValidator;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a "WakaLang translation languages" section to the standard WordPress
 * user-edit screen (`profile.php` / `user-edit.php`) for any user who holds
 * {@see TranslationPermissionService::CAP_MARKER} — never gated on a role name.
 *
 * No new admin screen is introduced (PRODUCT_SPEC §9.7): assigning a
 * restricted user's languages reuses core's own user-management UI. Only an
 * administrator who can change another user's capabilities (`promote_users`,
 * an existing unweakened core capability) may view or save this field.
 */
class UserLanguageProfileField {

	/**
	 * Nonce action/field name. Distinct from {@see FIELD} — they are both
	 * `$_POST` keys and must not collide.
	 */
	const NONCE = 'wakalang_allowed_languages_nonce';

	/**
	 * The submitted field name (an array of language codes).
	 */
	const FIELD = 'wakalang_allowed_languages';

	/**
	 * Permission service (allow-list read/write, restriction check).
	 *
	 * @var TranslationPermissionService
	 */
	private $permissions;

	/**
	 * Language registry (renders one checkbox per enabled language).
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Constructor.
	 *
	 * @param TranslationPermissionService $permissions Permission service.
	 * @param LanguageRepository           $languages   Language registry.
	 */
	public function __construct( TranslationPermissionService $permissions, LanguageRepository $languages ) {
		$this->permissions = $permissions;
		$this->languages   = $languages;
	}

	/**
	 * Hook the profile-screen render/save actions.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'show_user_profile', array( $this, 'render' ) );
		add_action( 'edit_user_profile', array( $this, 'render' ) );
		add_action( 'personal_options_update', array( $this, 'save' ) );
		add_action( 'edit_user_profile_update', array( $this, 'save' ) );
	}

	/**
	 * Render the assigned-languages field.
	 *
	 * @param \WP_User $user The profile being viewed/edited.
	 * @return void
	 */
	public function render( $user ) {
		if ( ! $this->can_manage( (int) $user->ID ) ) {
			return;
		}

		$selected = $this->permissions->allowed_language_codes( (int) $user->ID );

		echo '<h2>' . esc_html__( 'WakaLang translation languages', 'wakalang' ) . '</h2>';
		wp_nonce_field( self::NONCE, self::NONCE );
		echo '<table class="form-table"><tr>';
		echo '<th><label>' . esc_html__( 'Assigned languages', 'wakalang' ) . '</label></th>';
		echo '<td>';

		foreach ( $this->languages->enabled() as $language ) {
			printf(
				'<label><input type="checkbox" name="%1$s[]" value="%2$s" %3$s /> %4$s</label><br />',
				esc_attr( self::FIELD ),
				esc_attr( $language->code() ),
				checked( in_array( $language->code(), $selected, true ), true, false ),
				esc_html( $language->display_name() )
			);
		}

		echo '<p class="description">' . esc_html__( 'This user can only edit and publish translations in the languages checked above.', 'wakalang' ) . '</p>';
		echo '</td></tr></table>';
	}

	/**
	 * Persist the submitted allow-list.
	 *
	 * @param int $user_id Profile user id.
	 * @return void
	 */
	public function save( $user_id ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified inside should_save().
		$post_data = wp_unslash( $_POST );

		if ( ! $this->should_save( (int) $user_id, $post_data ) ) {
			return;
		}

		$this->permissions->set_allowed_languages( (int) $user_id, $this->codes_from_request( $post_data ) );
	}

	/**
	 * Whether the save handler should act.
	 *
	 * @param int                 $user_id   Profile user id.
	 * @param array<string,mixed> $post_data Unslashed post data.
	 * @return bool
	 */
	public function should_save( $user_id, array $post_data ) {
		if ( empty( $post_data[ self::NONCE ] ) || ! wp_verify_nonce( sanitize_text_field( $post_data[ self::NONCE ] ), self::NONCE ) ) {
			return false;
		}

		return $this->can_manage( (int) $user_id );
	}

	/**
	 * Read the submitted language codes from unslashed post data.
	 *
	 * @param array<string,mixed> $post_data Unslashed post data.
	 * @return string[]
	 */
	public function codes_from_request( array $post_data ) {
		if ( ! isset( $post_data[ self::FIELD ] ) || ! is_array( $post_data[ self::FIELD ] ) ) {
			return array();
		}

		return array_values( array_map( array( LanguageValidator::class, 'sanitize_code' ), $post_data[ self::FIELD ] ) );
	}

	/**
	 * Whether the current user may view/edit the target user's allow-list.
	 *
	 * @param int $user_id Target (profile) user id.
	 * @return bool
	 */
	private function can_manage( $user_id ) {
		return current_user_can( 'promote_users' ) && $this->permissions->is_restricted_user( $user_id );
	}
}
