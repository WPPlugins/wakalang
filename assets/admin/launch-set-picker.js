/** Launch set title picker. */
( function () {
	'use strict';
	const root = document.getElementById( 'wakalang-launch-picker' );
	if ( ! root ) {
		return;
	}
	const text = JSON.parse( root.dataset.text );
	let selected = JSON.parse( root.dataset.items );
	let results = [];
	let generation = 0;
	let searchPage = 1;
	let query = '';
	const field = root.querySelector( '#wakalang-launch-set-posts' );
	const input = root.querySelector( 'input[type="search"]' );
	const status = root.querySelector( '[role="status"]' );
	const list = root.querySelector( '[data-results]' );
	const chosen = root.querySelector( '[data-selected]' );
	const more = root.querySelector( '[data-more]' );

	function sync() {
		field.value = selected.map( ( item ) => item.id ).join( ',' );
	}

	function row( item, isSelected ) {
		const li = document.createElement( 'li' );
		const label = document.createElement( 'span' );
		label.textContent = [
			item.title,
			item.type,
			item.status,
			'#' + item.id,
		]
			.filter( Boolean )
			.join( ' · ' );
		li.appendChild( label );
		let reason = item.reason;
		if ( ! isSelected && ! reason ) {
			if ( selected.some( ( value ) => value.id === item.id ) ) {
				reason = text.selected;
			} else if ( selected.length >= 100 ) {
				reason = text.limit;
			}
		}
		const button = document.createElement( 'button' );
		button.type = 'button';
		button.className = 'button';
		button.style.marginLeft = '8px';
		button.textContent = isSelected ? text.remove : text.add;
		button.setAttribute(
			'aria-label',
			button.textContent + ' ' + item.title + ' #' + item.id
		);
		button.disabled = ! isSelected && Boolean( reason );
		button.addEventListener( 'click', function () {
			if ( isSelected ) {
				selected = selected.filter( ( value ) => value.id !== item.id );
			} else if (
				! selected.some( ( value ) => value.id === item.id ) &&
				selected.length < 100
			) {
				selected.push( item );
			}
			sync();
			render();
			input.focus();
		} );
		li.appendChild( button );
		if ( reason ) {
			const note = document.createElement( 'p' );
			note.className = 'description';
			note.textContent = reason;
			li.appendChild( note );
		}
		return li;
	}

	function render() {
		chosen.replaceChildren(
			...selected.map( ( item ) => row( item, true ) )
		);
		list.replaceChildren(
			...results.map( ( item ) => row( item, false ) )
		);
	}

	async function search( append ) {
		const current = ++generation;
		if ( ! append ) {
			searchPage = 1;
			query = input.value.trim();
			results = [];
			render();
		}
		more.hidden = true;
		more.style.display = 'none';
		if ( ! query ) {
			status.textContent = text.empty;
			return;
		}
		status.textContent = text.loading;
		list.setAttribute( 'aria-busy', 'true' );
		try {
			const response = await window.fetch( root.dataset.url, {
				method: 'POST',
				body: new window.URLSearchParams( {
					action: 'wakalang_launch_set_search',
					nonce: root.dataset.nonce,
					search: query,
					search_page: searchPage,
				} ),
			} );
			const payload = await response.json();
			if (
				! response.ok ||
				! payload.success ||
				! Array.isArray( payload.data.items )
			) {
				throw new Error( 'Search failed' );
			}
			if ( current !== generation ) {
				return;
			}
			results = append
				? results.concat( payload.data.items )
				: payload.data.items;
			more.hidden = ! payload.data.more;
			more.style.display = payload.data.more ? '' : 'none';
			status.textContent = results.length ? text.done : text.empty;
			render();
		} catch {
			if ( current === generation ) {
				status.textContent = text.failed;
			}
		} finally {
			if ( current === generation ) {
				list.removeAttribute( 'aria-busy' );
			}
		}
	}

	root.querySelector( '[data-search]' ).addEventListener( 'click', () =>
		search( false )
	);
	input.addEventListener( 'keydown', ( event ) => {
		if ( event.key === 'Enter' ) {
			event.preventDefault();
			search( false );
		}
	} );
	input.addEventListener( 'input', () => {
		generation++;
		results = [];
		more.hidden = true;
		more.style.display = 'none';
		status.textContent = '';
		list.removeAttribute( 'aria-busy' );
		render();
	} );
	more.addEventListener( 'click', () => {
		searchPage++;
		search( true );
	} );
	// Advanced CSV stays usable, including when JavaScript is unavailable.
	field.addEventListener( 'input', () => {
		const ids = [
			...new Set(
				field.value
					.split( /[\s,]+/ )
					.map( Number )
					.filter( ( id ) => Number.isInteger( id ) && id > 0 )
			),
		];
		selected = ids.map(
			( id ) =>
				selected.find( ( item ) => item.id === id ) || {
					id,
					title: '#' + id,
					type: '',
					status: '',
					reason: '',
				}
		);
		render();
	} );
	render();
	root.querySelector( '.wakalang-picker-ui' ).hidden = false;
} )();
