import apiFetch from '@wordpress/api-fetch';
import { cloneBlock, parse } from '@wordpress/blocks';
import { PluginDocumentSettingPanel } from '@wordpress/edit-post';
import {
	Button,
	createSlotFill,
	Notice,
	SelectControl,
	Spinner,
	TabPanel,
	TextControl,
} from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import {
	RawHTML,
	useCallback,
	useEffect,
	useMemo,
	useState,
} from '@wordpress/element';
import { registerPlugin } from '@wordpress/plugins';
import { __, sprintf } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';

const config = window.wakalangTranslationSidebarSettings || {};
const SLOT_NAME = config.slotName || 'wakalang.TranslationSidebarAfterLinking';
const { Slot } = createSlotFill( SLOT_NAME );
const ABILITY_BASE = config.abilityRoute || '/wp-abilities/v1/abilities/';

const STATUS_LABELS = {
	untranslated: __( 'Not translated', 'wakalang' ),
	draft: __( 'Draft', 'wakalang' ),
	published: __( 'Published', 'wakalang' ),
	needs_update: __( 'Needs update', 'wakalang' ),
};

const SEARCH_STATUSES = [
	{ label: __( 'Any status', 'wakalang' ), value: '' },
	{ label: __( 'Published', 'wakalang' ), value: 'publish' },
	{ label: __( 'Draft', 'wakalang' ), value: 'draft' },
	{ label: __( 'Pending review', 'wakalang' ), value: 'pending' },
	{ label: __( 'Private', 'wakalang' ), value: 'private' },
	{ label: __( 'Scheduled', 'wakalang' ), value: 'future' },
];

/**
 * Execute one WakaLang ability through the core Abilities REST projection.
 *
 * Read abilities use GET so the request follows the core API contract; writes
 * use POST. Both carry their arguments under the required `input` envelope.
 *
 * @param {string} name   Full ability name.
 * @param {Object} input  Ability input.
 * @param {string} method HTTP method.
 * @return {Promise<Object>} Ability result.
 */
function runAbility( name, input, method = 'GET' ) {
	const basePath = `${ ABILITY_BASE }${ name }/run`;
	const path =
		'GET' === method ? addQueryArgs( basePath, { input } ) : basePath;

	return apiFetch( {
		path,
		method,
		...( 'GET' === method ? {} : { data: { input } } ),
	} );
}

/**
 * Return a useful message from an api-fetch error.
 *
 * @param {Object} error API error.
 * @return {string} Human-readable message.
 */
function errorMessage( error ) {
	if ( error && error.data && error.data.message ) {
		return error.data.message;
	}

	if ( error && error.message ) {
		return error.message;
	}

	return __( 'Something went wrong. Try again.', 'wakalang' );
}

/**
 * Translation status for one language row.
 *
 * @param {Object|undefined} link Translation link.
 * @return {string} Sidebar status key.
 */
function linkStatus( link ) {
	if ( ! link ) {
		return 'untranslated';
	}

	if ( link.needs_update ) {
		return 'needs_update';
	}

	return 'publish' === link.post_status ? 'published' : 'draft';
}

/**
 * Find the default-language member that is the source for the current post.
 *
 * @param {Object} group           Translation group response.
 * @param {number} postId          Current editor post id.
 * @param {string} defaultLanguage Site default language.
 * @return {Object|null} Source link, or null when this is not a translation.
 */
function sourceMember( group, postId, defaultLanguage ) {
	const links = Array.isArray( group.links ) ? group.links : [];
	return (
		links.find(
			( link ) =>
				link.language_code === defaultLanguage &&
				Number( link.object_id ) !== Number( postId )
		) || null
	);
}

/**
 * Collect heading blocks from a parsed block tree in document order.
 *
 * @param {Array<Object>} blocks   Parsed blocks.
 * @param {Array<Object>} headings Heading accumulator.
 * @return {Array<Object>} Heading blocks.
 */
function collectHeadings( blocks, headings = [] ) {
	( Array.isArray( blocks ) ? blocks : [] ).forEach( ( block ) => {
		if ( block && 'core/heading' === block.name ) {
			headings.push( block );
		}
		if ( block && Array.isArray( block.innerBlocks ) ) {
			collectHeadings( block.innerBlocks, headings );
		}
	} );

	return headings;
}

