/**
 * Edit one snippet.
 */
import { __, sprintf } from '@wordpress/i18n';
import { useEffect, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	Notice,
	SelectControl,
	Spinner,
	TextareaControl,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import CodeEditor from './CodeEditor';
import PlacementsField from './PlacementsField';
import { TYPES, defaultPlacements, errorFromResponse, isDirty } from './utils';

const FIELDS = [
	'title',
	'description',
	'type',
	'code',
	'placements',
	'enabled',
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
};

export default function SnippetEditor( {
	id,
	listEnabled,
	onSaved,
	onDeleted,
	onDirtyChange,
} ) {
	const [ saved, setSaved ] = useState( null );
	const [ draft, setDraft ] = useState( id ? null : EMPTY );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );
	const [ notice, setNotice ] = useState( '' );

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
		if ( busy || ! draft ) {
			return;
		}
		setBusy( true );
		setNotice( '' );
		apiFetch( {
			path: id
				? `/hooksmith/v1/snippets/${ id }`
				: '/hooksmith/v1/snippets',
			method: id ? 'PUT' : 'POST',
			data: draft,
		} )
			.then( ( row ) => {
				setSaved( row );
				setDraft( toDraft( row ) );
				setError( null );
				setNotice( __( 'Snippet saved.', 'hooksmith' ) );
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

	const runtimeError = saved && saved.error;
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
				<Notice status="warning" isDismissible={ false }>
					{ sprintf(
						/* translators: 1: line number, 2: error message. */
						__( 'Last error (line %1$d): %2$s', 'hooksmith' ),
						runtimeError.line,
						runtimeError.message
					) }
				</Notice>
			) }
			{ notice && ! error && (
				<Notice status="success" onRemove={ () => setNotice( '' ) }>
					{ notice }
				</Notice>
			) }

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
				<Button
					variant="primary"
					isBusy={ busy }
					disabled={ busy }
					onClick={ save }
				>
					{ __( 'Save', 'hooksmith' ) }
				</Button>
			</div>
		</div>
	);
}
