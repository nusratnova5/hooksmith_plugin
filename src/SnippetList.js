/**
 * Sidebar list of snippets, grouped by folder.
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	CheckboxControl,
	ToggleControl,
	Tooltip,
} from '@wordpress/components';
import { hasConditions, reviewNotes } from './utils';

function Row( { s, selected, checked, onSelect, onToggle, onCheck } ) {
	return (
		<li className={ selected ? 'is-selected' : '' }>
			<CheckboxControl
				__nextHasNoMarginBottom
				label={
					<span className="screen-reader-text">
						{ __( 'Select', 'hooksmith' ) }
					</span>
				}
				checked={ checked }
				onChange={ ( value ) => onCheck( s.id, value ) }
			/>
			<ToggleControl
				__nextHasNoMarginBottom
				label={
					<span className="screen-reader-text">
						{ __( 'Enabled', 'hooksmith' ) }
					</span>
				}
				checked={ s.enabled }
				onChange={ ( enabled ) => onToggle( s.id, enabled ) }
			/>
			<button
				type="button"
				className="hksm-list-title"
				onClick={ () => onSelect( s.id ) }
			>
				{ s.title || __( '(untitled)', 'hooksmith' ) }
				{ s.tags && s.tags.length > 0 && (
					<span className="hksm-list-tags">
						{ s.tags.join( ', ' ) }
					</span>
				) }
			</button>
			{ s.review && s.review.length > 0 && (
				<Tooltip text={ reviewNotes( s.review, s ).join( '\n' ) }>
					<span
						className="hksm-review"
						aria-label={ reviewNotes( s.review, s ).join( ' ' ) }
					>
						{ __( 'Review', 'hooksmith' ) }
					</span>
				</Tooltip>
			) }
			{ s.error && (
				<Tooltip text={ s.error.message }>
					<span className="hksm-warn" aria-label={ s.error.message }>
						⚠
					</span>
				</Tooltip>
			) }
			{ hasConditions( s.conditions ) && (
				<span className="hksm-cond-tag">
					{ __( 'Conditions', 'hooksmith' ) }
				</span>
			) }
			<span className={ `hksm-badge hksm-badge-${ s.type }` }>
				{ s.type.toUpperCase() }
			</span>
		</li>
	);
}

export default function SnippetList( {
	groups,
	emptyText,
	collapsed,
	onToggleGroup,
	selectedId,
	onSelect,
	onToggle,
	selection,
	onCheck,
	onRenameFolder,
	onDeleteFolder,
	onNewFolder,
} ) {
	return (
		<div className="hksm-groups">
			{ emptyText && <p className="hksm-empty">{ emptyText }</p> }
			{ groups.map( ( g ) => {
				const open = ! collapsed.has( g.id );
				return (
					<section key={ g.id } className="hksm-group">
						<div className="hksm-group-head">
							<button
								type="button"
								className="hksm-group-toggle"
								aria-expanded={ open }
								onClick={ () => onToggleGroup( g.id ) }
							>
								<span aria-hidden="true">
									{ open ? '▾' : '▸' }
								</span>{ ' ' }
								{ g.name }{ ' ' }
								<span className="hksm-count">
									{ g.snippets.length }
								</span>
							</button>
							{ g.id > 0 && (
								<>
									<Button
										size="small"
										label={ sprintf(
											/* translators: %s: folder name. */
											__(
												'Rename folder %s',
												'hooksmith'
											),
											g.name
										) }
										onClick={ () => onRenameFolder( g ) }
									>
										✎
									</Button>
									<Button
										size="small"
										isDestructive
										label={ sprintf(
											/* translators: %s: folder name. */
											__(
												'Delete folder %s',
												'hooksmith'
											),
											g.name
										) }
										onClick={ () => onDeleteFolder( g ) }
									>
										🗑
									</Button>
								</>
							) }
						</div>
						{ open && g.snippets.length > 0 && (
							<ul className="hksm-list">
								{ g.snippets.map( ( s ) => (
									<Row
										key={ s.id }
										s={ s }
										selected={ s.id === selectedId }
										checked={ selection.has( s.id ) }
										onSelect={ onSelect }
										onToggle={ onToggle }
										onCheck={ onCheck }
									/>
								) ) }
							</ul>
						) }
					</section>
				);
			} ) }
			<Button variant="link" onClick={ onNewFolder }>
				{ __( '+ New folder', 'hooksmith' ) }
			</Button>
		</div>
	);
}