/**
 * Parse one serialized source block and clone it for insertion into the editor.
 *
 * @param {string} serialized Serialized block markup.
 * @return {Array<Object>} Fresh blocks with new client ids.
 */
function cloneSerializedBlocks( serialized ) {
	return parse( serialized ).map( ( block ) => cloneBlock( block ) );
}

/**
 * Whether a diff contains a segment that should be shown to the translator.
 *
 * @param {Array<Object>} segments Diff segments.
 * @return {boolean} True when at least one segment changed.
 */
function hasChangedSegments( segments ) {
	return (
		Array.isArray( segments ) &&
		segments.some(
			( segment ) => segment && 'unchanged' !== segment.status
		)
	);
}

/**
 * Read-only source block panel.
 *
 * @param {Object}   props            Panel props.
 * @param {Object}   props.source     Source ability response.
 * @param {Function} props.onCopy     Copy callback.
 * @param {Function} props.onHeadings Heading-structure callback.
 * @param {boolean}  props.busy       Whether an insertion is in progress.
 * @return {JSX.Element} Source panel.
 */
function SourcePanel( { source, onCopy, onHeadings, busy } ) {
	const blocks = Array.isArray( source.blocks ) ? source.blocks : [];
	const diff =
		source.diff && 'object' === typeof source.diff ? source.diff : null;
	const changedContent =
		diff && hasChangedSegments( diff.content )
			? diff.content.filter(
					( segment ) => segment && 'unchanged' !== segment.status
			  )
			: [];
	const changedTitle =
		diff && hasChangedSegments( diff.title )
			? diff.title.filter(
					( segment ) => segment && 'unchanged' !== segment.status
			  )
			: [];
	const headings = blocks.reduce( ( result, block ) => {
		if ( ! block || ! block.serialized ) {
			return result;
		}
		return collectHeadings( parse( block.serialized ), result );
	}, [] );

	return (
		<div
			className="wakalang-translation-sidebar__source"
			data-wakalang-source-panel
		>
			<p className="description">
				{ __(
					'Read-only source content. Copy only the blocks you need into the translation.',
					'wakalang'
				) }
			</p>
			{ source.title && (
				<div className="wakalang-translation-sidebar__source-title">
					<strong>{ __( 'Source title', 'wakalang' ) }</strong>
					<p>{ source.title }</p>
				</div>
			) }

			{ ( changedTitle.length > 0 || changedContent.length > 0 ) && (
				<div
					className="wakalang-translation-sidebar__source-diff"
					data-wakalang-source-diff
				>
					<strong>
						{ __( 'Changed source blocks', 'wakalang' ) }
					</strong>
					{ changedTitle.length > 0 && (
						<div className="wakalang-translation-sidebar__source-diff-title">
							<strong>
								{ __( 'Title changed.', 'wakalang' ) }
							</strong>
							{ changedTitle.map( ( segment, index ) => (
								<div
									className="wakalang-translation-sidebar__source-diff-item"
									key={ `title-${ segment.status }-${ index }` }
								>
									{ segment.before && (
										<del>{ segment.before }</del>
									) }
									{ segment.before && segment.after && (
										<br />
									) }
									{ segment.after && (
										<ins>{ segment.after }</ins>
									) }
								</div>
							) ) }
						</div>
					) }
					{ changedContent.map( ( segment, index ) => (
						<div
							className={ `wakalang-translation-sidebar__source-diff-item wakalang-translation-sidebar__source-diff-item--${ segment.status }` }
							key={ `${ segment.status }-${ index }` }
						>
							{ segment.before && <del>{ segment.before }</del> }
							{ segment.before && segment.after && <br /> }
							{ segment.after && <ins>{ segment.after }</ins> }
						</div>
					) ) }
				</div>
			) }

			{ headings.length > 0 && (
				<Button
					variant="secondary"
					onClick={ onHeadings }
					disabled={ busy }
				>
					{ __( 'Insert heading structure', 'wakalang' ) }
				</Button>
			) }

			{ blocks.length > 0 ? (
				<ul className="wakalang-translation-sidebar__source-blocks">
					{ blocks.map( ( block, index ) => (
						<li
							key={ `${ block.name || 'freeform' }-${ index }` }
							data-wakalang-source-block={ index }
						>
							<div className="wakalang-translation-sidebar__source-block-header">
								<strong>
									{ block.name ||
										__( 'Freeform content', 'wakalang' ) }
								</strong>
								<Button
									variant="link"
									onClick={ () => onCopy( block.serialized ) }
									disabled={ busy || ! block.serialized }
									aria-label={ sprintf(
										/* translators: %d: One-based source block position. */
										__( 'Copy block %d', 'wakalang' ),
										index + 1
									) }
								>
									{ __( 'Copy block', 'wakalang' ) }
								</Button>
							</div>
							<div className="wakalang-translation-sidebar__source-block-content">
								{ block.html ? (
									<RawHTML>{ block.html }</RawHTML>
								) : (
									<p className="description">
										{ __(
											'This block has no previewable HTML.',
											'wakalang'
										) }
									</p>
								) }
							</div>
						</li>
					) ) }
				</ul>
			) : (
				<p className="description">
					{ __( 'The source has no readable blocks.', 'wakalang' ) }
				</p>
			) }
		</div>
	);
}

