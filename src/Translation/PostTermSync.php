<?php
/**
 * Synchronize translated post terms from the main-language post.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

use WakaLang\Language\LanguageRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Mirrors grouped taxonomy terms from the main-language post to its translations.
 */
class PostTermSync {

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
	 * Recursion guard while applying terms to translated posts.
	 *
	 * @var bool
	 */
	private $syncing = false;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository $translations Translation links repository.
	 * @param LanguageRepository    $languages    Language registry.
	 */
	public function __construct( TranslationRepository $translations, LanguageRepository $languages ) {
		$this->translations = $translations;
		$this->languages    = $languages;
	}

	/**
	 * Hook into taxonomy assignment updates.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'set_object_terms', array( $this, 'sync' ), 10, 6 );
		add_action( 'rest_after_insert_post', array( $this, 'sync_post_categories_after_rest_save' ), 10, 3 );
		add_filter( 'rest_pre_insert_post', array( $this, 'sync_post_categories_from_rest_request' ), 10, 2 );
		add_filter( 'rest_request_before_callbacks', array( $this, 'schedule_rest_post_category_sync' ), 10, 3 );
		add_filter( 'rest_prepare_post', array( $this, 'prepare_rest_post_categories' ), 10, 3 );
		add_filter( 'get_terms_args', array( $this, 'filter_category_terms_args' ), 10, 2 );
		add_filter( 'rest_category_query', array( $this, 'filter_rest_category_query' ), 10, 2 );
		add_filter( 'rest_categories_query', array( $this, 'filter_rest_category_query' ), 10, 2 );
		add_filter( 'rest_post_dispatch', array( $this, 'filter_rest_category_response' ), 10, 3 );
	}

	/**
	 * Synchronize terms from a main-language post to translated posts.
	 *
	 * @param int        $object_id  Post id.
	 * @param array|int  $terms      Terms passed to WordPress.
	 * @param array<int> $tt_ids     Term-taxonomy ids.
	 * @param string     $taxonomy   Taxonomy name.
	 * @param bool       $append     Whether terms were appended.
	 * @param array<int> $old_tt_ids Previous term-taxonomy ids.
	 * @return void
	 */
	public function sync( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ) {
		unset( $terms, $tt_ids, $append, $old_tt_ids );

		if ( $this->syncing ) {
			return;
		}

		$post_id = (int) $object_id;
		if ( $post_id <= 0 || '' === (string) $taxonomy ) {
			return;
		}

		$source_terms = $this->assigned_term_ids( $post_id, (string) $taxonomy );
		if ( null === $source_terms ) {
			return;
		}

		$this->sync_category_ids( $post_id, (string) $taxonomy, $source_terms );
	}

	/**
	 * Synchronize the supplied category ids for a source post.
	 *
	 * @param int    $post_id      Source post id.
	 * @param string $taxonomy     Taxonomy name.
	 * @param int[]  $source_terms Source term ids.
	 * @return void
	 */
	private function sync_category_ids( $post_id, $taxonomy, array $source_terms ) {
		$source = $this->translations->find_for_object( 'post', (int) $post_id );
		if ( null === $source ) {
			return;
		}

		if ( $source->language_code() !== $this->main_language_code() ) {
			$this->restore_categories_from_main_post( $source, (string) $taxonomy );
			return;
		}

		$targets = $this->target_posts( $source );

		if ( ! empty( $targets ) ) {
			$this->syncing = true;
			try {
				foreach ( $targets as $target ) {
					$mapped = $this->translated_term_ids( $source_terms, (string) $taxonomy, $target->language_code() );
					$terms  = $this->target_term_ids( $target->object_id(), (string) $taxonomy, $mapped );

					if ( null !== $terms ) {
						wp_set_object_terms( $target->object_id(), $terms, (string) $taxonomy, false );
					}
				}
			} finally {
				$this->syncing = false;
			}
		}
	}

	/**
	 * Synchronize categories after REST post saves have applied taxonomy input.
	 *
	 * @param mixed $post     Saved post object.
	 * @param mixed $request  REST request.
	 * @param bool  $creating Whether the post was created.
	 * @return void
	 */
	public function sync_post_categories_after_rest_save( $post, $request, $creating ) {
		unset( $request, $creating );

		$post_id = is_object( $post ) && isset( $post->ID ) ? (int) $post->ID : 0;
		if ( $post_id <= 0 ) {
			return;
		}

		$this->sync( $post_id, array(), array(), 'category', false, array() );
	}

