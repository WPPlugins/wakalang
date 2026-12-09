<?php
/**
 * Finds site code that calls WPML's API directly.
 *
 * @package WakaLang
 */

namespace WakaLang\Migration;

use WakaLang\Integrations\WpmlLanguageVisibility;

defined( 'ABSPATH' ) || exit;

/**
 * Lists where site-owned code depends on WPML's API (W16).
 *
 * Code that calls `apply_filters( 'wpml_current_language', … )`, echoes
 * `[wpml_language_selector_widget]` or reads `ICL_LANGUAGE_CODE` keeps working
 * only while WPML is active: once WPML is deactivated the shortcode prints as
 * text and the filters return their default. The scanner reads the places a
 * site keeps such code — Code Snippets (`{prefix}snippets`, active snippets
 * only), the active theme and its parent, mu-plugins, and code or shortcodes
 * stored in options — plus, for blocks WPML limited to one language
 * (`"wpml_language":"en"`, W19), block widgets (options), theme block
 * templates and post content (posts, reusable blocks, template parts) — and reports each usage with the WakaLang replacement and
 * whether the WPML compatibility layer ({@see \WakaLang\Integrations\WpmlCompatLayer})
 * keeps it working.
 *
 * Only usage contexts are matched (a hook name passed to a hook function, a
 * shortcode tag, a function call, an `ICL_LANGUAGE_*` constant, a
 * `"wpml_language"` block attribute naming a language), not every
 * `wpml_` word, so configuration keys and variable names are not reported.
 * Read-only and bounded: every source has a file/row/byte cap and the result
 * says when one was hit.
 */
class WpmlApiUsageScanner {

	const SOURCE_SNIPPET   = 'snippet';
	const SOURCE_THEME     = 'theme';
	const SOURCE_MU_PLUGIN = 'mu_plugin';
	const SOURCE_OPTION    = 'option';
	const SOURCE_POST      = 'post';
	const SOURCE_WIDGET    = 'widget';

	/**
	 * Most files read from one directory tree.
	 */
	const MAX_FILES = 2000;

	/**
	 * Files larger than this (bytes) are skipped.
	 */
	const MAX_FILE_BYTES = 524288;

	/**
	 * Most bytes read from files in one scan.
	 */
	const MAX_TOTAL_BYTES = 8388608;

	/**
	 * Most snippet / option rows read.
	 */
	const MAX_ROWS = 500;

	/**
	 * Most usages reported.
	 */
	const MAX_USAGES = 500;

	/**
	 * Directory names never descended into.
	 *
	 * @var array<int,string>
	 */
	const SKIP_DIRS = array( 'node_modules', 'vendor', '.git', '.svn' );

	/**
	 * Option name prefixes that belong to WPML itself or hold no site code.
	 *
	 * @var array<int,string>
	 */
	const SKIP_OPTION_PREFIXES = array( 'icl_', 'wpml_', '_icl', '_wpml', 'wpml-', '_transient', '_site_transient', 'wakalang_' );

	/**
	 * Options that never hold site code.
	 *
	 * @var array<int,string>
	 */
	const SKIP_OPTIONS = array( 'active_plugins', 'recently_activated', 'rewrite_rules', 'cron', 'uninstall_plugins', 'active_sitewide_plugins' );

	/**
	 * Database access.
	 *
	 * @var \wpdb
	 */
	private $wpdb;

	/**
	 * Theme directories to scan (null: the active theme and its parent).
	 *
	 * @var array<int,string>|null
	 */
	private $theme_dirs;

	/**
	 * The mu-plugins directory to scan (null: WPMU_PLUGIN_DIR).
	 *
	 * @var string|null
	 */
	private $mu_dir;

	/**
	 * Bytes read from files in the current scan.
	 *
	 * @var int
	 */
	private $bytes_read = 0;

	/**
	 * Whether a cap was hit in the current scan.
	 *
	 * @var bool
	 */
	private $truncated = false;

	/**
	 * Constructor.
	 *
	 * @param \wpdb                  $wpdb       Database access.
	 * @param array<int,string>|null $theme_dirs Theme directories (tests); null for the active theme.
	 * @param string|null            $mu_dir     mu-plugins directory (tests); null for WPMU_PLUGIN_DIR.
	 */
	public function __construct( \wpdb $wpdb, $theme_dirs = null, $mu_dir = null ) {
		$this->wpdb       = $wpdb;
		$this->theme_dirs = null === $theme_dirs ? null : array_values( (array) $theme_dirs );
		$this->mu_dir     = null === $mu_dir ? null : (string) $mu_dir;
	}

