<?php
/**
 * Persisted progress of the Safe Start setup wizard.
 *
 * @package WakaLang
 */

namespace WakaLang\Onboarding;

defined( 'ABSPATH' ) || exit;

/**
 * Stores the wizard's own in-progress answers and completion status in a
 * dedicated option, separate from {@see \WakaLang\Infrastructure\Options}.
 *
 * This lets a step be revisited (answers survive a page reload) and a run be
 * abandoned and resumed later, without ever touching `wakalang_settings` or
 * `wakalang_languages` — those are written once, by
 * {@see WizardApplier}, only after the user explicitly confirms.
 */
class WizardState {

	const OPTION = 'wakalang_wizard_state';

	const STATUS_NOT_STARTED = 'not_started';
	const STATUS_IN_PROGRESS = 'in_progress';
	const STATUS_COMPLETED   = 'completed';
	const STATUS_SKIPPED     = 'skipped';

	/**
	 * The wizard's status.
	 *
	 * @return string One of the STATUS_* constants.
	 */
	public function status() {
		return (string) $this->state()['status'];
	}

	/**
	 * The step last saved (empty before any step has been saved).
	 *
	 * @return string
	 */
	public function current_step() {
		return (string) $this->state()['current_step'];
	}

	/**
	 * The answers collected so far, merged across every saved step.
	 *
	 * @return array<string,mixed>
	 */
	public function answers() {
		return (array) $this->state()['answers'];
	}

	/**
	 * Whether the wizard has neither finished nor been explicitly skipped.
	 *
	 * @return bool
	 */
	public function is_pending() {
		return in_array( $this->status(), array( self::STATUS_NOT_STARTED, self::STATUS_IN_PROGRESS ), true );
	}

	/**
	 * Whether the wizard was completed (settings/languages written).
	 *
	 * @return bool
	 */
	public function is_completed() {
		return self::STATUS_COMPLETED === $this->status();
	}

	/**
	 * Whether the wizard was explicitly skipped.
	 *
	 * @return bool
	 */
	public function is_skipped() {
		return self::STATUS_SKIPPED === $this->status();
	}

	/**
	 * Save one step's answers, merging over any already collected.
	 *
	 * @param string              $step    Step identifier (e.g. `languages`).
	 * @param array<string,mixed> $answers Answers to merge in.
	 * @return void
	 */
	public function save_step( $step, array $answers ) {
		$state                 = $this->state();
		$state['status']       = self::STATUS_IN_PROGRESS;
		$state['current_step'] = (string) $step;
		$state['answers']      = array_merge( $state['answers'], $answers );

		$this->persist( $state );
	}

	/**
	 * Mark the wizard as completed, keeping the final answers for reference.
	 *
	 * @return void
	 */
	public function mark_completed() {
		$state           = $this->state();
		$state['status'] = self::STATUS_COMPLETED;

		$this->persist( $state );
	}

	/**
	 * Mark the wizard as explicitly skipped.
	 *
	 * @return void
	 */
	public function mark_skipped() {
		$state           = $this->state();
		$state['status'] = self::STATUS_SKIPPED;

		$this->persist( $state );
	}

	/**
	 * Clear wizard progress back to not-started.
	 *
	 * Used to re-run the wizard from the beginning; this only clears the
	 * wizard's own bookkeeping and never touches the site's actual settings
	 * or language registry.
	 *
	 * @return void
	 */
	public function reset() {
		$this->persist( $this->defaults() );
	}

	/**
	 * The current stored state, merged over defaults.
	 *
	 * @return array{status:string,current_step:string,answers:array<string,mixed>}
	 */
	private function state() {
		$saved = get_option( self::OPTION, array() );

		return array_merge( $this->defaults(), is_array( $saved ) ? $saved : array() );
	}

	/**
	 * The not-started default state.
	 *
	 * @return array{status:string,current_step:string,answers:array<string,mixed>}
	 */
	private function defaults() {
		return array(
			'status'       => self::STATUS_NOT_STARTED,
			'current_step' => '',
			'answers'      => array(),
		);
	}

	/**
	 * Persist the state.
	 *
	 * Not autoloaded: only read on wizard-related admin screens, so it stays
	 * out of the per-request alloptions payload.
	 *
	 * @param array<string,mixed> $state State to persist.
	 * @return void
	 */
	private function persist( array $state ) {
		update_option( self::OPTION, $state, false );
	}
}