	/**
	 * Synchronize category request input while REST is saving the post.
	 *
	 * @param mixed $prepared_post Prepared post object.
	 * @param mixed $request       REST request.
	 * @return mixed
	 */
	public function sync_post_categories_from_rest_request( $prepared_post, $request ) {
		if ( ! is_object( $request ) || ! method_exists( $request, 'get_param' ) ) {
			return $prepared_post;
		}

		$categories = $request->get_param( 'categories' );
		if ( ! is_array( $categories ) ) {
			return $prepared_post;
		}

		$post_id = isset( $request['id'] ) ? (int) $request['id'] : 0;
		if ( $post_id <= 0 && is_object( $prepared_post ) && isset( $prepared_post->ID ) ) {
			$post_id = (int) $prepared_post->ID;
		}

		if ( $post_id > 0 ) {
			$this->sync_category_ids( $post_id, 'category', array_map( 'intval', $categories ) );
		}

		return $prepared_post;
	}

	/**
	 * Schedule category synchronization for generic REST post update requests.
	 *
	 * @param mixed $response Current response.
	 * @param mixed $handler  Route handler.
	 * @param mixed $request  REST request.
	 * @return mixed
	 */
	public function schedule_rest_post_category_sync( $response, $handler, $request ) {
		unset( $handler );

		if ( ! is_object( $request ) || ! method_exists( $request, 'get_route' ) || ! method_exists( $request, 'get_param' ) ) {
			return $response;
		}

		$post_id = $this->rest_post_id_from_request( $request );
		if ( $post_id <= 0 ) {
			return $response;
		}

		if ( method_exists( $request, 'get_method' ) && in_array( (string) $request->get_method(), array( 'GET', 'HEAD' ), true ) ) {
			if ( 'GET' === (string) $request->get_method() ) {
				$this->sync_group_categories_for_post( $post_id );
			}
			return $response;
		}

		$categories = $request->get_param( 'categories' );
		if ( ! is_array( $categories ) ) {
			return $response;
		}

		$terms = array_map( 'intval', $categories );

		add_action(
			'shutdown',
			function () use ( $post_id, $terms ) {
				$this->sync_category_ids( $post_id, 'category', $terms );
			}
		);

		return $response;
	}

	/**
	 * Ensure REST post responses expose the language-specific grouped categories.
	 *
	 * @param mixed $response REST response.
	 * @param mixed $post     Post object.
	 * @param mixed $request  REST request.
	 * @return mixed
	 */
	public function prepare_rest_post_categories( $response, $post, $request ) {
		unset( $request );

		if ( ! $response instanceof \WP_REST_Response || ! is_object( $post ) || empty( $post->ID ) ) {
			return $response;
		}

		$this->sync_group_categories_for_post( (int) $post->ID );

		$terms = $this->assigned_term_ids( (int) $post->ID, 'category' );
		if ( null === $terms ) {
			return $response;
		}

		$data = $response->get_data();
		if ( is_array( $data ) && array_key_exists( 'categories', $data ) ) {
			$data['categories'] = $terms;
			$response->set_data( $data );
		}

		return $response;
	}

	/**
	 * Extract a post id from a REST posts request.
	 *
	 * @param mixed $request REST request.
	 * @return int
	 */
	private function rest_post_id_from_request( $request ) {
		if ( ! is_object( $request ) || ! method_exists( $request, 'get_route' ) ) {
			return 0;
		}

		$route = (string) $request->get_route();
		if ( preg_match( '#^/wp/v2/posts/(?P<id>\d+)$#', $route, $matches ) ) {
			return (int) $matches['id'];
		}

		if ( 0 !== strpos( $route, '/wp/v2/posts' ) || ! method_exists( $request, 'get_param' ) ) {
			return 0;
		}

		return (int) $request->get_param( 'id' );
	}

	/**
	 * Backfill grouped categories from the main-language member in the group.
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	private function sync_group_categories_for_post( $post_id ) {
		$link = $this->translations->find_for_object( 'post', (int) $post_id );
		if ( null === $link ) {
			return;
		}

		if ( $link->language_code() !== $this->main_language_code() ) {
			$this->restore_categories_from_main_post( $link, 'category' );
			return;
		}

		$terms = $this->assigned_term_ids( (int) $post_id, 'category' );
		if ( null !== $terms ) {
			$this->sync_category_ids( (int) $post_id, 'category', $terms );
		}
	}

	/**
	 * Hide translated category rows from post-editor category selectors.
	 *
	 * @param array<string,mixed> $args       Terms query args.
	 * @param string|string[]     $taxonomies Taxonomy names.
	 * @return array<string,mixed>
	 */
	public function filter_category_terms_args( array $args, $taxonomies ) {
		if ( ! $this->should_filter_category_picker() || ! in_array( 'category', array_map( 'strval', (array) $taxonomies ), true ) ) {
			return $args;
		}

		return $this->with_non_main_category_excluded( $args );
	}

