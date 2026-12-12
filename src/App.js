/**
 * Hooksmith admin app.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	useCallback,
	useEffect,
	useMemo,
	useRef,
	useState,
} from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { Button, Notice } from '@wordpress/components';
import SnippetList from './SnippetList';
import SnippetEditor from './SnippetEditor';
import ListToolbar from './ListToolbar';
import BulkBar from './BulkBar';
import ImportDialog from './ImportDialog';
import { errorFromResponse } from './utils';
import {
	allTags,
	filterSnippets,
	groupByFolder,
	pruneFilters,
	sortSnippets,
} from './list';
import {
	bulkResult,
	deleteConfirmText,
	enableConfirmText,
	exportNotices,
} from './bulk';
import { exportFilename } from './transfer';

const NEW = 'new';
const NO_FILTERS = { type: 'all', status: 'all', folder: 'all', tag: 'all' };
const COLLAPSED_KEY = `hooksmith:collapsed:${
	window.hooksmithData?.blogId || 0
}`;

function readCollapsed() {
	try {
		const ids = JSON.parse(
			window.localStorage.getItem( COLLAPSED_KEY ) || '[]'
		);
		return new Set( Array.isArray( ids ) ? ids : [] );
	} catch {
		return new Set();
	}
}

export default function App() {
	const [ snippets, setSnippets ] = useState( [] );
	const [ folders, setFolders ] = useState( [] );
	// Save notices for the snippet about to open, e.g. a copy whose history couldn't be saved.
	const [ openNotices, setOpenNotices ] = useState( null );
	const [ selected, setSelected ] = useState( null );
	const [ reload, setReload ] = useState( 0 );
	const [ error, setError ] = useState( '' );
	const [ notice, setNotice ] = useState( null );
	const [ safeModeUrl, setSafeModeUrl ] = useState(
		window.hooksmithData?.safeModeUrl || ''
	);
	const [ copied, setCopied ] = useState( false );
	const [ search, setSearch ] = useState( '' );
	const [ matchIds, setMatchIds ] = useState( null );
	const [ chosenFilters, setFilters ] = useState( NO_FILTERS );
	const [ sort, setSort ] = useState( 'name' );
	const [ collapsed, setCollapsed ] = useState( readCollapsed );
	const [ selection, setSelection ] = useState( () => new Set() );
	const [ busy, setBusy ] = useState( false );
	const [ importing, setImporting ] = useState( false );
	const [ listVersion, setListVersion ] = useState( 0 );
	const dirty = useRef( false );
	const searchSeq = useRef( 0 );

	const fail = ( err ) => setError( errorFromResponse( err ).message );

	const load = useCallback(
		() =>
			apiFetch( { path: '/hooksmith/v1/snippets' } )
				.then( ( list ) => {
					setSnippets( list );
					setListVersion( ( n ) => n + 1 );
					const ids = new Set( list.map( ( s ) => s.id ) );
					setSelection( ( prev ) =>
						prev.size
							? new Set(
									[ ...prev ].filter( ( id ) =>
										ids.has( id )
									)
								)
							: prev
					);
				} )
				.catch( fail ),
		[]
	);

	const loadFolders = useCallback(
		() =>
			apiFetch( { path: '/hooksmith/v1/folders' } )
				.then( setFolders )
				.catch( fail ),
		[]
	);

	useEffect( () => {
		load();
		loadFolders();
	}, [ load, loadFolders ] );

	// Server search, 300 ms after the last keystroke; only the latest answer counts.
	useEffect( () => {
		const term = search.trim().slice( 0, 200 );
		const seq = ++searchSeq.current;
		if ( ! term ) {
			setMatchIds( null );
			return;
		}
		const timer = setTimeout( () => {
			apiFetch( {
				path:
					'/hooksmith/v1/snippets?search=' +
					encodeURIComponent( term ),
			} )
				.then( ( rows ) => {
					if ( seq === searchSeq.current ) {
						setMatchIds( new Set( rows.map( ( r ) => r.id ) ) );
					}
				} )
				.catch( ( err ) => seq === searchSeq.current && fail( err ) );
		}, 300 );
		return () => clearTimeout( timer );
	}, [ search, listVersion ] );

	useEffect( () => {
		try {
			window.localStorage.setItem(
				COLLAPSED_KEY,
				JSON.stringify( [ ...collapsed ] )
			);
		} catch {
			// Storage full or blocked: collapse state just won't persist.
		}
	}, [ collapsed ] );

	const tags = useMemo( () => allTags( snippets ), [ snippets ] );
	// A filter on a folder or tag that is gone shows everything, as its dropdown does.
	const filters = useMemo(
		() => pruneFilters( chosenFilters, folders, tags ),
		[ chosenFilters, folders, tags ]
	);
	const filtering =
		search.trim() !== '' ||
		Object.keys( NO_FILTERS ).some( ( k ) => filters[ k ] !== 'all' );
	const shown = useMemo(
		() =>
			sortSnippets( filterSnippets( snippets, filters, matchIds ), sort ),
		[ snippets, filters, matchIds, sort ]
	);
	const groups = groupByFolder( shown, folders, filtering );
	const allShownSelected =
		shown.length > 0 && shown.every( ( s ) => selection.has( s.id ) );

	const onDirtyChange = useCallback( ( value ) => {
		dirty.current = value;
	}, [] );

	const confirmDiscard = () =>
		! dirty.current ||
		// eslint-disable-next-line no-alert
		window.confirm( __( 'Discard unsaved changes?', 'hooksmith' ) );

	const select = ( id ) => {
		if ( id !== selected && ! confirmDiscard() ) {
			return;
		}
		dirty.current = false;
		setOpenNotices( null );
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
			.catch( fail );
	};

	const changeSearch = ( value ) => {
		setSearch( value );
		setSelection( new Set() );
	};

	const changeFilters = ( value ) => {
		setFilters( value );
		setSelection( new Set() );
	};

	const toggleGroup = ( id ) =>
		setCollapsed( ( prev ) => {
			const next = new Set( prev );
			if ( next.has( id ) ) {
				next.delete( id );
			} else {
				next.add( id );
			}
			return next;
		} );

	const check = ( id, on ) =>
		setSelection( ( prev ) => {
			const next = new Set( prev );
			if ( on ) {
				next.add( id );
			} else {
				next.delete( id );
			}
			return next;
		} );

	const selectAll = ( on ) =>
		setSelection( on ? new Set( shown.map( ( s ) => s.id ) ) : new Set() );

	const folderAction = ( request ) =>
		request
			.catch( fail )
			.then( () => Promise.all( [ loadFolders(), load() ] ) );

	const newFolder = () => {
		// eslint-disable-next-line no-alert
		const name = window.prompt( __( 'Folder name', 'hooksmith' ) );
		if ( name === null ) {
			return;
		}
		folderAction(
			apiFetch( {
				path: '/hooksmith/v1/folders',
				method: 'POST',
				data: { name },
			} )
		);
	};

	const renameFolder = ( folder ) => {
		// eslint-disable-next-line no-alert
		const name = window.prompt(
			__( 'Folder name', 'hooksmith' ),
			folder.name
		);
		if ( name === null || name === folder.name ) {
			return;
		}
		folderAction(
			apiFetch( {
				path: `/hooksmith/v1/folders/${ folder.id }`,
				method: 'PUT',
				data: { name },
			} )
		);
	};

	const deleteFolder = ( folder ) => {
		const count = snippets.filter(
			( s ) => s.folder_id === folder.id
		).length;
		if (
			// eslint-disable-next-line no-alert
			! window.confirm(
				sprintf(
					/* translators: 1: folder name, 2: number of snippets. */
					_n(
						'Delete folder \'%1$s\'? Its %2$d snippet moves to "No folder".',
						'Delete folder \'%1$s\'? Its %2$d snippets move to "No folder".',
						count,
						'hooksmith'
					),
					folder.name,
					count
				)
			)
		) {
			return;
		}
		folderAction(
			apiFetch( {
				path: `/hooksmith/v1/folders/${ folder.id }`,
				method: 'DELETE',
			} )
		).then( () => {
			// The open snippet may have been in that folder: show it as it is now.
			if ( selected !== null && selected !== NEW && ! dirty.current ) {
				setReload( ( n ) => n + 1 );
			}
		} );
	};

	const sortedSelection = () => [ ...selection ].sort( ( a, b ) => a - b );

	const bulk = ( action, extra = {} ) => {
		if (
			action === 'delete' &&
			// eslint-disable-next-line no-alert
			! window.confirm(
				deleteConfirmText(
					snippets.filter( ( s ) => selection.has( s.id ) )
				)
			)
		) {
			return;
		}
		if (
			action === 'enable' &&
			// eslint-disable-next-line no-alert
			! window.confirm( enableConfirmText( selection.size ) )
		) {
			return;
		}
		const openSelected = selection.has( selected );
		if ( openSelected && ! confirmDiscard() ) {
			return;
		}
		const ids = sortedSelection();
		setBusy( true );
		apiFetch( {
			path: '/hooksmith/v1/snippets/bulk',
			method: 'POST',
			data: { ids, action, ...extra },
		} )
			.then( ( res ) => {
				const titles = new Map(
					snippets.map( ( s ) => [
						s.id,
						s.title || __( '(untitled)', 'hooksmith' ),
					] )
				);
				const result = bulkResult( action, ids, res, titles );
				setNotice( {
					status: result.failures.length ? 'warning' : 'success',
					lines: [ result.text, ...result.failures ],
				} );
				setSelection( new Set( result.keepSelected ) );
				if ( openSelected && res.done.includes( selected ) ) {
					dirty.current = false;
					if ( action === 'delete' ) {
						setSelected( null );
					} else {
						setReload( ( n ) => n + 1 );
					}
				}
				return load();
			} )
			.catch( fail )
			.finally( () => setBusy( false ) );
	};

	const exportSelected = () => {
		const ids = sortedSelection();
		setBusy( true );
		apiFetch( {
			path: '/hooksmith/v1/snippets/export?ids=' + ids.join( ',' ),
		} )
			.then( ( doc ) => {
				const url = window.URL.createObjectURL(
					new window.Blob( [ JSON.stringify( doc ) ], {
						type: 'application/json',
					} )
				);
				const link = document.createElement( 'a' );
				link.href = url;
				link.download = exportFilename(
					window.location.host,
					new Date()
				);
				document.body.appendChild( link );
				link.click();
				link.remove();
				setTimeout( () => window.URL.revokeObjectURL( url ), 1000 );
				const open = snippets.find( ( s ) => s.id === selected );
				setNotice( {
					status: 'success',
					lines: exportNotices(
						ids.length,
						doc.snippets.length,
						open && selection.has( open.id ) && dirty.current
							? open.title || __( '(untitled)', 'hooksmith' )
							: null
					),
				} );
			} )
			.catch( fail )
			.finally( () => setBusy( false ) );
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
			.catch( fail );
	};

	let emptyText = '';
	if ( ! snippets.length ) {
		emptyText = __( 'No snippets yet.', 'hooksmith' );
	} else if ( filtering && ! shown.length ) {
		emptyText = __( 'No snippets match.', 'hooksmith' );
	}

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
			{ notice && (
				<Notice
					status={ notice.status }
					onRemove={ () => setNotice( null ) }
				>
					{ notice.lines.map( ( line, i ) => (
						<div key={ i }>{ line }</div>
					) ) }
				</Notice>
			) }

			<div className="hksm-layout">
				<aside className="hksm-sidebar">
					<div className="hksm-sidebar-actions">
						<Button
							variant="primary"
							onClick={ () => select( NEW ) }
						>
							{ __( '+ New snippet', 'hooksmith' ) }
						</Button>
						<Button
							variant="secondary"
							onClick={ () => setImporting( true ) }
						>
							{ __( 'Import', 'hooksmith' ) }
						</Button>
					</div>
					<ListToolbar
						search={ search }
						onSearch={ changeSearch }
						filters={ filters }
						onFilters={ changeFilters }
						sort={ sort }
						onSort={ setSort }
						folders={ folders }
						tags={ tags }
						shownCount={ shown.length }
						allShownSelected={ allShownSelected }
						onSelectAll={ selectAll }
					/>
					{ selection.size > 0 && (
						<BulkBar
							count={ selection.size }
							folders={ folders }
							busy={ busy }
							onAction={ bulk }
							onExport={ exportSelected }
							onClear={ () => setSelection( new Set() ) }
						/>
					) }
					<SnippetList
						groups={ groups }
						emptyText={ emptyText }
						collapsed={ collapsed }
						onToggleGroup={ toggleGroup }
						selectedId={ selected }
						onSelect={ select }
						onToggle={ toggle }
						selection={ selection }
						onCheck={ check }
						onRenameFolder={ renameFolder }
						onDeleteFolder={ deleteFolder }
						onNewFolder={ newFolder }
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
							folders={ folders }
							tags={ tags }
							listEnabled={
								snippets.find( ( s ) => s.id === selected )
									?.enabled
							}
							onDirtyChange={ onDirtyChange }
							initialNotices={ openNotices }
							onNoticesShown={ () => setOpenNotices( null ) }
							onSaved={ ( row ) => {
								load();
								dirty.current = false;
								// A new snippet reopens under its id: carry its save notices across.
								setOpenNotices(
									selected === NEW
										? {
												codes: row.notices,
												type: row.type,
												created: true,
											}
										: null
								);
								if ( selected === NEW ) {
									setSelected( row.id );
								}
							} }
							onChanged={ load }
							onDuplicated={ ( row ) => {
								load();
								dirty.current = false;
								setOpenNotices( {
									codes: row.notices,
									type: row.type,
									created: false,
								} );
								setSelected( row.id );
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

			{ importing && (
				<ImportDialog
					snippets={ snippets }
					onClose={ () => setImporting( false ) }
					onDone={ () => Promise.all( [ loadFolders(), load() ] ) }
					onOpenSnippet={ ( id ) => {
						setImporting( false );
						select( id );
					} }
				/>
			) }
		</div>
	);
}
