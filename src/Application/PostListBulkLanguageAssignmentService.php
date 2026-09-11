<?php
/**
 * Post list-table bulk language assignment (issue #438, #722).
 *
 * @package WakaLang
 */

namespace WakaLang\Application;

use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Shared bulk-assign loop for the posts list table; UI hooks stay in admin.
 */
class PostListBulkLanguageAssignmentService {

	/**
	 * Bulk-action slug prefix for per-language assign actions.
	 */
	const BULK_ACTION_PREFIX = 'wakalang_assign_language_';

	/**
	 * Internal helper.
	 *
	 * @var DefaultLanguageAssignmentService
	 */
	private $assignment;

	/**
	 * Internal helper.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Internal helper.
	 *
	 * @param DefaultLanguageAssignmentService $assignment Shared assign_ids() logic.
	 * @param LanguageRepository               $languages    Language registry.
	 */
	public function __construct( DefaultLanguageAssignmentService $assignment, LanguageRepository $languages ) {
		$this->assignment = $assignment;
		$this->languages  = $languages;
	}

	/**
	 * Recover the language code from a bulk-action slug, or '' when not ours.
	 *
	 * @param string $doaction Bulk-action slug.
	 * @return string
	 */
	public static function language_code_from_bulk_action( $doaction ) {
		if ( 0 !== strpos( $doaction, self::BULK_ACTION_PREFIX ) ) {
			return '';
		}

		return substr( $doaction, strlen( self::BULK_ACTION_PREFIX ) );
	}

	/**
	 * Assign a language to eligible post ids from a list-table bulk action.
	 *
	 * @param string $doaction     Submitted bulk-action slug.
	 * @param int[]  $post_ids     Selected post ids from core.
	 * @param int[]  $eligible_ids Post ids that passed admin UI caps/type checks.
	 * @return array{assigned:int,skipped:int,language:string}|null Null when the action is not a WakaLang assign action or the language is invalid.
	 */
	public function assign( $doaction, array $post_ids, array $eligible_ids ) {
		$code = self::language_code_from_bulk_action( (string) $doaction );
		if ( '' === $code ) {
			return null;
		}

		$language = $this->languages->get( $code );
		if ( ! $language || ! $language->is_enabled() ) {
			return null;
		}

		unset( $post_ids );

		$result = $this->assignment->assign_ids( $eligible_ids, $code );

		return array(
			'assigned' => (int) $result['assigned'],
			'skipped'  => (int) $result['skipped'],
			'language' => $code,
		);
	}
}
