/** Fill only blank language fields; all data comes from bundled PHP presets. */
( function () {
	'use strict';
	const form = document.getElementById( 'wakalang-add-language' );
	if ( ! form ) {
		return;
	}
	const select = form.elements.wakalang_preset;
	function fill() {
		const option = select.options[ select.selectedIndex ];
		if ( ! option.dataset.preset ) {
			return;
		}
		const preset = JSON.parse( option.dataset.preset );
		Object.keys( preset ).forEach( function ( key ) {
			const field = form.elements[ key ];
			if ( field && field.value === '' ) {
				field.value = preset[ key ];
			}
		} );
	}
	select.addEventListener( 'change', fill );
	form.elements.wakalang_fill_preset.addEventListener(
		'click',
		function ( event ) {
			event.preventDefault();
			fill();
		}
	);
} )();
