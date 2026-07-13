<?php
/**
 * Shared translation-group resolution for admin "link" forms.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

defined( 'ABSPATH' ) || exit;

/**
 * The group-id validation and "join an existing object's group" logic used by
 * both {@see \WakaLang\Admin\PostTranslationMetaBox} and
 * {@see \WakaLang\Admin\TermTranslationFields}; the only difference between the
 * two callers is the `object_type` passed through to the repository.
 */
class TranslationGroupResolver {

	/**
	 * Sanitize a raw group-id form field.
	 *
	 * @param mixed $raw Raw value.
	 * @return string
	 */
	public static function sanitize_group_id( $raw ) {
		return sanitize_text_field( (string) $raw );
	}

	/**
	 * Validate a UUID v4 group id.
	 *
	 * @param string $value Candidate group id.
	 * @return bool
	 */
	public static function is_valid_group_id( $value ) {
		return (bool) preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', (string) $value );
	}

	/**
	 * Resolve the group an object should join: an existing object's group (when
	 * a valid, non-self `$link_object_id` is given), else the validated hidden
	 * group id.
	 *
	 * `$raw_group` is expected to already be sanitized (see sanitize_group_id());
	 * this method only validates its shape, it does not sanitize.
	 *
	 * @param TranslationRepository $translations      Translation links repository.
	 * @param string                $object_type       Object type (`post` or `term`).
	 * @param string                $raw_group         Sanitized hidden group-id field value.
	 * @param mixed                 $link_object_id    "Link existing object" field value.
	 * @param int                   $current_object_id Object being saved.
	 * @return string|null
	 */
	public static function resolve_target_group( TranslationRepository $translations, $object_type, $raw_group, $link_object_id, $current_object_id ) {
		$link_object_id    = (int) $link_object_id;
		$current_object_id = (int) $current_object_id;

		if ( $link_object_id > 0 && $link_object_id !== $current_object_id ) {
			$target = $translations->find_for_object( $object_type, $link_object_id );
			if ( null !== $target ) {
				return $target->group_id();
			}
		}

		$group_id = (string) $raw_group;

		return self::is_valid_group_id( $group_id ) ? $group_id : null;
	}
}
