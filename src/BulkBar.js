/**
 * Actions for the selected snippets.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { useState } from '@wordpress/element';
import { Button, SelectControl, TextControl } from '@wordpress/components';
import { BULK_MAX } from './bulk';

export default function BulkBar( {
	count,
	folders,
	busy,
	onAction,
	onExport,
	onClear,
} ) {
	const [ tag, setTag ] = useState( '' );
	const tooMany = count > BULK_MAX;
	const off = busy || tooMany;

	return (
		<div className="hksm-bulkbar">
			<div className="hksm-bulkbar-head">
				<strong>
					{ sprintf(
						/* translators: %d: number of selected snippets. */
						_n( '%d selected', '%d selected', count, 'hooksmith' ),
						count
					) }
				</strong>
				<Button size="small" variant="link" onClick={ onClear }>
					{ __( 'Clear', 'hooksmith' ) }
				</Button>
			</div>
			{ tooMany && (
				<p className="hksm-bulkbar-limit">
					{ sprintf(
						/* translators: %d: maximum number of snippets. */
						__( 'Select at most %d snippets.', 'hooksmith' ),
						BULK_MAX
					) }
				</p>
			) }
			<div className="hksm-bulkbar-row">
				<Button
					size="compact"
					variant="secondary"
					disabled={ off }
					onClick={ () => onAction( 'enable' ) }
				>
					{ __( 'Enable', 'hooksmith' ) }
				</Button>
				<Button
					size="compact"
					variant="secondary"
					disabled={ off }
					onClick={ () => onAction( 'disable' ) }
				>
					{ __( 'Disable', 'hooksmith' ) }
				</Button>
				<Button
					size="compact"
					variant="secondary"
					disabled={ off }
					onClick={ onExport }
				>
					{ __( 'Export', 'hooksmith' ) }
				</Button>
				<Button
					size="compact"
					variant="secondary"
					isDestructive
					disabled={ off }
					onClick={ () => onAction( 'delete' ) }
				>
					{ __( 'Delete', 'hooksmith' ) }
				</Button>
			</div>
			<SelectControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				label={ __( 'Move to folder', 'hooksmith' ) }
				value=""
				disabled={ off }
				options={ [
					{ label: __( 'Choose a folder…', 'hooksmith' ), value: '' },
					...folders.map( ( f ) => ( {
						label: f.name,
						value: String( f.id ),
					} ) ),
					{ label: __( 'No folder', 'hooksmith' ), value: '0' },
				] }
				onChange={ ( value ) =>
					value !== '' &&
					onAction( 'move', { folder_id: Number( value ) } )
				}
			/>
			<div className="hksm-bulkbar-row hksm-bulkbar-tag">
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Tag', 'hooksmith' ) }
					value={ tag }
					disabled={ off }
					onChange={ setTag }
				/>
				<Button
					size="compact"
					variant="secondary"
					disabled={ off || ! tag.trim() }
					onClick={ () => onAction( 'add_tag', { tag } ) }
				>
					{ __( 'Add', 'hooksmith' ) }
				</Button>
				<Button
					size="compact"
					variant="secondary"
					disabled={ off || ! tag.trim() }
					onClick={ () => onAction( 'remove_tag', { tag } ) }
				>
					{ __( 'Remove', 'hooksmith' ) }
				</Button>
			</div>
		</div>
	);
}