/**
 * The Gutenberg translation panel.
 *
 * @param {{postId:number}} props Panel props.
 * @return {JSX.Element} Panel.
 */
function TranslationSidebar( { postId } ) {
	const languages = Array.isArray( config.languages ) ? config.languages : [];
	const defaultLanguage =
		config.defaultLanguage ||
		( languages[ 0 ] && languages[ 0 ].code ) ||
		'';
	const [ group, setGroup ] = useState( {
		language: defaultLanguage,
		group_id: '',
		links: [],
	} );
	const [ currentLanguage, setCurrentLanguage ] = useState( defaultLanguage );
	const [ loading, setLoading ] = useState( true );
	const [ busy, setBusy ] = useState( '' );
	const [ error, setError ] = useState( '' );
	const [ search, setSearch ] = useState( '' );
	const [ searchLanguage, setSearchLanguage ] = useState( '' );
	const [ searchStatus, setSearchStatus ] = useState( '' );
	const [ candidates, setCandidates ] = useState( [] );
	const [ selectedCandidate, setSelectedCandidate ] = useState( null );
	const [ searching, setSearching ] = useState( false );
	const [ source, setSource ] = useState( null );
	const { insertBlocks } = useDispatch( 'core/block-editor' );

	const refresh = useCallback( async () => {
		setLoading( true );
		setError( '' );

		try {
			const result = await runAbility( 'wakalang/list-group', {
				object_type: 'post',
				object_id: postId,
			} );
			const next =
				result && Array.isArray( result.links )
					? result
					: { language: defaultLanguage, group_id: '', links: [] };

			setGroup( next );
			setCurrentLanguage( next.language || defaultLanguage );
		} catch ( fetchError ) {
			setError( errorMessage( fetchError ) );
		} finally {
			setLoading( false );
		}
	}, [ defaultLanguage, postId ] );

	useEffect( () => {
		refresh();
	}, [ refresh ] );

	const perform = useCallback( async ( action, callback ) => {
		setBusy( action );
		setError( '' );

		try {
			await callback();
		} catch ( actionError ) {
			setError( errorMessage( actionError ) );
		} finally {
			setBusy( '' );
		}
	}, [] );

	const linksByLanguage = useMemo( () => {
		const links = {};
		( Array.isArray( group.links ) ? group.links : [] ).forEach(
			( link ) => {
				links[ link.language_code ] = link;
			}
		);
		return links;
	}, [ group.links ] );

	const sourceLink = useMemo(
		() => sourceMember( group, postId, defaultLanguage ),
		[ defaultLanguage, group, postId ]
	);
	const sourcePostId = sourceLink ? Number( sourceLink.object_id ) : 0;
	const sourceKey = sourceLink
		? `${ sourcePostId }-${ sourceLink.needs_update ? 'stale' : 'current' }`
		: '';

	useEffect( () => {
		let cancelled = false;
		setSource( null );

		if ( ! sourceKey ) {
			return undefined;
		}

		runAbility( 'wakalang/get-source-post', {
			object_type: 'post',
			object_id: postId,
		} )
			.then( ( result ) => {
				if (
					! cancelled &&
					result &&
					result.found &&
					Number( result.source_id ) === sourcePostId
				) {
					setSource( result );
				}
			} )
			.catch( () => {
				// A 403 is expected when the translator cannot edit the source. Hide
				// the tab instead of revealing either the source or the reason it is
				// unavailable; the server remains the authorization boundary.
				if ( ! cancelled ) {
					setSource( null );
				}
			} );

		return () => {
			cancelled = true;
		};
	}, [ postId, sourceKey, sourcePostId ] );

	const languageOptions = languages.map( ( language ) => ( {
		label: language.label,
		value: language.code,
	} ) );
	const searchLanguageOptions = [
		{ label: __( 'Any language', 'wakalang' ), value: '' },
		...languageOptions,
	];

	useEffect( () => {
		let cancelled = false;
		const query = search.trim();

		if ( '' === query || '' === currentLanguage ) {
			setCandidates( [] );
			setSearching( false );
			return undefined;
		}

		const timer = setTimeout( () => {
			setSearching( true );
			runAbility( 'wakalang/search-translation-candidates', {
				search: query,
				language: searchLanguage,
				status: searchStatus,
				exclude: postId,
				current_language: currentLanguage,
				limit: 20,
			} )
				.then( ( result ) => {
					if ( ! cancelled ) {
						setCandidates(
							result && Array.isArray( result.candidates )
								? result.candidates
								: []
						);
					}
				} )
				.catch( ( searchError ) => {
					if ( ! cancelled ) {
						setCandidates( [] );
						setError( errorMessage( searchError ) );
					}
				} )
				.finally( () => {
					if ( ! cancelled ) {
						setSearching( false );
					}
				} );
		}, 250 );

		return () => {
			cancelled = true;
			clearTimeout( timer );
		};
	}, [ currentLanguage, postId, search, searchLanguage, searchStatus ] );

	const applyLanguage = () => {
		if (
			! currentLanguage ||
			( group.group_id && currentLanguage === group.language )
		) {
			return;
		}

		perform( 'language', async () => {
			const input = {
				object_type: 'post',
				object_id: postId,
				language_code: currentLanguage,
			};
			if ( group.group_id ) {
				input.group_id = group.group_id;
			}
			await runAbility( 'wakalang/link-translation', input, 'POST' );
			await refresh();
		} );
	};

	const changeLanguage = ( language ) => {
		setCurrentLanguage( language );
	};

	const createDraft = ( language ) => {
		perform( `create-${ language }`, async () => {
			await runAbility(
				'wakalang/create-translation-draft',
				{ source_post_id: postId, target_language: language },
				'POST'
			);
			await refresh();
		} );
	};

	const unlink = () => {
		if (
			! window.confirm(
				__( 'Unlink this post from its translation group?', 'wakalang' )
			)
		) {
			return;
		}

		perform( 'unlink', async () => {
			await runAbility(
				'wakalang/unlink-translation',
				{ object_type: 'post', object_id: postId },
				'POST'
			);
			await refresh();
		} );
	};

	const linkCandidate = () => {
		if (
			! selectedCandidate ||
			! currentLanguage ||
			! selectedCandidate.group_id
		) {
			return;
		}

		perform( 'link', async () => {
			await runAbility(
				'wakalang/link-translation',
				{
					object_type: 'post',
					object_id: postId,
					language_code: currentLanguage,
					group_id: selectedCandidate.group_id,
				},
				'POST'
			);
			setSelectedCandidate( null );
			setSearch( '' );
			await refresh();
		} );
	};

	const openTranslation = ( language ) => {
		perform( `resolve-${ language }`, async () => {
			const result = await runAbility( 'wakalang/resolve-translation', {
				object_type: 'post',
				object_id: postId,
				target_language: language,
			} );

			if (
				result &&
				result.found &&
				result.object_id &&
				config.adminEditUrl
			) {
				window.location.href = `${
					config.adminEditUrl
				}?post=${ encodeURIComponent( result.object_id ) }&action=edit`;
			}
		} );
	};

	const copySourceBlock = useCallback(
		( serialized ) => {
			if ( ! serialized ) {
				return;
			}

			const blocks = cloneSerializedBlocks( serialized );
			if ( blocks.length > 0 ) {
				insertBlocks( blocks );
			}
		},
		[ insertBlocks ]
	);

	const insertHeadingStructure = useCallback( () => {
		if ( ! source || ! Array.isArray( source.blocks ) ) {
			return;
		}

		const headings = [];
		source.blocks.forEach( ( block ) => {
			if ( block && block.serialized ) {
				collectHeadings( parse( block.serialized ), headings );
			}
		} );

		if ( headings.length > 0 ) {
			insertBlocks( headings.map( ( block ) => cloneBlock( block ) ) );
		}
	}, [ insertBlocks, source ] );

	const translationPanel = loading ? (
		<Spinner />
	) : (
		<>
			<SelectControl
				id="wakalang-language"
				label={ __( 'Language', 'wakalang' ) }
				value={ currentLanguage }
				options={ languageOptions }
				onChange={ changeLanguage }
				disabled={ !! busy }
			/>
			{ currentLanguage &&
				( ! group.group_id || currentLanguage !== group.language ) && (
					<Button
						variant="secondary"
						onClick={ applyLanguage }
						disabled={ !! busy }
					>
						{ __( 'Apply language', 'wakalang' ) }
					</Button>
				) }

			<p className="description">
				<strong>{ __( 'Translation group', 'wakalang' ) }</strong>
				{ ': ' }
				{ group.group_id || __( 'Not linked', 'wakalang' ) }
			</p>

			<ul className="wakalang-translation-sidebar__languages">
				{ languages.map( ( language ) => {
					const link = linksByLanguage[ language.code ];
					const status = linkStatus( link );
					const findings = Array.isArray(
						link && link.structure_findings
					)
						? link.structure_findings
						: [];

					return (
						<li
							key={ language.code }
							data-wakalang-translation-language={ language.code }
						>
							<strong>{ language.label }</strong>
							{ ': ' }
							<span
								className={ `wakalang-translation-sidebar__status wakalang-translation-sidebar__status--${ status }` }
							>
								{ STATUS_LABELS[ status ] }
							</span>
							{ link && link.structure_mismatch && (
								<Notice
									status="warning"
									isDismissible={ false }
									className="wakalang-translation-sidebar__structure"
								>
									<strong>
										{ __(
											'Structure mismatch',
											'wakalang'
										) }
									</strong>
									{ findings.length > 0 && (
										<ul>
											{ findings.map( ( finding ) => (
												<li key={ finding }>
													{ finding }
												</li>
											) ) }
										</ul>
									) }
								</Notice>
							) }
							{ link && link.object_id !== postId && (
								<Button
									variant="link"
									onClick={ () =>
										openTranslation( language.code )
									}
									disabled={ !! busy }
								>
									{ __( 'Open', 'wakalang' ) }
								</Button>
							) }
							{ ! link && language.code !== group.language && (
								<Button
									variant="secondary"
									onClick={ () =>
										createDraft( language.code )
									}
									disabled={ !! busy }
								>
									{ __( 'Create draft', 'wakalang' ) }
								</Button>
							) }
						</li>
					);
				} ) }
			</ul>

			{ group.group_id && (
				<Button
					variant="link"
					isDestructive
					onClick={ unlink }
					disabled={ !! busy }
				>
					{ __( 'Unlink from translation group', 'wakalang' ) }
				</Button>
			) }

			<div className="wakalang-translation-sidebar__search">
				<TextControl
					id="wakalang-translation-search-input"
					label={ __( 'Link an existing translation', 'wakalang' ) }
					value={ search }
					onChange={ setSearch }
					placeholder={ __(
						'Search by title or post ID…',
						'wakalang'
					) }
					autocomplete="off"
				/>
				<div className="wakalang-translation-sidebar__filters">
					<SelectControl
						id="wakalang-translation-search-language"
						label={ __( 'Filter by language', 'wakalang' ) }
						value={ searchLanguage }
						options={ searchLanguageOptions }
						onChange={ setSearchLanguage }
					/>
					<SelectControl
						id="wakalang-translation-search-status-filter"
						label={ __( 'Filter by status', 'wakalang' ) }
						value={ searchStatus }
						options={ SEARCH_STATUSES }
						onChange={ setSearchStatus }
					/>
				</div>

				{ searching && <Spinner /> }
				{ ! searching && search.trim() && ! candidates.length && (
					<p className="description">
						{ __( 'No matching posts found.', 'wakalang' ) }
					</p>
				) }
				<ul className="wakalang-translation-search__results">
					{ candidates.map( ( candidate ) => (
						<li key={ candidate.id }>
							<Button
								className="wakalang-translation-search__result"
								variant="link"
								onClick={ () =>
									setSelectedCandidate( candidate )
								}
							>
								{ candidate.title || `#${ candidate.id }` }
								{ ' · ' }
								{ candidate.language_label }
								{ ' · ' }
								{ candidate.status }
							</Button>
						</li>
					) ) }
				</ul>

				{ selectedCandidate && (
					<div className="wakalang-translation-search__selected">
						<Notice
							status={
								selectedCandidate.conflict ? 'warning' : 'info'
							}
							isDismissible={ false }
						>
							<p>
								{ __( 'Selected:', 'wakalang' ) }{ ' ' }
								<strong>
									{ selectedCandidate.title ||
										`#${ selectedCandidate.id }` }
								</strong>
							</p>
							{ selectedCandidate.conflict && (
								<p>
									{ __(
										'The selected language already has a different post in that group.',
										'wakalang'
									) }
								</p>
							) }
							<Button
								variant="secondary"
								onClick={ linkCandidate }
								disabled={
									!! busy || !! selectedCandidate.conflict
								}
							>
								{ __( 'Link translation', 'wakalang' ) }
							</Button>{ ' ' }
							<Button
								variant="link"
								onClick={ () => setSelectedCandidate( null ) }
								disabled={ !! busy }
							>
								{ __( 'Clear selection', 'wakalang' ) }
							</Button>
						</Notice>
					</div>
				) }
			</div>

			<Slot
				postId={ postId }
				groupId={ group.group_id }
				currentLanguage={ currentLanguage }
			/>
		</>
	);

	const panel = source ? (
		<TabPanel
			className="wakalang-translation-sidebar__tabs"
			activeClass="is-active"
			initialTabName="translations"
			tabs={ [
				{
					name: 'translations',
					title: __( 'Translations', 'wakalang' ),
				},
				{ name: 'source', title: __( 'Source', 'wakalang' ) },
			] }
		>
			{ ( tab ) =>
				'source' === tab.name ? (
					<SourcePanel
						source={ source }
						onCopy={ copySourceBlock }
						onHeadings={ insertHeadingStructure }
						busy={ !! busy }
					/>
				) : (
					translationPanel
				)
			}
		</TabPanel>
	) : (
		translationPanel
	);

	return (
		<PluginDocumentSettingPanel
			name="wakalang-translation-sidebar"
			title={ __( 'Translations', 'wakalang' ) }
			initialOpen={ true }
		>
			<div
				className="wakalang-translation-sidebar"
				data-wakalang-translation-sidebar
			>
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }
				{ panel }
			</div>
		</PluginDocumentSettingPanel>
	);
}

/**
 * Register the panel only for post types WakaLang supports.
 *
 * @return {JSX.Element|null} Registered panel.
 */
function TranslationSidebarPlugin() {
	const { postId, postType } = useSelect( ( select ) => {
		const editor = select( 'core/editor' );
		return {
			postId: editor.getCurrentPostId(),
			postType: editor.getCurrentPostType
				? editor.getCurrentPostType()
				: 'post',
		};
	}, [] );
	const postTypes = Array.isArray( config.postTypes )
		? config.postTypes
		: [ 'post', 'page' ];

	if ( ! postId || ! postTypes.includes( postType ) ) {
		return null;
	}

	return <TranslationSidebar postId={ postId } />;
}

registerPlugin( 'wakalang-translation-sidebar', {
	render: TranslationSidebarPlugin,
} );
