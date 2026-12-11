/**
 * Pure helpers for bulk actions and export: confirmation and result texts.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Most snippets one bulk action or export can take.
 */
export const BULK_MAX = 500;

/**
 * Confirmation text for deleting snippets.
 *
 * @param {Object[]} rows Selected snippets.
 * @return {string} Text.
 */
export function deleteConfirmText( rows ) {
	const parts = [
		sprintf(
			/* translators: %d: number of snippets. */
			_n(
				"Delete %d snippet? This can't be undone.",
				"Delete %d snippets? This can't be undone.",
				rows.length,
				'hooksmith'
			),
			rows.length
		),
	];
	const titles = rows
		.slice( 0, 5 )
		.map( ( r ) => r.title || __( '(untitled)', 'hooksmith' ) );
	if ( rows.length > 5 ) {
		titles.push(
			/* translators: %d: number of further snippets. */
			sprintf( __( '+ %d more', 'hooksmith' ), rows.length - 5 )
		);
	}
	parts.push( titles.join( '\n' ) );
	const on = rows.filter( ( r ) => r.enabled ).length;
	if ( on ) {
		parts.push(
			sprintf(
				/* translators: %d: number of enabled snippets. */
				_n(
					'%d of them is switched on and will stop running.',
					'%d of them are switched on and will stop running.',
					on,
					'hooksmith'
				),
				on
			)
		);
	}
	return parts.join( '\n\n' );
}

/**
 * Confirmation text for enabling snippets.
 *
 * @param {number} count Number of snippets.
 * @return {string} Text.
 */
export function enableConfirmText( count ) {
	return sprintf(
		/* translators: %d: number of snippets. */
		_n( 'Enable %d snippet?', 'Enable %d snippets?', count, 'hooksmith' ),
		count
	);
}

/**
 * "Deleted 4 of 5 snippets." and the like.
 *
 * @param {string} action Bulk action.
 * @param {number} done   Snippets done.
 * @param {number} sent   Snippets sent.
 * @return {string} Text.
 */
function resultText( action, done, sent ) {
	switch ( action ) {
		case 'enable':
			return sprintf(
				/* translators: 1: snippets done, 2: snippets sent. */
				_n(
					'Enabled %1$d of %2$d snippet.',
					'Enabled %1$d of %2$d snippets.',
					sent,
					'hooksmith'
				),
				done,
				sent
			);
		case 'disable':
			return sprintf(
				/* translators: 1: snippets done, 2: snippets sent. */
				_n(
					'Disabled %1$d of %2$d snippet.',
					'Disabled %1$d of %2$d snippets.',
					sent,
					'hooksmith'
				),
				done,
				sent
			);
		case 'move':
			return sprintf(
				/* translators: 1: snippets done, 2: snippets sent. */
				_n(
					'Moved %1$d of %2$d snippet.',
					'Moved %1$d of %2$d snippets.',
					sent,
					'hooksmith'
				),
				done,
				sent
			);
		case 'add_tag':
			return sprintf(
				/* translators: 1: snippets done, 2: snippets sent. */
				_n(
					'Tagged %1$d of %2$d snippet.',
					'Tagged %1$d of %2$d snippets.',
					sent,
					'hooksmith'
				),
				done,
				sent
			);
		case 'remove_tag':
			return sprintf(
				/* translators: 1: snippets done, 2: snippets sent. */
				_n(
					'Untagged %1$d of %2$d snippet.',
					'Untagged %1$d of %2$d snippets.',
					sent,
					'hooksmith'
				),
				done,
				sent
			);
		case 'delete':
			return sprintf(
				/* translators: 1: snippets done, 2: snippets sent. */
				_n(
					'Deleted %1$d of %2$d snippet.',
					'Deleted %1$d of %2$d snippets.',
					sent,
					'hooksmith'
				),
				done,
				sent
			);
	}
	return '';
}

/**
 * The notice after a bulk action, and which snippets stay selected (the failed ones).
 *
 * @param {string}              action    Bulk action.
 * @param {number[]}            sentIds   Ids sent.
 * @param {Object}              response  { done: number[], failed: [{ id, code, message }] }.
 * @param {Map<number, string>} titleById Snippet titles.
 * @return {{text: string, failures: string[], keepSelected: number[]}} Result.
 */
export function bulkResult( action, sentIds, response, titleById ) {
	return {
		text: resultText( action, response.done.length, sentIds.length ),
		failures: response.failed.map( ( f ) =>
			sprintf(
				/* translators: 1: snippet title, 2: reason. */
				__( "'%1$s': %2$s", 'hooksmith' ),
				titleById.get( f.id ) || `#${ f.id }`,
				f.message
			)
		),
		keepSelected: response.failed.map( ( f ) => f.id ),
	};
}

/**
 * Notices after an export.
 *
 * @param {number}      asked        Snippets selected.
 * @param {number}      got          Snippets in the file.
 * @param {string|null} unsavedTitle Title of the open snippet if it is selected and has unsaved changes.
 * @return {string[]} Notices.
 */
export function exportNotices( asked, got, unsavedTitle ) {
	const out = [
		got === asked
			? sprintf(
					/* translators: %d: number of snippets. */
					_n(
						'Exported %d snippet.',
						'Exported %d snippets.',
						got,
						'hooksmith'
					),
					got
				)
			: sprintf(
					/* translators: 1: snippets exported, 2: snippets selected, 3: snippets that no longer exist. */
					_n(
						'Exported %1$d of %2$d. %3$d no longer exists.',
						'Exported %1$d of %2$d. %3$d no longer exist.',
						asked - got,
						'hooksmith'
					),
					got,
					asked,
					asked - got
				),
	];
	if ( unsavedTitle !== null ) {
		out.push(
			sprintf(
				/* translators: %s: snippet title. */
				__(
					"Unsaved changes in '%s' are not in the file.",
					'hooksmith'
				),
				unsavedTitle
			)
		);
	}
	return out;
}
