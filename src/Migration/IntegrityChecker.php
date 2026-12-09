<?php
/**
 * Flags data-integrity issues in a migration source's relationships.
 *
 * @package WakaLang
 */

namespace WakaLang\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Flags data-integrity issues in a migration source's relationships ahead of
 * import: the same object referenced more than once (duplicate), a reference to
 * an object that no longer exists (orphaned), and a translation group missing a
 * member for an otherwise-known language (incomplete). Unknown-language members
 * and language-prefix conflicts are already reported by {@see Migrator::plan()};
 * this class covers what that projection does not.
 */
class IntegrityChecker {

	/**
	 * The empty/no-findings shape, also used before a source is walked.
	 *
	 * @return array{duplicates:array<int,array<string,mixed>>,orphaned:array<int,array<string,mixed>>,incomplete_groups:array<int,array<string,mixed>>}
	 */
	public static function empty_result() {
		return array(
			'duplicates'        => array(),
			'orphaned'          => array(),
			'incomplete_groups' => array(),
		);
	}

	/**
	 * Walk a source's translation groups and report findings.
	 *
	 * @param array<int,array<int,array<string,mixed>>> $relationships        Migration source groups.
	 * @param string[]                                  $known_language_codes Enabled WakaLang language codes.
	 * @return array{duplicates:array<int,array<string,mixed>>,orphaned:array<int,array<string,mixed>>,incomplete_groups:array<int,array<string,mixed>>}
	 */
	public function check( array $relationships, array $known_language_codes ) {
		$result = self::empty_result();
		$seen   = array();

		foreach ( $relationships as $index => $group ) {
			$languages_present = array();

			foreach ( $group as $row ) {
				$member = MigrationMember::from_row( $row );

				// A reader that already found the post missing (WpmlReader, W10) zeroes
				// object_id so the importer skips it; it is still an orphaned source
				// reference, so keep reporting it here under its original id.
				if ( isset( $row['skip_reason'], $row['source_element_id'] ) && 'post_not_found' === $row['skip_reason'] ) {
					$result['orphaned'][] = array(
						'object_type'   => $member->object_type,
						'object_id'     => (int) $row['source_element_id'],
						'language_code' => $member->language_code,
					);

					if ( '' !== $member->language_code ) {
						$languages_present[ $member->language_code ] = true;
					}
					continue;
				}

				if ( ! $member->is_identifiable() ) {
					continue;
				}

				$key = $member->object_type . ':' . $member->object_id;

				if ( isset( $seen[ $key ] ) ) {
					$result['duplicates'][] = array(
						'object_type'   => $member->object_type,
						'object_id'     => $member->object_id,
						'language_code' => $member->language_code,
					);
				} else {
					$seen[ $key ] = true;
				}

				if ( ! $this->object_exists( $member->object_type, $member->object_subtype, $member->object_id ) ) {
					$result['orphaned'][] = array(
						'object_type'   => $member->object_type,
						'object_id'     => $member->object_id,
						'language_code' => $member->language_code,
					);
				}

				if ( '' !== $member->language_code ) {
					$languages_present[ $member->language_code ] = true;
				}
			}

			if ( empty( $languages_present ) ) {
				continue;
			}

			$missing = array_values( array_diff( $known_language_codes, array_keys( $languages_present ) ) );

			if ( ! empty( $missing ) ) {
				$result['incomplete_groups'][] = array(
					'group_index' => $index,
					'present'     => array_keys( $languages_present ),
					'missing'     => $missing,
				);
			}
		}

		return $result;
	}

	/**
	 * Whether an object a source relationship points at still exists.
	 *
	 * @param string $type    'post' or 'term'.
	 * @param string $subtype Post type or taxonomy.
	 * @param int    $id      Object id.
	 * @return bool
	 */
	private function object_exists( $type, $subtype, $id ) {
		if ( 'term' === $type ) {
			$term = get_term( $id, $subtype );

			return ! is_wp_error( $term ) && null !== $term;
		}

		return null !== get_post( $id );
	}
}
