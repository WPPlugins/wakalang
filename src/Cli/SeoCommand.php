<?php
/**
 * `wp wakalang seo` commands.
 *
 * @package WakaLang
 */

namespace WakaLang\Cli;

use WakaLang\Seo\SeoMetaRepository;
use WP_CLI;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the WakaLang-owned SEO title / meta description for a post.
 *
 * Thin wrapper over {@see SeoMetaRepository}, shared with the SEO-meta abilities.
 */
class SeoCommand {

	/**
	 * SEO meta store.
	 *
	 * @var SeoMetaRepository
	 */
	private $seo;

	/**
	 * Constructor.
	 *
	 * @param SeoMetaRepository $seo SEO meta store.
	 */
	public function __construct( SeoMetaRepository $seo ) {
		$this->seo = $seo;
	}

	/**
	 * Print a post's WakaLang SEO title and meta description.
	 *
	 * ## OPTIONS
	 *
	 * --post_id=<id>
	 * : The post id.
	 *
	 * [--format=<format>]
	 * : Output format. Accepts `table` (default) or `json`.
	 *
	 * @param array<int,string>    $args       Positional args (unused).
	 * @param array<string,string> $assoc_args Associative args.
	 * @return void
	 */
	public function get( $args, $assoc_args ) {
		unset( $args );

		$post_id = isset( $assoc_args['post_id'] ) ? (int) $assoc_args['post_id'] : 0;
		$format  = isset( $assoc_args['format'] ) ? (string) $assoc_args['format'] : 'table';

		CliOutput::map(
			$format,
			array(
				'title'       => $this->seo->title( $post_id ),
				'description' => $this->seo->description( $post_id ),
			)
		);
	}

	/**
	 * Set a post's WakaLang SEO title and meta description.
	 *
	 * ## OPTIONS
	 *
	 * --post_id=<id>
	 * : The post id.
	 *
	 * [--title=<title>]
	 * : SEO title (empty clears it).
	 *
	 * [--description=<description>]
	 * : Meta description (empty clears it).
	 *
	 * @param array<int,string>    $args       Positional args (unused).
	 * @param array<string,string> $assoc_args Associative args.
	 * @return void
	 */
	public function set( $args, $assoc_args ) {
		unset( $args );

		$post_id     = isset( $assoc_args['post_id'] ) ? (int) $assoc_args['post_id'] : 0;
		$title       = isset( $assoc_args['title'] ) ? (string) $assoc_args['title'] : '';
		$description = isset( $assoc_args['description'] ) ? (string) $assoc_args['description'] : '';

		$this->seo->save( $post_id, $title, $description );

		WP_CLI::success( sprintf( 'Updated SEO meta for post #%d.', $post_id ) );
	}
}