	/**
	 * Hide translated category rows from the block editor's REST category query.
	 *
	 * @param array<string,mixed> $args    Terms query args.
	 * @param mixed               $request REST request.
	 * @return array<string,mixed>
	 */
	public function filter_rest_category_query( array $args, $request ) {
		unset( $request );

		return $this->with_non_main_category_excluded( $args );
	}

	/**
	 * Hide translated category rows from REST category collection responses.
	 *
	 * @param mixed $response REST response.
	 * @param mixed $server   REST server.
	 * @param mixed $request  REST request.
	 * @return mixed
	 */
	public function filter_rest_category_response( $response, $server, $request ) {
		unset( $server );

		if ( ! $response instanceof \WP_REST_Response ) {
			return $response;
		}

		if ( ! is_object( $request ) || ! method_exists( $request, 'get_route' ) ) {
			return $response;
		}

		$route  = (string) $request->get_route();
		$method = method_exists( $request, 'get_method' ) ? (string) $request->get_method() : '';

		$post_id = $this->rest_post_id_from_request( $request );
		if ( $post_id > 0 && ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			$data = $response->get_data();
			if ( is_array( $data ) && isset( $data['categories'] ) && is_array( $data['categories'] ) ) {
				$this->sync_category_ids( $post_id, 'category', array_map( 'intval', $data['categories'] ) );
			} else {
				$this->sync( $post_id, array(), array(), 'category', false, array() );
			}
			return $response;
		}

		if ( '/wp/v2/categories' !== $route ) {
			return $response;
		}

		if ( ! in_array( $method, array( '', 'GET', 'HEAD' ), true ) ) {
			return $response;
		}

		$exclude = $this->non_main_language_term_ids( 'category' );
		if ( empty( $exclude ) ) {
			return $response;
		}

		$data = $response->get_data();
		if ( ! is_array( $data ) ) {
			return $response;
		}

		$filtered = array();
		foreach ( $data as $item ) {
			if ( is_array( $item ) && isset( $item['id'] ) && in_array( (int) $item['id'], $exclude, true ) ) {
				continue;
			}

			$filtered[] = $item;
		}

		$response->set_data( $filtered );

		return $response;
	}

	/**
	 * Translated posts in the same group and post type as the source.
	 *
	 * @param TranslationLink $source Source post link.
	 * @return TranslationLink[]
	 */
	private function target_posts( TranslationLink $source ) {
		$targets = array();

		foreach ( $this->translations->translations_in_group( $source->group_id() ) as $member ) {
			if ( 'post' !== $member->object_type() ) {
				continue;
			}

			if ( $member->object_id() === $source->object_id() ) {
				continue;
			}

			if (
				null !== $member->object_subtype()
				&& null !== $source->object_subtype()
				&& $member->object_subtype() !== $source->object_subtype()
			) {
				continue;
			}

			$targets[] = $member;
		}

		return $targets;
	}

	/**
	 * Restore a translated post's grouped categories from the main-language post.
	 *
	 * @param TranslationLink $target   Translated post link.
	 * @param string          $taxonomy Taxonomy name.
	 * @return void
	 */
	private function restore_categories_from_main_post( TranslationLink $target, $taxonomy ) {
		if ( 'category' !== (string) $taxonomy ) {
			return;
		}

		$main = $this->translations->find_in_group_by_language( $target->group_id(), 'post', $this->main_language_code() );
		if ( null === $main || 'post' !== $main->object_type() || $main->object_id() === $target->object_id() ) {
			return;
		}

		if (
			null !== $main->object_subtype()
			&& null !== $target->object_subtype()
			&& $main->object_subtype() !== $target->object_subtype()
		) {
			return;
		}

		$main_terms = $this->assigned_term_ids( $main->object_id(), (string) $taxonomy );
		if ( null === $main_terms ) {
			return;
		}

		$mapped = $this->translated_term_ids( $main_terms, (string) $taxonomy, $target->language_code() );
		$terms  = $this->target_term_ids( $target->object_id(), (string) $taxonomy, $mapped );
		if ( null === $terms ) {
			return;
		}

		$this->syncing = true;
		try {
			wp_set_object_terms( $target->object_id(), $terms, (string) $taxonomy, false );
		} finally {
			$this->syncing = false;
		}
	}

