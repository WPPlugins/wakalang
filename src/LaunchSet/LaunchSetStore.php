<?php
/**
 * Persisted overseas launch page sets (Issue #759).
 *
 * @package WakaLang
 */

namespace WakaLang\LaunchSet;

defined( 'ABSPATH' ) || exit;

/**
 * Stores named page collections, target languages and readiness check toggles.
 *
 * Non-autoload: read only on the Launch set admin screen.
 */
class LaunchSetStore {

	const OPTION = 'wakalang_launch_sets';

	const MAX_POSTS = 100;

	const MAX_SETS = 20;

	/**
	 * Default diagnostic toggles.
	 *
	 * @return array<string,bool>
	 */
	public static function default_checks() {
		return array(
			'translation'      => true,
			'publish_status'   => true,
			'source_freshness' => true,
			'structure'        => true,
			'links'            => true,
			'seo'              => false,
		);
	}

	/**
	 * In-memory option cache.
	 *
	 * @var array<string,mixed>|null
	 */
	private $cache = null;

	/**
	 * Full persisted document.
	 *
	 * @return array{active_id:string,sets:array<string,array<string,mixed>>}
	 */
	public function all() {
		if ( null === $this->cache ) {
			$saved       = get_option( self::OPTION, array() );
			$this->cache = is_array( $saved ) ? $saved : array();
		}

		if ( ! isset( $this->cache['sets'] ) || ! is_array( $this->cache['sets'] ) ) {
			$this->cache['sets'] = array();
		}

		if ( ! isset( $this->cache['active_id'] ) || ! is_string( $this->cache['active_id'] ) ) {
			$this->cache['active_id'] = '';
		}

		return $this->cache;
	}

	/**
	 * All sets sorted by name.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function list_sets() {
		$sets = $this->all()['sets'];
		$rows = array_values( $sets );
		usort(
			$rows,
			static function ( $a, $b ) {
				$an = isset( $a['name'] ) ? (string) $a['name'] : '';
				$bn = isset( $b['name'] ) ? (string) $b['name'] : '';

				return strcasecmp( $an, $bn );
			}
		);

		return $rows;
	}

	/**
	 * Fetch one set by id.
	 *
	 * @param string $id Set id.
	 * @return array<string,mixed>|null
	 */
	public function get( $id ) {
		$id = sanitize_key( (string) $id );
		if ( '' === $id ) {
			return null;
		}

		$set = $this->all()['sets'][ $id ] ?? null;

		return is_array( $set ) ? $set : null;
	}

	/**
	 * Active set for the screen, falling back to the first saved set.
	 *
	 * @return array<string,mixed>|null
	 */
	public function active() {
		$doc = $this->all();
		$id  = (string) $doc['active_id'];
		if ( '' !== $id && isset( $doc['sets'][ $id ] ) ) {
			return $doc['sets'][ $id ];
		}

		foreach ( $doc['sets'] as $set ) {
			return $set;
		}

		return null;
	}

	/**
	 * Mark one set as the active set.
	 *
	 * @param string $id Set id.
	 * @return bool
	 */
	public function set_active( $id ) {
		$id = sanitize_key( (string) $id );
		if ( '' === $id || ! isset( $this->all()['sets'][ $id ] ) ) {
			return false;
		}

		$doc                 = $this->all();
		$doc['active_id']    = $id;
		$this->cache         = $doc;
		$this->cache['sets'] = $doc['sets'];

		return update_option( self::OPTION, $doc, false );
	}

