/**
 * Sidebar list of snippets.
 */
import { __ } from '@wordpress/i18n';
import { ToggleControl, Tooltip } from '@wordpress/components';

export default function SnippetList( {
	snippets,
	selectedId,
	onSelect,
	onToggle,
} ) {
	if ( ! snippets.length ) {
		return (
			<p className="hksm-empty">
				{ __( 'No snippets yet.', 'hooksmith' ) }
			</p>
		);
	}
	return (
		<ul className="hksm-list">
			{ snippets.map( ( s ) => (
				<li
					key={ s.id }
					className={ s.id === selectedId ? 'is-selected' : '' }
				>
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
					</button>
					{ s.error && (
						<Tooltip text={ s.error.message }>
							<span
								className="hksm-warn"
								aria-label={ s.error.message }
							>
								⚠
							</span>
						</Tooltip>
					) }
					<span className={ `hksm-badge hksm-badge-${ s.type }` }>
						{ s.type.toUpperCase() }
					</span>
				</li>
			) ) }
		</ul>
	);
}
