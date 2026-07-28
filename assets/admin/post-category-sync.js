/**
 * Keep the block editor's canonical `categories` state in sync with the WakaLang
 * grouped-category checkboxes, and lock managed inputs on controlled translation
 * posts.
 *
 * Read-only state is derived from the DOM: the meta box renders the
 * `.wakalang-category-sync-notice` element only when the post is a controlled
 * translation, so its presence is equivalent to the server-side $is_readonly
 * flag (this file ships as a static asset and is not localized).
 */
( function () {
	const readOnly = !! document.querySelector(
		'#wakalang-categories .wakalang-category-sync-notice'
	);

	function uniqueNumbers( values ) {
		return Array.from(
			new Set(
				values
					.map( function ( value ) {
						return parseInt( value, 10 );
					} )
					.filter( function ( value ) {
						return value > 0;
					} )
			)
		);
	}

	function syncCategory( input ) {
		if ( readOnly ) {
			return;
		}

		const target = parseInt(
			input.getAttribute( 'data-wakalang-target-term' ) || '0',
			10
		);
		const groupTerms = uniqueNumbers(
			( input.getAttribute( 'data-wakalang-group-terms' ) || '' ).split(
				','
			)
		);
		const wpData = window.wp && window.wp.data;
		const editor =
			wpData && wpData.select && wpData.select( 'core/editor' );
		const dispatcher =
			wpData && wpData.dispatch && wpData.dispatch( 'core/editor' );

		if (
			! target ||
			! editor ||
			! dispatcher ||
			! editor.getEditedPostAttribute ||
			! dispatcher.editPost
		) {
			return;
		}

		const current = uniqueNumbers(
			editor.getEditedPostAttribute( 'categories' ) || []
		).filter( function ( termId ) {
			return groupTerms.indexOf( termId ) === -1;
		} );

		if ( input.checked ) {
			current.push( target );
		}

		dispatcher.editPost( { categories: uniqueNumbers( current ) } );
	}

	function disableCategoryInputs() {
		if ( ! readOnly ) {
			return;
		}

		let lockedTerms = [];
		document
			.querySelectorAll(
				'#wakalang-categories input[name="wakalang_category_terms[]"][data-wakalang-managed="1"]'
			)
			.forEach( function ( input ) {
				lockedTerms = lockedTerms.concat(
					uniqueNumbers(
						(
							input.getAttribute( 'data-wakalang-group-terms' ) ||
							''
						).split( ',' )
					)
				);
				input.disabled = true;
				input.setAttribute( 'aria-disabled', 'true' );
			} );
		lockedTerms = uniqueNumbers( lockedTerms );

		document
			.querySelectorAll(
				'.editor-post-taxonomies__hierarchical-terms-list input[type="checkbox"]'
			)
			.forEach( function ( input ) {
				const value = parseInt(
					input.value || input.getAttribute( 'value' ) || '0',
					10
				);
				if ( lockedTerms.indexOf( value ) === -1 ) {
					return;
				}

				input.disabled = true;
				input.setAttribute( 'aria-disabled', 'true' );
			} );
	}

	document.addEventListener( 'change', function ( event ) {
		const input = event.target;
		if (
			input &&
			input.matches &&
			input.matches(
				'#wakalang-categories input[name="wakalang_category_terms[]"]'
			)
		) {
			syncCategory( input );
		}
	} );

	disableCategoryInputs();
	if ( readOnly && window.MutationObserver ) {
		new window.MutationObserver( disableCategoryInputs ).observe(
			document.body,
			{
				childList: true,
				subtree: true,
			}
		);
	}
} )();
