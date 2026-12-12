/**
 * Import snippets from a Hooksmith export file: choose → preview → report.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { useMemo, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	CheckboxControl,
	Modal,
	Notice,
	Spinner,
} from '@wordpress/components';
import {
	fileSizeError,
	parseImportFile,
	serialize,
	isTooLarge,
	tooLargeText,
	titleIndex,
	titleKey,
	runImport,
	importSummary,
} from './transfer';

const DEFAULT_MAX = 8388608;

/**
 * Resolve { status, data } for any HTTP answer, including the non-2xx Response apiFetch rejects with.
 *
 * @param {Response} response Fetch response.
 * @return {Promise<{status: number, data: Object|null}>} Result.
 */
function toResult( response ) {
	return response.json().then(
		( data ) => ( { status: response.status, data } ),
		() => ( { status: response.status, data: null } )
	);
}

function send( body ) {
	return apiFetch( {
		path: '/hooksmith/v1/snippets/import',
		method: 'POST',
		body,
		headers: { 'Content-Type': 'application/json' },
		parse: false,
	} ).then( toResult, ( err ) => {
		if ( err instanceof window.Response ) {
			return toResult( err );
		}
		throw new Error(
			( err && err.message ) || __( 'Network error.', 'hooksmith' )
		);
	} );
}

const reload = () => apiFetch( { path: '/hooksmith/v1/snippets' } );

function existsText( snippet ) {
	return snippet.enabled
		? sprintf(
				/* translators: %d: snippet id. */
				__(
					'⚠ A snippet with this title already exists (#%d, on).',
					'hooksmith'
				),
				snippet.id
			)
		: sprintf(
				/* translators: %d: snippet id. */
				__(
					'⚠ A snippet with this title already exists (#%d, off).',
					'hooksmith'
				),
				snippet.id
			);
}

