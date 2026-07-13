/**
 * Post-editor "link an existing translation" search (issue #282).
 *
 * Talks to TranslationCandidateSearchController over admin-ajax.php and fills
 * the existing #wakalang-link-post number field with the chosen post id, so
 * the normal save()/target_group_for() flow is completely unchanged — this
 * script only picks the value that field would otherwise be typed into.
 *
 * All strings are read from data-i18n-* attributes on the container (see
 * PostTranslationMetaBox::render_translation_search()); this file ships as a
 * static asset and is not localized itself.
 *
 * @package WakaLang
 */
( function () {
	'use strict';

	if ( window.wakalangPostTranslationSearch ) {
		return;
	}
	window.wakalangPostTranslationSearch = true;

	var container = document.querySelector( '[data-wakalang-translation-search]' );
	if ( ! container ) {
		return;
	}

	var searchInput = document.getElementById( 'wakalang-translation-search-input' );
	var languageSelect = document.getElementById( 'wakalang-translation-search-language' );
	var postTypeSelect = document.getElementById( 'wakalang-translation-search-post-type' );
	var statusSelect = document.getElementById( 'wakalang-translation-search-status-filter' );
	var resultsList = container.querySelector( '.wakalang-translation-search__results' );
	var statusRegion = document.getElementById( 'wakalang-translation-search-status' );
	var selectedRegion = container.querySelector( '.wakalang-translation-search__selected' );
	var targetField = document.getElementById( container.getAttribute( 'data-target-field' ) || 'wakalang-link-post' );

	if ( ! searchInput || ! resultsList || ! targetField ) {
		return;
	}

	var i18n = {
		searching: container.getAttribute( 'data-i18n-searching' ) || 'Searching…',
		error: container.getAttribute( 'data-i18n-error' ) || 'Something went wrong. Try again.',
		noResults: container.getAttribute( 'data-i18n-no-results' ) || 'No matching posts found.',
		resultsTemplate: container.getAttribute( 'data-i18n-results-template' ) || '%s results found.',
		selectedTemplate: container.getAttribute( 'data-i18n-selected-template' ) || 'Selected: %s',
		clear: container.getAttribute( 'data-i18n-clear' ) || 'Clear selection',
		conflict: container.getAttribute( 'data-i18n-conflict' ) || 'The selected language already has a different post in that group; saving will not change the link.'
	};

	var requestToken = 0;
	var debounceTimer = null;

	function format( template, value ) {
		return template.replace( '%s', value );
	}

	function currentLanguage() {
		var field = document.getElementById( container.getAttribute( 'data-language-field' ) || 'wakalang-language' );
		return field ? field.value : '';
	}

	function clearResults() {
		resultsList.innerHTML = '';
	}

	function renderStatus( message ) {
		statusRegion.textContent = message;
	}

	function renderSelected( candidate ) {
		if ( ! candidate ) {
			selectedRegion.innerHTML = '';
			return;
		}

		var label = candidate.title + ' (' + candidate.language_label + ')';
		var wrapper = document.createElement( 'p' );
		wrapper.appendChild( document.createTextNode( format( i18n.selectedTemplate, label ) + ' ' ) );

		var clearButton = document.createElement( 'button' );
		clearButton.type = 'button';
		clearButton.className = 'button-link';
		clearButton.textContent = i18n.clear;
		clearButton.addEventListener( 'click', function () {
			targetField.value = '';
			renderSelected( null );
			searchInput.focus();
		} );
		wrapper.appendChild( clearButton );

		if ( candidate.conflict ) {
			var warning = document.createElement( 'p' );
			warning.className = 'wakalang-translation-search__conflict';
			warning.setAttribute( 'role', 'alert' );
			warning.textContent = i18n.conflict;
			wrapper.appendChild( warning );
		}

		selectedRegion.innerHTML = '';
		selectedRegion.appendChild( wrapper );
	}

	function selectCandidate( candidate ) {
		targetField.value = String( candidate.id );
		renderSelected( candidate );
	}

	function renderResults( candidates ) {
		clearResults();

		if ( ! candidates.length ) {
			renderStatus( i18n.noResults );
			return;
		}

		renderStatus( format( i18n.resultsTemplate, String( candidates.length ) ) );

		candidates.forEach( function ( candidate ) {
			var item = document.createElement( 'li' );
			var button = document.createElement( 'button' );
			button.type = 'button';
			button.className = 'wakalang-translation-search__result';

			var title = document.createElement( 'span' );
			title.className = 'wakalang-translation-search__result-title';
			title.textContent = candidate.title || ( '#' + candidate.id );
			button.appendChild( title );

			var meta = document.createElement( 'span' );
			meta.className = 'wakalang-translation-search__result-meta';
			meta.textContent = [ candidate.language_label, candidate.status, candidate.url ].filter( function ( part ) {
				return !! part;
			} ).join( ' · ' );
			button.appendChild( meta );

			if ( candidate.conflict ) {
				var badge = document.createElement( 'span' );
				badge.className = 'wakalang-translation-search__result-conflict';
				badge.textContent = i18n.conflict;
				button.appendChild( badge );
			}

			button.addEventListener( 'click', function () {
				selectCandidate( candidate );
			} );

			item.appendChild( button );
			resultsList.appendChild( item );
		} );
	}

	function runSearch() {
		var token = ++requestToken;
		var body = new URLSearchParams( {
			action: container.getAttribute( 'data-action' ),
			nonce: container.getAttribute( 'data-nonce' ),
			search: searchInput.value,
			language: languageSelect ? languageSelect.value : '',
			post_type: postTypeSelect ? postTypeSelect.value : '',
			status: statusSelect ? statusSelect.value : '',
			exclude: container.getAttribute( 'data-exclude' ) || '0',
			current_language: currentLanguage()
		} );

		renderStatus( i18n.searching );

		window.fetch( container.getAttribute( 'data-ajax-url' ), {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString()
		} ).then( function ( response ) {
			return response.json();
		} ).then( function ( payload ) {
			if ( token !== requestToken ) {
				return;
			}
			if ( ! payload || ! payload.success ) {
				renderStatus( i18n.error );
				clearResults();
				return;
			}
			renderResults( ( payload.data && payload.data.candidates ) || [] );
		} ).catch( function () {
			if ( token !== requestToken ) {
				return;
			}
			renderStatus( i18n.error );
			clearResults();
		} );
	}

	function scheduleSearch() {
		window.clearTimeout( debounceTimer );
		debounceTimer = window.setTimeout( runSearch, 250 );
	}

	searchInput.addEventListener( 'input', scheduleSearch );
	[ languageSelect, postTypeSelect, statusSelect ].forEach( function ( select ) {
		if ( select ) {
			select.addEventListener( 'change', scheduleSearch );
		}
	} );
}() );