	/**
	 * Translate main-language term ids to term ids for a target language.
	 *
	 * @param int[]  $source_terms Source term ids.
	 * @param string $taxonomy     Taxonomy name.
	 * @param string $language     Target language code.
	 * @return int[]
	 */
	private function translated_term_ids( array $source_terms, $taxonomy, $language ) {
		$ids = array();

		foreach ( $source_terms as $source_term_id ) {
			$link = $this->translations->find_for_object( 'term', (int) $source_term_id );
			if ( null === $link ) {
				continue;
			}

			if ( $link->object_subtype() !== (string) $taxonomy ) {
				continue;
			}

			$target = $this->translations->find_in_group_by_language( $link->group_id(), 'term', (string) $language );
			if ( null === $target || $target->object_subtype() !== (string) $taxonomy ) {
				continue;
			}

			$ids[] = $target->object_id();
		}

		return array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
	}

	/**
	 * Existing target terms with WakaLang-managed translated terms replaced.
	 *
	 * @param int    $post_id    Target post id.
	 * @param string $taxonomy   Taxonomy name.
	 * @param int[]  $translated Translated term ids to apply.
	 * @return int[]|null
	 */
	private function target_term_ids( $post_id, $taxonomy, array $translated ) {
		$existing = $this->assigned_term_ids( (int) $post_id, (string) $taxonomy );
		if ( null === $existing ) {
			return null;
		}

		$preserved = array();
		foreach ( $existing as $term_id ) {
			if ( ! $this->is_managed_translated_term( (int) $term_id, (string) $taxonomy ) ) {
				$preserved[] = (int) $term_id;
			}
		}

		return array_values( array_unique( array_merge( $preserved, $translated ) ) );
	}

	/**
	 * Whether a term belongs to a group controlled by the main-language term.
	 *
	 * @param int    $term_id  Term id.
	 * @param string $taxonomy Taxonomy name.
	 * @return bool
	 */
	private function is_managed_translated_term( $term_id, $taxonomy ) {
		$link = $this->translations->find_for_object( 'term', (int) $term_id );
		if ( null === $link || $link->object_subtype() !== (string) $taxonomy ) {
			return false;
		}

		return null !== $this->translations->find_in_group_by_language( $link->group_id(), 'term', $this->main_language_code() );
	}

	/**
	 * Assigned term ids, or null when WordPress reports an error.
	 *
	 * @param int    $post_id  Post id.
	 * @param string $taxonomy Taxonomy name.
	 * @return int[]|null
	 */
	private function assigned_term_ids( $post_id, $taxonomy ) {
		$terms = wp_get_object_terms(
			(int) $post_id,
			(string) $taxonomy,
			array(
				'fields' => 'ids',
			)
		);

		if ( is_wp_error( $terms ) ) {
			return null;
		}

		return array_values( array_unique( array_filter( array_map( 'intval', (array) $terms ) ) ) );
	}

	/**
	 * Non-main term ids that should be hidden from category pickers.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return int[]
	 */
	private function non_main_language_term_ids( $taxonomy ) {
		$main_code = $this->main_language_code();
		$groups    = array();

		foreach ( $this->translations->all_links() as $link ) {
			if ( 'term' !== $link->object_type() || $link->object_subtype() !== (string) $taxonomy ) {
				continue;
			}

			$groups[ $link->group_id() ][ $link->language_code() ] = $link->object_id();
		}

		$exclude = array();
		foreach ( $groups as $members ) {
			if ( ! isset( $members[ $main_code ] ) ) {
				continue;
			}

			foreach ( $members as $language_code => $object_id ) {
				if ( $language_code !== $main_code ) {
					$exclude[] = (int) $object_id;
				}
			}
		}

		return array_values( array_unique( $exclude ) );
	}

	/**
	 * Add non-main grouped categories to a term query exclude list.
	 *
	 * @param array<string,mixed> $args Terms query args.
	 * @return array<string,mixed>
	 */
	private function with_non_main_category_excluded( array $args ) {
		$exclude = isset( $args['exclude'] ) ? array_map( 'intval', (array) $args['exclude'] ) : array();
		$exclude = array_merge( $exclude, $this->non_main_language_term_ids( 'category' ) );
		$exclude = array_values( array_unique( array_filter( $exclude ) ) );

		if ( ! empty( $exclude ) ) {
			$args['exclude'] = $exclude;
		}

		return $args;
	}

	/**
	 * Whether a category query belongs to an editor category picker.
	 *
	 * @return bool
	 */
	private function should_filter_category_picker() {
		$pagenow = isset( $GLOBALS['pagenow'] ) ? (string) $GLOBALS['pagenow'] : '';
		if ( is_admin() && in_array( $pagenow, array( 'post.php', 'post-new.php' ), true ) ) {
			return true;
		}

		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return true;
		}

		return function_exists( 'wp_is_json_request' ) && wp_is_json_request();
	}

	/**
	 * WakaLang language matching the WordPress site locale.
	 *
	 * @return string
	 */
	private function main_language_code() {
		return $this->languages->main_code();
	}
}
