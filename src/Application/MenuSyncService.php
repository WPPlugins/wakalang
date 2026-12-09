<?php
/**
 * Classic nav-menu sync: generates / updates per-language menus from a source menu.
 *
 * @package WakaLang
 */

namespace WakaLang\Application;

use WakaLang\Infrastructure\MenuLocations;
use WakaLang\Language\LanguageRepository;
use WakaLang\Routing\LinkLocalizer;
use WakaLang\Routing\UrlBuilder;
use WakaLang\Routing\UrlPrefixParser;
use WakaLang\Translation\MenuTargetResolver;
use WakaLang\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * The "Menu sync" engine for classic nav menus (Issue #716).
 *
 * Takes one source menu (the default-language menu, hand-built) and, per
 * target language, creates or updates a mirror menu with the same hierarchy.
 * For each source item:
 * - `post_type` / `taxonomy` items are re-pointed at the translation group's
 *   member in the target language; when no translation exists the source
 *   object is kept and the front-end filters apply the configured
 *   `fallback_mode` at render time (a generated link can never be hidden,
 *   mirroring {@see \WakaLang\Translation\TranslationUrlFilter}).
 * - `custom` links are prefix-swapped with the front-end localizer's
 *   exclusion policy (external links, anchors, mailto:, reserved paths stay
 *   untouched).
 * - Labels are copied from the source through the `wakalang_menu_sync_label`
 *   filter (the Pro AI hook-in), and the label last written is recorded in
 *   item meta: a re-run only relabels an item whose label still equals the
 *   recorded one, so hand-edited labels survive every re-run.
 *
 * Re-runs are diffs: matching is keyed by the recorded source-item id
 * (`_wakalang_sync_source` meta) — vanished source items delete their mirror,
 * new source items are added, and parent/order changes are applied. Items the
 * user created inside a generated menu carry no source marker and are never
 * touched.
 *
 * Linked translations (W11): when the source menu already has a translation in
 * the target language — a `nav_menu` term in the same translation group, e.g.
 * the per-language menus a WPML / Polylang migration imported — that menu is
 * used as-is. Nothing is created and its items are never touched (they carry
 * no source marker, so syncing would duplicate them); the plan only proposes
 * assigning it to the source menu's theme locations. A linked translation takes
 * precedence over a menu this sync generated earlier.
 */
class MenuSyncService {

	const SOURCE_META = '_wakalang_sync_source';
	const LABEL_META  = '_wakalang_sync_label';
	const MAP_OPTION  = 'wakalang_menu_sync_map';

	/**
	 * Plan mode: the target menu is generated and item-synced by this service.
	 */
	const MODE_SYNC = 'sync';

	/**
	 * Plan mode: the target menu is an existing translation of the source menu
	 * (same translation group); it is assigned, never modified.
	 */
	const MODE_LINKED = 'linked';

	/**
	 * Translation links repository (linked-menu lookup).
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
	 * Per-language menu assignment store (assignment proposal / apply).
	 *
	 * @var MenuLocations
	 */
	private $menu_locations;

	/**
	 * Per-language target resolver.
	 *
	 * @var MenuTargetResolver
	 */
	private $resolver;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository $translations   Translation links repository.
	 * @param LanguageRepository    $languages      Language registry.
	 * @param MenuLocations         $menu_locations Per-language menu assignments.
	 * @param UrlBuilder            $builder        URL builder (prefix swapper).
	 * @param UrlPrefixParser       $parser         Prefix parser (localizer input).
	 */
	public function __construct( TranslationRepository $translations, LanguageRepository $languages, MenuLocations $menu_locations, UrlBuilder $builder, UrlPrefixParser $parser ) {
		$this->translations   = $translations;
		$this->languages      = $languages;
		$this->menu_locations = $menu_locations;
		$this->resolver       = new MenuTargetResolver( $translations, $languages, new LinkLocalizer( $builder, $parser ) );
	}

	/**
	 * The candidate source menus, with an item count each.
	 *
	 * @return array<int,array<string,mixed>> `{ id, name, items }` per menu.
	 */
	public function menus() {
		$menus = array();

		foreach ( wp_get_nav_menus() as $menu ) {
			$menu_id = (int) $menu->term_id;
			$items   = wp_get_nav_menu_items( $menu_id );

			$menus[] = array(
				'id'    => $menu_id,
				'name'  => (string) $menu->name,
				'items' => is_array( $items ) ? count( $items ) : 0,
			);
		}

		return $menus;
	}

	/**
	 * The generated target menu id recorded for a source menu + language, or 0.
	 *
	 * @param int    $source_menu_id Source menu id.
	 * @param string $code           Language code.
	 * @return int
	 */
	public function mapped_menu_id( $source_menu_id, $code ) {
		$saved = get_option( self::MAP_OPTION, array() );
		$key   = (string) (int) $source_menu_id;

		if ( ! is_array( $saved ) || ! isset( $saved[ $key ][ (string) $code ] ) ) {
			return 0;
		}

		$menu_id = (int) $saved[ $key ][ (string) $code ];

		// A menu deleted by hand must read as "not generated yet" so the next
		// run creates a fresh one instead of writing into a dead term.
		return wp_get_nav_menu_object( $menu_id ) ? $menu_id : 0;
	}

	/**
	 * The menu linked to the source menu as its translation in a language, or 0.
	 *
	 * Reads the source menu's translation group (`term` links) and returns the
	 * member for `$code` when it is a live nav menu other than the source.
	 *
	 * @param int    $source_menu_id Source menu id.
	 * @param string $code           Language code.
	 * @return int
	 */
	public function linked_menu_id( $source_menu_id, $code ) {
		$source_menu_id = (int) $source_menu_id;
		$link           = $this->translations->find_for_object( 'term', $source_menu_id );

		if ( null === $link ) {
			return 0;
		}

		$member = $this->translations->find_in_group_by_language( $link->group_id(), 'term', (string) $code );

		if ( null === $member ) {
			return 0;
		}

		$menu_id = (int) $member->object_id();

		if ( $menu_id <= 0 || $menu_id === $source_menu_id ) {
			return 0;
		}

		// wp_get_nav_menu_object() only resolves `nav_menu` terms, so a group
		// member of another taxonomy (or a deleted menu) never qualifies.
		return wp_get_nav_menu_object( $menu_id ) ? $menu_id : 0;
	}

	/**
	 * Build the change plan for one source menu and a set of target languages.
	 *
	 * Pure read-only: nothing is created, updated or deleted. The plan is what
	 * the dry-run renders and what {@see execute()} applies.
	 *
	 * @param int              $source_menu_id Source (default-language) menu id.
	 * @param array<int,mixed> $requested_codes Raw target language codes (allowlisted internally).
	 * @return array<string,mixed> Report, or `{ 'error' => 'missing_source' }`.
	 */
	public function plan( $source_menu_id, array $requested_codes ) {
		$source_menu_id = (int) $source_menu_id;
		$source         = wp_get_nav_menu_object( $source_menu_id );
		$codes          = $this->resolver->filter_target_codes( $requested_codes );

		if ( ! $source ) {
			return array(
				'error'     => 'missing_source',
				'languages' => array(),
			);
		}

		$source_items = wp_get_nav_menu_items( $source_menu_id );
		$source_items = is_array( $source_items ) ? $source_items : array();
		$source_name  = (string) $source->name;

		$report = array(
			'error'       => '',
			'source'      => array(
				'id'        => $source_menu_id,
				'name'      => $source_name,
				'locations' => $this->locations_of( $source_menu_id ),
			),
			'languages'   => array(),
			'suggestions' => array(),
		);

		foreach ( $codes as $code ) {
			$report['languages'][] = $this->plan_language( $source_menu_id, (string) $code, $source_name, $source_items );
		}

		$report['suggestions'] = $this->suggestion_rows( $report, 0 );

		return $report;
	}

	/**
	 * Apply the plan for one source menu, and optionally write the assignment
	 * suggestions into {@see MenuLocations}.
	 *
	 * The plan is re-computed inside the same request, then applied, so the
	 * report a caller shows matches what actually happened.
	 *
	 * @param int              $source_menu_id Source menu id.
	 * @param array<int,mixed> $requested_codes Raw target language codes.
	 * @param bool             $assign          Write the assignment suggestions.
	 * @return array<string,mixed> Report with `applied` counts merged in, or `{ 'error' => … }`.
	 */
	public function execute( $source_menu_id, array $requested_codes, $assign = false ) {
		$report = $this->plan( $source_menu_id, $requested_codes );

		if ( '' !== (string) $report['error'] ) {
			return $report;
		}

		$source_menu_id = (int) $source_menu_id;
		$source_name    = (string) $report['source']['name'];

		$map   = get_option( self::MAP_OPTION, array() );
		$map   = is_array( $map ) ? $map : array();
		$key   = (string) $source_menu_id;
		$entry = isset( $map[ $key ] ) && is_array( $map[ $key ] ) ? $map[ $key ] : array();
		$dirty = false;

		$source_items = wp_get_nav_menu_items( $source_menu_id );
		$source_items = is_array( $source_items ) ? $source_items : array();

		foreach ( $report['languages'] as $index => $plan ) {
			$code = (string) $plan['code'];

			if ( self::MODE_LINKED === $plan['mode'] ) {
				// The existing translation is used as-is: nothing to write.
				$report['languages'][ $index ]['applied'] = array(
					'added'       => 0,
					'updated'     => 0,
					'deleted'     => 0,
					'labels_kept' => 0,
					'unresolved'  => 0,
				);

				continue;
			}

			$menu_id = $this->mapped_menu_id( $source_menu_id, $code );

			if ( $menu_id <= 0 ) {
				$menu_id = $this->create_menu( $source_name, $code );

				if ( $menu_id <= 0 ) {
					$report['languages'][ $index ]['applied'] = array(
						'added'       => 0,
						'updated'     => 0,
						'deleted'     => 0,
						'labels_kept' => 0,
						'unresolved'  => 0,
						'error'       => 'create_menu_failed',
					);

					continue;
				}

				$entry[ $code ] = $menu_id;
				$dirty          = true;
			}

			$report['languages'][ $index ]['menu_id'] = $menu_id;
			$report['languages'][ $index ]['created'] = $plan['menu_id'] <= 0;
			$report['languages'][ $index ]['applied'] = $this->apply_items( $menu_id, $code, $source_items );
		}

		if ( $dirty ) {
			$map[ $key ] = $entry;
			update_option( self::MAP_OPTION, $map, true );
		}

		$report['suggestions'] = $this->suggestion_rows( $report, 1 );

		if ( ! empty( $assign ) ) {
			$report['assignments'] = $this->apply_assignments( $report['suggestions'] );
		}

		return $report;
	}

	/**
	 * The plan for one target language: create-or-update plus per-item actions.
	 *
	 * @param int              $source_menu_id Source menu id.
	 * @param string           $code           Target language code.
	 * @param string           $source_name    Source menu name.
	 * @param array<int,mixed> $source_items   Set-up source menu items.
	 * @return array<string,mixed>
	 */
	private function plan_language( $source_menu_id, $code, $source_name, array $source_items ) {
		$linked_id = $this->linked_menu_id( $source_menu_id, $code );

		if ( $linked_id > 0 ) {
			return $this->linked_plan( $code, $linked_id );
		}

		$menu_id = $this->mapped_menu_id( $source_menu_id, $code );
		$menu    = $menu_id > 0 ? wp_get_nav_menu_object( $menu_id ) : false;

		$plan = array(
			'code'       => $code,
			'mode'       => self::MODE_SYNC,
			'menu_id'    => $menu_id,
			'menu_name'  => $menu ? (string) $menu->name : $this->target_menu_name( $source_name, $code ),
			'created'    => false === $menu,
			'items'      => array(),
			'counts'     => array(
				'add'       => 0,
				'update'    => 0,
				'delete'    => 0,
				'unchanged' => 0,
			),
			'unresolved' => 0,
		);

		$target_by_source = false === $menu ? array() : $this->synced_items_of( $menu_id );
		$seen_sources     = array();
		$source_by_target = array();
		foreach ( $target_by_source as $source_id => $target_item ) {
			$source_by_target[ isset( $target_item->ID ) ? (int) $target_item->ID : 0 ] = (int) $source_id;
		}

		foreach ( $source_items as $source_item ) {
			$source_id = isset( $source_item->ID ) ? (int) $source_item->ID : 0;

			if ( $source_id <= 0 ) {
				continue;
			}

			$seen_sources[ $source_id ] = true;
			$target                     = isset( $target_by_source[ $source_id ] ) ? $target_by_source[ $source_id ] : null;
			$action                     = $this->item_action( $source_item, $code, $target );
			$planning                   = null !== $target ? 'update' : 'add';

			if ( null !== $target && $this->item_is_unchanged( $target, $action ) ) {
				$planning = 'unchanged';
			}

			$parent               = isset( $source_item->menu_item_parent ) ? (int) $source_item->menu_item_parent : 0;
			$order                = isset( $source_item->menu_order ) ? (int) $source_item->menu_order : 0;
			$old_parent           = null !== $target ? (int) ( isset( $target->menu_item_parent ) ? $target->menu_item_parent : 0 ) : 0;
			$old_source_parent    = isset( $source_by_target[ $old_parent ] ) ? $source_by_target[ $old_parent ] : 0;
			$action['before']     = null !== $target ? array(
				'label'     => (string) ( isset( $target->title ) ? $target->title : '' ),
				'url'       => (string) ( isset( $target->url ) ? $target->url : '' ),
				'object_id' => 'custom' === $action['type'] ? 0 : (int) ( isset( $target->object_id ) ? $target->object_id : 0 ),
				'position'  => (int) ( isset( $target->menu_order ) ? $target->menu_order : 0 ),
				'parent'    => $old_source_parent,
			) : array();
			$action['label_kept'] = null !== $target && $this->label_was_hand_edited( $target, (string) $action['title'] );
			$action['title']      = null !== $target ? $this->hand_kept_label( $target, (string) $action['title'] ) : $action['title'];
			$action['after']      = array(
				'label'     => $action['title'],
				'url'       => '' !== $action['url'] ? $action['url'] : $this->object_url( $source_item, (int) $action['object_id'] ),
				'object_id' => $action['object_id'],
				'position'  => $order,
				'parent'    => $parent,
			);
			if ( null !== $target && ( (int) ( isset( $target->menu_order ) ? $target->menu_order : 0 ) !== $order || $old_source_parent !== $parent || ( $old_parent > 0 && 0 === $old_source_parent ) ) ) {
				$planning = 'update';
			}
			$action['action'] = $planning;

			if ( false === $action['resolved'] ) {
				++$plan['unresolved'];
			}

			++$plan['counts'][ 'unchanged' === $planning ? 'unchanged' : ( 'add' === $planning ? 'add' : 'update' ) ];
			$plan['items'][] = $action;
		}

		foreach ( $target_by_source as $source_id => $target_item ) {
			if ( isset( $seen_sources[ $source_id ] ) ) {
				continue;
			}

			++$plan['counts']['delete'];
			$plan['items'][] = array(
				'action'         => 'delete',
				'source_item_id' => (int) $source_id,
				'item_id'        => isset( $target_item->ID ) ? (int) $target_item->ID : 0,
				'title'          => isset( $target_item->title ) ? (string) $target_item->title : '',
				'resolved'       => true,
				'before'         => array(
					'label'    => (string) ( isset( $target_item->title ) ? $target_item->title : '' ),
					'url'      => (string) ( isset( $target_item->url ) ? $target_item->url : '' ),
					'position' => (int) ( isset( $target_item->menu_order ) ? $target_item->menu_order : 0 ),
					'parent'   => (int) ( isset( $target_item->menu_item_parent ) ? $target_item->menu_item_parent : 0 ),
				),
				'after'          => array(),
			);
		}

		foreach ( $menu_id > 0 ? (array) wp_get_nav_menu_items( $menu_id ) : array() as $item ) {
			if ( (int) get_post_meta( (int) $item->ID, self::SOURCE_META, true ) <= 0 ) {
				$plan['items'][] = array(
					'action'     => 'keep',
					'title'      => (string) $item->title,
					'user_added' => true,
					'before'     => array( 'url' => (string) $item->url ),
					'after'      => array( 'url' => (string) $item->url ),
				);
			}
		}

		return $plan;
	}

	/**
	 * The plan for a language whose menu is an existing linked translation.
	 *
	 * No item actions: the linked menu's items are listed as `keep` so the
	 * preview shows what will be displayed, and nothing is ever written to it.
	 *
	 * @param string $code    Target language code.
	 * @param int    $menu_id Linked translation menu id.
	 * @return array<string,mixed>
	 */
	private function linked_plan( $code, $menu_id ) {
		$menu  = wp_get_nav_menu_object( $menu_id );
		$items = array();

		foreach ( (array) wp_get_nav_menu_items( $menu_id ) as $item ) {
			if ( ! is_object( $item ) ) {
				continue;
			}

			$url     = (string) ( isset( $item->url ) ? $item->url : '' );
			$items[] = array(
				'action' => 'keep',
				'title'  => (string) ( isset( $item->title ) ? $item->title : '' ),
				'before' => array( 'url' => $url ),
				'after'  => array( 'url' => $url ),
			);
		}

		return array(
			'code'       => $code,
			'mode'       => self::MODE_LINKED,
			'menu_id'    => (int) $menu_id,
			'menu_name'  => $menu ? (string) $menu->name : '',
			'created'    => false,
			'items'      => $items,
			'counts'     => array(
				'add'       => 0,
				'update'    => 0,
				'delete'    => 0,
				'unchanged' => 0,
			),
			'unresolved' => 0,
		);
	}

	/**
	 * The planned resolution for one source item against its target item.
	 *
	 * @param object      $source_item Set-up source menu item.
	 * @param string      $code        Target language code.
	 * @param object|null $target_item Current target item, or null when absent.
	 * @return array<string,mixed>
	 */
	private function item_action( $source_item, $code, $target_item ) {
		$source_id  = isset( $source_item->ID ) ? (int) $source_item->ID : 0;
		$type       = isset( $source_item->type ) ? (string) $source_item->type : 'custom';
		$source_url = isset( $source_item->url ) ? (string) $source_item->url : '';
		$label      = $this->filter_label( isset( $source_item->title ) ? (string) $source_item->title : '', $source_id, $code );

		$action = array(
			'source_item_id' => $source_id,
			'item_id'        => null !== $target_item && isset( $target_item->ID ) ? (int) $target_item->ID : 0,
			'title'          => $label,
			'type'           => $type,
			'object'         => isset( $source_item->object ) ? (string) $source_item->object : '',
			'resolved'       => true,
		);

		if ( 'custom' === $type ) {
			$action['url']       = $this->resolver->localize_url( $source_url, $code );
			$action['object_id'] = 0;

			return $action;
		}

		$object_type = 'taxonomy' === $type ? 'term' : 'post';
		$object_id   = isset( $source_item->object_id ) ? (int) $source_item->object_id : 0;
		$target_id   = $this->resolver->target_object_id( $object_type, $object_id, $code );

		if ( $target_id > 0 ) {
			$action['object_id'] = $target_id;
			$action['url']       = '';
		} else {
			$action['resolved']  = false;
			$action['object_id'] = $object_id;
			$action['url']       = $source_url;
		}

		return $action;
	}

	/**
	 * Resolve a planned object link without changing the menu item.
	 *
	 * @param object $source Source item.
	 * @param int    $id Object id.
	 * @return string
	 */
	private function object_url( $source, $id ) {
		$url = isset( $source->type ) && 'taxonomy' === (string) $source->type ? get_term_link( $id, isset( $source->object ) ? (string) $source->object : '' ) : get_permalink( $id );
		return is_wp_error( $url ) ? '' : (string) $url;
	}

	/**
	 * Whether a target item already matches the planned resolution.
	 *
	 * @param object              $target_item Current target item.
	 * @param array<string,mixed> $action      Planned action data.
	 * @return bool
	 */
	private function item_is_unchanged( $target_item, array $action ) {
		if ( ( isset( $target_item->type ) ? (string) $target_item->type : '' ) !== $action['type'] || ( isset( $target_item->object ) ? (string) $target_item->object : '' ) !== $action['object'] ) {
			return false;
		}
		$label = $this->hand_kept_label( $target_item, (string) $action['title'] );

		if ( (string) ( isset( $target_item->title ) ? $target_item->title : '' ) !== $label ) {
			return false;
		}

		if ( 'custom' !== $action['type'] && isset( $action['object_id'] ) && ( isset( $target_item->object_id ) ? (int) $target_item->object_id : 0 ) !== (int) $action['object_id'] ) {
			return false;
		}

		if ( isset( $action['url'] ) && '' !== (string) $action['url'] && (string) ( isset( $target_item->url ) ? $target_item->url : '' ) !== (string) $action['url'] ) {
			return false;
		}

		return true;
	}

	/**
	 * A generated menu's items indexed by their recorded source-item id.
	 *
	 * @param int $menu_id Generated menu id.
	 * @return array<int,object> Source-item-id => target item.
	 */
	private function synced_items_of( $menu_id ) {
		$items  = wp_get_nav_menu_items( $menu_id );
		$items  = is_array( $items ) ? $items : array();
		$synced = array();

		foreach ( $items as $item ) {
			$source_id = (int) get_post_meta( (int) $item->ID, self::SOURCE_META, true );

			if ( $source_id > 0 ) {
				$synced[ $source_id ] = $item;
			}
		}

		return $synced;
	}

	/**
	 * The theme menu locations the source menu is assigned to.
	 *
	 * @param int $menu_id Source menu id.
	 * @return array<int,string>
	 */
	private function locations_of( $menu_id ) {
		$locations = array();

		foreach ( get_nav_menu_locations() as $location => $assigned ) {
			if ( (int) $assigned === $menu_id ) {
				$locations[] = (string) $location;
			}
		}

		return $locations;
	}

	/**
	 * Assignment proposal rows: every location where the source menu is
	 * assigned but the language has no assignment of its own yet.
	 *
	 * @param array<string,mixed> $report Plan report.
	 * @param int                 $pass   0 = plan pass (no real menu ids yet),
	 *                                    1 = execute pass (real ids available).
	 * @return array<int,array<string,mixed>> `{ location, code, menu_id, linked, menu_name }` rows.
	 */
	private function suggestion_rows( array $report, $pass ) {
		$rows = array();

		if ( empty( $report['source']['locations'] ) ) {
			return $rows;
		}

		foreach ( $report['languages'] as $plan ) {
			$linked = isset( $plan['mode'] ) && self::MODE_LINKED === $plan['mode'];
			// A linked translation's id is known on the plan pass already; a
			// generated menu's id only once it has been created.
			$menu_id = ( 1 === $pass || $linked ) ? (int) $plan['menu_id'] : 0;

			if ( 1 === $pass && $menu_id <= 0 ) {
				continue;
			}

			foreach ( $report['source']['locations'] as $location ) {
				$current = $this->menu_locations->get( (string) $location, (string) $plan['code'] );

				if ( null !== $current && $current === $menu_id ) {
					continue;
				}

				$rows[] = array(
					'location'  => (string) $location,
					'code'      => (string) $plan['code'],
					'menu_id'   => $menu_id,
					'linked'    => $linked,
					'menu_name' => isset( $plan['menu_name'] ) ? (string) $plan['menu_name'] : '',
				);
			}
		}

		return $rows;
	}

	/**
	 * Write the accepted suggestions into the MenuLocations option.
	 *
	 * @param array<int,array<string,mixed>> $suggestions `{ location, code, menu_id }` rows.
	 * @return int Assignments written.
	 */
	private function apply_assignments( array $suggestions ) {
		$written = 0;
		$all     = $this->menu_locations->get_all();
		$dirty   = false;

		foreach ( $suggestions as $suggestion ) {
			$location = (string) $suggestion['location'];
			$code     = (string) $suggestion['code'];
			$menu_id  = (int) $suggestion['menu_id'];

			if ( '' === $location || '' === $code || $menu_id <= 0 ) {
				continue;
			}

			if ( ! isset( $all[ $location ] ) ) {
				$all[ $location ] = array();
			}

			if ( isset( $all[ $location ][ $code ] ) && (int) $all[ $location ][ $code ] === $menu_id ) {
				continue;
			}

			$all[ $location ][ $code ] = $menu_id;
			++$written;
			$dirty = true;
		}

		if ( $dirty ) {
			$sanitized = $this->menu_locations->sanitize(
				$all,
				array_keys( get_registered_nav_menus() ),
				$this->language_codes()
			);

			update_option( MenuLocations::OPTION, $sanitized, true );
		}

		return $written;
	}

	/**
	 * The allowed language codes for the MenuLocations sanitizer.
	 *
	 * @return array<int,string>
	 */
	private function language_codes() {
		$codes = array();
		foreach ( $this->languages->rows() as $row ) {
			$codes[] = (string) $row['code'];
		}

		return $codes;
	}

	/**
	 * Create the generated menu for one language.
	 *
	 * @param string $source_name Source menu name.
	 * @param string $code        Target language code.
	 * @return int New menu id, or 0 on failure.
	 */
	private function create_menu( $source_name, $code ) {
		$created = wp_create_nav_menu( $this->target_menu_name( $source_name, $code ) );

		if ( is_wp_error( $created ) ) {
			return 0;
		}

		return (int) $created;
	}

	/**
	 * The generated menu's name: the source name plus the language code.
	 *
	 * @param string $source_name Source menu name.
	 * @param string $code        Target language code.
	 * @return string
	 */
	private function target_menu_name( $source_name, $code ) {
		return trim( (string) $source_name ) . ' (' . (string) $code . ')';
	}

	/**
	 * Apply the per-language plan in source order.
	 *
	 * @param int              $menu_id      Target (generated) menu id.
	 * @param string           $code         Target language code.
	 * @param array<int,mixed> $source_items Set-up source menu items.
	 * @return array<string,int> `{ added, updated, deleted, labels_kept, unresolved }`.
	 */
	private function apply_items( $menu_id, $code, array $source_items ) {
		$applied = array(
			'added'       => 0,
			'updated'     => 0,
			'deleted'     => 0,
			'labels_kept' => 0,
			'unresolved'  => 0,
		);

		$existing   = $this->synced_items_of( $menu_id );
		$source_ids = array();
		$target_ids = array();

		foreach ( $source_items as $source_item ) {
			$source_id = isset( $source_item->ID ) ? (int) $source_item->ID : 0;

			if ( $source_id <= 0 ) {
				continue;
			}

			$source_ids[ $source_id ] = true;

			$target = isset( $existing[ $source_id ] ) ? $existing[ $source_id ] : null;
			$type   = isset( $source_item->type ) ? (string) $source_item->type : 'custom';
			$action = $this->item_action( $source_item, $code, $target );

			$label       = (string) $action['title'];
			$hand_edited = null !== $target && $this->label_was_hand_edited( $target, $label );

			if ( $hand_edited ) {
				$label = $this->hand_kept_label( $target, $label );
				++$applied['labels_kept'];
			}

			$parent        = isset( $source_item->menu_item_parent ) ? (int) $source_item->menu_item_parent : 0;
			$target_parent = isset( $target_ids[ $parent ] ) ? (int) $target_ids[ $parent ] : 0;

			$args = array(
				'menu-item-title'     => $label,
				'menu-item-status'    => 'publish',
				'menu-item-parent-id' => $target_parent,
				'menu-item-position'  => isset( $source_item->menu_order ) ? (int) $source_item->menu_order : 0,
			);

			if ( 'custom' === $type ) {
				$args['menu-item-type']      = 'custom';
				$args['menu-item-object']    = '';
				$args['menu-item-object-id'] = 0;
				$args['menu-item-url']       = (string) $action['url'];
			} else {
				$args['menu-item-type']      = $type;
				$args['menu-item-object']    = isset( $source_item->object ) ? (string) $source_item->object : '';
				$args['menu-item-object-id'] = (int) $action['object_id'];

				if ( $action['resolved'] ) {
					// Re-pointed at the translated object: let WordPress resolve
					// its own permalink instead of copying the source URL.
					$args['menu-item-url'] = '';
				} else {
					$args['menu-item-url'] = (string) $action['url'];
				}
			}

			if ( null === $target ) {
				$created = wp_update_nav_menu_item( $menu_id, 0, $args );
				$created = is_wp_error( $created ) ? 0 : (int) $created;

				if ( $created <= 0 ) {
					continue;
				}

				$target_id = $created;
				++$applied['added'];
			} else {
				$target_id = (int) $target->ID;

				if ( $this->item_matches( $target, $args, $type ) ) {
					$target_ids[ $source_id ] = $target_id;

					continue;
				}

				$updated = wp_update_nav_menu_item( $menu_id, $target_id, $args );

				if ( is_wp_error( $updated ) || 0 === (int) $updated ) {
					$target_ids[ $source_id ] = $target_id;

					continue;
				}

				++$applied['updated'];
			}

			if ( 'custom' !== $type && false === $action['resolved'] ) {
				++$applied['unresolved'];
			}

			update_post_meta( $target_id, self::SOURCE_META, $source_id );

			if ( ! $hand_edited ) {
				update_post_meta( $target_id, self::LABEL_META, $label );
			}

			$target_ids[ $source_id ] = $target_id;
		}

		foreach ( $existing as $source_id => $target_item ) {
			if ( isset( $source_ids[ $source_id ] ) ) {
				continue;
			}

			if ( wp_delete_post( (int) $target_item->ID, true ) ) {
				++$applied['deleted'];
			}
		}

		return $applied;
	}

	/**
	 * The label filter (the Pro AI hook-in).
	 *
	 * @param string $label          Source label.
	 * @param int    $source_item_id Source nav-menu-item id.
	 * @param string $code           Target language code.
	 * @return string
	 */
	private function filter_label( $label, $source_item_id, $code ) {
		/**
		 * Filters a generated menu item's label.
		 *
		 * The Free plugin copies the source label; an add-on (WakaLang Pro) may
		 * translate it here. `$source_item_id` is the source nav-menu-item id,
		 * `$code` the target language.
		 *
		 * @since 0.6.23
		 *
		 * @param string $label          Copied source label.
		 * @param int    $source_item_id Source nav-menu-item id.
		 * @param string $code           Target language code.
		 */
		return (string) apply_filters( 'wakalang_menu_sync_label', (string) $label, (int) $source_item_id, (string) $code );
	}

	/**
	 * The label a re-run keeps when the current label was hand-edited.
	 *
	 * A missing `_wakalang_sync_label` record counts as hand-edited: the safe
	 * side of the diff is to leave a label this sync never wrote alone.
	 *
	 * @param object $target_item Target menu item.
	 * @param string $synced_label Label the sync would write.
	 * @return string The label to keep (the current one when edited).
	 */
	private function hand_kept_label( $target_item, $synced_label ) {
		$recorded = (string) get_post_meta( (int) $target_item->ID, self::LABEL_META, true );
		$current  = (string) ( isset( $target_item->title ) ? $target_item->title : '' );

		if ( '' === $recorded || $recorded !== $current ) {
			return $current;
		}

		return $synced_label;
	}

	/**
	 * Whether a target item already matches the desired menu-item args.
	 *
	 * Object-linked items resolve their URL from the linked object at render
	 * time, so the stored URL is deliberately not compared for them.
	 *
	 * @param object              $target_item Current target item (set-up fields).
	 * @param array<string,mixed> $args        Desired `menu-item-*` args.
	 * @param string              $type        Source item type.
	 * @return bool
	 */
	private function item_matches( $target_item, array $args, $type ) {
		$current_title = (string) ( isset( $target_item->title ) ? $target_item->title : '' );

		if ( $current_title !== (string) $args['menu-item-title'] ) {
			return false;
		}

		if ( (int) ( isset( $target_item->menu_item_parent ) ? $target_item->menu_item_parent : 0 ) !== (int) $args['menu-item-parent-id'] ) {
			return false;
		}

		if ( (int) ( isset( $target_item->menu_order ) ? $target_item->menu_order : 0 ) !== (int) $args['menu-item-position'] ) {
			return false;
		}

		if ( (string) ( isset( $target_item->type ) ? $target_item->type : '' ) !== (string) $args['menu-item-type'] ) {
			return false;
		}

		if ( 'custom' !== (string) $args['menu-item-type'] && (int) ( isset( $target_item->object_id ) ? $target_item->object_id : 0 ) !== (int) $args['menu-item-object-id'] ) {
			return false;
		}

		if ( 'custom' === (string) $args['menu-item-type'] ) {
			$desired_url = (string) ( isset( $args['menu-item-url'] ) ? $args['menu-item-url'] : '' );
			$current_url = (string) ( isset( $target_item->url ) ? $target_item->url : '' );

			if ( $desired_url !== $current_url ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a target item's label was hand-edited since the last sync.
	 *
	 * @param object $target_item  Target menu item.
	 * @param string $synced_label Label the sync would write.
	 * @return bool
	 */
	private function label_was_hand_edited( $target_item, $synced_label ) {
		$recorded = (string) get_post_meta( (int) $target_item->ID, self::LABEL_META, true );
		$current  = (string) ( isset( $target_item->title ) ? $target_item->title : '' );

		return '' === $recorded || $recorded !== $current;
	}
}
