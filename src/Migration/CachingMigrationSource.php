<?php
/**
 * Memoizes a migration source's reads for one call chain.
 *
 * @package WakaLang
 */

namespace WakaLang\Migration;

defined( 'ABSPATH' ) || exit;

/**
 * Memoizes a {@see MigrationSource}'s reads for the lifetime of one
 * {@see CutoverGuard::preflight()}/{@see CutoverGuard::cutover()} call, so the
 * source is only actually queried once even though the guard reads
 * `languages()`/`relationships()` itself (for the URL diff and integrity
 * checks) *and* again through {@see Migrator::plan()}/{@see Migrator::migrate()}.
 * This matters most for {@see WpmlReader}, which has no query cache of its own
 * — an uncached, unbounded `SELECT` against `icl_translations` — so without
 * this, every preflight/cutover call would scan that table twice.
 *
 * Each guard call wraps the caller's source in a fresh instance, so a
 * `preflight()` re-run after a {@see CutoverGuard::cutover()} write (the
 * postflight re-diagnosis) still reads current data rather than a stale cache
 * from before the write.
 */
class CachingMigrationSource implements MigrationSource {

	/**
	 * Wrapped source.
	 *
	 * @var MigrationSource
	 */
	private $source;

	/**
	 * Memoized is_available() result.
	 *
	 * @var bool|null
	 */
	private $available;

	/**
	 * Memoized languages() result.
	 *
	 * @var array<int,array<string,mixed>>|null
	 */
	private $languages;

	/**
	 * Memoized relationships() result.
	 *
	 * @var array<int,array<int,array<string,mixed>>>|null
	 */
	private $relationships;

	/**
	 * Constructor.
	 *
	 * @param MigrationSource $source Source to memoize.
	 */
	public function __construct( MigrationSource $source ) {
		$this->source = $source;
	}

	/**
	 * The wrapped source's stable identifier.
	 *
	 * @return string
	 */
	public function id() {
		return $this->source->id();
	}

	/**
	 * The wrapped source's human-readable label.
	 *
	 * @return string
	 */
	public function label() {
		return $this->source->label();
	}

	/**
	 * Whether the source plugin's data is present on this site (memoized).
	 *
	 * @return bool
	 */
	public function is_available() {
		if ( null === $this->available ) {
			$this->available = $this->source->is_available();
		}

		return $this->available;
	}

	/**
	 * The source's registered languages (memoized).
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function languages() {
		if ( null === $this->languages ) {
			$this->languages = $this->source->languages();
		}

		return $this->languages;
	}

	/**
	 * The source's translation groups (memoized).
	 *
	 * @return array<int,array<int,array<string,mixed>>>
	 */
	public function relationships() {
		if ( null === $this->relationships ) {
			$this->relationships = $this->source->relationships();
		}

		return $this->relationships;
	}
}
