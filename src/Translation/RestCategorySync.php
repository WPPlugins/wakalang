<?php
/**
 * Mirror category selections through the WordPress REST post lifecycle.
 *
 * @package WakaLang
 */

namespace WakaLang\Translation;

defined( 'ABSPATH' ) || exit;

/**
 * Adapts the REST post create/update/read stages to {@see PostTermSync}'s category
 * mirroring. The block editor sends taxonomy input across several REST stages, so
 * each is wired to keep a translated post's grouped categories aligned with its
 * main-language post.
 *
 * Split out of {@see PostTermSync}: this is the REST transport adapter, holding no
 * domain logic of its own. It delegates the actual mirroring to the shared
 * {@see PostTermSync} instance (so its recursion guard is shared) and, on the
 * `rest_post_dispatch` collection response, delegates the non-main category
 * hiding to {@see CategoryPickerFilter}. The `rest_post_dispatch` callback stays a
 * single registration: its post-save branch triggers a sync, its
 * `/wp/v2/categories` branch hides terms — the two routes are mutually exclusive.
 */
class RestCategorySync {

	/**
	 * Term-mirroring domain service (shared instance; owns the recursion guard).
	 *
	 * @var PostTermSync
	 */
	private $core;

	/**
	 * Category picker hiding (provides the non-main term id query).
	 *
	 * @var CategoryPickerFilter
	 */
	private $picker;

	/**
	 * Constructor.
	 *
	 * @param PostTermSync         $core   Term-mirroring domain service.
	 * @param CategoryPickerFilter $picker Category picker hiding.
	 */
	public function __construct( PostTermSync $core, CategoryPickerFilter $picker ) {
		$this->core   = $core;
		$this->picker = $picker;
	}

	/**
	 * Hook into the REST post lifecycle.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'rest_after_insert_post', array( $this, 'sync_post_categories_after_rest_save' ), 10, 3 );
		add_filter( 'rest_pre_insert_post', array( $this, 'sync_post_categories_from_rest_request' ), 10, 2 );
		add_filter( 'rest_request_before_callbacks', array( $this, 'schedule_rest_post_category_sync' ), 10, 3 );
		add_filter( 'rest_prepare_post', array( $this, 'prepare_rest_post_categories' ), 10, 3 );
		add_filter( 'rest_post_dispatch', array( $this, 'filter_rest_category_response' ), 10, 3 );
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

		$this->core->sync( $post_id, array(), array(), 'category', false, array() );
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
			$this->core->sync_category_ids( $post_id, 'category', array_map( 'intval', $categories ) );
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
				$this->core->sync_group_categories_for_post( $post_id );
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
				$this->core->sync_category_ids( $post_id, 'category', $terms );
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

		$this->core->sync_group_categories_for_post( (int) $post->ID );

		$terms = $this->core->assigned_term_ids( (int) $post->ID, 'category' );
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
	 * React to a dispatched REST response: sync after a post write, or hide
	 * non-main grouped categories from the category collection.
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
				$this->core->sync_category_ids( $post_id, 'category', array_map( 'intval', $data['categories'] ) );
			} else {
				$this->core->sync( $post_id, array(), array(), 'category', false, array() );
			}
			return $response;
		}

		if ( '/wp/v2/categories' !== $route ) {
			return $response;
		}

		if ( ! in_array( $method, array( '', 'GET', 'HEAD' ), true ) ) {
			return $response;
		}

		$exclude = $this->picker->non_main_language_term_ids( 'category' );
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
}
