<?php
/**
 * Computes and stores Free structure-check results on save.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Writes `_wakalang_structure_check` after a real post save (issue #715).
 *
 * Like {@see TranslationFreshnessTracker}, this runs on every request type so a
 * REST / block-editor publish is recorded. Comparator and store are constructed
 * lazily so a front-end boot only autoloads this tracker class.
 */
class StructureCheckTracker {

	/**
	 * Translation links repository.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Stored results. Null until first use.
	 *
	 * @var StructureCheckStore|null
	 */
	private $store;

	/**
	 * Fingerprint comparator. Null until first use.
	 *
	 * @var StructureComparator|null
	 */
	private $comparator;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository    $translations Translation links repository.
	 * @param LanguageRepository       $languages    Language registry.
	 * @param StructureCheckStore|null $store        Optional store (tests).
	 * @param StructureComparator|null $comparator   Optional comparator (tests).
	 */
	public function __construct( TranslationRepository $translations, LanguageRepository $languages, ?StructureCheckStore $store = null, ?StructureComparator $comparator = null ) {
		$this->translations = $translations;
		$this->languages    = $languages;
		$this->store        = $store;
		$this->comparator   = $comparator;
	}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'save_post', array( $this, 'handle_save_post' ), 25, 3 );
		add_action( 'wakalang_translation_group_updated', array( $this, 'handle_group_updated' ), 20, 2 );
	}

	/**
	 * React to a real post content save.
	 *
	 * @param int      $post_id Post id.
	 * @param \WP_Post $post    Saved post object.
	 * @param bool     $update  Whether this is an existing post update.
	 * @return void
	 */
	public function handle_save_post( $post_id, $post = null, $update = true ) {
		unset( $update );
		$post_id = (int) $post_id;

		if ( ! $this->should_track( $post_id ) ) {
			return;
		}

		$link = $this->translations->find_for_object( 'post', $post_id );
		if ( null === $link || 'post' !== $link->object_type() ) {
			$this->store()->delete( $post_id );

			return;
		}

		$this->refresh_group( $link->group_id() );
	}

	/**
	 * Refresh every post member of a group after membership changes.
	 *
	 * @param string $group_id   Group id.
	 * @param int[]  $object_ids Current member object ids (unused; membership is re-read).
	 * @return void
	 */
	public function handle_group_updated( $group_id, $object_ids = array() ) {
		unset( $object_ids );
		$this->refresh_group( (string) $group_id );
	}

	/**
	 * Recompute structure-check meta for every non-source post in a group.
	 *
	 * @param string $group_id Group id.
	 * @return void
	 */
	private function refresh_group( $group_id ) {
		if ( '' === $group_id ) {
			return;
		}

		$members = $this->translations->translations_in_group( $group_id );
		$default = $this->languages->default_code();
		$source  = null;

		foreach ( $members as $member ) {
			if ( 'post' === $member->object_type() && $member->language_code() === $default ) {
				$source = $member;
				break;
			}
		}

		if ( null === $source ) {
			return;
		}

		$source_post = get_post( $source->object_id() );
		if ( ! is_object( $source_post ) ) {
			return;
		}

		$prefixes = $this->url_prefixes();

		foreach ( $members as $member ) {
			if ( 'post' !== $member->object_type() ) {
				continue;
			}

			if ( $member->object_id() === $source->object_id() ) {
				$this->store()->delete( $member->object_id() );
				continue;
			}

			if ( apply_filters( 'wakalang_translations_externally_managed', false, $member->object_id() ) ) {
				$this->store()->delete( $member->object_id() );
				continue;
			}

			$this->refresh_member( $member, $source_post, $prefixes );
		}
	}

	/**
	 * Compare one translation against the source and persist the result.
	 *
	 * @param TranslationLink $member     Translation member.
	 * @param object          $source_post Source post object.
	 * @param string[]        $prefixes    Language URL prefixes.
	 * @return void
	 */
	private function refresh_member( TranslationLink $member, $source_post, array $prefixes ) {
		$target = get_post( $member->object_id() );
		if ( ! is_object( $target ) ) {
			$this->store()->delete( $member->object_id() );

			return;
		}

		$source_content = (string) $source_post->post_content;
		$target_content = (string) $target->post_content;

		$findings = $this->comparator()->compare( $source_content, $target_content, $prefixes );
		$this->store()->save( $member->object_id(), $findings );
	}

	/**
	 * Enabled-language URL prefixes used to normalise internal hrefs.
	 *
	 * @return string[]
	 */
	private function url_prefixes() {
		$prefixes = array();
		foreach ( $this->languages->enabled() as $language ) {
			$prefix = $language->url_prefix();
			if ( '' !== $prefix ) {
				$prefixes[] = $prefix;
			}
		}

		return $prefixes;
	}

	/**
	 * Whether the save event is eligible for structure checks.
	 *
	 * @param int $post_id Post id.
	 * @return bool
	 */
	private function should_track( $post_id ) {
		if ( $post_id < 1 ) {
			return false;
		}

		if ( function_exists( 'wp_is_post_autosave' ) && wp_is_post_autosave( $post_id ) ) {
			return false;
		}

		if ( wp_is_post_revision( $post_id ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Lazy store.
	 *
	 * @return StructureCheckStore
	 */
	private function store() {
		if ( null === $this->store ) {
			$this->store = new StructureCheckStore();
		}

		return $this->store;
	}

	/**
	 * Lazy comparator.
	 *
	 * @return StructureComparator
	 */
	private function comparator() {
		if ( null === $this->comparator ) {
			$this->comparator = new StructureComparator();
		}

		return $this->comparator;
	}
}
