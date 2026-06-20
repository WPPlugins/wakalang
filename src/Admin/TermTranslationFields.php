<?php
/**
 * Term add/edit fields for linking taxonomy terms to translation groups.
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
 * Adds Free/manual multilingual metadata to term screens.
 */
class TermTranslationFields {

	const NONCE  = 'wakalang_term_translation';
	const COLUMN = 'wakalang_term_translations';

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
	 * Hook every public, UI-backed taxonomy term screen.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'created_term', array( $this, 'save' ), 10, 3 );
		add_action( 'edited_term', array( $this, 'save' ), 10, 3 );
		add_filter( 'term_name', array( $this, 'filter_term_name' ), 10, 2 );
		add_filter( 'get_terms_args', array( $this, 'filter_get_terms_args' ), 10, 2 );

		foreach ( $this->taxonomies() as $taxonomy ) {
			add_action( $taxonomy . '_add_form_fields', array( $this, 'render_add_fields' ) );
			add_action( $taxonomy . '_edit_form_fields', array( $this, 'render_edit_fields' ), 10, 2 );
			add_filter( 'manage_edit-' . $taxonomy . '_columns', array( $this, 'filter_list_columns' ) );
			add_filter( 'manage_' . $taxonomy . '_custom_column', array( $this, 'render_list_column' ), 10, 3 );
		}
	}

	/**
	 * Render fields on the term creation screen.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return void
	 */
	public function render_add_fields( $taxonomy ) {
		wp_nonce_field( self::NONCE, self::NONCE );

		echo '<div class="form-field term-wakalang-language-wrap">';
		echo '<label for="wakalang-term-language">' . esc_html__( 'WakaLang language', 'wakalang' ) . '</label>';
		$this->render_language_select( $this->main_language_code() );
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
		wp_nonce_field( self::NONCE, self::NONCE );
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
	 * Add the translation status column to taxonomy list tables.
	 *
	 * @param array<string,string> $columns Existing columns.
	 * @return array<string,string>
	 */
	public function filter_list_columns( array $columns ) {
		if ( empty( $this->languages->enabled() ) ) {
			return $columns;
		}

		$filtered = array();
		foreach ( $columns as $key => $label ) {
			$filtered[ $key ] = $label;

			if ( 'name' === $key ) {
				$filtered[ self::COLUMN ] = __( 'Translations', 'wakalang' );
			}
		}

		if ( ! isset( $filtered[ self::COLUMN ] ) ) {
			$filtered[ self::COLUMN ] = __( 'Translations', 'wakalang' );
		}

		return $filtered;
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
		if ( self::COLUMN !== (string) $column ) {
			return $output;
		}

		$term_id = (int) $term_id;
		$link    = $this->translations->find_for_object( 'term', $term_id );
		$members = $link ? $this->group_members( $link->group_id() ) : array( $this->main_language_code() => $term_id );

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
	 * Replace translated term names in the list table with the main-language name.
	 *
	 * @param string   $name Term name as prepared by WordPress.
	 * @param \WP_Term $term Term object.
	 * @return string
	 */
	public function filter_term_name( $name, $term ) {
		if ( ! is_admin() ) {
			return $name;
		}

		$link = $this->translations->find_for_object( 'term', (int) $term->term_id );
		if ( null === $link ) {
			return $name;
		}

		$main_code = $this->main_language_code();
		if ( $link->language_code() === $main_code ) {
			return $name;
		}

		$main = $this->translations->find_in_group_by_language( $link->group_id(), 'term', $main_code );
		if ( null === $main ) {
			return $name;
		}

		$main_term = get_term( $main->object_id(), (string) $main->object_subtype() );
		if ( is_wp_error( $main_term ) ) {
			return $name;
		}

		return $main_term->name;
	}

	/**
	 * Remove translated term rows from taxonomy list tables so only the main
	 * language term remains visible for each group.
	 *
	 * @param array<string,mixed> $args      Terms query args.
	 * @param string|string[]     $taxonomies Taxonomy names.
	 * @return array<string,mixed>
	 */
	public function filter_get_terms_args( array $args, $taxonomies ) {
		if ( ! $this->should_filter_term_list() ) {
			return $args;
		}

		$taxonomies = array_values(
			array_filter(
				array_map( 'strval', (array) $taxonomies )
			)
		);

		$supported = array_values( array_intersect( $taxonomies, $this->taxonomies() ) );
		if ( empty( $supported ) || empty( $this->languages->enabled() ) ) {
			return $args;
		}

		$exclude = isset( $args['exclude'] ) ? array_map( 'intval', (array) $args['exclude'] ) : array();
		$exclude = array_merge( $exclude, $this->exclude_non_main_language_terms( $supported ) );
		$exclude = array_values( array_unique( array_filter( $exclude ) ) );

		if ( empty( $exclude ) ) {
			return $args;
		}

		$args['exclude'] = $exclude;

		return $args;
	}

	/**
	 * Persist term language/group metadata.
	 *
	 * @param int    $term_id  Term id.
	 * @param int    $tt_id    Term-taxonomy id.
	 * @param string $taxonomy Taxonomy name.
	 * @return void
	 */
	public function save( $term_id, $tt_id, $taxonomy ) {
		unset( $tt_id );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified inside should_save().
		if ( ! $this->should_save( (int) $term_id, (string) $taxonomy, wp_unslash( $_POST ) ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified inside should_save().
		if ( ! empty( $_POST['wakalang_unlink_term'] ) ) {
			$this->translations->unlink( 'term', (int) $term_id );
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified inside should_save().
		$language = isset( $_POST['wakalang_term_language'] ) ? sanitize_key( wp_unslash( $_POST['wakalang_term_language'] ) ) : '';
		if ( ! $this->languages->is_valid_code( $language ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified inside should_save().
		$raw_group = isset( $_POST['wakalang_term_group_id'] ) ? sanitize_text_field( wp_unslash( $_POST['wakalang_term_group_id'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified inside should_save().
		$link_term = isset( $_POST['wakalang_link_term'] ) ? (int) $_POST['wakalang_link_term'] : 0;

		$group_id = $this->target_group_for( $raw_group, $link_term, (int) $term_id );

		$this->translations->link( 'term', (int) $term_id, $language, $group_id, (string) $taxonomy );
	}

	/**
	 * Resolve the group a term should join.
	 *
	 * @param string $raw_group       Hidden group-id field value.
	 * @param int    $link_term       "Link existing term" field value.
	 * @param int    $current_term_id Term being saved.
	 * @return string|null
	 */
	public function target_group_for( $raw_group, $link_term, $current_term_id ) {
		$link_term = $this->valid_link_term( $link_term, (int) $current_term_id );

		if ( $link_term > 0 ) {
			$target = $this->translations->find_for_object( 'term', $link_term );
			if ( null !== $target ) {
				return $target->group_id();
			}
		}

		return $this->valid_group_id( (string) $raw_group );
	}

	/**
	 * Whether save() should persist.
	 *
	 * @param int                 $term_id   Term id.
	 * @param string              $taxonomy  Taxonomy name.
	 * @param array<string,mixed> $post_data Unslashed post data.
	 * @return bool
	 */
	public function should_save( $term_id, $taxonomy, array $post_data ) {
		if ( ! in_array( (string) $taxonomy, $this->taxonomies(), true ) ) {
			return false;
		}

		if ( empty( $post_data[ self::NONCE ] ) || ! wp_verify_nonce( sanitize_text_field( $post_data[ self::NONCE ] ), self::NONCE ) ) {
			return false;
		}

		if ( ! current_user_can( 'manage_categories' ) && ! current_user_can( 'edit_term', $term_id ) ) {
			return false;
		}

		return ! empty( $post_data['wakalang_term_language'] ) || ! empty( $post_data['wakalang_unlink_term'] );
	}

	/**
	 * The WakaLang language matching the WordPress site locale.
	 *
	 * Falls back to the configured WakaLang default when the site locale is not
	 * represented in the enabled language registry.
	 *
	 * @return string
	 */
	public function main_language_code() {
		return $this->languages->main_code();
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
	 * Term ids that should be hidden from taxonomy list tables.
	 *
	 * Only translated terms that are not the current site's main-language member
	 * of their group are removed. If a group does not have a main-language member
	 * yet, the existing term remains visible.
	 *
	 * @param string[] $taxonomies Taxonomy names.
	 * @return int[]
	 */
	private function exclude_non_main_language_terms( array $taxonomies ) {
		$main_code = $this->main_language_code();
		$groups    = array();

		foreach ( $this->translations->all_links() as $link ) {
			if ( 'term' !== $link->object_type() ) {
				continue;
			}

			if ( ! in_array( $link->object_subtype(), $taxonomies, true ) ) {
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
				if ( $language_code === $main_code ) {
					continue;
				}

				$exclude[] = (int) $object_id;
			}
		}

		return array_values( array_unique( $exclude ) );
	}

	/**
	 * Whether the current admin request is the taxonomy list table.
	 *
	 * @return bool
	 */
	private function should_filter_term_list() {
		if ( ! is_admin() ) {
			return false;
		}

		$pagenow = isset( $GLOBALS['pagenow'] ) ? (string) $GLOBALS['pagenow'] : '';
		return 'edit-tags.php' === $pagenow;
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

	/**
	 * Taxonomies that expose manual term translation fields.
	 *
	 * @return string[]
	 */
	private function taxonomies() {
		if ( ! function_exists( 'get_taxonomies' ) ) {
			return array( 'category', 'post_tag' );
		}

		$taxonomies = get_taxonomies(
			array(
				'public'  => true,
				'show_ui' => true,
			),
			'names'
		);

		return array_values( array_map( 'strval', $taxonomies ) );
	}

	/**
	 * A positive "link existing term" id that is not the current term.
	 *
	 * @param int $value           Raw id.
	 * @param int $current_term_id Term being saved.
	 * @return int
	 */
	private function valid_link_term( $value, $current_term_id ) {
		$id = (int) $value;

		return ( $id > 0 && $id !== (int) $current_term_id ) ? $id : 0;
	}

	/**
	 * Validate a UUID v4 group id, returning it or null.
	 *
	 * @param string $value Candidate group id.
	 * @return string|null
	 */
	private function valid_group_id( $value ) {
		$value = (string) $value;

		return preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value )
			? $value
			: null;
	}
}