	/**
	 * Create or replace one set.
	 *
	 * @param array<string,mixed> $input Raw input.
	 * @return array<string,mixed>|\WP_Error Sanitized set.
	 */
	public function save( array $input ) {
		$doc  = $this->all();
		$sets = $doc['sets'];

		$id = isset( $input['id'] ) ? sanitize_key( (string) $input['id'] ) : '';
		if ( '' === $id ) {
			$id = 'set_' . dechex( random_int( 0, 0x7fffffff ) );
		}

		if ( ! isset( $sets[ $id ] ) && count( $sets ) >= self::MAX_SETS ) {
			return new \WP_Error(
				'wakalang_launch_set_limit',
				__( 'Too many launch sets. Delete one before adding another.', 'wakalang' )
			);
		}

		$name = isset( $input['name'] ) ? sanitize_text_field( (string) $input['name'] ) : '';
		if ( '' === $name ) {
			return new \WP_Error(
				'wakalang_launch_set_name_required',
				__( 'Launch set name is required.', 'wakalang' )
			);
		}

		$post_ids = $this->sanitize_post_ids( isset( $input['post_ids'] ) ? $input['post_ids'] : array() );
		if ( empty( $post_ids ) ) {
			return new \WP_Error(
				'wakalang_launch_set_posts_required',
				__( 'Add at least one page to the launch set.', 'wakalang' )
			);
		}

		$languages = $this->sanitize_languages( isset( $input['languages'] ) ? $input['languages'] : array() );
		if ( empty( $languages ) ) {
			return new \WP_Error(
				'wakalang_launch_set_languages_required',
				__( 'Select at least one target language.', 'wakalang' )
			);
		}

		$checks = $this->sanitize_checks( isset( $input['checks'] ) ? $input['checks'] : array() );

		$set = array(
			'id'        => $id,
			'name'      => $name,
			'post_ids'  => $post_ids,
			'languages' => $languages,
			'checks'    => $checks,
			'updated'   => gmdate( 'Y-m-d H:i:s' ),
		);

		$sets[ $id ]      = $set;
		$doc['sets']      = $sets;
		$doc['active_id'] = $id;
		$this->cache      = $doc;

		update_option( self::OPTION, $doc, false );

		return $set;
	}

	/**
	 * Delete one saved set.
	 *
	 * @param string $id Set id.
	 * @return bool
	 */
	public function delete( $id ) {
		$id = sanitize_key( (string) $id );
		if ( '' === $id || ! isset( $this->all()['sets'][ $id ] ) ) {
			return false;
		}

		$doc = $this->all();
		unset( $doc['sets'][ $id ] );
		if ( $doc['active_id'] === $id ) {
			$doc['active_id'] = '';
			foreach ( $doc['sets'] as $remaining ) {
				$doc['active_id'] = isset( $remaining['id'] ) ? sanitize_key( (string) $remaining['id'] ) : '';
				break;
			}
		}

		$this->cache = $doc;

		return update_option( self::OPTION, $doc, false );
	}

	/**
	 * Normalize a post id list.
	 *
	 * @param mixed $raw Raw post ids.
	 * @return int[]
	 */
	private function sanitize_post_ids( $raw ) {
		if ( is_string( $raw ) ) {
			$raw = preg_split( '/[\s,]+/', $raw, -1, PREG_SPLIT_NO_EMPTY );
		}

		if ( ! is_array( $raw ) ) {
			return array();
		}

		$ids = array();
		foreach ( $raw as $value ) {
			$id = (int) $value;
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}

		$ids = array_values( array_unique( $ids ) );

		return array_slice( $ids, 0, self::MAX_POSTS );
	}

	/**
	 * Normalize target language codes.
	 *
	 * @param mixed $raw Raw language codes.
	 * @return string[]
	 */
	private function sanitize_languages( $raw ) {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$codes = array();
		foreach ( $raw as $code ) {
			$code = sanitize_key( (string) $code );
			if ( '' !== $code ) {
				$codes[] = $code;
			}
		}

		return array_values( array_unique( $codes ) );
	}

	/**
	 * Normalize readiness check toggles.
	 *
	 * @param mixed $raw Raw checks map.
	 * @return array<string,bool>
	 */
	private function sanitize_checks( $raw ) {
		$defaults = self::default_checks();
		if ( ! is_array( $raw ) ) {
			return $defaults;
		}

		$checks = array();
		foreach ( $defaults as $key => $default ) {
			$checks[ $key ] = ! empty( $raw[ $key ] );
		}

		return $checks;
	}
}
