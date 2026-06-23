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
		echo '<label for="wakalang-link-term">' . esc_html__( 'Link an existing term', 'wakalang' ) . '</label>';
		echo '<input type="number" min="1" step="1" id="wakalang-link-term" name="wakalang_link_term" value="" />';
		echo '<p class="description">' . esc_html__( "Enter another term's ID to join its translation group.", 'wakalang' ) . '</p>';
		echo '</div>';

		unset( $taxonomy );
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
		echo '<td><input type="number" min="1" step="1" id="wakalang-link-term" name="wakalang_link_term" value="" />';
		echo '<p class="description">' . esc_html__( "Enter another term's ID to join its translation group when you save.", 'wakalang' ) . '</p>';
		if ( '' !== $group_id ) {
			echo '<label><input type="checkbox" name="wakalang_unlink_term" value="1" /> ' . esc_html__( 'Unlink from translation group', 'wakalang' ) . '</label>';
		}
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
				echo '<td colspan="3"><span class="description">' . esc_html__( 'Not linked', 'wakalang' ) . '</span></td>';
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
	 * Render one list-table language status item.
	 *
	 * @param Language $language Language.
	 * @return string
	 */
	private function render_list_language_item( Language $language ) {
		$flag = Flag::for_language( $language );
		if ( '' === $flag ) {
			return '';
		}

		return sprintf(
			'<span class="wakalang-term-translation" title="%1$s" aria-label="%1$s">%2$s</span>',
			esc_attr( $this->country_name_for_language( $language ) ),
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
			'JP' => 'Japan',
			'US' => 'United States',
			'GB' => 'United Kingdom',
			'KR' => 'South Korea',
			'CN' => 'China',
			'DE' => 'Germany',
			'FR' => 'France',
			'ES' => 'Spain',
			'IT' => 'Italy',
			'PT' => 'Portugal',
			'BR' => 'Brazil',
			'RU' => 'Russia',
			'NL' => 'Netherlands',
			'SE' => 'Sweden',
			'PL' => 'Poland',
			'TR' => 'Turkey',
			'VN' => 'Vietnam',
			'TH' => 'Thailand',
			'ID' => 'Indonesia',
			'SA' => 'Saudi Arabia',
			'IN' => 'India',
			'IL' => 'Israel',
			'GR' => 'Greece',
			'CZ' => 'Czech Republic',
			'DK' => 'Denmark',
			'FI' => 'Finland',
			'NO' => 'Norway',
			'UA' => 'Ukraine',
			'RO' => 'Romania',
			'HU' => 'Hungary',
		);

		return isset( $names[ $country_code ] ) ? $names[ $country_code ] : $country_code;
	}
}
