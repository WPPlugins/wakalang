<?php
/**
 * HTML rendering for the term translation fields and list-table column.
 *
 * @package WakaLang
 */

namespace WakaLang\Admin;

use WakaLang\Language\Flag;
use WakaLang\Language\Language;
use WakaLang\Language\LanguageRepository;
use WakaLang\Translation\TranslationRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Presentation half of {@see TermTranslationFields}: renders the add/edit term
 * form fields and the taxonomy list-table "Translations" column. Split out so the
 * hook wiring, persistence and query filtering in TermTranslationFields stay free
 * of markup; this class holds no save/validation logic. The form field names,
 * nonce ({@see TermTranslationFields::NONCE}) and column key
 * ({@see TermTranslationFields::COLUMN}) are unchanged.
 */
class TermTranslationFieldsRenderer {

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
	 * Render fields on the term creation screen.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return void
	 */
	public function render_add_fields( $taxonomy ) {
		wp_nonce_field( TermTranslationFields::NONCE, TermTranslationFields::NONCE );

		echo '<div class="form-field term-wakalang-language-wrap">';
		echo '<label for="wakalang-term-language">' . esc_html__( 'WakaLang language', 'wakalang' ) . '</label>';
		$this->render_language_select( $this->languages->main_code() );
		echo '<p class="description">' . esc_html__( 'Select the language for this term.', 'wakalang' ) . '</p>';
		echo '</div>';

		echo '<div class="form-field term-wakalang-link-term-wrap">';
		$this->render_translation_search( 0, (string) $taxonomy );
		echo '<details class="wakalang-link-existing-term"><summary>' . esc_html__( 'Advanced: link an existing term', 'wakalang' ) . '</summary>';
		echo '<label for="wakalang-link-term">' . esc_html__( 'Link an existing term', 'wakalang' ) . '</label>';
		echo '<input type="number" min="1" step="1" id="wakalang-link-term" name="wakalang_link_term" value="" />';
		echo '<p class="description">' . esc_html__( "Enter another term's ID to join its translation group.", 'wakalang' ) . '</p>';
		echo '</details>';
		echo '</div>';
	}

	/**
	 * Render fields on the term edit screen.
	 *
	 * @param \WP_Term|object $term     Current term.
	 * @param string          $taxonomy Taxonomy name.
	 * @return void
	 */
	public function render_edit_fields( $term, $taxonomy ) {
		$term_id  = isset( $term->term_id ) ? (int) $term->term_id : 0;
		$link     = $this->translations->find_for_object( 'term', $term_id );
		$current  = $link ? $link->language_code() : $this->languages->default_code();
		$group_id = $link ? $link->group_id() : '';

		echo '<tr class="form-field term-wakalang-language-wrap">';
		echo '<th scope="row"><label for="wakalang-term-language">' . esc_html__( 'WakaLang language', 'wakalang' ) . '</label></th>';
		echo '<td>';
		wp_nonce_field( TermTranslationFields::NONCE, TermTranslationFields::NONCE );
		$this->render_language_select( $current );
		printf( '<input type="hidden" name="wakalang_term_group_id" value="%s" />', esc_attr( $group_id ) );
		echo '<p class="description">' . esc_html__( 'Each translated term keeps its own WordPress slug; WakaLang uses the translation group to resolve the correct term URL for the active language.', 'wakalang' ) . '</p>';
		echo '</td></tr>';

		echo '<tr class="form-field term-wakalang-group-wrap"><th scope="row">' . esc_html__( 'Other languages', 'wakalang' ) . '</th><td>';
		if ( '' !== $group_id ) {
			$this->render_group( $group_id, $term_id, (string) $taxonomy );
		} else {
			echo '<p class="description">' . esc_html__( 'Save the term to start a translation group.', 'wakalang' ) . '</p>';
		}
		echo '</td></tr>';

		echo '<tr class="form-field term-wakalang-link-term-wrap">';
		echo '<th scope="row"><label for="wakalang-link-term">' . esc_html__( 'Link an existing term', 'wakalang' ) . '</label></th>';
		echo '<td>';
		$this->render_translation_search( $term_id, (string) $taxonomy );
		echo '<details class="wakalang-link-existing-term"><summary>' . esc_html__( 'Advanced: link an existing term', 'wakalang' ) . '</summary>';
		echo '<input type="number" min="1" step="1" id="wakalang-link-term" name="wakalang_link_term" value="" />';
		echo '<p class="description">' . esc_html__( "Enter another term's ID to join its translation group when you save.", 'wakalang' ) . '</p>';
		if ( '' !== $group_id ) {
			printf(
				'<label><input type="checkbox" name="wakalang_unlink_term" value="1" data-wakalang-confirm-checkbox="%1$s" /> %2$s</label>',
				esc_attr__( 'Unlink this term from its translation group when you save?', 'wakalang' ),
				esc_html__( 'Unlink from translation group', 'wakalang' )
			);
		}
		echo '</details>';
		echo '</td></tr>';
	}

