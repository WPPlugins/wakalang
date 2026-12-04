import { registerBlockBindingsSource } from '@wordpress/blocks';
import {
	InspectorControls,
	useBlockBindingsUtils,
} from '@wordpress/block-editor';
import { PanelBody, SelectControl, Notice } from '@wordpress/components';
import { createHigherOrderComponent } from '@wordpress/compose';
import {
	createReduxStore,
	register,
	useSelect,
	useDispatch,
	dispatch,
} from '@wordpress/data';
import apiFetch from '@wordpress/api-fetch';
import { useEffect } from '@wordpress/element';
import { addFilter } from '@wordpress/hooks';
import { __ } from '@wordpress/i18n';

const SOURCE = 'wakalang/site-string';
const settings = window.wakalangSiteString || {
	languages: [],
	defaultLanguage: '',
};
// The server adds version-gated targets (List Item `content` on WordPress
// 7.1+) only where core processes the binding.
const attributesByBlock = settings.targets || {
	'core/heading': 'content',
	'core/paragraph': 'content',
	'core/button': 'text',
};
let previewRequest;
const siteFields = [
	{ value: 'blogname', label: __( 'Site title', 'wakalang' ) },
	{ value: 'blogdescription', label: __( 'Tagline', 'wakalang' ) },
	{ value: 'date_format', label: __( 'Date format', 'wakalang' ) },
	{ value: 'time_format', label: __( 'Time format', 'wakalang' ) },
	{ value: 'start_of_week', label: __( 'Week starts on (0–6)', 'wakalang' ) },
];
const sources = [
	{
		name: SOURCE,
		label: __( 'Site string', 'wakalang' ),
		fieldLabel: __( 'Site string field', 'wakalang' ),
		disconnectLabel: __( 'No site string binding', 'wakalang' ),
		conflict: __(
			'Disconnect the existing text source before choosing a site string.',
			'wakalang'
		),
		empty: __( 'This site string is empty.', 'wakalang' ),
		fields: siteFields,
	},
	{
		name: 'wakalang/language',
		label: __( 'Current language', 'wakalang' ),
		fieldLabel: __( 'Language field', 'wakalang' ),
		disconnectLabel: __( 'No language binding', 'wakalang' ),
		conflict: __(
			'Disconnect the existing text source before choosing a language field.',
			'wakalang'
		),
		empty: __( 'This language value is unavailable.', 'wakalang' ),
		fields: [
			{ value: 'name', label: __( 'Language name', 'wakalang' ) },
			{
				value: 'native_name',
				label: __( 'Native language name', 'wakalang' ),
			},
			{ value: 'code', label: __( 'Language code', 'wakalang' ) },
			{
				value: 'direction',
				label: __( 'Text direction (text only)', 'wakalang' ),
			},
		],
		values: window.wakalangLanguage || {},
	},
];
// Preview language is shared across blocks but never serialized into content.
const store = createReduxStore( SOURCE, {
	reducer(
		state = {
			language: settings.defaultLanguage,
			values: {},
			status: 'loading',
		},
		action
	) {
		return action.type === 'PREVIEW'
			? { ...state, ...action.value }
			: state;
	},
	actions: { preview: ( value ) => ( { type: 'PREVIEW', value } ) },
	selectors: { getPreview: ( state ) => state },
} );

