/**
 * WakaLang settings screen — unsaved-changes guard.
 *
 * Sidebar sections switch via a normal GET link navigation, so an in-progress
 * edit would be discarded silently. Track the settings form's dirty state and
 * warn on unload; clear the guard once the form is actually submitted. The
 * confirmation text is supplied by the browser (modern browsers ignore custom
 * strings), so there is nothing to translate here.
 */
( function () {
	'use strict';

	// Scoped to the Settings screen (this script only enqueues there): the
	// shared .wakalang-shell__content class is also used by other screens' cards.
	const form = document.querySelector(
		'.wakalang-settings .wakalang-shell__content form'
	);

	if ( ! form ) {
		return;
	}

	const placement = form.querySelector(
		'select[name="wakalang_settings[switcher_location]"]'
	);
	if ( placement ) {
		const guidance = form.querySelectorAll( '[data-wakalang-placement]' );
		const updatePlacement = function () {
			guidance.forEach( function ( item ) {
				item.hidden =
					item.dataset.wakalangPlacement !== placement.value;
			} );
		};
		placement.addEventListener( 'change', updatePlacement );
		updatePlacement();
	}

	let dirty = false;
	let submitting = false;

	function markDirty() {
		dirty = true;
	}

	form.addEventListener( 'change', markDirty );
	form.addEventListener( 'input', markDirty );
	form.addEventListener( 'submit', function () {
		submitting = true;
	} );

	window.addEventListener( 'beforeunload', function ( event ) {
		if ( ! dirty || submitting ) {
			return undefined;
		}

		event.preventDefault();
		// Legacy browsers require returnValue to be set to trigger the prompt.
		event.returnValue = '';

		return '';
	} );
} )();
