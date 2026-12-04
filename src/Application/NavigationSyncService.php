<?php
/**
 * Block-navigation sync: generates / updates per-language wp_navigation posts.
 *
 * @package WakaLang
 */

namespace WakaLang\Application;

use WakaLang\Infrastructure\NavigationRefs;
use WakaLang\Language\LanguageRepository;
use WakaLang\Routing\LinkLocalizer;
use WakaLang\Routing\UrlBuilder;
use WakaLang\Routing\UrlPrefixParser;
use WakaLang\Translation\MenuTargetResolver;
use WakaLang\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * The "Menu sync" engine for block themes (Issue #716): mirrors one source
 * `wp_navigation` post into a per-language navigation with the same block
 * tree, and registers the result in {@see NavigationRefs} so the front-end
 * `render_block_data` swap uses it.
 *
 * The classic-menu rules carry over:
 * - `core/navigation-link` blocks with a page/post `id` are re-pointed at the
 *   translation group's member in the target language (the source block is
 *   kept when no translation exists — the front-end applies `fallback_mode`
 *   at render).
 * - Links with only a URL are prefix-swapped with the localizer's exclusion
 *   policy.
 * - Labels are copied through the `wakalang_menu_sync_label` filter (the Pro
 *   AI hook-in), and the label last written per block path is recorded in the
 *   target's `_wakalang_nav_sync` post meta so hand-edited labels survive.
 *
 * Matching across re-runs is positional (the block path, e.g. `0.2.1`) keyed
 * off the source tree, which is the stable reference.
 */
class NavigationSyncService {

	const SYNC_META = '_wakalang_nav_sync';

	/**
	 * Language registry.
	 *
	 * @var LanguageRepository
	 */
	private $languages;

	/**
	 * Block-navigation assignment store (also the sync's ref map).
	 *
	 * @var NavigationRefs
	 */
	private $refs;

	/**
	 * Per-language target resolver.
	 *
	 * @var MenuTargetResolver
	 */
	private $resolver;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository $translations Translation links repository.
	 * @param LanguageRepository    $languages    Language registry.
	 * @param NavigationRefs        $refs         Block-navigation assignments.
	 * @param UrlBuilder            $builder      URL builder (prefix swapper).
	 * @param UrlPrefixParser       $parser       Prefix parser (localizer input).
	 */
	public function __construct( TranslationRepository $translations, LanguageRepository $languages, NavigationRefs $refs, UrlBuilder $builder, UrlPrefixParser $parser ) {
		$this->languages = $languages;
		$this->refs      = $refs;
		$this->resolver  = new MenuTargetResolver( $translations, $languages, new LinkLocalizer( $builder, $parser ) );
	}

