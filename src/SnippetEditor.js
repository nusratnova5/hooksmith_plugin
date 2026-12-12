/**
 * Edit one snippet.
 */
import { __, sprintf } from '@wordpress/i18n';
import { useEffect, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	FormTokenField,
	Notice,
	SelectControl,
	Spinner,
	TextareaControl,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import CodeEditor from './CodeEditor';
import PlacementsField from './PlacementsField';
import HistoryModal from './HistoryModal';
import ConditionsPanel from './ConditionsPanel';
import {
	TYPES,
	DEFAULT_CONDITIONS,
	defaultPlacements,
	errorFromResponse,
	formatTime,
	isDirty,
	noticeText,
	restoreDraft,
	reviewNotes,
	sameContent,
	saveBlocked,
	saveNoticeText,
} from './utils';
import { folderOrNone, folderToSend, normalizeTags } from './list';

const FIELDS = [
	'title',
	'description',
	'type',
	'code',
	'placements',
	'enabled',
	'folder_id',
	'tags',
	'conditions',
];

function toDraft( row ) {
	return Object.fromEntries( FIELDS.map( ( key ) => [ key, row[ key ] ] ) );
}

const EMPTY = {
	title: '',
	description: '',
	type: 'php',
	code: '',
	placements: defaultPlacements( 'php' ),
	enabled: true,
	folder_id: 0,
	tags: [],
	conditions: DEFAULT_CONDITIONS,
};

export default function SnippetEditor( {
	id,
	folders,
	tags,
	listEnabled,
	onSaved,
	onChanged,
	onDuplicated,
	onDeleted,
	onDirtyChange,
	initialNotices = null,
	onNoticesShown = () => {},
} ) {
	const [ saved, setSaved ] = useState( null );
	const [ draft, setDraft ] = useState( id ? null : EMPTY );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );
	// Notices from the save that opened this editor (a create or a duplicate), shown once.
	const [ carried ] = useState( () =>
		initialNotices
			? saveNoticeText(
					initialNotices.codes,
					initialNotices.type,
					initialNotices.created
				)
			: { notice: '', warnings: [] }
	);
	const [ notice, setNotice ] = useState( carried.notice );
	const [ warnings, setWarnings ] = useState( carried.warnings );
	useEffect( () => {
		if ( initialNotices ) {
			onNoticesShown();
		}
		// Only on mount: the notices were read into state above.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );
	const [ historyOpen, setHistoryOpen ] = useState( false );

	useEffect( () => {
		if ( ! id ) {
			return;
		}
		apiFetch( { path: `/hooksmith/v1/snippets/${ id }` } )
			.then( ( row ) => {
				setSaved( row );
				setDraft( toDraft( row ) );
			} )
			.catch( ( err ) => setError( errorFromResponse( err ) ) );
	}, [ id ] );

	// A toggle in the list must not be undone by the next save of unsaved edits.
	useEffect( () => {
		if ( typeof listEnabled !== 'boolean' ) {
			return;
		}
		const sync = ( row ) =>
			row && row.enabled !== listEnabled
				? { ...row, enabled: listEnabled }
				: row;
		setSaved( sync );
		setDraft( sync );
	}, [ listEnabled ] );

	const dirty = draft ? isDirty( saved && toDraft( saved ), draft ) : false;

	useEffect( () => onDirtyChange( dirty ), [ dirty, onDirtyChange ] );

	useEffect( () => {
		if ( ! dirty ) {
			return;
		}
		const warn = ( event ) => {
			event.preventDefault();
			event.returnValue = '';
		};
		window.addEventListener( 'beforeunload', warn );
		return () => window.removeEventListener( 'beforeunload', warn );
	}, [ dirty ] );

	const save = () => {
		if ( busy || ! draft || saveBlocked( draft.conditions ) ) {
			return;
		}
		setBusy( true );
		setNotice( '' );
		apiFetch( {
			path: id
				? `/hooksmith/v1/snippets/${ id }`
				: '/hooksmith/v1/snippets',
			method: id ? 'PUT' : 'POST',
			data: {
				...draft,
				folder_id: folderToSend(
					draft.folder_id,
					saved ? saved.folder_id : null,
					folders
				),
			},
		} )
			.then( ( row ) => {
				const text = saveNoticeText( row.notices, row.type );
				setSaved( row );
				setDraft( toDraft( row ) );
				setError( null );
				setNotice( text.notice );
				setWarnings( text.warnings );
				onSaved( row );
			} )
			.catch( ( err ) => setError( errorFromResponse( err ) ) )
			.finally( () => setBusy( false ) );
	};

	// Ctrl/Cmd+S anywhere on the page (CodeMirror handles it itself while focused).
	const saveRef = useRef( save );
	saveRef.current = save;
	useEffect( () => {
		const onKey = ( event ) => {
			if (
				( event.metaKey || event.ctrlKey ) &&
				event.key === 's' &&
				! event.defaultPrevented
			) {
				event.preventDefault();
				saveRef.current();
			}
		};
		window.addEventListener( 'keydown', onKey );
		return () => window.removeEventListener( 'keydown', onKey );
	}, [] );

	const remove = () => {
		if (
			// eslint-disable-next-line no-alert
			! window.confirm(
				__( 'Delete this snippet? This cannot be undone.', 'hooksmith' )
			)
		) {
			return;
		}
		setBusy( true );
		apiFetch( { path: `/hooksmith/v1/snippets/${ id }`, method: 'DELETE' } )
			.then( () => onDeleted( id ) )
			.catch( ( err ) => {
				setError( errorFromResponse( err ) );
				setBusy( false );
			} );
	};

	const clearError = () => {
		setBusy( true );
		apiFetch( {
			path: `/hooksmith/v1/snippets/${ id }`,
			method: 'PUT',
			data: { clear_error: true },
		} )
			.then( ( row ) => {
				setSaved( row );
				onChanged();
			} )
			.catch( ( err ) => setError( errorFromResponse( err ) ) )
			.finally( () => setBusy( false ) );
	};

	const duplicate = () => {
		setBusy( true );
		apiFetch( {
			path: `/hooksmith/v1/snippets/${ id }/duplicate`,
			method: 'POST',
		} )
			.then( onDuplicated )
			.catch( ( err ) => {
				setError( errorFromResponse( err ) );
				setBusy( false );
			} );
	};

	if ( ! draft ) {
		return error ? (
			<Notice status="error" isDismissible={ false }>
				{ error.message }
			</Notice>
		) : (
			<Spinner />
		);
	}

	const set = ( changes ) => setDraft( ( d ) => ( { ...d, ...changes } ) );

	const changeType = ( type ) => {
		const keepPlacements =
			JSON.stringify( draft.placements ) !==
			JSON.stringify( defaultPlacements( draft.type ) );
		set( {
			type,
			placements: keepPlacements
				? draft.placements
				: defaultPlacements( type ),
		} );
	};

	// Restore loads a saved version into the editor; the user then saves it like any edit.
	const restore = ( version ) => {
		if (
			saved &&
			! sameContent( saved, draft ) &&
			// eslint-disable-next-line no-alert
			! window.confirm(
				__(
					'Replace your unsaved changes with this version?',
					'hooksmith'
				)
			)
		) {
			return;
		}
		setDraft( ( d ) => restoreDraft( d, version ) );
		setHistoryOpen( false );
		setError( null );
		setWarnings( [] );
		setNotice(
			sprintf(
				/* translators: %s: date and time the version was saved. */
				__(
					'Version from %s loaded into the editor. Review it, then click Save to restore it.',
					'hooksmith'
				),
				formatTime( version.created_at )
			)
		);
	};

	const blocked = saveBlocked( draft.conditions );
	const runtimeError = saved && saved.error;
	const review = saved ? reviewNotes( saved.review, saved ) : [];
	const errorLine =
		( error && error.line ) || ( runtimeError && runtimeError.line ) || 0;

	return (
		<div className="hksm-editor">
			<div className="hksm-editor-head">
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					className="hksm-title"
					label={ __( 'Title', 'hooksmith' ) }
					value={ draft.title }
					onChange={ ( title ) => set( { title } ) }
				/>
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Type', 'hooksmith' ) }
					value={ draft.type }
					options={ TYPES.map( ( t ) => ( {
						label: t.toUpperCase(),
						value: t,
					} ) ) }
					onChange={ changeType }
				/>
				<ToggleControl
					__nextHasNoMarginBottom
					label={ __( 'Enabled', 'hooksmith' ) }
					checked={ draft.enabled }
					onChange={ ( enabled ) => set( { enabled } ) }
				/>
			</div>

			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error.line
						? sprintf(
								/* translators: 1: line number, 2: error message. */
								__( 'Line %1$d: %2$s', 'hooksmith' ),
								error.line,
								error.message
							)
						: error.message }
				</Notice>
			) }
			{ ! error && runtimeError && (
				<Notice
					status="warning"
					isDismissible={ false }
					actions={ [
						{
							label: __( 'Clear error', 'hooksmith' ),
							onClick: clearError,
							disabled: busy,
						},
					] }
				>
					{ sprintf(
						/* translators: 1: line number, 2: error message. */
						__( 'Last error (line %1$d): %2$s', 'hooksmith' ),
						runtimeError.line,
						runtimeError.message
					) }
				</Notice>
			) }
			{ review.length > 0 && (
				<Notice status="warning" isDismissible={ false }>
					<ul className="hksm-review-notes">
						{ review.map( ( note ) => (
							<li key={ note }>{ note }</li>
						) ) }
					</ul>
				</Notice>
			) }
			{ notice && ! error && (
				<Notice status="success" onRemove={ () => setNotice( '' ) }>
					{ notice }
				</Notice>
			) }
			{ warnings.map( ( code ) => (
				<Notice
					key={ code }
					status="warning"
					onRemove={ () =>
						setWarnings( ( list ) =>
							list.filter( ( c ) => c !== code )
						)
					}
				>
					{ noticeText( code ) }
				</Notice>
			) ) }

			<CodeEditor
				value={ draft.code }
				type={ draft.type }
				errorLine={ errorLine }
				onChange={ ( code ) => set( { code } ) }
				onSave={ save }
			/>

			<PlacementsField
				type={ draft.type }
				value={ draft.placements }
				onChange={ ( placements ) => set( { placements } ) }
			/>

			<ConditionsPanel
				conditions={ draft.conditions }
				placements={ draft.placements }
				type={ draft.type }
				pageLabels={ saved && saved.page_labels }
				onChange={ ( conditions ) => set( { conditions } ) }
			/>

			<div className="hksm-editor-meta">
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Folder', 'hooksmith' ) }
					value={ String( folderOrNone( draft.folder_id, folders ) ) }
					options={ [
						{ label: __( 'No folder', 'hooksmith' ), value: '0' },
						...folders.map( ( f ) => ( {
							label: f.name,
							value: String( f.id ),
						} ) ),
					] }
					onChange={ ( value ) =>
						set( { folder_id: Number( value ) } )
					}
				/>
				<FormTokenField
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Tags', 'hooksmith' ) }
					value={ draft.tags }
					suggestions={ tags }
					maxLength={ 20 }
					onChange={ ( tokens ) =>
						set( {
							tags: normalizeTags(
								tokens.map( ( t ) =>
									typeof t === 'string' ? t : t.value
								)
							),
						} )
					}
				/>
			</div>

			<TextareaControl
				__nextHasNoMarginBottom
				label={ __( 'Description', 'hooksmith' ) }
				value={ draft.description }
				rows={ 2 }
				onChange={ ( description ) => set( { description } ) }
			/>

			<div className="hksm-actions">
				{ id > 0 && (
					<Button
						variant="tertiary"
						isDestructive
						disabled={ busy }
						onClick={ remove }
					>
						{ __( 'Delete', 'hooksmith' ) }
					</Button>
				) }
				{ id > 0 && (
					<Button
						variant="secondary"
						disabled={ busy }
						onClick={ () => setHistoryOpen( true ) }
					>
						{ __( 'History', 'hooksmith' ) }
					</Button>
				) }
				{ id > 0 && (
					<Button
						variant="secondary"
						disabled={ busy || dirty }
						onClick={ duplicate }
					>
						{ dirty
							? __( 'Save first to duplicate', 'hooksmith' )
							: __( 'Duplicate', 'hooksmith' ) }
					</Button>
				) }
				<Button
					variant="primary"
					isBusy={ busy }
					disabled={ busy || Boolean( blocked ) }
					onClick={ save }
				>
					{ __( 'Save', 'hooksmith' ) }
				</Button>
			</div>
			{ blocked && <p className="hksm-save-hint">{ blocked }</p> }

			{ historyOpen && (
				<HistoryModal
					snippetId={ id }
					title={ draft.title }
					draft={ draft }
					onRestore={ restore }
					onClose={ () => setHistoryOpen( false ) }
				/>
			) }
		</div>
	);
}