	/**
	 * Render linked-language status on taxonomy list tables.
	 *
	 * @param string $output  Existing cell output.
	 * @param string $column  Column name.
	 * @param int    $term_id Term id.
	 * @return string
	 */
	public function render_list_column( $output, $column, $term_id ) {
		if ( TermTranslationFields::COLUMN !== (string) $column ) {
			return $output;
		}

		$term_id = (int) $term_id;
		$link    = $this->translations->find_for_object( 'term', $term_id );
		$members = $link ? $this->group_members( $link->group_id() ) : array( $this->languages->main_code() => $term_id );

		$items = array();
		foreach ( $this->languages->enabled() as $language ) {
			if ( ! isset( $members[ $language->code() ] ) ) {
				continue;
			}

			$items[] = $this->render_list_language_item( $language );
		}

		return '<div class="wakalang-term-translations">' . implode( ' ', $items ) . '</div>';
	}

	/**
	 * Render the language select.
	 *
	 * @param string $current Current language code.
	 * @return void
	 */
	private function render_language_select( $current ) {
		echo '<select name="wakalang_term_language" id="wakalang-term-language">';
		foreach ( $this->languages->enabled() as $language ) {
			printf(
				'<option value="%s"%s>%s</option>',
				esc_attr( $language->code() ),
				selected( $language->code(), $current, false ),
				esc_html( $language->display_name() )
			);
		}
		echo '</select>';
	}