	/**
	 * The candidate source navigations (published `wp_navigation` posts).
	 *
	 * @return array<int,array<string,mixed>> `{ id, title }` rows.
	 */
	public function navigations() {
		$posts = get_posts(
			array(
				'post_type'      => 'wp_navigation',
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);

		$rows = array();
		foreach ( (array) $posts as $post ) {
			if ( empty( $post->ID ) ) {
				continue;
			}

			$rows[] = array(
				'id'    => (int) $post->ID,
				'title' => (string) $post->post_title,
			);
		}

		return $rows;
	}

	/**
	 * The generated target navigation id recorded for a source ref + language,
	 * or 0 (also 0 when the target was deleted and the mapping pruned).
	 *
	 * @param int    $source_ref Source wp_navigation id.
	 * @param string $code       Language code.
	 * @return int
	 */
	public function mapped_ref( $source_ref, $code ) {
		return (int) $this->refs->get( (int) $source_ref, (string) $code );
	}

	/**
	 * Build the change plan for one source navigation and target languages.
	 *
	 * @param int              $source_ref      Source wp_navigation post id.
	 * @param array<int,mixed> $requested_codes Raw target language codes.
	 * @return array<string,mixed> Report, or `{ 'error' => 'missing_source' }`.
	 */
	public function plan( $source_ref, array $requested_codes ) {
		$source_ref = (int) $source_ref;
		$source     = $this->source_navigation( $source_ref );
		$codes      = $this->resolver->filter_target_codes( $requested_codes );

		if ( null === $source ) {
			return array(
				'error'     => 'missing_source',
				'languages' => array(),
			);
		}

		$source_blocks = parse_blocks( (string) $source->post_content );
		$source_name   = (string) $source->post_title;

		$report = array(
			'error'     => '',
			'source'    => array(
				'id'    => $source_ref,
				'title' => $source_name,
			),
			'languages' => array(),
		);

		foreach ( $codes as $code ) {
			$report['languages'][] = $this->plan_language( $source_ref, (string) $code, $source_name, $source_blocks );
		}

		return $report;
	}

	/**
	 * Apply the plan for one source navigation.
	 *
	 * @param int              $source_ref      Source wp_navigation post id.
	 * @param array<int,mixed> $requested_codes Raw target language codes.
	 * @return array<string,mixed> Report with `applied` counts, or `{ 'error' => … }`.
	 */
	public function execute( $source_ref, array $requested_codes ) {
		$report = $this->plan( $source_ref, $requested_codes );

		if ( '' !== (string) $report['error'] ) {
			return $report;
		}

		$source_ref    = (int) $source_ref;
		$source        = $this->source_navigation( $source_ref );
		$source_blocks = parse_blocks( (string) $source->post_content );
		$source_name   = (string) $source->post_title;

		foreach ( $report['languages'] as $index => $plan ) {
			$code    = (string) $plan['code'];
			$ref_id  = $this->mapped_ref( $source_ref, $code );
			$target  = $ref_id > 0 ? get_post( $ref_id ) : null;
			$created = false;

			if ( null === $target || 'wp_navigation' !== (string) $target->post_type ) {
				$created_id = wp_insert_post(
					array(
						'post_title'   => $this->target_title( $source_name, $code ),
						'post_name'    => sanitize_title( $this->target_title( $source_name, $code ) ),
						'post_content' => '',
						'post_status'  => 'publish',
						'post_type'    => 'wp_navigation',
					),
					true
				);

				if ( is_wp_error( $created_id ) ) {
					$report['languages'][ $index ]['applied'] = array( 'error' => 'create_navigation_failed' );

					continue;
				}

				$ref_id  = (int) $created_id;
				$created = true;
			}

			$result = $this->apply_blocks( $ref_id, $code, $source_blocks, $created );

			$this->register_ref( $source_ref, $code, $ref_id );

			$report['languages'][ $index ]['ref_id']  = $ref_id;
			$report['languages'][ $index ]['created'] = $created;
			$report['languages'][ $index ]['applied'] = $result;
		}

		return $report;
	}

	/**
	 * The source wp_navigation post, or null when it is not one.
	 *
	 * @param int $source_ref Post id.
	 * @return object|null
	 */
	private function source_navigation( $source_ref ) {
		$source = get_post( (int) $source_ref );

		if ( null === $source || 'wp_navigation' !== (string) $source->post_type ) {
			return null;
		}

		return $source;
	}

	/**
	 * The plan for one target language.
	 *
	 * @param int              $source_ref    Source wp_navigation id.
	 * @param string           $code          Target language code.
	 * @param string           $source_name   Source navigation title.
	 * @param array<int,mixed> $source_blocks Parsed source blocks.
	 * @return array<string,mixed>
	 */
	private function plan_language( $source_ref, $code, $source_name, array $source_blocks ) {
		$ref_id        = $this->mapped_ref( $source_ref, $code );
		$target        = $ref_id > 0 ? get_post( $ref_id ) : null;
		$created       = null === $target || 'wp_navigation' !== (string) $target->post_type;
		$target_blocks = $created ? array() : array_values( parse_blocks( (string) $target->post_content ) );
		$snapshot      = $created ? array() : $this->synced_labels( $ref_id );
		$items         = $this->preview_items( $code, $source_blocks, $target_blocks, $snapshot );
		$changes       = 0;
		$kept          = 0;
		$unresolved    = 0;
		foreach ( $items as $item ) {
			if ( in_array( $item['action'], array( 'add', 'update', 'delete' ), true ) ) {
				++$changes;
			}
			if ( ! empty( $item['label_kept'] ) ) {
				++$kept;
			}
			if ( isset( $item['resolved'] ) && false === $item['resolved'] ) {
				++$unresolved;
			}
		}
		return array(
			'code'       => $code,
			'ref_id'     => $created ? 0 : $ref_id,
			'title'      => $this->target_title( $source_name, $code ),
			'created'    => $created,
			'items'      => $items,
			'blocks'     => $this->count_link_blocks( $source_blocks ),
			'changes'    => $changes,
			'kept'       => $kept,
			'unresolved' => $unresolved,
		);
	}

	/**
	 * Item details from the actual read-only rebuild, using positional matching.
	 *
	 * @param string               $code Target language.
	 * @param array<int,mixed>     $source Source blocks.
	 * @param array<int,mixed>     $target Target blocks.
	 * @param array<string,string> $snapshot Recorded labels.
	 * @return array<int,array<string,mixed>>
	 */
	private function preview_items( $code, array $source, array $target, array $snapshot ) {
		$counts       = array(
			'updated'     => 0,
			'labels_kept' => 0,
			'unresolved'  => 0,
		);
		$recorded     = $snapshot;
		$origins      = array();
		$rebuilt      = $this->rebuild( $code, $source, $target, '', $snapshot, $counts, $origins );
		$before       = $this->preview_tree( $target );
		$after        = $this->preview_tree( $rebuilt );
		$original     = $this->preview_tree( $source );
		$paths        = array();
		$after_counts = array();
		foreach ( $before as $candidate_path => $candidate ) {
			$key             = $candidate['kind'] . ':' . $candidate['object_id'] . ':' . $candidate['url'];
			$paths[ $key ][] = (string) $candidate_path;
		}
		foreach ( $after as $candidate ) {
			$key                  = $candidate['kind'] . ':' . $candidate['object_id'] . ':' . $candidate['url'];
			$after_counts[ $key ] = isset( $after_counts[ $key ] ) ? $after_counts[ $key ] + 1 : 1;
		}
		$items    = array();
		$consumed = array();
		foreach ( $after as $path => $new ) {
			$old_path              = isset( $origins[ $path ] ) ? $origins[ $path ] : (string) $path;
			$old                   = isset( $before[ $old_path ] ) ? $before[ $old_path ] : array();
			$consumed[ $old_path ] = true;
			$user_added            = isset( $origins[ $path ] );
			$identity              = $new['kind'] . ':' . $new['object_id'] . ':' . $new['url'];
			$previous_path         = isset( $paths[ $identity ] ) && 1 === count( $paths[ $identity ] ) && 1 === $after_counts[ $identity ] ? $paths[ $identity ][0] : (string) $path;
			$items[]               = array(
				'action'        => $user_added ? 'keep' : ( empty( $old ) ? 'add' : ( $old === $new ? 'unchanged' : 'update' ) ),
				'title'         => $new['label'],
				'path'          => (string) $path,
				'previous_path' => $previous_path,
				'order_changed' => $previous_path !== (string) $path,
				'before'        => $old,
				'after'         => $new,
				'user_added'    => $user_added,
				'label_kept'    => ! $user_added && ! empty( $old ) && '' !== $old['label'] && $old['label'] === $new['label'] && ( ! isset( $recorded[ $path ] ) || $old['label'] !== $recorded[ $path ] ),
				'resolved'      => ! isset( $original[ $path ] ) || empty( $original[ $path ]['object_id'] ) || $this->resolver->target_object_id( 'post', (int) $original[ $path ]['object_id'], $code ) > 0,
			);
		}
		foreach ( $before as $path => $old ) {
			if ( ! isset( $consumed[ $path ] ) ) {
				$items[] = array(
					'action' => 'delete',
					'title'  => $old['label'],
					'path'   => (string) $path,
					'before' => $old,
					'after'  => array(),
				);
			}
		}
		return $items;
	}

	/**
	 * Flatten link blocks for before/after inspection.
	 *
	 * @param array<int,mixed> $blocks Parsed tree.
	 * @param string           $path Parent path.
	 * @return array<string,array<string,mixed>>
	 */
	private function preview_tree( array $blocks, $path = '' ) {
		$rows = array();
		foreach ( $blocks as $index => $block ) {
			$key = $this->child_path( $path, $index );
			if ( $this->is_link_block( $block ) ) {
				$attrs        = isset( $block['attrs'] ) ? $block['attrs'] : array();
				$rows[ $key ] = array(
					'label'     => isset( $attrs['label'] ) ? (string) $attrs['label'] : '',
					'url'       => isset( $attrs['url'] ) ? (string) $attrs['url'] : '',
					'object_id' => isset( $attrs['id'] ) ? (int) $attrs['id'] : 0,
					'position'  => (int) $index + 1,
					'parent'    => (string) $path,
					'kind'      => (string) $block['blockName'],
				);
			}
			$rows += $this->preview_tree( isset( $block['innerBlocks'] ) ? $block['innerBlocks'] : array(), $key );
		}
		return $rows;
	}

	/**
	 * Count the link-bearing blocks of a block tree.
	 *
	 * @param array<int,mixed> $blocks Parsed blocks.
	 * @param string           $path   Current path prefix.
	 * @return int
	 */
	private function count_link_blocks( array $blocks, $path = '' ) {
		$count = 0;

		foreach ( $blocks as $index => $block ) {
			$block_path = $this->child_path( $path, $index );

			if ( $this->is_link_block( $block ) ) {
				++$count;
			}

			if ( isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$count += $this->count_link_blocks( $block['innerBlocks'], $block_path );
			}
		}

		return $count;
	}

	/**
	 * Apply the source block tree to one target navigation.
	 *
	 * @param int              $ref_id        Target wp_navigation id.
	 * @param string           $code          Target language code.
	 * @param array<int,mixed> $source_blocks Parsed source blocks.
	 * @param bool             $is_create     Whether the target was just created.
	 * @return array<string,int|string> `{ created, updated, labels_kept, unresolved }` (plus `error` on failure).
	 */
	private function apply_blocks( $ref_id, $code, array $source_blocks, $is_create = false ) {
		$applied = array(
			'created'     => 0,
			'updated'     => 0,
			'labels_kept' => 0,
			'unresolved'  => 0,
		);

		$target        = get_post( $ref_id );
		$target_blocks = null !== $target && '' !== (string) $target->post_content ? parse_blocks( (string) $target->post_content ) : array();
		$snapshot      = $this->synced_labels( $ref_id );

		$rebuilt  = $this->rebuild( $code, $source_blocks, $target_blocks, '', $snapshot, $applied );
		$snapshot = array_intersect_key( $snapshot, $this->preview_tree( $source_blocks ) );

		$done = wp_update_post(
			array(
				'ID'           => $ref_id,
				'post_content' => serialize_blocks( $rebuilt ),
			),
			true
		);

		if ( is_wp_error( $done ) ) {
			$applied['error'] = 'update_navigation_failed';

			return $applied;
		}

		update_post_meta( $ref_id, self::SYNC_META, $snapshot );

		if ( $is_create ) {
			// A fresh navigation is one write, not a diff.
			$applied['created'] = $this->count_link_blocks( $source_blocks );
			$applied['updated'] = 0;
		}

		return $applied;
	}

	/**
	 * Rebuild the source block tree as the target-language tree.
	 *
	 * @param string               $code          Target language code.
	 * @param array<int,mixed>     $source_blocks Source tree.
	 * @param array<int,mixed>     $target_blocks Current target tree (label preservation).
	 * @param string               $path          Current block path.
	 * @param array<string,string> $snapshot      Path => label last written (mutated: absorbs written labels).
	 * @param array<string,int>    $applied       Counter accumulator (mutated).
	 * @param array<string,string> $origins Retained output path to original target path.
	 * @return array<int,mixed> The rebuilt blocks.
	 */
	private function rebuild( $code, array $source_blocks, array $target_blocks, $path, array &$snapshot, array &$applied, array &$origins = array() ) {
		$out = array();

		foreach ( $source_blocks as $index => $block ) {
			$block_path = $this->child_path( $path, $index );
			$rebuilt    = $block;

			if ( $this->is_link_block( $block ) ) {
				$rebuilt = $this->rebuild_link_block( $code, $block, $target_blocks, $index, $block_path, $snapshot, $applied );
			}

			if ( isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$target_inner           = isset( $target_blocks[ $index ]['innerBlocks'] ) && is_array( $target_blocks[ $index ]['innerBlocks'] ) ? $target_blocks[ $index ]['innerBlocks'] : array();
				$rebuilt['innerBlocks'] = $this->rebuild( $code, $block['innerBlocks'], $target_inner, $block_path, $snapshot, $applied, $origins );
				for ( $extra = count( $block['innerBlocks'] ); $extra < count( $rebuilt['innerBlocks'] ); ++$extra ) {
					$rebuilt['innerContent'][] = null;
				}
			}

			$out[] = $rebuilt;
		}

		// Paths absent from the sync snapshot belong to the user. Keep
		// target-only trailing blocks, including their entire subtree.
		foreach ( $target_blocks as $index => $block ) {
			$block_path = $this->child_path( $path, $index );
			if ( ! isset( $source_blocks[ $index ] ) && ! isset( $snapshot[ $block_path ] ) ) {
				$new_path = $this->child_path( $path, count( $out ) );
				foreach ( $this->preview_tree( array( $block ) ) as $relative => $unused ) {
					$suffix                         = substr( (string) $relative, 1 );
					$origins[ $new_path . $suffix ] = $block_path . $suffix;
				}
				$out[] = $block;
			}
		}

		return $out;
	}

	/**
	 * Rebuild one navigation-link / navigation-submenu block for the language.
	 *
	 * @param string               $code          Target language code.
	 * @param array<string,mixed>  $block         Source block.
	 * @param array<int,mixed>     $target_blocks Sibling target blocks (same level).
	 * @param int                  $index         Source block's index among its siblings.
	 * @param string               $path          Block path.
	 * @param array<string,string> $snapshot      Path => label last written (mutated).
	 * @param array<string,int>    $applied       Counter accumulator (mutated).
	 * @return array<string,mixed> The rebuilt block.
	 */
	private function rebuild_link_block( $code, array $block, array $target_blocks, $index, $path, array &$snapshot, array &$applied ) {
		$attrs   = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
		$rebuilt = $block;

		if ( isset( $attrs['id'] ) && (int) $attrs['id'] > 0 ) {
			$target_id = $this->resolver->target_object_id( 'post', (int) $attrs['id'], $code );

			if ( $target_id > 0 ) {
				$rebuilt['attrs']['id']  = $target_id;
				$rebuilt['attrs']['url'] = $this->object_url( $target_id );
			} else {
				++$applied['unresolved'];
			}
		} elseif ( isset( $attrs['url'] ) && '' !== (string) $attrs['url'] ) {
			$rebuilt['attrs']['url'] = $this->resolver->localize_url( (string) $attrs['url'], $code );
		}

		$computed_label = $this->filter_label( isset( $attrs['label'] ) ? (string) $attrs['label'] : '', $path, $code );

		$kept_label = $this->kept_label( $target_blocks, $index, $block, $path, $snapshot );

		$rebuilt['attrs']['label'] = '' !== $kept_label ? $kept_label : $computed_label;

		if ( '' !== $kept_label ) {
			++$applied['labels_kept'];
		} elseif ( $rebuilt !== $block ) {
			++$applied['updated'];
		}

		// Record the label this sync wrote so the next run can tell a
		// hand-edit from its own output.
		$snapshot[ $path ] = (string) $rebuilt['attrs']['label'];

		return $rebuilt;
	}

	/**
	 * The label to keep from the current target block, or '' to use the
	 * computed one.
	 *
	 * A label counts as hand-edited (and is kept) when it differs from what
	 * the sync last wrote at this path — including when nothing was ever
	 * recorded there.
	 *
	 * @param array<int,mixed>     $target_blocks Sibling target blocks.
	 * @param int                  $index         Block index among its siblings.
	 * @param array<string,mixed>  $block         Source block.
	 * @param string               $path          Source block path.
	 * @param array<string,string> $snapshot      Path => label last written.
	 * @return string
	 */
	private function kept_label( array $target_blocks, $index, array $block, $path, array $snapshot ) {
		if ( ! isset( $target_blocks[ $index ] ) || ! is_array( $target_blocks[ $index ] ) ) {
			return '';
		}

		$candidate = $target_blocks[ $index ];

		$source_name = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
		$target_name = isset( $candidate['blockName'] ) ? (string) $candidate['blockName'] : '';

		if ( '' !== $target_name && $target_name !== $source_name ) {
			return '';
		}

		if ( ! isset( $candidate['attrs']['label'] ) ) {
			return '';
		}

		$recorded = isset( $snapshot[ $path ] ) ? (string) $snapshot[ $path ] : '';
		$current  = (string) $candidate['attrs']['label'];

		if ( '' === $recorded || $recorded !== $current ) {
			return $current;
		}

		return '';
	}

	/**
	 * The URL of a translated object (permalink map backed).
	 *
	 * @param int $post_id Target post id.
	 * @return string
	 */
	private function object_url( $post_id ) {
		return (string) get_permalink( (int) $post_id );
	}

	/**
	 * Whether a block carries a label/link this sync manages.
	 *
	 * @param array<string,mixed> $block Parsed block.
	 * @return bool
	 */
	private function is_link_block( array $block ) {
		$name = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';

		return 'core/navigation-link' === $name || 'core/navigation-submenu' === $name;
	}

	/**
	 * Snapshot labels in the target's sync meta (path => label).
	 *
	 * @param int $ref_id Target wp_navigation id.
	 * @return array<string,string>
	 */
	private function synced_labels( $ref_id ) {
		$saved = get_post_meta( (int) $ref_id, self::SYNC_META, true );

		if ( ! is_array( $saved ) ) {
			return array();
		}

		$labels = array();
		foreach ( $saved as $path => $label ) {
			$labels[ (string) $path ] = (string) $label;
		}

		return $labels;
	}

	/**
	 * The target title: source title plus the language code.
	 *
	 * @param string $source_name Source navigation title.
	 * @param string $code        Target language code.
	 * @return string
	 */
	private function target_title( $source_name, $code ) {
		return trim( (string) $source_name ) . ' (' . (string) $code . ')';
	}

	/**
	 * The label filter (the Pro AI hook-in), shared with the classic sync.
	 *
	 * @param string $label Source label.
	 * @param string $path  Source block path (`0.2.1`).
	 * @param string $code  Target language code.
	 * @return string
	 */
	private function filter_label( $label, $path, $code ) {
		/**
		 * Filters a generated navigation block's label.
		 *
		 * The Free plugin copies the source label; an add-on (WakaLang Pro) may
		 * translate it here. `$path` is the block's path inside the source
		 * navigation, `$code` the target language.
		 *
		 * @since 0.6.23
		 *
		 * @param string $label Copied source label.
		 * @param string $path  Source block path.
		 * @param string $code  Target language code.
		 */
		$filtered = apply_filters( 'wakalang_menu_sync_label', (string) $label, (string) $path, (string) $code );

		return (string) $filtered;
	}

	/**
	 * A child's block path.
	 *
	 * @param string $path  Parent path ('' at the root).
	 * @param int    $index Child index.
	 * @return string
	 */
	private function child_path( $path, $index ) {
		return '' === (string) $path ? (string) $index : $path . '.' . $index;
	}

	/**
	 * Register the mapping in {@see NavigationRefs} (sanitized, persisted).
	 *
	 * @param int    $source_ref Source wp_navigation id.
	 * @param string $code       Target language code.
	 * @param int    $target_ref Target wp_navigation id.
	 * @return void
	 */
	private function register_ref( $source_ref, $code, $target_ref ) {
		$all     = $this->refs->get_all();
		$allowed = $this->existing_ref_ids();

		$all[ (int) $source_ref ][ (string) $code ] = (int) $target_ref;

		$sanitized = $this->refs->sanitize( $all, $allowed, $this->language_codes() );

		if ( $sanitized !== $this->refs->get_all() ) {
			update_option( NavigationRefs::OPTION, $sanitized, true );
		}
	}

	/**
	 * The site's existing wp_navigation post ids (sanitizer allow-list).
	 *
	 * @return array<int,int>
	 */
	private function existing_ref_ids() {
		$ids = array();
		foreach ( $this->navigations() as $row ) {
			$ids[] = (int) $row['id'];
		}

		return $ids;
	}

	/**
	 * The allowed language codes for the sanitizer.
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
}
