/** Progressive language interactions; policy is shared with classic controllers. */
import * as interactivity from '@wordpress/interactivity';

const { store, getConfig, getContext, getElement } = interactivity;
const synchronous = interactivity.withSyncEvent || ( ( callback ) => callback );
const config = getConfig( 'wakalang/frontend' );
const preferences = window.wakalangLanguagePreferences;

// Native toggle notification can follow a fast click/Escape. Close both views
// even while the context still holds its initial false value.
function closeDropdown( context, element ) {
	context.open = false;
	element.open = false;
}

const { state, actions } = store( 'wakalang/frontend', {
	state: { bannerHidden: true },
	actions: {
		// Newer core defers event actions by default. A cookie must precede navigation.
		rememberLanguage: synchronous( ( event ) => {
			const target = event.target;
			const link =
				target && typeof target.closest === 'function'
					? target.closest( 'a[data-wakalang-language]' )
					: null;
			if ( link ) {
				preferences.persist(
					link.getAttribute( 'data-wakalang-language' ),
					config.switcher
				);
			}
		} ),
		syncOpen: synchronous( () => {
			getContext().open = getElement().ref.open;
		} ),
		closeOutside: synchronous( ( event ) => {
			const element = getElement().ref;
			if (
				element.open &&
				event.target &&
				! element.contains( event.target )
			) {
				closeDropdown( getContext(), element );
			}
		} ),
		closeOnEscape: synchronous( ( event ) => {
			const element = getElement().ref;
			if ( event.key === 'Escape' && element.open ) {
				closeDropdown( getContext(), element );
				const summary = element.querySelector( 'summary' );
				if ( summary ) {
					summary.focus();
				}
			}
		} ),
		dismissBanner() {
			preferences.dismiss( config.banner );
			state.bannerHidden = true;
		},
	},
	callbacks: {
		suggest() {
			const banner = preferences.suggest(
				config.banner,
				getElement().ref,
				() => actions.dismissBanner()
			);
			state.bannerHidden = ! banner;
		},
	},
} );
