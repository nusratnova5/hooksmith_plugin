/**
 * Pure helpers for the snippet list: tags, filters, sort and folder groups.
 */
import { __ } from '@wordpress/i18n';

/**
 * Tag filter value for snippets without tags.
 */
export const UNTAGGED = '__untagged__';

const key = ( text ) => String( text ).toLowerCase();

/**
 * Trim tags, drop empty ones and drop duplicates ignoring case (first spelling wins), as the server does.
 *
 * @param {string[]} tags Tags.
 * @return {string[]} Clean tags.
 */
export function normalizeTags( tags ) {
	const seen = new Set();
	const out = [];
	for ( const raw of tags || [] ) {
		const tag = String( raw ).trim();
		if ( tag && ! seen.has( key( tag ) ) ) {
			seen.add( key( tag ) );
			out.push( tag );
		}
	}
	return out;
}

/**
 * Every tag in use, unique ignoring case, sorted ignoring case.
 *
 * @param {Object[]} snippets Snippets.
 * @return {string[]} Tags.
 */
export function allTags( snippets ) {
	return normalizeTags( snippets.flatMap( ( s ) => s.tags || [] ) ).sort(
		( a, b ) => a.localeCompare( b, undefined, { sensitivity: 'base' } )
	);
}

/**
 * Snippets that pass the filters and, when a search is active, match it.
 *
 * @param {Object}           snippets Snippets.
 * @param {Object}           filters  { type, status, folder, tag }; 'all' means no filter.
 * @param {Set<number>|null} matchIds Ids the search returned, or null for no search.
 * @return {Object[]} Snippets shown.
 */
export function filterSnippets( snippets, filters, matchIds ) {
	const { type, status, folder, tag } = filters;
	return snippets.filter( ( s ) => {
		if ( matchIds && ! matchIds.has( s.id ) ) {
			return false;
		}
		if ( type !== 'all' && s.type !== type ) {
			return false;
		}
		if (
			( status === 'on' && ! s.enabled ) ||
			( status === 'off' && s.enabled ) ||
			( status === 'error' && s.error === null )
		) {
			return false;
		}
		if ( folder !== 'all' && ( s.folder_id || 0 ) !== Number( folder ) ) {
			return false;
		}
		const tags = s.tags || [];
		if ( tag === UNTAGGED ) {
			return tags.length === 0;
		}
		return tag === 'all' || tags.some( ( t ) => key( t ) === key( tag ) );
	} );
}

/**
 * A sorted copy: by name ignoring case (ties: lowest id first) or by last modified, newest first (ties:
 * highest id first, so the newest imports come first).
 *
 * @param {Object[]} list Snippets.
 * @param {string}   sort 'name' or 'modified'.
 * @return {Object[]} Sorted snippets.
 */
export function sortSnippets( list, sort ) {
	const byName = ( a, b ) =>
		( a.title || '' ).localeCompare( b.title || '', undefined, {
			sensitivity: 'base',
		} ) || a.id - b.id;
	const byModified = ( a, b ) => {
		if ( a.updated_at !== b.updated_at ) {
			return a.updated_at < b.updated_at ? 1 : -1;
		}
		return b.id - a.id;
	};
	return [ ...list ].sort( sort === 'modified' ? byModified : byName );
}

/**
 * Group snippets by folder, in the folders' order, with "No folder" (id 0) last. A snippet whose folder is
 * gone goes to "No folder".
 *
 * @param {Object[]} list      Snippets, already sorted.
 * @param {Object[]} folders   Folders { id, name }.
 * @param {boolean}  hideEmpty Leave out groups with no snippets.
 * @return {Array<{id: number, name: string, snippets: Object[]}>} Groups.
 */
export function groupByFolder( list, folders, hideEmpty ) {
	const groups = [
		...folders.map( ( f ) => ( { id: f.id, name: f.name, snippets: [] } ) ),
		{ id: 0, name: __( 'No folder', 'hooksmith' ), snippets: [] },
	];
	const byId = new Map( groups.map( ( g ) => [ g.id, g ] ) );
	for ( const s of list ) {
		( byId.get( s.folder_id || 0 ) || byId.get( 0 ) ).snippets.push( s );
	}
	return hideEmpty ? groups.filter( ( g ) => g.snippets.length ) : groups;
}

/**
 * The folder id if that folder still exists, else 0 ("No folder").
 *
 * @param {number}   id      Folder id.
 * @param {Object[]} folders Folders { id, name }.
 * @return {number} Folder id.
 */
export function folderOrNone( id, folders ) {
	return folders.some( ( f ) => f.id === id ) ? id : 0;
}

/**
 * The folder id an editor save sends. An unchanged folder is left out (undefined, which JSON drops): the
 * server keeps it, or turns it into "No folder" if it is gone. So a save never depends on the folder list,
 * which may not have loaded. A changed folder is sent, as 0 if the chosen folder is gone.
 *
 * @param {number}      draftId Folder id in the editor.
 * @param {number|null} savedId Folder id as saved, or null for a snippet not saved yet.
 * @param {Object[]}    folders Folders { id, name }.
 * @return {number|undefined} Folder id to send, or undefined to leave it out.
 */
export function folderToSend( draftId, savedId, folders ) {
	return draftId === savedId ? undefined : folderOrNone( draftId, folders );
}

/**
 * The filters, with a folder or tag filter set back to 'all' once its folder or tag is gone (deleted, or
 * removed from the last snippet). Otherwise the list stays empty while the dropdown shows "All". Returns
 * the same object when nothing changes.
 *
 * @param {Object}   filters { type, status, folder, tag }.
 * @param {Object[]} folders Folders { id, name }.
 * @param {string[]} tags    Tags in use.
 * @return {Object} Filters.
 */
export function pruneFilters( filters, folders, tags ) {
	const { folder, tag } = filters;
	const folderGone =
		folder !== 'all' &&
		folder !== '0' &&
		! folders.some( ( f ) => String( f.id ) === folder );
	const tagGone =
		tag !== 'all' &&
		tag !== UNTAGGED &&
		! tags.some( ( t ) => key( t ) === key( tag ) );
	if ( ! folderGone && ! tagGone ) {
		return filters;
	}
	return {
		...filters,
		folder: folderGone ? 'all' : folder,
		tag: tagGone ? 'all' : tag,
	};
}
