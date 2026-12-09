/**
 * Hooksmith admin app.
 */
import { __ } from '@wordpress/i18n';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { Button, Notice } from '@wordpress/components';
import SnippetList from './SnippetList';
import SnippetEditor from './SnippetEditor';
import { errorFromResponse } from './utils';

const NEW = 'new';

export default function App() {
	const [ snippets, setSnippets ] = useState( [] );
	const [ selected, setSelected ] = useState( null );
	const [ reload, setReload ] = useState( 0 );
	const [ error, setError ] = useState( '' );
	const [ safeModeUrl, setSafeModeUrl ] = useState(
		window.hooksmithData?.safeModeUrl || ''
	);
	const [ copied, setCopied ] = useState( false );
	const dirty = useRef( false );

	const load = useCallback(
		() =>
			apiFetch( { path: '/hooksmith/v1/snippets' } )
				.then( setSnippets )
				.catch( ( err ) =>
					setError( errorFromResponse( err ).message )
				),
		[]
	);

	useEffect( () => {
		load();
	}, [ load ] );

	const onDirtyChange = useCallback( ( value ) => {
		dirty.current = value;
	}, [] );

	const select = ( id ) => {
		if (
			id !== selected &&
			dirty.current &&
			// eslint-disable-next-line no-alert
			! window.confirm( __( 'Discard unsaved changes?', 'hooksmith' ) )
		) {
			return;
		}
		dirty.current = false;
		setSelected( id );
	};

	const toggle = ( id, enabled ) => {
		apiFetch( {
			path: `/hooksmith/v1/snippets/${ id }`,
			method: 'PUT',
			data: { enabled },
		} )
			.then( ( row ) => {
				setSnippets( ( list ) =>
					list.map( ( s ) => ( s.id === id ? { ...s, ...row } : s ) )
				);
				if ( id === selected && ! dirty.current ) {
					setReload( ( n ) => n + 1 );
				}
			} )
			.catch( ( err ) => setError( errorFromResponse( err ).message ) );
	};

	const copy = () => {
		window.navigator.clipboard
			.writeText( safeModeUrl )
			.then( () => setCopied( true ) );
	};

	const regenerate = () => {
		if (
			// eslint-disable-next-line no-alert
			! window.confirm(
				__(
					'Create a new Safe Mode link? The old link stops working.',
					'hooksmith'
				)
			)
		) {
			return;
		}
		apiFetch( { path: '/hooksmith/v1/safe-mode-key', method: 'POST' } )
			.then( ( res ) => {
				setSafeModeUrl( res.url );
				setCopied( false );
			} )
			.catch( ( err ) => setError( errorFromResponse( err ).message ) );
	};

	return (
		<div className="hksm-app">
			<header className="hksm-header">
				<h1>{ __( 'Hooksmith', 'hooksmith' ) }</h1>
				<div className="hksm-safe-mode">
					<span>{ __( 'Safe Mode link:', 'hooksmith' ) }</span>
					<code>{ safeModeUrl }</code>
					<Button size="compact" variant="secondary" onClick={ copy }>
						{ copied
							? __( 'Copied', 'hooksmith' )
							: __( 'Copy', 'hooksmith' ) }
					</Button>
					<Button
						size="compact"
						variant="tertiary"
						onClick={ regenerate }
					>
						{ __( 'Regenerate', 'hooksmith' ) }
					</Button>
				</div>
			</header>

			{ error && (
				<Notice status="error" onRemove={ () => setError( '' ) }>
					{ error }
				</Notice>
			) }

			<div className="hksm-layout">
				<aside className="hksm-sidebar">
					<Button variant="primary" onClick={ () => select( NEW ) }>
						{ __( '+ New snippet', 'hooksmith' ) }
					</Button>
					<SnippetList
						snippets={ snippets }
						selectedId={ selected }
						onSelect={ select }
						onToggle={ toggle }
					/>
				</aside>
				<main className="hksm-main">
					{ selected === null ? (
						<p className="hksm-empty">
							{ __(
								'Select a snippet or create a new one.',
								'hooksmith'
							) }
						</p>
					) : (
						<SnippetEditor
							key={ `${ selected }-${ reload }` }
							id={ selected === NEW ? 0 : selected }
							listEnabled={
								snippets.find( ( s ) => s.id === selected )
									?.enabled
							}
							onDirtyChange={ onDirtyChange }
							onSaved={ ( row ) => {
								load();
								dirty.current = false;
								if ( selected === NEW ) {
									setSelected( row.id );
								}
							} }
							onDeleted={ () => {
								dirty.current = false;
								setSelected( null );
								load();
							} }
						/>
					) }
				</main>
			</div>
		</div>
	);
}
