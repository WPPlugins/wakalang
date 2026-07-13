<?php
/**
 * Translatable post type selection and resolution.
 *
 * @package WakaLang
 */

namespace WakaLang\Infrastructure;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves the post types WakaLang should treat as translatable.
 *
 * Posts and pages are always included. Administrators may opt in additional
 * public post types from the settings screen; runtime consumers call all() to
 * read the merged set while the settings UI calls available_choices() to render
 * the opt-in checkboxes.
 */
class TranslatablePostTypes {

	/**
	 * The always-on default translatable post types.
	 *
	 * @var string[]
	 */
	const DEFAULT_TYPES = array( 'post', 'page' );

	/**
	 * Persisted plugin options.
	 *
	 * @var Options
	 */
	private $options;

	/**
	 * Constructor.
	 *
	 * @param Options $options Options gateway.
	 */
	public function __construct( Options $options ) {
		$this->options = $options;
	}

	/**
	 * The full list of translatable post types.
	 *
	 * @return string[]
	 */
	public function all() {
		$types = array_merge( self::DEFAULT_TYPES, $this->selected_custom_types() );
		$types = array_values( array_unique( array_filter( array_map( 'sanitize_key', $types ) ) ) );

		/**
		 * Filter the post types WakaLang treats as translatable.
		 *
		 * @since 0.4.0
		 *
		 * @param string[]             $types    Translatable post types.
		 * @param array<string,mixed>   $settings Current WakaLang settings.
		 */
		$types = (array) apply_filters( 'wakalang_translatable_post_types', $types, $this->options->get_settings() );

		return array_values( array_unique( array_filter( array_map( 'sanitize_key', $types ) ) ) );
	}

	/**
	 * Whether a post type should be treated as translatable.
	 *
	 * @param string $post_type Post type slug.
	 * @return bool
	 */
	public function supports( $post_type ) {
		return in_array( sanitize_key( (string) $post_type ), $this->all(), true );
	}

	/**
	 * Public custom post types that may be opted into translation.
	 *
	 * Posts, pages and attachments are omitted because the default package already
	 * covers the first two and attachments are intentionally out of scope.
	 *
	 * @return array<string,string>
	 */
	public function available_choices() {
		if ( ! function_exists( 'get_post_types' ) ) {
			return array();
		}

		$types = get_post_types( array( 'public' => true ), 'objects' );

		unset( $types['attachment'] );
		unset( $types['post'] );
		unset( $types['page'] );

		$choices = array();
		foreach ( $types as $slug => $type ) {
			$slug = sanitize_key( (string) $slug );
			if ( '' === $slug ) {
				continue;
			}

			$choices[ $slug ] = $this->label_for_type( $slug, $type );
		}

		natcasesort( $choices );

		return $choices;
	}

	/**
	 * Human label for a translatable post type (including post/page, which
	 * available_choices() deliberately omits).
	 *
	 * @param string $slug Post type slug.
	 * @return string
	 */
	public function label( $slug ) {
		$slug = sanitize_key( (string) $slug );
		if ( '' === $slug ) {
			return '';
		}

		return $this->label_for_type( $slug, get_post_type_object( $slug ) );
	}

	/**
	 * The selected extra post types, filtered to available public choices.
	 *
	 * @return string[]
	 */
	private function selected_custom_types() {
		$settings = $this->options->get_settings();
		$selected = isset( $settings['translatable_post_types'] ) && is_array( $settings['translatable_post_types'] )
			? $settings['translatable_post_types']
			: array();
		$chosen   = array();

		foreach ( $selected as $slug ) {
			$slug = sanitize_key( (string) $slug );
			if ( '' !== $slug && ! in_array( $slug, self::DEFAULT_TYPES, true ) ) {
				$chosen[] = $slug;
			}
		}

		return array_values( array_unique( $chosen ) );
	}

	/**
	 * Resolve a public post type object to a human label.
	 *
	 * @param string $slug Post type slug.
	 * @param mixed  $type Post type object or fallback value.
	 * @return string
	 */
	private function label_for_type( $slug, $type ) {
		if ( is_object( $type ) ) {
			if ( isset( $type->labels->name ) && '' !== (string) $type->labels->name ) {
				return (string) $type->labels->name;
			}

			if ( isset( $type->label ) && '' !== (string) $type->label ) {
				return (string) $type->label;
			}
		}

		return (string) $slug;
	}
}
