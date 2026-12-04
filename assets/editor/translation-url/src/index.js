import { registerBlockBindingsSource } from '@wordpress/blocks';
import {
	InspectorControls,
	useBlockBindingsUtils,
} from '@wordpress/block-editor';
import {
	PanelBody,
	SelectControl,
	Notice,
	ExternalLink,
	SearchControl,
	Button,
} from '@wordpress/components';
import { createHigherOrderComponent, useDebounce } from '@wordpress/compose';
import { useSelect } from '@wordpress/data';
import { useMemo, useState } from '@wordpress/element';
import { addFilter } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';

const SOURCE = 'wakalang/translation-url';
const settings = window.wakalangTranslationUrl || {
	languages: [],
	postTypes: [],
};
// Navigation Link / Submenu join on WordPress 6.9+, where core binds their URL.
const supportedBlocks = settings.blocks || [ 'core/button' ];
const isNavigation = ( name ) => name !== 'core/button';

// Feature detection also protects editors supplied by older Gutenberg builds.
if ( registerBlockBindingsSource && useBlockBindingsUtils ) {
	registerBlockBindingsSource( {
		name: SOURCE,
		usesContext: [ 'postId', 'postType' ],
		getValues( { select, context, bindings } ) {
			if (
				! settings.postTypes.includes( context?.postType ) ||
				! context?.postId
			) {
				return { url: '' };
			}
			const post = select( 'core' ).getEntityRecord(
				'postType',
				context.postType,
				context.postId,
				{ context: 'edit' }
			);
			return {
				url:
					post?.wakalang_translation_urls?.[
						bindings.url?.args?.language
					] || '',
			};
		},
		canUserEditValue: () => false,
	} );

	addFilter(
		'blocks.registerBlockType',
		'wakalang/translation-url-context',
		( block, name ) => {
			if ( ! supportedBlocks.includes( name ) ) {
				return block;
			}
			return {
				...block,
				usesContext: [
					...new Set( [
						...( block.usesContext || [] ),
						'postId',
						'postType',
					] ),
				],
			};
		}
	);

	addFilter(
		'editor.BlockEdit',
		'wakalang/translation-url',
		createHigherOrderComponent(
			( BlockEdit ) => ( props ) => (
				<>
					<BlockEdit { ...props } />
					{ supportedBlocks.includes( props.name ) &&
						props.isSelected && <TranslationLink { ...props } /> }
				</>
			),
			'withTranslationLink'
		)
	);
}