	/**
	 * Render members in the current term's group.
	 *
	 * @param string $group_id Group id.
	 * @param int    $term_id  Current term id.
	 * @param string $taxonomy Taxonomy name.
	 * @return void
	 */
	private function render_group( $group_id, $term_id, $taxonomy ) {
		$members = $this->group_members( $group_id );

		echo '<p class="description wakalang-term-group-summary">';
		printf(
			'%1$s <strong>%2$s</strong> <span class="wakalang-term-group-id">%3$s <code>%4$s</code></span>',
			esc_html__( 'Translation group taxonomy:', 'wakalang' ),
			esc_html( $this->taxonomy_label( $taxonomy ) ),
			esc_html__( 'Group ID:', 'wakalang' ),
			esc_html( (string) $group_id )
		);
		echo '</p>';

		echo '<table class="widefat striped wakalang-term-group-table"><thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Language', 'wakalang' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Grouped term', 'wakalang' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Slug', 'wakalang' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Term ID', 'wakalang' ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $this->languages->enabled() as $language ) {
			$code = $language->code();

			echo '<tr>';
			echo '<th scope="row">' . esc_html( $language->display_name() );
			if ( isset( $members[ $code ] ) && (int) $members[ $code ] === $term_id ) {
				echo ' <span class="description">(' . esc_html__( 'Current', 'wakalang' ) . ')</span>';
			}
			echo '</th>';

			if ( isset( $members[ $code ] ) ) {
				$member_id = (int) $members[ $code ];
				$term      = get_term( $member_id, $taxonomy );
				$name      = ( ! is_wp_error( $term ) && isset( $term->name ) ) ? (string) $term->name : sprintf( '#%d', $member_id );
				$slug      = ( ! is_wp_error( $term ) && isset( $term->slug ) ) ? (string) $term->slug : '';
				$edit      = get_edit_term_link( $member_id, $taxonomy );

				echo '<td>';
				if ( $edit ) {
					printf( '<a href="%s">%s</a>', esc_url( $edit ), esc_html( $name ) );
				} else {
					echo esc_html( $name );
				}
				echo '</td>';
				echo '<td><code>' . esc_html( $slug ) . '</code></td>';
				echo '<td><code>' . esc_html( (string) $member_id ) . '</code></td>';
			} else {
				echo '<td colspan="3">' . $this->create_link( $term_id, $code ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- create_link() returns escaped HTML.
			}

			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Human-readable taxonomy name for admin group summaries.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return string
	 */
	private function taxonomy_label( $taxonomy ) {
		if ( function_exists( 'get_taxonomy' ) ) {
			$object = get_taxonomy( $taxonomy );
			if ( $object && isset( $object->labels->singular_name ) && '' !== (string) $object->labels->singular_name ) {
				return (string) $object->labels->singular_name;
			}
		}

		return (string) $taxonomy;
	}

	/**
	 * Build a nonce-protected "create translation" link (returns escaped HTML).
	 *
	 * @param int    $term_id Source term id.
	 * @param string $code    Target language code.
	 * @return string
	 */
	private function create_link( $term_id, $code ) {
		$url = TermTranslationFields::create_translation_url( $term_id, $code );

		return '<a href="' . esc_url( $url ) . '" class="button button-small">' . esc_html__( 'Create translation', 'wakalang' ) . '</a>';
	}

	/**
	 * Render the translation-candidate search widget (issue #442). Pure markup:
	 * all behavior (the ajax call, filtering, keyboard handling, writing the
	 * chosen id into #wakalang-link-term) lives in the enqueued
	 * term-translation-search.js, which self-guards on the
	 * [data-wakalang-translation-search] container below. Mirrors
	 * {@see \WakaLang\Admin\PostTranslationMetaBox::render_translation_search()};
	 * the fixed `taxonomy` scope stands in for that widget's post-type filter,
	 * since a term screen is always scoped to a single taxonomy.
	 *
	 * @param int    $term_id  Current term id (0 on the "add new term" screen);
	 *                         excluded from search results.
	 * @param string $taxonomy Current taxonomy.
	 * @return void
	 */
	private function render_translation_search( $term_id, $taxonomy ) {
		$attributes = array(
			'data-wakalang-translation-search' => '1',
			'data-ajax-url'                    => admin_url( 'admin-ajax.php' ),
			'data-action'                      => TermTranslationCandidateSearchController::AJAX_ACTION,
			'data-nonce'                       => wp_create_nonce( TermTranslationCandidateSearchController::NONCE_ACTION ),
			'data-exclude'                     => (string) (int) $term_id,
			'data-taxonomy'                    => $taxonomy,
			'data-language-field'              => 'wakalang-term-language',
			'data-target-field'                => 'wakalang-link-term',
			'data-i18n-searching'              => __( 'Searching…', 'wakalang' ),
			'data-i18n-error'                  => __( 'Something went wrong. Try again.', 'wakalang' ),
			'data-i18n-no-results'             => __( 'No matching terms found.', 'wakalang' ),
			/* translators: %s: number of search results. */
			'data-i18n-results-template'       => __( '%s results found.', 'wakalang' ),
			/* translators: %s: selected term name and language. */
			'data-i18n-selected-template'      => __( 'Selected: %s', 'wakalang' ),
			'data-i18n-clear'                  => __( 'Clear selection', 'wakalang' ),
			'data-i18n-conflict'               => __( 'The selected language already has a different term in that group; saving will not change the link.', 'wakalang' ),
		);

		echo '<div class="wakalang-translation-search"';
		foreach ( $attributes as $name => $value ) {
			printf( ' %s="%s"', esc_attr( $name ), esc_attr( $value ) );
		}
		echo '>';

		echo '<p><label for="wakalang-translation-search-input"><strong>' . esc_html__( 'Link an existing translation', 'wakalang' ) . '</strong></label></p>';

		echo '<p class="wakalang-translation-search__query">';
		echo '<input type="text" id="wakalang-translation-search-input" class="widefat" autocomplete="off" placeholder="' . esc_attr__( 'Search by name or term ID…', 'wakalang' ) . '" aria-describedby="wakalang-translation-search-status" />';
		echo '</p>';

		echo '<p class="wakalang-translation-search__filters">';
		echo '<label class="screen-reader-text" for="wakalang-translation-search-language">' . esc_html__( 'Filter by language', 'wakalang' ) . '</label>';
		echo '<select id="wakalang-translation-search-language"><option value="">' . esc_html__( 'Any language', 'wakalang' ) . '</option>';
		foreach ( $this->languages->enabled() as $language ) {
			printf( '<option value="%s">%s</option>', esc_attr( $language->code() ), esc_html( $language->display_name() ) );
		}
		echo '</select>';
		echo '</p>';

		echo '<div id="wakalang-translation-search-status" class="wakalang-translation-search__status" role="status" aria-live="polite"></div>';
		echo '<ul class="wakalang-translation-search__results" aria-label="' . esc_attr__( 'Search results', 'wakalang' ) . '"></ul>';
		echo '<div class="wakalang-translation-search__selected" aria-live="polite"></div>';

		echo '</div>';
	}

	/**
	 * Render one list-table language status item.
	 *
	 * A language whose locale can't resolve to a flag emoji still gets an
	 * item — the title/emoji both fall back to its display name (#441) rather
	 * than the item vanishing, unifying with PostListLanguageFlags and
	 * PostTranslationMetaBox.
	 *
	 * @param Language $language Language.
	 * @return string
	 */
	private function render_list_language_item( Language $language ) {
		$emoji = Flag::for_language( $language );
		$flag  = '' !== $emoji ? $emoji : $language->display_name();
		$title = '' !== $emoji ? $this->country_name_for_language( $language ) : $language->display_name();

		return sprintf(
			'<span class="wakalang-term-translation" title="%1$s" aria-label="%1$s">%2$s</span>',
			esc_attr( $title ),
			esc_html( $flag )
		);
	}

	/**
	 * Translation-group term members by language code.
	 *
	 * @param string $group_id Translation group id.
	 * @return array<string,int>
	 */
	private function group_members( $group_id ) {
		$members = array();
		foreach ( $this->translations->translations_in_group( $group_id ) as $member ) {
			if ( 'term' === $member->object_type() ) {
				$members[ $member->language_code() ] = $member->object_id();
			}
		}

		return $members;
	}

	/**
	 * Country name for a configured language.
	 *
	 * @param Language $language Language.
	 * @return string
	 */
	private function country_name_for_language( Language $language ) {
		$country_code = Flag::country_code( $language->locale(), $language->code() );

		$names = array(
			'JP' => __( 'Japan', 'wakalang' ),
			'US' => __( 'United States', 'wakalang' ),
			'GB' => __( 'United Kingdom', 'wakalang' ),
			'KR' => __( 'South Korea', 'wakalang' ),
			'CN' => __( 'China', 'wakalang' ),
			'DE' => __( 'Germany', 'wakalang' ),
			'FR' => __( 'France', 'wakalang' ),
			'ES' => __( 'Spain', 'wakalang' ),
			'IT' => __( 'Italy', 'wakalang' ),
			'PT' => __( 'Portugal', 'wakalang' ),
			'BR' => __( 'Brazil', 'wakalang' ),
			'RU' => __( 'Russia', 'wakalang' ),
			'NL' => __( 'Netherlands', 'wakalang' ),
			'SE' => __( 'Sweden', 'wakalang' ),
			'PL' => __( 'Poland', 'wakalang' ),
			'TR' => __( 'Turkey', 'wakalang' ),
			'VN' => __( 'Vietnam', 'wakalang' ),
			'TH' => __( 'Thailand', 'wakalang' ),
			'ID' => __( 'Indonesia', 'wakalang' ),
			'SA' => __( 'Saudi Arabia', 'wakalang' ),
			'IN' => __( 'India', 'wakalang' ),
			'IL' => __( 'Israel', 'wakalang' ),
			'GR' => __( 'Greece', 'wakalang' ),
			'CZ' => __( 'Czech Republic', 'wakalang' ),
			'DK' => __( 'Denmark', 'wakalang' ),
			'FI' => __( 'Finland', 'wakalang' ),
			'NO' => __( 'Norway', 'wakalang' ),
			'UA' => __( 'Ukraine', 'wakalang' ),
			'RO' => __( 'Romania', 'wakalang' ),
			'HU' => __( 'Hungary', 'wakalang' ),
		);

		return isset( $names[ $country_code ] ) ? $names[ $country_code ] : $country_code;
	}
}