if ( registerBlockBindingsSource && useBlockBindingsUtils ) {
	register( store );
	sources.forEach( ( source ) =>
		registerBlockBindingsSource( {
			name: source.name,
			getValues( { select, bindings } ) {
				const { language, values } = select( store ).getPreview();
				const available = source.values || values;
				return Object.fromEntries(
					Object.entries( bindings ).map(
						( [ attribute, binding ] ) => [
							attribute,
							Object.prototype.hasOwnProperty.call(
								available,
								language
							) &&
							source.fields.some(
								( item ) => item.value === binding.args?.field
							)
								? available[ language ]?.[
										binding.args.field
									] || ''
								: '',
						]
					)
				);
			},
			canUserEditValue: () => false,
		} )
	);
	addFilter(
		'editor.BlockEdit',
		SOURCE,
		createHigherOrderComponent(
			( BlockEdit ) => ( props ) => (
				<>
					<BlockEdit { ...props } />
					{ attributesByBlock[ props.name ] &&
						sources.map(
							( source ) =>
								( props.isSelected ||
									props.attributes.metadata?.bindings?.[
										attributesByBlock[ props.name ]
									]?.source === source.name ) && (
									<TextBinding
										key={ source.name }
										{ ...props }
										source={ source }
									/>
								)
						) }
				</>
			),
			'withTextBindings'
		)
	);
}

function TextBinding( {
	source,
	name,
	attributes,
	clientId,
	setAttributes,
	isSelected,
} ) {
	const attribute = attributesByBlock[ name ];
	const binding = attributes.metadata?.bindings?.[ attribute ];
	const connected = binding?.source === source.name;
	const field = connected ? binding.args?.field || '' : '';
	const { updateBlockBindings } = useBlockBindingsUtils( clientId );
	const {
		language,
		values: siteValues,
		status: siteStatus,
	} = useSelect( ( select ) => select( store ).getPreview(), [] );
	const { preview } = useDispatch( store );
	const values = source.values || siteValues;
	const status = source.values ? 'ready' : siteStatus;
	const fields = source.fields;
	useEffect( () => {
		if ( ! source.values && ! previewRequest ) {
			previewRequest = apiFetch( { path: '/wakalang/v1/site-strings' } )
				.then( ( data ) =>
					dispatch( store ).preview( {
						values: data,
						status: 'ready',
					} )
				)
				.catch( () =>
					dispatch( store ).preview( { status: 'error' } )
				);
		}
	}, [ source ] );
	if ( ! isSelected ) {
		return null;
	}
	return (
		<InspectorControls>
			<PanelBody title={ source.label } initialOpen>
				<p>
					{ __(
						'Public text follows the URL language. Preview language is temporary and shared across this editor.',
						'wakalang'
					) }
				</p>
				{ binding && ! connected ? (
					<Notice status="info" isDismissible={ false }>
						{ source.conflict }
					</Notice>
				) : (
					<SelectControl
						label={ source.fieldLabel }
						value={ field }
						options={ [
							{
								value: '',
								label: source.disconnectLabel,
							},
							...fields,
							...( connected &&
							! fields.some( ( item ) => item.value === field )
								? [
										{
											value: field,
											label: __(
												'Unavailable field',
												'wakalang'
											),
										},
									]
								: [] ),
						] }
						onChange={ ( value ) => {
							setAttributes( { [ attribute ]: '' } );
							updateBlockBindings( {
								[ attribute ]: value
									? {
											source: source.name,
											args: { field: value },
										}
									: undefined,
							} );
						} }
					/>
				) }
				{ connected && (
					<>
						<SelectControl
							label={ __( 'Preview language', 'wakalang' ) }
							value={ language }
							options={ settings.languages }
							onChange={ ( value ) =>
								preview( { language: value } )
							}
						/>
						{ status === 'error' ? (
							<Notice status="error" isDismissible={ false }>
								{ __(
									'The preview could not be loaded. Reload the editor to try again.',
									'wakalang'
								) }
							</Notice>
						) : null }
						{ status === 'loading' && (
							<p>{ __( 'Loading preview…', 'wakalang' ) }</p>
						) }
						{ status === 'ready' && (
							<p role="status">
								{ values[ language ]?.[ field ]
									? __(
											'Preview is shown in the block.',
											'wakalang'
										)
									: source.empty }
							</p>
						) }
						<p>
							{ __(
								'Connecting or disconnecting clears the saved text. After disconnecting, enter new text manually.',
								'wakalang'
							) }
						</p>
					</>
				) }
			</PanelBody>
		</InspectorControls>
	);
}
