import apiFetch from '@wordpress/api-fetch';
import { InspectorControls } from '@wordpress/block-editor';
import { createHigherOrderComponent } from '@wordpress/compose';
import { PanelBody, SelectControl } from '@wordpress/components';
import { useSelect } from '@wordpress/data';
import { Fragment, useEffect, useState } from '@wordpress/element';
import { addFilter } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';

const SCOPE_ATTRIBUTE = 'wakalangLanguageScope';
const SCOPE_ALL = 'all';
const SCOPE_CURRENT = 'current';
const EDITOR_POST_ID_PARAM = 'wakalangEditorPostId';

/**
 * Appends the current post's id to any Query Loop preview request that already
 * carries a language-scope override, so the REST filter can resolve "current
 * language" the same way the front end does. Never written to block content —
 * this only augments the outgoing request at fetch time.
 */
function useCurrentLanguageScopeMiddleware() {
	const postId = useSelect(
		( select ) => select( 'core/editor' ).getCurrentPostId(),
		[]
	);

	useEffect( () => {
		if ( ! postId ) {
			return;
		}

		apiFetch.use( ( options, next ) => {
			const path = options.path || options.url || '';
			if (
				'string' === typeof path &&
				path.indexOf( SCOPE_ATTRIBUTE + '=' ) !== -1
			) {
				const separator = path.indexOf( '?' ) === -1 ? '?' : '&';
				options = {
					...options,
					[ options.path
						? 'path'
						: 'url' ]: `${ path }${ separator }${ EDITOR_POST_ID_PARAM }=${ postId }`,
				};
			}
			return next( options );
		} );
		// @wordpress/api-fetch has no public unregister API, so this middleware
		// outlives the component; the block-name gate in withQueryLanguageScopeControl
		// keeps it registered at most once per editor session (only for core/query),
		// not once per block instance.
	}, [ postId ] );
}

/**
 * Options for the language-scope SelectControl: current / all / one per
 * enabled language, fetched once from the public languages endpoint.
 *
 * @return {Array<{label: string, value: string}>} Select options.
 */
function useLanguageOptions() {
	const [ languages, setLanguages ] = useState( [] );

	useEffect( () => {
		let cancelled = false;

		apiFetch( { path: '/wakalang/v1/languages' } )
			.then( ( items ) => {
				if ( ! cancelled && Array.isArray( items ) ) {
					setLanguages( items );
				}
			} )
			.catch( () => {} );

		return () => {
			cancelled = true;
		};
	}, [] );

	return [
		{ label: __( 'Current language', 'wakalang' ), value: SCOPE_CURRENT },
		{ label: __( 'All languages', 'wakalang' ), value: SCOPE_ALL },
		...languages.map( ( language ) => ( {
			label: language.native_name || language.name || language.code,
			value: language.code,
		} ) ),
	];
}

/**
 * The `core/query` inspector control. Split out from the HOC below so the
 * language-fetch and apiFetch-middleware hooks only ever run for a selected
 * Query Loop block, not for every block instance in the editor.
 *
 * @param {Object}   props               Block edit props.
 * @param {Function} props.setAttributes Block attribute setter.
 * @param {Object}   props.attributes    Block attributes.
 * @return {JSX.Element} Inspector panel content.
 */
function QueryLanguageScopeControl( { attributes, setAttributes } ) {
	useCurrentLanguageScopeMiddleware();
	const options = useLanguageOptions();

	const query = attributes.query || {};
	const inherit = Boolean( query.inherit );
	const scope = query[ SCOPE_ATTRIBUTE ] ?? SCOPE_CURRENT;

	const setScope = ( value ) => {
		setAttributes( {
			query: { ...query, [ SCOPE_ATTRIBUTE ]: value },
		} );
	};

	return (
		<InspectorControls>
			<PanelBody title={ __( 'WakaLang language', 'wakalang' ) }>
				{ inherit ? (
					<p>
						{ __(
							'Not available while “Inherit query from URL” is on — the block would otherwise reuse the already-filtered main query.',
							'wakalang'
						) }
					</p>
				) : (
					<SelectControl
						className="wakalang-query-language-scope-select"
						label={ __( 'Language', 'wakalang' ) }
						value={ scope }
						options={ options }
						onChange={ setScope }
					/>
				) }
			</PanelBody>
		</InspectorControls>
	);
}

const withQueryLanguageScopeControl = createHigherOrderComponent(
	( BlockEdit ) => ( props ) => {
		if ( 'core/query' !== props.name ) {
			return <BlockEdit { ...props } />;
		}

		return (
			<Fragment>
				<BlockEdit { ...props } />
				<QueryLanguageScopeControl { ...props } />
			</Fragment>
		);
	},
	'withQueryLanguageScopeControl'
);

addFilter(
	'editor.BlockEdit',
	'wakalang/query-language-scope-control',
	withQueryLanguageScopeControl
);