export default function ImportDialog( {
	snippets,
	onClose,
	onOpenSnippet,
	onDone,
} ) {
	const max = Number( window.hooksmithData?.importRequestMax ) || DEFAULT_MAX;
	const [ step, setStep ] = useState( 'choose' );
	const [ error, setError ] = useState( '' );
	const [ rows, setRows ] = useState( [] );
	const [ items, setItems ] = useState( [] );
	const [ ticked, setTicked ] = useState( new Set() );
	const [ progress, setProgress ] = useState( null );
	const [ result, setResult ] = useState( null );
	// The site's titles before the import, for the preview's warnings.
	const [ existing ] = useState( () => titleIndex( snippets ) );

	const titleOf = ( index ) =>
		String( ( rows[ index ] && rows[ index ].title ) || '' ) ||
		__( '(untitled)', 'hooksmith' );

	const onFile = ( event ) => {
		const file = event.target.files && event.target.files[ 0 ];
		if ( ! file ) {
			return;
		}
		setError( '' );
		const sizeError = fileSizeError( file.size );
		if ( sizeError ) {
			setError( sizeError );
			return;
		}
		const reader = new window.FileReader();
		reader.onload = () => {
			const parsed = parseImportFile( String( reader.result ) );
			if ( parsed.error ) {
				setError( parsed.error );
				return;
			}
			const serialized = serialize( parsed.snippets );
			setRows( parsed.snippets );
			setItems( serialized );
			setTicked(
				new Set(
					serialized
						.filter( ( i ) => ! isTooLarge( i, max ) )
						.map( ( i ) => i.index )
				)
			);
			setStep( 'preview' );
		};
		reader.onerror = () =>
			setError( __( 'The file could not be read.', 'hooksmith' ) );
		reader.readAsText( file );
	};

	const clashes = useMemo(
		() =>
			items.filter( ( i ) => existing.has( titleKey( i.title ) ) ).length,
		[ items, existing ]
	);

	const start = () => {
		setStep( 'importing' );
		runImport( {
			items: items.filter( ( i ) => ticked.has( i.index ) ),
			importRequestMax: max,
			send,
			reload,
			maxIdBefore: Math.max( 0, ...snippets.map( ( s ) => s.id ) ),
			onProgress: ( n, of ) => setProgress( [ n, of ] ),
		} ).then( ( r ) => {
			setResult( r );
			setStep( 'report' );
			onDone();
		} );
	};

	const tick = ( index, on ) =>
		setTicked( ( prev ) => {
			const next = new Set( prev );
			if ( on ) {
				next.add( index );
			} else {
				next.delete( index );
			}
			return next;
		} );

	return (
		<Modal
			title={ __( 'Import snippets', 'hooksmith' ) }
			className="hksm-import"
			size="large"
			isDismissible={ step !== 'importing' }
			shouldCloseOnEsc={ step !== 'importing' }
			shouldCloseOnClickOutside={ step !== 'importing' }
			onRequestClose={ () => step !== 'importing' && onClose() }
		>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }

			{ step === 'choose' && (
				<p>
					<input
						type="file"
						accept=".json,application/json"
						aria-label={ __( 'Export file', 'hooksmith' ) }
						onChange={ onFile }
					/>
				</p>
			) }

			{ step === 'preview' && (
				<>
					<p>
						{ __(
							'Imported snippets are switched off.',
							'hooksmith'
						) }
						{ clashes > 0 && (
							<>
								{ ' ' }
								{ sprintf(
									/* translators: %d: number of titles. */
									_n(
										'%d title already exists on this site.',
										'%d titles already exist on this site.',
										clashes,
										'hooksmith'
									),
									clashes
								) }
							</>
						) }
					</p>
					<table className="widefat striped hksm-import-table">
						<thead>
							<tr>
								<td />
								<th>{ __( 'Title', 'hooksmith' ) }</th>
								<th>{ __( 'Type', 'hooksmith' ) }</th>
								<th>{ __( 'Folder', 'hooksmith' ) }</th>
							</tr>
						</thead>
						<tbody>
							{ items.map( ( item ) => {
								const row = rows[ item.index ] || {};
								const big = isTooLarge( item, max );
								const same = existing.get(
									titleKey( item.title )
								);
								return (
									<tr key={ item.index }>
										<td>
											<CheckboxControl
												__nextHasNoMarginBottom
												label={
													<span className="screen-reader-text">
														{ __(
															'Import',
															'hooksmith'
														) }
													</span>
												}
												checked={ ticked.has(
													item.index
												) }
												disabled={ big }
												onChange={ ( on ) =>
													tick( item.index, on )
												}
											/>
										</td>
										<td>
											{ titleOf( item.index ) }
											{ same && (
												<div className="hksm-import-note">
													{ existsText( same ) }
												</div>
											) }
											{ big && (
												<div className="hksm-import-note">
													{ tooLargeText( max ) }
												</div>
											) }
										</td>
										<td>
											{ String(
												row.type || ''
											).toUpperCase() }
										</td>
										<td>{ String( row.folder || '' ) }</td>
									</tr>
								);
							} ) }
						</tbody>
					</table>
					<div className="hksm-actions">
						<Button variant="tertiary" onClick={ onClose }>
							{ __( 'Cancel', 'hooksmith' ) }
						</Button>
						<Button
							variant="primary"
							disabled={ ticked.size === 0 }
							onClick={ start }
						>
							{ sprintf(
								/* translators: %d: number of snippets. */
								_n(
									'Import %d snippet',
									'Import %d snippets',
									ticked.size,
									'hooksmith'
								),
								ticked.size
							) }
						</Button>
					</div>
				</>
			) }

			{ step === 'importing' && (
				<p>
					<Spinner />
					{ progress
						? sprintf(
								/* translators: 1: batch number, 2: number of batches. */
								__(
									'Importing batch %1$d of %2$d…',
									'hooksmith'
								),
								progress[ 0 ],
								progress[ 1 ]
							)
						: __( 'Importing…', 'hooksmith' ) }
				</p>
			) }

			{ step === 'report' && result && (
				<>
					<p>
						<strong>{ importSummary( result ) }</strong>
					</p>
					{ result.historyFailed > 0 && (
						<p className="hksm-import-note">
							{ sprintf(
								/* translators: %d: number of imported snippets. */
								_n(
									"Version history couldn't be saved for %d imported snippet.",
									"Version history couldn't be saved for %d imported snippets.",
									result.historyFailed,
									'hooksmith'
								),
								result.historyFailed
							) }
						</p>
					) }
					{ result.imported.size > 0 && (
						<>
							<h3>{ __( 'Imported', 'hooksmith' ) }</h3>
							<ul className="hksm-import-list">
								{ [ ...result.imported ].map(
									( [ index, id ] ) => (
										<li key={ index }>
											<Button
												variant="link"
												onClick={ () =>
													onOpenSnippet( id )
												}
											>
												{ titleOf( index ) }
											</Button>
										</li>
									)
								) }
							</ul>
						</>
					) }
					{ result.failed.size > 0 && (
						<>
							<h3>{ __( 'Failed', 'hooksmith' ) }</h3>
							<ul className="hksm-import-list">
								{ [ ...result.failed ].map(
									( [ index, message ] ) => (
										<li key={ index }>
											<strong>
												{ titleOf( index ) }
											</strong>
											{ ': ' }
											{ message }
										</li>
									)
								) }
							</ul>
						</>
					) }
					{ result.notSent.length > 0 && (
						<>
							<h3>{ __( 'Not sent', 'hooksmith' ) }</h3>
							<p>
								{ __(
									'The import stopped after an error, so these were not sent. Import the file again and tick only these.',
									'hooksmith'
								) }
							</p>
							<ul className="hksm-import-list">
								{ result.notSent.map( ( index ) => (
									<li key={ index }>{ titleOf( index ) }</li>
								) ) }
							</ul>
						</>
					) }
					<div className="hksm-actions">
						<Button variant="primary" onClick={ onClose }>
							{ __( 'Close', 'hooksmith' ) }
						</Button>
					</div>
				</>
			) }
		</Modal>
	);
}
