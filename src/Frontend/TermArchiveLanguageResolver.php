<?php
/**
 * Resolves a tag / category / taxonomy archive to the current language's term.
 *
 * @package WakaLang
 */

namespace WakaLang\Frontend;

use WakaLang\Infrastructure\Options;
use WakaLang\Language\LanguageRepository;
use WakaLang\Routing\UrlPrefixParser;
use WakaLang\Translation\TranslationRepository;
use WP_Query;
use WakaLang\Translation\TermArchiveExclusion;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress resolves an archive URL such as `/en/tag/composer/` to **one** term by
 * slug, with no notion of language. When the Japanese and English terms share a
 * slug (WPML allowed that, so migrated sites have it) core picks the Japanese
 * term, and when the slugs differ the Japanese slug only ever matches the
 * Japanese term. The posts of the English archive are attached to the English
 * term, so {@see QueryLanguageFilter} then removes every post and the archive is
 * empty (Issue #879).
 *
 * This swaps each queried term for its translation in the URL's language, the
 * same way `get_term_link()` already does for links. The swap happens on
 * `parse_tax_query` — after core has built the main query's tax query and before
 * any SQL runs — so the queried object, the posts, pagination and the hreflang
 * resolution all agree on the translated term.
 *
 * A term with no translation in the URL's language is left alone (the archive
 * then follows the language filter as before), and so is a term that already
 * belongs to the URL's language. Only the main query is touched, and only the
 * `slug` / `term_id` fields that core's archive query vars produce.
 *
 * A GraphQL request is not an archive navigation. WPGraphQL 2.28 calls
 * `parse_query()` on the global main query while setting up each term node, and
 * that reaches `parse_tax_query`. Swapping terms there would look up one
 * translation group per node (Issue #1026).
 */
class TermArchiveLanguageResolver {

	use FrontRequestGuard;

	/**
	 * Translation links repository.
	 *
	 * @var TranslationRepository
	 */
	private $translations;

	/**
	 * URL prefix parser (the source of truth for the current language).
	 *
	 * @var UrlPrefixParser
	 */
	private $parser;

	/**
	 * Language registry (default code fallback).
	 *
	 * @var LanguageRepository
	 */
	private $repository;

	/**
	 * Plugin options (the query filter enable flag).
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Constructor.
	 *
	 * @param TranslationRepository $translations Translation links repository.
	 * @param UrlPrefixParser       $parser       URL prefix parser.
	 * @param LanguageRepository    $repository   Language registry.
	 * @param Options               $options      Plugin options.
	 */
	public function __construct( TranslationRepository $translations, UrlPrefixParser $parser, LanguageRepository $repository, Options $options ) {
		$this->translations = $translations;
		$this->parser       = $parser;
		$this->repository   = $repository;
		$this->options      = $options;
	}

	/**
	 * Register the parse_tax_query hook (front-end requests only).
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'parse_tax_query', array( $this, 'resolve' ) );
	}

	/**
	 * Replace the main query's queried terms with their current-language translations.
	 *
	 * @param mixed $query The query whose tax query was just built.
	 * @return void
	 */
	public function resolve( $query ) {
		if ( ! $this->is_front_request() ) {
			return;
		}

		// WPGraphQL marks the whole graphql() execution, including each term
		// node's parse_query(). Feature-detected: Free does not require WPGraphQL.
		if ( function_exists( 'is_graphql_request' ) && is_graphql_request() ) {
			return;
		}

		if ( ! $query instanceof WP_Query || ! $query->is_main_query() || ! $this->options->query_filter_enabled() ) {
			return;
		}

		if ( empty( $query->tax_query->queries ) ) {
			return;
		}

		$language       = $this->current_language();
		$swapped_object = false;

		foreach ( $query->tax_query->queries as $index => $clause ) {
			if ( ! is_array( $clause ) ) {
				continue;
			}

			$resolved = $this->resolve_clause( $clause, $language );

			if ( null !== $resolved ) {
				$query->tax_query->queries[ $index ] = $resolved;

				if ( ! $swapped_object ) {
					$swapped_object = $this->pin_queried_object( $query, $resolved );
				}
			}
		}
	}

	/**
	 * Point the main query's queried object at the swapped term.
	 *
	 * Core resolves `get_queried_object()` for tag / category archives from the
	 * `tag` / `category_name` query vars (a slug lookup that returns the lowest term
	 * id, whichever language it is in), not from the tax query rewritten above. The
	 * archive heading, `<title>` and meta description (including Rank Math's) read
	 * that object, so with a same-slug Japanese term they showed the Japanese term
	 * above English posts (Issue #897). `WP_Query::get_queried_object()` returns
	 * the cached property when it is set, so pinning it here wins.
	 *
	 * @param WP_Query            $query    The main query.
	 * @param array<string,mixed> $resolved The translated tax-query clause.
	 * @return bool True when the queried object was replaced.
	 */
	private function pin_queried_object( WP_Query $query, array $resolved ) {
		if ( ! $query->is_category && ! $query->is_tag && ! $query->is_tax ) {
			return false;
		}

		$term_id = isset( $resolved['terms'][0] ) ? (int) $resolved['terms'][0] : 0;
		$term    = $term_id > 0 ? get_term( $term_id, (string) $resolved['taxonomy'] ) : null;

		if ( ! $term instanceof \WP_Term ) {
			return false;
		}

		$query->queried_object    = $term;
		$query->queried_object_id = (int) $term->term_id;

		return true;
	}

	/**
	 * The current language for this request, from the URL prefix.
	 *
	 * @return string
	 */
	private function current_language() {
		$code = $this->parser->parse_from_request();

		return ( null !== $code ) ? $code : $this->repository->default_code();
	}

	/**
	 * Translate one tax-query clause, or null when it must stay as core built it.
	 *
	 * @param array<string,mixed> $clause   A tax_query clause.
	 * @param string              $language Current language code.
	 * @return array<string,mixed>|null
	 */
	private function resolve_clause( array $clause, $language ) {
		$operator = isset( $clause['operator'] ) ? strtoupper( (string) $clause['operator'] ) : 'IN';
		$field    = isset( $clause['field'] ) ? (string) $clause['field'] : 'term_id';

		if ( 'IN' !== $operator || empty( $clause['taxonomy'] ) || empty( $clause['terms'] ) || ! in_array( $field, array( 'slug', 'term_id' ), true ) ) {
			return null;
		}

		$taxonomy = (string) $clause['taxonomy'];
		$term_ids = $this->term_ids( $taxonomy, $field, (array) $clause['terms'] );

		if ( empty( $term_ids ) ) {
			return null;
		}

		update_meta_cache( 'term', $term_ids );

		// Slugs can identify several migrated terms. Retired terms are never
		// translation sources; explicit ids retain their retirement policy.
		$eligible = array_values(
			array_filter(
				$term_ids,
				static function ( $id ) {
					return ! TermArchiveExclusion::is_excluded( $id );
				}
			)
		);
		if ( 'slug' !== $field && count( $eligible ) !== count( $term_ids ) ) {
			return null;
		}
		if ( empty( $eligible ) ) {
			return null;
		}

		$mapped = array();
		foreach ( $eligible as $term_id ) {
			$mapped[] = $this->term_in_language( $term_id, $language );
		}
		$mapped = array_values( array_unique( $mapped ) );

		// Only a slug can be ambiguous across languages; explicit term ids are
		// the caller's own choice and stay as given.
		if ( 'slug' === $field ) {
			$mapped = $this->narrow_to_language( $mapped, $language );
		}

		if ( $mapped === $term_ids ) {
			return null;
		}

		$clause['field'] = 'term_id';
		$clause['terms'] = $mapped;

		return $clause;
	}

	/**
	 * Keep only the terms that belong to $language when several terms remain.
	 *
	 * A migrated site can hold two terms with one slug that are *not* linked as
	 * translations (WPML kept them in separate groups), e.g. an English `wordpress`
	 * tag and a Japanese `wordpress` tag. Core's slug lookup (`get_term_by()`) then
	 * returns only the lowest term id, whichever language it is in, so the other
	 * language's archive is empty (Issue #895). Terms of the URL's language win;
	 * unassigned terms are the next best; when neither exists the set is untouched.
	 *
	 * @param int[]  $term_ids Candidate term ids (already translation-swapped).
	 * @param string $language Current language code.
	 * @return int[]
	 */
	private function narrow_to_language( array $term_ids, $language ) {
		if ( count( $term_ids ) < 2 ) {
			return $term_ids;
		}

		$in_language = array();
		$unassigned  = array();

		foreach ( $term_ids as $term_id ) {
			$link = $this->translations->find_for_object( 'term', $term_id );

			if ( null === $link ) {
				$unassigned[] = $term_id;
			} elseif ( $link->language_code() === $language ) {
				$in_language[] = $term_id;
			}
		}

		if ( ! empty( $in_language ) ) {
			return $in_language;
		}

		return ! empty( $unassigned ) ? $unassigned : $term_ids;
	}

	/**
	 * The term ids a clause refers to.
	 *
	 * A slug can match more than one term when translations share it, so every
	 * match is returned, not just the first.
	 *
	 * @param string           $taxonomy Taxonomy name.
	 * @param string           $field    `slug` or `term_id`.
	 * @param array<int,mixed> $terms    The clause's terms.
	 * @return int[]
	 */
	private function term_ids( $taxonomy, $field, array $terms ) {
		if ( 'term_id' === $field ) {
			return array_values( array_unique( array_filter( array_map( 'intval', $terms ) ) ) );
		}

		$slugs = array_values( array_unique( array_filter( array_map( 'strval', $terms ) ) ) );
		if ( empty( $slugs ) ) {
			return array();
		}

		$ids = $this->term_ids_for_slugs( $taxonomy, $slugs );

		if ( empty( $ids ) ) {
			$fallback = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'slug'       => $slugs,
					'hide_empty' => false,
					'fields'     => 'ids',
				)
			);

			if ( is_array( $fallback ) ) {
				$ids = array_map( 'intval', $fallback );
			}
		}

		return array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
	}

	/**
	 * Every term id that shares one of $slugs in $taxonomy.
	 *
	 * Migrated WPML data can hold duplicate slugs across languages. Core's own
	 * slug-to-id resolution (and `get_terms()` with a `number` cap) may return
	 * only the lowest id, so archives such as `/tag/wordpress/` never see the
	 * Japanese term (Issue #890 / #895).
	 *
	 * @param string        $taxonomy Taxonomy name.
	 * @param array<string> $slugs    Term slugs.
	 * @return int[]
	 */
	private function term_ids_for_slugs( $taxonomy, array $slugs ) {
		global $wpdb;

		$placeholders = implode( ',', array_fill( 0, count( $slugs ), '%s' ) );
		$tt_table     = $wpdb->prefix . 'term_taxonomy';

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- placeholders are generated from a fixed count.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT t.term_id FROM {$wpdb->terms} t INNER JOIN {$tt_table} tt ON t.term_id = tt.term_id WHERE tt.taxonomy = %s AND t.slug IN ($placeholders) ORDER BY t.term_id ASC", ...array_merge( array( $taxonomy ), $slugs ) ) );

		if ( ! is_array( $ids ) ) {
			return array();
		}

		return array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
	}

	/**
	 * The id of $term_id's translation in $language, or $term_id itself.
	 *
	 * @param int    $term_id  Term id.
	 * @param string $language Language code.
	 * @return int
	 */
	private function term_in_language( $term_id, $language ) {
		$link = $this->translations->find_for_object( 'term', $term_id );

		if ( null === $link || $link->language_code() === $language ) {
			return (int) $term_id;
		}

		$target = $this->translations->find_in_group_by_language( $link->group_id(), 'term', $language );

		return null === $target || TermArchiveExclusion::is_excluded( $target->object_id() ) ? (int) $term_id : (int) $target->object_id();
	}
}
