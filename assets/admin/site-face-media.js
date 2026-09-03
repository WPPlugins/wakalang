/**
 * Logo / site-icon media picker for the Tools "String translations" section
 * (issue #709). Wires each `.wakalang-site-face-media__select` /
 * `..._remove` button pair to the hidden attachment-id input its
 * `data-wakalang-media-target` names, via the WordPress media modal
 * (`wp.media`). Never uploads on its own behalf — it only lets the admin
 * pick an existing attachment, matching the "no media duplication" rule.
 */
( function () {
	if ( ! window.wp || ! window.wp.media ) {
		return;
	}

	function attachmentPreviewUrl( attachment ) {
		if ( attachment.sizes && attachment.sizes.thumbnail ) {
			return attachment.sizes.thumbnail.url;
		}

		return attachment.url;
	}

	function setPreview( targetId, attachment ) {
		const preview = document.querySelector(
			'[data-wakalang-preview-for="' + targetId + '"]'
		);

		if ( ! preview ) {
			return;
		}

		preview.innerHTML = '';

		if ( ! attachment ) {
			return;
		}

		const img = document.createElement( 'img' );
		img.src = attachmentPreviewUrl( attachment );
		img.alt = '';
		img.className = 'attachment-thumbnail';
		img.style.maxWidth = '64px';
		img.style.maxHeight = '64px';
		preview.appendChild( img );
	}

	function removeButtonFor( targetId ) {
		return document.querySelector(
			'.wakalang-site-face-media__remove[data-wakalang-media-target="' +
				targetId +
				'"]'
		);
	}

	function openPicker( button ) {
		const targetId = button.getAttribute( 'data-wakalang-media-target' );
		const input = targetId && document.getElementById( targetId );

		if ( ! input ) {
			return;
		}

		const frame = window.wp.media( {
			title: button.getAttribute( 'data-wakalang-media-title' ) || '',
			library: { type: 'image' },
			multiple: false,
		} );

		frame.on( 'select', function () {
			const attachment = frame
				.state()
				.get( 'selection' )
				.first()
				.toJSON();

			input.value = attachment.id;
			setPreview( targetId, attachment );

			const remove = removeButtonFor( targetId );
			if ( remove ) {
				remove.disabled = false;
			}
		} );

		frame.open();
	}

	function clearSelection( button ) {
		const targetId = button.getAttribute( 'data-wakalang-media-target' );
		const input = targetId && document.getElementById( targetId );

		if ( input ) {
			input.value = '';
		}

		setPreview( targetId, null );
		button.disabled = true;
	}

	document.addEventListener( 'click', function ( event ) {
		const selectButton =
			event.target.closest &&
			event.target.closest( '.wakalang-site-face-media__select' );
		if ( selectButton ) {
			event.preventDefault();
			openPicker( selectButton );
			return;
		}

		const removeButton =
			event.target.closest &&
			event.target.closest( '.wakalang-site-face-media__remove' );
		if ( removeButton ) {
			event.preventDefault();
			clearSelection( removeButton );
		}
	} );
} )();
