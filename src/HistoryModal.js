/**
 * A snippet's saved versions: list, read-only view, restore into the editor.
 */
import { __, sprintf } from '@wordpress/i18n';
import { useEffect, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { Button, Modal, Notice, Spinner } from '@wordpress/components';
import CodeEditor from './CodeEditor';
import {
	errorFromResponse,
	formatTime,
	placementSummary,
	sameContent,
} from './utils';

export default function HistoryModal( {
	snippetId,
	title,
	draft,
	onRestore,
	onClose,
} ) {
	const [ items, setItems ] = useState( null );
	const [ version, setVersion ] = useState( null );
	const [ error, setError ] = useState( '' );

	useEffect( () => {
		apiFetch( { path: `/hooksmith/v1/snippets/${ snippetId }/revisions` } )
			.then( setItems )
			.catch( ( err ) => setError( errorFromResponse( err ).message ) );
	}, [ snippetId ] );

	const open = ( revisionId ) => {
		setVersion( null );
		setError( '' );
		apiFetch( {
			path: `/hooksmith/v1/snippets/${ snippetId }/revisions/${ revisionId }`,
		} )
			.then( setVersion )
			.catch( ( err ) => setError( errorFromResponse( err ).message ) );
	};

	const label = ( item ) =>
		item.current
			? sprintf(
					/* translators: 1: date and time, 2: author name. */
					__( '%1$s · %2$s (current)', 'hooksmith' ),
					formatTime( item.created_at ),
					item.user.name
				)
			: sprintf(
					/* translators: 1: date and time, 2: author name. */
					__( '%1$s · %2$s', 'hooksmith' ),
					formatTime( item.created_at ),
					item.user.name
				);

	return (
		<Modal
			title={ sprintf(
				/* translators: %s: snippet title. */
				__( 'History: %s', 'hooksmith' ),
				title
			) }
			className="hksm-history"
			size="large"
			onRequestClose={ onClose }
		>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ items === null && ! error && <Spinner /> }
			{ items && items.length === 0 && (
				<p>
					{ __(
						'No earlier versions yet. A version is kept each time a change to the code, type or placements is saved.',
						'hooksmith'
					) }
				</p>
			) }
			{ items && items.length > 0 && (
				<div className="hksm-history-body">
					<ul className="hksm-history-list">
						{ items.map( ( item ) => (
							<li key={ item.id }>
								<Button
									variant={
										version && version.id === item.id
											? 'primary'
											: 'tertiary'
									}
									onClick={ () => open( item.id ) }
								>
									{ label( item ) }
								</Button>
							</li>
						) ) }
					</ul>
					<div className="hksm-history-view">
						{ version ? (
							<>
								<p>
									{ version.type.toUpperCase() }
									{ ' · ' }
									{ version.placements
										.map( ( p ) =>
											placementSummary( p, version.type )
										)
										.join( ', ' ) }
								</p>
								<CodeEditor
									value={ version.code }
									type={ version.type }
									errorLine={ 0 }
									readOnly
								/>
								<Button
									variant="primary"
									disabled={ sameContent( version, draft ) }
									onClick={ () => onRestore( version ) }
								>
									{ __(
										'Restore this version',
										'hooksmith'
									) }
								</Button>
							</>
						) : (
							<p>
								{ __(
									'Choose a version to see its code.',
									'hooksmith'
								) }
							</p>
						) }
					</div>
				</div>
			) }
		</Modal>
	);
}
