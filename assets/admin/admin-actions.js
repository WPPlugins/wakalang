/**
 * Shared WakaLang admin actions (issue #444):
 *
 * 1. Confirm-before-submit for destructive form/button/link actions, driven by
 *    `data-wakalang-confirm` (on a submit button/link, or on the whole form) and
 *    `data-wakalang-confirm-checkbox` (a checkbox whose message only applies when
 *    it is checked at submit time, e.g. the term "unlink" checkbox that shares a
 *    form with the regular save button).
 * 2. Persisting a click on a `.notice-dismiss` button inside a
 *    `[data-wakalang-notice]` admin notice: core only fades the notice out of the
 *    current page, so this fires the matching ajax call to remember the dismissal
 *    per user.
 *
 * Loaded on every admin screen (see AdminAssets): the notices and unlink actions
 * this backs are not confined to WakaLang's own screens.
 */
( function () {
	'use strict';

	function confirmMessageFor( form, submitter ) {
		if (
			submitter &&
			submitter.hasAttribute &&
			submitter.hasAttribute( 'data-wakalang-confirm' )
		) {
			return submitter.getAttribute( 'data-wakalang-confirm' );
		}

		if ( form.hasAttribute( 'data-wakalang-confirm' ) ) {
			return form.getAttribute( 'data-wakalang-confirm' );
		}

		const trigger = form.querySelector(
			'[data-wakalang-confirm-checkbox]:checked'
		);

		return trigger
			? trigger.getAttribute( 'data-wakalang-confirm-checkbox' )
			: '';
	}

	document.addEventListener(
		'submit',
		function ( event ) {
			const form = event.target;

			if ( ! ( form instanceof HTMLFormElement ) ) {
				return;
			}

			const message = confirmMessageFor( form, event.submitter );

			if ( message && ! window.confirm( message ) ) {
				event.preventDefault();
			}
		},
		true
	);

	document.addEventListener( 'click', function ( event ) {
		const link = event.target.closest
			? event.target.closest( 'a[data-wakalang-confirm]' )
			: null;

		if (
			link &&
			! window.confirm( link.getAttribute( 'data-wakalang-confirm' ) )
		) {
			event.preventDefault();
		}
	} );

	document.addEventListener( 'click', function ( event ) {
		const dismissButton = event.target.closest
			? event.target.closest( '.notice-dismiss' )
			: null;

		if ( ! dismissButton ) {
			return;
		}

		const notice = dismissButton.closest( '[data-wakalang-notice]' );

		if ( ! notice ) {
			return;
		}

		const body = new URLSearchParams( {
			action: 'wakalang_dismiss_notice',
			notice: notice.getAttribute( 'data-wakalang-notice' ),
			nonce: notice.getAttribute( 'data-nonce' ),
		} );

		window.fetch( notice.getAttribute( 'data-ajax-url' ), {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString(),
		} );
	} );
} )();
