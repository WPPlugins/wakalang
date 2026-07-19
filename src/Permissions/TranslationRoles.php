<?php
/**
 * Registers the minimal translation permission model's two roles.
 *
 * Removal on uninstall is handled by `uninstall.php` directly (no autoloader
 * there, so it strips the marker capability / removes these role slugs as
 * literal strings, regression-tested against the constants below rather than
 * duplicating that logic here for a caller that would never exist — the
 * plugin's `Deactivator` deliberately preserves roles/capabilities).
 *
 * @package WakaLang
 */

namespace WakaLang\Permissions;

use WP_Role;

defined( 'ABSPATH' ) || exit;

/**
 * Two roles cloned from WordPress core, plus the {@see TranslationPermissionService::CAP_MARKER}
 * marker capability: `Translation Contributor` (core `contributor` — can edit but
 * never publish) and `Translation Editor` (core `editor` — can also publish).
 *
 * Cloning the core role capability sets (rather than inventing a bespoke list)
 * is what "does not weaken core WordPress capabilities" means in practice here:
 * every primitive capability a Contributor/Editor normally has is carried over
 * unchanged, and the language allow-list narrows access only through the
 * orthogonal {@see TranslationPermissionService} `map_meta_cap` filter.
 */
class TranslationRoles {

	/**
	 * Role slug: can edit translations in their assigned languages, cannot publish.
	 */
	const ROLE_CONTRIBUTOR = 'wakalang_translation_contributor';

	/**
	 * Role slug: can edit and publish translations in their assigned languages.
	 */
	const ROLE_EDITOR = 'wakalang_translation_editor';

	/**
	 * Register both roles if they do not already exist.
	 *
	 * Never overwrites an existing role — a second activation, or a site admin's
	 * own customisation of the role, is left untouched.
	 *
	 * @return void
	 */
	public function register() {
		if ( null === get_role( self::ROLE_CONTRIBUTOR ) ) {
			add_role( self::ROLE_CONTRIBUTOR, __( 'Translation Contributor', 'wakalang' ), $this->contributor_capabilities() );
		}

		if ( null === get_role( self::ROLE_EDITOR ) ) {
			add_role( self::ROLE_EDITOR, __( 'Translation Editor', 'wakalang' ), $this->editor_capabilities() );
		}
	}

	/**
	 * Capability set for `Translation Contributor`: core `contributor`'s own
	 * capabilities (or a fallback if that core role is missing), plus
	 * `edit_others_posts`/`edit_others_pages` and the marker capability.
	 *
	 * Core Contributor can only edit posts it authored itself. A translation
	 * contributor must be able to edit translation drafts regardless of who
	 * created them (e.g. a draft another editor scaffolded via "Create
	 * translation"), so this role adds the "others" editing capabilities on top
	 * of the core set — a deliberate, documented addition, never a removal, and
	 * `publish_posts`/`publish_pages` are still withheld.
	 *
	 * @return array<string,bool>
	 */
	private function contributor_capabilities() {
		$core         = get_role( 'contributor' );
		$capabilities = $core instanceof WP_Role ? $core->capabilities : $this->fallback_contributor_capabilities();

		$capabilities['edit_others_posts']                        = true;
		$capabilities['edit_others_pages']                        = true;
		$capabilities[ TranslationPermissionService::CAP_MARKER ] = true;

		return $capabilities;
	}

	/**
	 * Capability set for `Translation Editor`: core `editor`'s own capabilities
	 * (or a fallback if that core role is missing) unchanged, plus the marker
	 * capability. Core Editor already includes `publish_posts`/`publish_pages`
	 * and the "others"/"private" editing capabilities.
	 *
	 * @return array<string,bool>
	 */
	private function editor_capabilities() {
		$core         = get_role( 'editor' );
		$capabilities = $core instanceof WP_Role ? $core->capabilities : $this->fallback_editor_capabilities();

		$capabilities[ TranslationPermissionService::CAP_MARKER ] = true;

		return $capabilities;
	}

	/**
	 * Minimal capability set used only when core's `contributor` role is absent.
	 *
	 * @return array<string,bool>
	 */
	private function fallback_contributor_capabilities() {
		return array(
			'read'         => true,
			'edit_posts'   => true,
			'delete_posts' => true,
		);
	}

	/**
	 * Minimal capability set used only when core's `editor` role is absent.
	 *
	 * @return array<string,bool>
	 */
	private function fallback_editor_capabilities() {
		return array(
			'read'                   => true,
			'edit_posts'             => true,
			'edit_others_posts'      => true,
			'edit_published_posts'   => true,
			'edit_private_posts'     => true,
			'publish_posts'          => true,
			'read_private_posts'     => true,
			'delete_posts'           => true,
			'delete_others_posts'    => true,
			'delete_published_posts' => true,
			'delete_private_posts'   => true,
			'edit_pages'             => true,
			'edit_others_pages'      => true,
			'edit_published_pages'   => true,
			'edit_private_pages'     => true,
			'read_private_pages'     => true,
			'publish_pages'          => true,
			'delete_pages'           => true,
			'delete_others_pages'    => true,
			'delete_published_pages' => true,
			'delete_private_pages'   => true,
			'upload_files'           => true,
		);
	}
}