	/**
	 * The result shape when nothing was scanned.
	 *
	 * @param bool $compat_enabled Whether the compatibility layer is enabled.
	 * @return array<string,mixed>
	 */
	public static function empty_result( $compat_enabled = false ) {
		return array(
			'scanned'        => false,
			'compat_enabled' => (bool) $compat_enabled,
			'total'          => 0,
			'warnings'       => 0,
			'truncated'      => false,
			'usages'         => array(),
		);
	}

	/**
	 * Scan every source.
	 *
	 * @param bool $compat_enabled Whether the compatibility layer will serve the covered symbols.
	 * @return array<string,mixed>
	 */
	public function scan( $compat_enabled ) {
		$this->bytes_read = 0;
		$this->truncated  = false;

		$usages = array_merge(
			$this->scan_snippets(),
			$this->scan_themes(),
			$this->scan_mu_plugins(),
			$this->scan_options(),
			$this->scan_posts(),
			$this->scan_widgets()
		);

		return $this->build_result( $usages, $compat_enabled );
	}

	/**
	 * Turn raw usages into the reported result.
	 *
	 * @param array<int,array<string,mixed>> $usages         Raw usages.
	 * @param bool                           $compat_enabled Whether the compatibility layer is enabled.
	 * @return array<string,mixed>
	 */
	public function build_result( array $usages, $compat_enabled ) {
		$result                   = self::empty_result( $compat_enabled );
		$result['scanned']        = true;
		$result['truncated']      = $this->truncated;
		$result['compat_enabled'] = (bool) $compat_enabled;

		if ( count( $usages ) > self::MAX_USAGES ) {
			$usages              = array_slice( $usages, 0, self::MAX_USAGES );
			$result['truncated'] = true;
		}

		foreach ( $usages as $usage ) {
			$usage['covered']   = $compat_enabled && $usage['compat'];
			$result['usages'][] = $usage;
			if ( ! $usage['covered'] ) {
				++$result['warnings'];
			}
		}

		$result['total'] = count( $result['usages'] );

		return $result;
	}

	/**
	 * Find the WPML API usages in one piece of code or stored content.
	 *
	 * @param string $source   One of the SOURCE_* constants.
	 * @param string $location Human-readable location (path, snippet, option name).
	 * @param string $text     The code or content.
	 * @return array<int,array<string,mixed>>
	 */
	public static function scan_text( $source, $location, $text ) {
		$text = (string) $text;

		if ( false === stripos( $text, 'wpml_' ) && false === stripos( $text, 'icl_' ) ) {
			return array();
		}

		$found = array();

		if ( preg_match_all( '/\b(apply_filters(?:_ref_array)?|do_action(?:_ref_array)?|add_filter|add_action|remove_filter|remove_action|has_filter|has_action)\s*\(\s*([\'"])((?:wpml|icl)_[a-z0-9_]+)\2/i', $text, $m, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $m[3] as $i => $hit ) {
				$fn      = strtolower( $m[1][ $i ][0] );
				$kind    = 0 === strpos( $fn, 'apply_filters' ) ? WpmlApiCatalog::KIND_FILTER : ( 0 === strpos( $fn, 'do_action' ) ? WpmlApiCatalog::KIND_ACTION : WpmlApiCatalog::KIND_HOOK );
				$found[] = array( $hit[0], $kind, $hit[1] );
			}
		}

		if ( preg_match_all( '/\[((?:wpml|icl)_[a-z0-9_]+)(?=[\s\]\/])/', $text, $m, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $m[1] as $hit ) {
				$found[] = array( $hit[0], WpmlApiCatalog::KIND_SHORTCODE, $hit[1] );
			}
		}

		if ( preg_match_all( '/(?<![\w$>:\\\\\'"-])((?:wpml|icl)_[a-z0-9_]+)\s*\(/i', $text, $m, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $m[1] as $hit ) {
				// A definition (`function icl_foo(`) is not a call into WPML.
				if ( preg_match( '/function\s+&?\s*$/i', substr( $text, max( 0, $hit[1] - 20 ), min( 20, $hit[1] ) ) ) ) {
					continue;
				}
				$found[] = array( $hit[0], WpmlApiCatalog::KIND_FUNCTION, $hit[1] );
			}
		}

		if ( preg_match_all( '/(?<![\w$])(ICL_LANGUAGE_(?:CODE|NAME_EN|NAME))(?!\w)/', $text, $m, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $m[1] as $hit ) {
				$found[] = array( $hit[0], WpmlApiCatalog::KIND_CONSTANT, $hit[1] );
			}
		}

		// A block shown in one language only (W19). `all` shows everywhere and
		// needs nothing, so only a value naming languages is reported.
		if ( preg_match_all( '/"(wpml_language)"\s*:\s*("(?:[^"\\\\]|\\\\.)*"|\[[^\]]*\])/', $text, $m, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $m[1] as $i => $hit ) {
				$value = json_decode( $m[2][ $i ][0], true );
				if ( WpmlLanguageVisibility::is_restricted( $value ) ) {
					$found[] = array( $hit[0], WpmlApiCatalog::KIND_BLOCK_ATTRIBUTE, $hit[1] );
				}
			}
		}

		usort(
			$found,
			static function ( $a, $b ) {
				return $a[2] - $b[2];
			}
		);

		$usages = array();
		foreach ( $found as $hit ) {
			list( $symbol, $kind, $offset ) = $hit;

			$line = 1 + substr_count( $text, "\n", 0, $offset );
			$key  = $line . '|' . $symbol . '|' . $kind;
			if ( isset( $usages[ $key ] ) ) {
				continue;
			}

			$usages[ $key ] = array(
				'source'      => (string) $source,
				'location'    => (string) $location,
				'line'        => $line,
				'symbol'      => $symbol,
				'kind'        => $kind,
				'replacement' => WpmlApiCatalog::replacement( $symbol, $kind ),
				'compat'      => WpmlApiCatalog::is_compat( $symbol, $kind ),
			);
		}

		return array_values( $usages );
	}