function TranslationLink( {
	name,
	attributes,
	clientId,
	context = {},
	setAttributes,
} ) {
	const { updateBlockBindings } = useBlockBindingsUtils( clientId );
	const binding = attributes.metadata?.bindings?.url;
	const connected = binding?.source === SOURCE;
	const otherSource = binding && ! connected;
	const language = connected ? binding.args?.language || '' : '';
	const [ previewType, setPreviewType ] = useState( 'page' );
	const [ previewId, setPreviewId ] = useState( 0 );
	const [ search, setSearch ] = useState( '' );
	const [ previewPage, setPreviewPage ] = useState( 1 );
	const [ searchQuery, setSearchQuery ] = useState( '' );
	const searchPosts = useDebounce( setSearchQuery, 300 );
	const contextual =
		settings.postTypes.includes( context.postType ) && !! context.postId;
	const type = contextual ? context.postType : previewType;
	const id = contextual ? context.postId : previewId;
	const query = useMemo(
		() => ( {
			per_page: 20,
			page: previewPage,
			search: searchQuery,
			_fields: 'id,title',
			status: 'publish',
			orderby: 'title',
			order: 'asc',
		} ),
		[ searchQuery, previewPage ]
	);
	const { post, posts, previewError } = useSelect(
		( select ) => {
			const core = select( 'core' );
			return {
				post: id
					? core.getEntityRecord( 'postType', type, id, {
							context: 'edit',
						} )
					: null,
				posts:
					! contextual && connected
						? core.getEntityRecords(
								'postType',
								previewType,
								query
							)
						: [],
				previewError:
					( id &&
						core.getResolutionError( 'getEntityRecord', [
							'postType',
							type,
							id,
							{ context: 'edit' },
						] ) ) ||
					( ! contextual &&
						connected &&
						core.getResolutionError( 'getEntityRecords', [
							'postType',
							previewType,
							query,
						] ) ),
			};
		},
		[ type, id, contextual, connected, previewType, query ]
	);
	const navigation = isNavigation( name );
	let previewMessage = navigation
		? __(
				'No destination is available. Without a matching translation/fallback for the viewed page, this navigation item has no link.',
				'wakalang'
			)
		: __(
				'No destination is available. Without a post context or a matching translation/fallback, this button has no link.',
				'wakalang'
			);
	if ( id && ! post ) {
		previewMessage = __( 'Loading preview…', 'wakalang' );
	}
	if ( previewError ) {
		previewMessage = __(
			'The preview could not be loaded. Choose another post or reload the editor.',
			'wakalang'
		);
	}

	const url = post?.wakalang_translation_urls?.[ language ] || '';

	function connect( code ) {
		// Never persist a contextual preview URL or resurrect an old static URL.
		// A navigation item also drops its linked-entity identity so core does
		// not treat it as a link to one fixed post.
		setAttributes(
			navigation
				? { url: '', id: undefined, kind: 'custom', type: 'custom' }
				: { url: '' }
		);
		updateBlockBindings( {
			url: code
				? { source: SOURCE, args: { language: code } }
				: undefined,
		} );
	}

	return (
		<InspectorControls>
			<PanelBody
				title={ __( 'Translation link', 'wakalang' ) }
				initialOpen
			>
				<p>
					{ navigation
						? __(
								'Link this navigation item to the page being viewed, in another language. Pages without a single post follow the missing-translation setting.',
								'wakalang'
							)
						: __(
								'Link this button to the current post in another language. In a Query Loop, each item uses its own post.',
								'wakalang'
							) }
				</p>
				{ otherSource ? (
					<Notice status="info" isDismissible={ false }>
						{ __(
							'Disconnect the existing URL source before choosing a translation.',
							'wakalang'
						) }
					</Notice>
				) : (
					<SelectControl
						label={ __( 'Destination language', 'wakalang' ) }
						value={ language }
						options={ [
							{
								value: '',
								label: __(
									'No translation binding',
									'wakalang'
								),
							},
							...settings.languages,
							...( connected &&
							language &&
							! settings.languages.some(
								( item ) => item.value === language
							)
								? [
										{
											value: language,
											label:
												__(
													'Unavailable language',
													'wakalang'
												) +
												' (' +
												language +
												')',
										},
									]
								: [] ),
						] }
						onChange={ connect }
					/>
				) }
				{ connected && ! contextual && (
					<>
						<p>
							{ __(
								'Choose a published post to preview this template link. This choice is not saved; the public page supplies its own post.',
								'wakalang'
							) }
						</p>
						<SelectControl
							label={ __( 'Preview post type', 'wakalang' ) }
							value={ previewType }
							options={ settings.postTypes.map( ( value ) => ( {
								value,
								label: value,
							} ) ) }
							onChange={ ( value ) => {
								setPreviewType( value );
								setPreviewPage( 1 );
								setPreviewId( 0 );
							} }
						/>
						<SearchControl
							label={ __( 'Find a preview post', 'wakalang' ) }
							value={ search }
							onChange={ ( value ) => {
								setSearch( value );
								setPreviewPage( 1 );
								searchPosts( value );
								setPreviewId( 0 );
							} }
						/>
						<SelectControl
							label={ __( 'Preview post', 'wakalang' ) }
							value={ previewId }
							options={ [
								{
									value: 0,
									label: __( 'Choose a post', 'wakalang' ),
								},
								...( posts || [] ).map( ( item ) => ( {
									value: item.id,
									label:
										item.title?.raw ||
										item.title?.rendered ||
										String( item.id ),
								} ) ),
							] }
							onChange={ ( value ) =>
								setPreviewId( Number( value ) )
							}
						/>
						<div>
							<Button
								variant="secondary"
								disabled={ previewPage === 1 }
								onClick={ () => {
									setPreviewPage( previewPage - 1 );
									setPreviewId( 0 );
								} }
							>
								{ __( 'Previous preview posts', 'wakalang' ) }
							</Button>
							<Button
								variant="secondary"
								disabled={ ! posts || posts.length < 20 }
								onClick={ () => {
									setPreviewPage( previewPage + 1 );
									setPreviewId( 0 );
								} }
							>
								{ __( 'Next preview posts', 'wakalang' ) }
							</Button>
						</div>
					</>
				) }
				{ connected &&
					( url ? (
						<p>
							<ExternalLink href={ url }>
								{ __( 'Preview destination', 'wakalang' ) }
							</ExternalLink>
							<br />
							<code>{ url }</code>
						</p>
					) : (
						<Notice status="info" isDismissible={ false }>
							{ previewMessage }
						</Notice>
					) ) }
			</PanelBody>
		</InspectorControls>
	);
}
