<?php
/**
 * A single multilingual-diagnostic result.
 *
 * @package WakaLang
 */

namespace WakaLang\Diagnostics;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable value object for one finding produced by a {@see CheckInterface}.
 *
 * A finding carries everything the acceptance criteria of issue #286 require:
 * a severity, the human-readable evidence (`message`), the object/URL it is
 * about (`target`), and where to fix it (`fix`). It is **facts only** — it must
 * never carry secrets, private post content, or upsell/"Pro" copy: the same
 * value object feeds the admin screen, WP-CLI, the Abilities API and WordPress
 * Site Health, so anything placed here is exposed on every surface.
 */
class Finding {

	const CRITICAL    = 'critical';
	const RECOMMENDED = 'recommended';
	const GOOD        = 'good';

	/**
	 * Severity: one of the class constants.
	 *
	 * @var string
	 */
	private $severity;

	/**
	 * Owning check id (stable slug, groups findings on Site Health).
	 *
	 * @var string
	 */
	private $check;

	/**
	 * Owning check label (human-readable group heading).
	 *
	 * @var string
	 */
	private $check_label;

	/**
	 * Finding id (stable slug, unique within a check).
	 *
	 * @var string
	 */
	private $id;

	/**
	 * Short human-readable headline.
	 *
	 * @var string
	 */
	private $label;

	/**
	 * Evidence: why this was reported. No secrets, no private content.
	 *
	 * @var string
	 */
	private $message;

	/**
	 * Optional target: {type:string, value:string, label?:string}, or null.
	 *
	 * @var array<string,string>|null
	 */
	private $target;

	/**
	 * Optional fix pointer: {label:string, url:string}, or null.
	 *
	 * @var array<string,string>|null
	 */
	private $fix;

	/**
	 * Constructor.
	 *
	 * @param string                    $severity    Severity constant.
	 * @param string                    $check       Owning check slug.
	 * @param string                    $check_label Owning check label.
	 * @param string                    $id          Finding slug.
	 * @param string                    $label       Short headline.
	 * @param string                    $message     Evidence.
	 * @param array<string,string>|null $target      Optional target.
	 * @param array<string,string>|null $fix         Optional fix pointer.
	 */
	public function __construct( $severity, $check, $check_label, $id, $label, $message, $target = null, $fix = null ) {
		$this->severity    = $severity;
		$this->check       = $check;
		$this->check_label = $check_label;
		$this->id          = $id;
		$this->label       = $label;
		$this->message     = $message;
		$this->target      = $target;
		$this->fix         = $fix;
	}

	/**
	 * Severity constant.
	 *
	 * @return string
	 */
	public function severity() {
		return $this->severity;
	}

	/**
	 * Owning check slug.
	 *
	 * @return string
	 */
	public function check() {
		return $this->check;
	}

	/**
	 * Owning check label.
	 *
	 * @return string
	 */
	public function check_label() {
		return $this->check_label;
	}

	/**
	 * Finding slug.
	 *
	 * @return string
	 */
	public function id() {
		return $this->id;
	}

	/**
	 * Short headline.
	 *
	 * @return string
	 */
	public function label() {
		return $this->label;
	}

	/**
	 * Whether this finding reports a problem (not the healthy "good" state).
	 *
	 * @return bool
	 */
	public function is_problem() {
		return self::GOOD !== $this->severity;
	}

	/**
	 * Serialise for JSON / Abilities / CLI. Omits null target/fix.
	 *
	 * @return array<string,mixed>
	 */
	public function to_array() {
		$data = array(
			'id'          => $this->id,
			'severity'    => $this->severity,
			'check'       => $this->check,
			'check_label' => $this->check_label,
			'label'       => $this->label,
			'message'     => $this->message,
		);

		if ( null !== $this->target ) {
			$data['target'] = $this->target;
		}

		if ( null !== $this->fix ) {
			$data['fix'] = $this->fix;
		}

		return $data;
	}

	/**
	 * Sort weight for a severity (lower sorts first): critical < recommended < good.
	 *
	 * @param string $severity Severity constant.
	 * @return int
	 */
	public static function weight( $severity ) {
		switch ( $severity ) {
			case self::CRITICAL:
				return 0;
			case self::GOOD:
				return 2;
			default:
				return 1;
		}
	}
}