	/**
	 * Active Code Snippets snippets.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function scan_snippets() {
		$db    = $this->wpdb;
		$table = $db->prefix . 'snippets';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off read-only diagnostic.
		if ( $table !== $db->get_var( $db->prepare( 'SHOW TABLES LIKE %s', $db->esc_like( $table ) ) ) ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off read-only diagnostic.
		$rows = $db->get_results( $db->prepare( 'SELECT id, name, code FROM %i WHERE active = 1 ORDER BY id LIMIT %d', $table, self::MAX_ROWS + 1 ), ARRAY_A );
		$rows = is_array( $rows ) ? $rows : array();
		if ( count( $rows ) > self::MAX_ROWS ) {
			$rows            = array_slice( $rows, 0, self::MAX_ROWS );
			$this->truncated = true;
		}

		$usages = array();
		foreach ( $rows as $row ) {
			if ( ! isset( $row['code'] ) ) {
				continue;
			}
			$location = sprintf(
				/* translators: 1: snippet id, 2: snippet title. */
				__( 'Code Snippets #%1$d "%2$s"', 'wakalang' ),
				isset( $row['id'] ) ? (int) $row['id'] : 0,
				isset( $row['name'] ) ? (string) $row['name'] : ''
			);
			$usages = array_merge( $usages, self::scan_text( self::SOURCE_SNIPPET, $location, (string) $row['code'] ) );
		}

		return $usages;
	}

	/**
	 * The active theme and its parent.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function scan_themes() {
		$dirs = $this->theme_dirs;
		if ( null === $dirs ) {
			$dirs = array_unique( array( get_stylesheet_directory(), get_template_directory() ) );
		}

		$usages = array();
		foreach ( $dirs as $dir ) {
			$usages = array_merge( $usages, $this->scan_dir( self::SOURCE_THEME, (string) $dir, array( 'php', 'html' ) ) );
		}

		return $usages;
	}

	/**
	 * Must-use plugins.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function scan_mu_plugins() {
		$dir = $this->mu_dir;
		if ( null === $dir ) {
			$dir = defined( 'WPMU_PLUGIN_DIR' ) ? WPMU_PLUGIN_DIR : '';
		}

		return '' === $dir ? array() : $this->scan_dir( self::SOURCE_MU_PLUGIN, $dir, array( 'php' ) );
	}

	/**
	 * Code and shortcodes stored in options (widgets, theme options, …).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function scan_options() {
		$db = $this->wpdb;

		$where = array();
		$args  = array( $db->options );
		foreach ( array( 'wpml_', 'icl_', 'ICL_LANGUAGE_' ) as $needle ) {
			$where[] = 'option_value LIKE %s';
			$args[]  = '%' . $db->esc_like( $needle ) . '%';
		}
		$exclude = array();
		foreach ( self::SKIP_OPTION_PREFIXES as $prefix ) {
			$exclude[] = 'option_name NOT LIKE %s';
			$args[]    = $db->esc_like( $prefix ) . '%';
		}
		$args[] = self::MAX_ROWS + 1;

		$sql = 'SELECT option_name, option_value FROM %i WHERE (' . implode( ' OR ', $where ) . ') AND ' . implode( ' AND ', $exclude ) . ' ORDER BY option_id LIMIT %d';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- placeholders only; one-off read-only diagnostic.
		$rows = $db->get_results( $db->prepare( $sql, $args ), ARRAY_A );
		$rows = is_array( $rows ) ? $rows : array();
		if ( count( $rows ) > self::MAX_ROWS ) {
			$rows            = array_slice( $rows, 0, self::MAX_ROWS );
			$this->truncated = true;
		}

		$usages = array();
		foreach ( $rows as $row ) {
			if ( ! isset( $row['option_name'], $row['option_value'] ) ) {
				continue;
			}
			$name = (string) $row['option_name'];
			if ( in_array( $name, self::SKIP_OPTIONS, true ) ) {
				continue;
			}
			$usages = array_merge( $usages, self::scan_text( self::SOURCE_OPTION, $name, (string) $row['option_value'] ) );
		}

		return $usages;
	}

	/**
	 * Post content holding blocks WPML limited to one language (W19).
	 *
	 * Covers posts and pages as well as reusable blocks (`wp_block`) and block
	 * templates / template parts saved in the database. Revisions, trashed and
	 * auto-draft rows are skipped.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function scan_posts() {
		$db = $this->wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off read-only diagnostic.
		$rows = $db->get_results(
			$db->prepare(
				"SELECT ID, post_type, post_title, post_content FROM %i WHERE post_content LIKE %s AND post_type <> 'revision' AND post_status NOT IN ( 'trash', 'auto-draft', 'inherit' ) ORDER BY ID LIMIT %d",
				$db->posts,
				'%' . $db->esc_like( '"wpml_language"' ) . '%',
				self::MAX_ROWS + 1
			),
			ARRAY_A
		);
		$rows = is_array( $rows ) ? $rows : array();
		if ( count( $rows ) > self::MAX_ROWS ) {
			$rows            = array_slice( $rows, 0, self::MAX_ROWS );
			$this->truncated = true;
		}

		$usages = array();
		foreach ( $rows as $row ) {
			if ( ! isset( $row['post_content'] ) ) {
				continue;
			}
			$location = sprintf(
				/* translators: 1: post type, 2: post id, 3: post title. */
				__( '%1$s #%2$d "%3$s"', 'wakalang' ),
				isset( $row['post_type'] ) ? (string) $row['post_type'] : '',
				isset( $row['ID'] ) ? (int) $row['ID'] : 0,
				isset( $row['post_title'] ) ? (string) $row['post_title'] : ''
			);
			$usages = array_merge( $usages, self::scan_text( self::SOURCE_POST, $location, (string) $row['post_content'] ) );
		}

		return $usages;
	}

	/**
	 * Classic widgets placed in a sidebar.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private function scan_widgets() {
		$sidebars = get_option( 'sidebars_widgets', array() );
		if ( ! is_array( $sidebars ) ) {
			return array();
		}

		$options = array();
		foreach ( $sidebars as $sidebar => $widget_ids ) {
			if ( ! is_array( $widget_ids ) ) {
				continue;
			}
			foreach ( $widget_ids as $widget_id ) {
				$parsed = self::parse_widget_id( $widget_id );
				if ( null !== $parsed && ! isset( $options[ $parsed[0] ] ) ) {
					$stored                = get_option( 'widget_' . $parsed[0], array() );
					$options[ $parsed[0] ] = is_array( $stored ) ? $stored : array();
				}
			}
		}

		return $this->widget_usages( $sidebars, $options );
	}

	/**
	 * WPML widget settings the compatibility layer takes over (W20).
	 *
	 * Reports, for every widget placed in a sidebar (inactive widgets aside),
	 * a display language other than `all` (`wpml_language`, WPML's per-widget
	 * language) and every navigation menu widget (WPML rendered the current
	 * language's translated menu in it).
	 *
	 * @param array<string,mixed>              $sidebars The `sidebars_widgets` option.
	 * @param array<string,array<mixed,mixed>> $options  Widget base => its `widget_{base}` option.
	 * @return array<int,array<string,mixed>>
	 */
	public function widget_usages( array $sidebars, array $options ) {
		$usages = array();
		$seen   = 0;

		foreach ( $sidebars as $sidebar => $widget_ids ) {
			if ( 'wp_inactive_widgets' === $sidebar || ! is_array( $widget_ids ) ) {
				continue;
			}

			foreach ( $widget_ids as $widget_id ) {
				$parsed = self::parse_widget_id( $widget_id );
				if ( null === $parsed ) {
					continue;
				}
				list( $base, $number ) = $parsed;

				if ( ! isset( $options[ $base ][ $number ] ) || ! is_array( $options[ $base ][ $number ] ) ) {
					continue;
				}

				if ( ++$seen > self::MAX_ROWS ) {
					$this->truncated = true;
					return $usages;
				}

				$instance = $options[ $base ][ $number ];
				$location = sprintf(
					/* translators: 1: widget id, 2: sidebar id. */
					__( 'Widget %1$s (%2$s)', 'wakalang' ),
					(string) $widget_id,
					(string) $sidebar
				);

				if ( isset( $instance['wpml_language'] ) && WpmlLanguageVisibility::is_restricted( $instance['wpml_language'] ) ) {
					$usages[] = self::widget_usage( $location, WpmlApiCatalog::WIDGET_LANGUAGE );
				}

				if ( 'nav_menu' === $base && ! empty( $instance['nav_menu'] ) ) {
					$usages[] = self::widget_usage( $location, WpmlApiCatalog::WIDGET_NAV_MENU );
				}
			}
		}

		return $usages;
	}

	/**
	 * One widget usage row.
	 *
	 * @param string $location Location label.
	 * @param string $symbol   One of the WpmlApiCatalog::WIDGET_* symbols.
	 * @return array<string,mixed>
	 */
	private static function widget_usage( $location, $symbol ) {
		return array(
			'source'      => self::SOURCE_WIDGET,
			'location'    => $location,
			'line'        => 1,
			'symbol'      => $symbol,
			'kind'        => WpmlApiCatalog::KIND_WIDGET,
			'replacement' => WpmlApiCatalog::replacement( $symbol, WpmlApiCatalog::KIND_WIDGET ),
			'compat'      => WpmlApiCatalog::is_compat( $symbol, WpmlApiCatalog::KIND_WIDGET ),
		);
	}

	/**
	 * Split a widget id (`nav_menu-5`) into base and number.
	 *
	 * @param mixed $widget_id Widget id.
	 * @return array{0:string,1:int}|null
	 */
	private static function parse_widget_id( $widget_id ) {
		if ( ! is_string( $widget_id ) || ! preg_match( '/^(.+)-(\d+)$/', $widget_id, $m ) ) {
			return null;
		}

		return array( $m[1], (int) $m[2] );
	}

	/**
	 * Scan every file with one of $extensions under $dir.
	 *
	 * @param string            $source     One of the SOURCE_* constants.
	 * @param string            $dir        Directory.
	 * @param array<int,string> $extensions Lower-case file extensions.
	 * @return array<int,array<string,mixed>>
	 */
	private function scan_dir( $source, $dir, array $extensions ) {
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return array();
		}

		$usages = array();
		$files  = 0;
		$base   = self::display_base();

		try {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveCallbackFilterIterator(
					new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
					static function ( $current ) {
						return ! ( $current->isDir() && in_array( $current->getFilename(), WpmlApiUsageScanner::SKIP_DIRS, true ) );
					}
				)
			);

			foreach ( $iterator as $file ) {
				if ( ! $file->isFile() || ! in_array( strtolower( $file->getExtension() ), $extensions, true ) ) {
					continue;
				}

				if ( $files >= self::MAX_FILES || $this->bytes_read >= self::MAX_TOTAL_BYTES ) {
					$this->truncated = true;
					break;
				}

				if ( $file->getSize() > self::MAX_FILE_BYTES ) {
					$this->truncated = true;
					continue;
				}

				++$files;
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file read, no remote URL.
				$code = file_get_contents( $file->getPathname() );
				if ( false === $code ) {
					continue;
				}
				$this->bytes_read += strlen( $code );

				$path = wp_normalize_path( $file->getPathname() );
				if ( '' !== $base && 0 === strpos( $path, $base ) ) {
					$path = substr( $path, strlen( $base ) );
				}

				$usages = array_merge( $usages, self::scan_text( $source, $path, $code ) );
			}
		} catch ( \Exception $e ) {
			$this->truncated = true;
		}

		return $usages;
	}

	/**
	 * Prefix stripped from reported file paths (the wp-content directory).
	 *
	 * @return string
	 */
	private static function display_base() {
		return defined( 'WP_CONTENT_DIR' ) ? trailingslashit( wp_normalize_path( WP_CONTENT_DIR ) ) : '';
	}
}
