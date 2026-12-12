/**
 * Pure helpers for export and import: file checks, byte-sized batches, the import run and its report.
 */
import { __, sprintf } from '@wordpress/i18n';

export const FORMAT = 'hooksmith-snippets';

/**
 * Largest import file: 10 MB. Exports refuse anything larger, so every Hooksmith export fits.
 */
export const IMPORT_FILE_MAX = 10485760;

export const IMPORT_MAX_SNIPPETS = 200;

/**
 * Size each import request aims for: 1 MB, which also fits nginx's default body limit.
 */
export const BATCH_TARGET = 1048576;

/**
 * Bytes reserved for the request envelope: format, version, brackets and the commas between snippets.
 */
export const ENVELOPE_RESERVE = 1024;

const MB = 1048576;

/**
 * An error for a file over the size limit, or null.
 *
 * @param {number} size File size in bytes.
 * @return {string|null} Error.
 */
export function fileSizeError( size ) {
	return size > IMPORT_FILE_MAX
		? __(
				'This file is larger than 10 MB, the most Hooksmith imports.',
				'hooksmith'
			)
		: null;
}

/**
 * Parse and check an import file.
 *
 * @param {string} text File contents.
 * @return {{snippets: Object[]}|{error: string}} Snippets, or an error.
 */
export function parseImportFile( text ) {
	let doc;
	try {
		doc = JSON.parse( text );
	} catch {
		return { error: __( 'This file is not valid JSON.', 'hooksmith' ) };
	}
	if (
		! doc ||
		doc.format !== FORMAT ||
		! [ 1, 2 ].includes( doc.version ) ||
		! Array.isArray( doc.snippets )
	) {
		return {
			error: __( 'This is not a Hooksmith export file.', 'hooksmith' ),
		};
	}
	if ( doc.snippets.length > IMPORT_MAX_SNIPPETS ) {
		return {
			error: sprintf(
				/* translators: %d: maximum number of snippets. */
				__( 'A file can hold at most %d snippets.', 'hooksmith' ),
				IMPORT_MAX_SNIPPETS
			),
		};
	}
	return { snippets: doc.snippets };
}

/**
 * Size of a string in UTF-8 bytes.
 *
 * @param {string} str Text.
 * @return {number} Bytes.
 */
export function byteLength( str ) {
	return new TextEncoder().encode( str ).length;
}

/**
 * Serialize each snippet once and measure it. The import body is built from these very strings.
 *
 * @param {Object[]} snippets Snippets from the file.
 * @return {Array<{index: number, title: string, json: string, bytes: number}>} Items.
 */
export function serialize( snippets ) {
	return snippets.map( ( snippet, index ) => {
		const json = JSON.stringify( snippet );
		return {
			index,
			title: String( ( snippet && snippet.title ) || '' ),
			json,
			bytes: byteLength( json ),
		};
	} );
}

/**
 * Whether a snippet can't be sent at all: even alone, with its envelope, it is over the server's limit.
 *
 * @param {Object} item             Serialized item.
 * @param {number} importRequestMax Server's request limit in bytes.
 * @return {boolean} Too large.
 */
export function isTooLarge( item, importRequestMax ) {
	return item.bytes + ENVELOPE_RESERVE > importRequestMax;
}

/**
 * Group items into requests, in file order: each request's size (snippets plus the envelope reserve) stays
 * within the target and holds at most 200 snippets. A snippet over the target goes alone. Snippets too large
 * for the server are left out.
 *
 * @param {Object[]} items            Serialized items.
 * @param {number}   importRequestMax Server's request limit in bytes.
 * @return {Array<Object[]>} Batches.
 */
export function packBatches( items, importRequestMax ) {
	const target = Math.min( BATCH_TARGET, importRequestMax );
	const batches = [];
	let current = [];
	let size = ENVELOPE_RESERVE;
	for ( const item of items ) {
		if ( isTooLarge( item, importRequestMax ) ) {
			continue;
		}
		if (
			current.length &&
			( size + item.bytes > target ||
				current.length >= IMPORT_MAX_SNIPPETS )
		) {
			batches.push( current );
			current = [];
			size = ENVELOPE_RESERVE;
		}
		current.push( item );
		size += item.bytes;
	}
	if ( current.length ) {
		batches.push( current );
	}
	return batches;
}

/**
 * The request body for a batch, joined from the measured strings.
 *
 * @param {Object[]} batch Items.
 * @return {string} JSON body.
 */
export function buildBody( batch ) {
	return (
		'{"format":"' +
		FORMAT +
		'","version":2,"snippets":[' +
		batch.map( ( item ) => item.json ).join( ',' ) +
		']}'
	);
}

/**
 * A title as the server stores it: WordPress's sanitize_text_field(), for the cases a title meets. Lone
 * "<" become "&lt;", tags (and script/style blocks) go, whitespace runs become one space, percent-encoded
 * octets go. tests/fixtures/sanitized-titles.json holds the cases both test suites check.
 *
 * @param {string} title Title.
 * @return {string} Clean title.
 */
function cleanTitle( title ) {
	let text = String( title || '' );
	if ( text.includes( '<' ) ) {
		// wp_pre_kses_less_than(): a "<" with no ">" before the next "<" is text, so escape it as esc_html() does.
		text = text.replace( /<[^>]*?((?=<)|>|$)/g, ( part ) =>
			part.includes( '>' )
				? part
				: part
						.replace(
							/&(?!(?:[a-zA-Z][a-zA-Z0-9]*|#\d+|#x[0-9a-fA-F]+);)/g,
							'&amp;'
						)
						.replace( /</g, '&lt;' )
						.replace( /"/g, '&quot;' )
						.replace( /'/g, '&#039;' )
		);
		// wp_strip_all_tags().
		text = text
			.replace( /<(script|style)[^>]*?>[\s\S]*?<\/\1>/gi, '' )
			.replace( /<[^>]*>/g, '' )
			.trim();
	}
	text = text.replace( /[\r\n\t ]+/g, ' ' ).trim();
	const octet = /%[a-f0-9]{2}/i;
	if ( octet.test( text ) ) {
		let match;
		while ( ( match = text.match( octet ) ) ) {
			text = text.split( match[ 0 ] ).join( '' );
		}
		text = text.replace( / +/g, ' ' ).trim();
	}
	return text;
}

/**
 * Title comparison key: the title as the server stores it, lower case.
 *
 * @param {string} title Title.
 * @return {string} Key.
 */
export function titleKey( title ) {
	return cleanTitle( title ).toLowerCase();
}

/**
 * The first snippet for each title key.
 *
 * @param {Object[]} snippets Snippets on this site.
 * @return {Map<string, Object>} Index.
 */
export function titleIndex( snippets ) {
	const index = new Map();
	for ( const s of snippets ) {
		if ( ! index.has( titleKey( s.title ) ) ) {
			index.set( titleKey( s.title ), s );
		}
	}
	return index;
}

/**
 * Text for a snippet the server refused with HTTP 413 even on its own.
 *
 * @param {number} bytes Request size.
 * @return {string} Text.
 */
function refusedText( bytes ) {
	return sprintf(
		/* translators: %s: request size in MB. */
		__(
			"The server refused a request of %s MB (HTTP 413). Raise the web server's upload limit, for example nginx client_max_body_size.",
			'hooksmith'
		),
		( bytes / MB ).toFixed( 1 )
	);
}

/**
 * Text for a snippet too large for this server's request limit.
 *
 * @param {number} importRequestMax Server's request limit in bytes.
 * @return {string} Text.
 */
export function tooLargeText( importRequestMax ) {
	return sprintf(
		/* translators: %s: limit in MB. */
		__(
			"Too large for this server's request limit (%s MB, set by post_max_size).",
			'hooksmith'
		),
		( importRequestMax / MB ).toFixed( 1 )
	);
}

/**
 * Settle a batch whose request failed: the server may have saved part of it. A new snippet (id above
 * maxIdBefore, not confirmed by an earlier batch) with the same title counts as imported, matched one to one.
 *
 * @param {Object[]}    batch        Items of the failed batch.
 * @param {number}      maxIdBefore  Highest snippet id before the import started.
 * @param {Set<number>} confirmedIds Ids earlier batches confirmed.
 * @param {Object[]}    listAfter    Snippet list reloaded after the failure.
 * @param {string}      error        The request's error.
 * @return {{imported: Map<number, number>, failed: Map<number, string>}} Outcome by file index.
 */
export function reconcile(
	batch,
	maxIdBefore,
	confirmedIds,
	listAfter,
	error
) {
	const free = listAfter.filter(
		( s ) => s.id > maxIdBefore && ! confirmedIds.has( s.id )
	);
	const imported = new Map();
	const failed = new Map();
	for ( const item of batch ) {
		const at = free.findIndex(
			( s ) => titleKey( s.title ) === titleKey( item.title )
		);
		if ( at === -1 ) {
			failed.set(
				item.index,
				sprintf(
					/* translators: %s: error message. */
					__(
						'The request failed before this snippet was confirmed: %s',
						'hooksmith'
					),
					error
				)
			);
		} else {
			imported.set( item.index, free[ at ].id );
			free.splice( at, 1 );
		}
	}
	return { imported, failed };
}

/**
 * Send the items in byte-sized batches, one request at a time. Every item ends up in exactly one of
 * imported, failed or notSent.
 *
 * @param {Object}                                                    args
 * @param {Object[]}                                                  args.items            Serialized items to import (the ticked ones).
 * @param {number}                                                    args.importRequestMax Server's request limit in bytes.
 * @param {(body: string) => Promise<{status: number, data: Object}>} args.send             Sends one body; rejects only on a network error.
 * @param {() => Promise<Object[]>}                                   args.reload           Loads the snippet list.
 * @param {number}                                                    args.maxIdBefore      Highest snippet id before the import.
 * @param {(n: number, of: number) => void}                           [args.onProgress]     Request number and requests so far.
 * @return {Promise<{imported: Map<number, number>, failed: Map<number, string>, notSent: number[], historyFailed: number}>} Result.
 */
export async function runImport( {
	items,
	importRequestMax,
	send,
	reload,
	maxIdBefore,
	onProgress,
} ) {
	const imported = new Map();
	const failed = new Map();
	const confirmed = new Set();
	let historyFailed = 0;
	for ( const item of items ) {
		if ( isTooLarge( item, importRequestMax ) ) {
			failed.set( item.index, tooLargeText( importRequestMax ) );
		}
	}
	const queue = packBatches( items, importRequestMax );
	let sent = 0;

	const settle = async ( batch, error ) => {
		let list = [];
		try {
			list = await reload();
		} catch {
			// Nothing to match against: every snippet of the batch counts as failed.
		}
		const r = reconcile( batch, maxIdBefore, confirmed, list, error );
		r.imported.forEach( ( id, index ) => imported.set( index, id ) );
		r.failed.forEach( ( message, index ) => failed.set( index, message ) );
	};

	while ( queue.length ) {
		const batch = queue.shift();
		const body = buildBody( batch );
		const bytes = byteLength( body );
		if ( bytes > importRequestMax ) {
			// Packing makes this impossible; never send a body over the limit all the same.
			batch.forEach( ( item ) =>
				failed.set( item.index, tooLargeText( importRequestMax ) )
			);
			continue;
		}
		sent++;
		if ( onProgress ) {
			onProgress( sent, sent + queue.length );
		}

		let res;
		try {
			res = await send( body );
		} catch ( e ) {
			await settle( batch, ( e && e.message ) || String( e ) );
			break;
		}

		if ( res.status === 413 ) {
			if ( batch.length > 1 ) {
				const half = Math.ceil( batch.length / 2 );
				queue.unshift( batch.slice( 0, half ), batch.slice( half ) );
			} else {
				failed.set( batch[ 0 ].index, refusedText( bytes ) );
			}
			continue;
		}
		if ( res.status < 200 || res.status >= 300 ) {
			await settle(
				batch,
				( res.data && res.data.message ) || `HTTP ${ res.status }`
			);
			break;
		}

		if ( ! res.data ) {
			await settle(
				batch,
				sprintf(
					/* translators: %d: HTTP status code. */
					__(
						'The server answered HTTP %d without a readable result.',
						'hooksmith'
					),
					res.status
				)
			);
			break;
		}
		const data = res.data;
		( data.created || [] ).forEach( ( c ) => {
			if ( batch[ c.index ] ) {
				imported.set( batch[ c.index ].index, c.id );
				confirmed.add( c.id );
				if ( c.history_failed ) {
					historyFailed++;
				}
			}
		} );
		( data.failed || [] ).forEach( ( f ) => {
			if ( batch[ f.index ] ) {
				failed.set(
					batch[ f.index ].index,
					f.line
						? sprintf(
								/* translators: 1: line number, 2: error message. */
								__( 'Line %1$d: %2$s', 'hooksmith' ),
								f.line,
								f.message
							)
						: f.message
				);
			}
		} );
		batch.forEach( ( item ) => {
			if ( ! imported.has( item.index ) && ! failed.has( item.index ) ) {
				failed.set(
					item.index,
					__(
						'The server gave no answer for this snippet.',
						'hooksmith'
					)
				);
			}
		} );
	}

	const notSent = queue.flat().map( ( item ) => item.index );
	return { imported, failed, notSent, historyFailed };
}

/**
 * "Imported 12 · Failed 2 · Not sent 5".
 *
 * @param {Object} result runImport() result.
 * @return {string} Summary.
 */
export function importSummary( result ) {
	return sprintf(
		/* translators: 1: snippets imported, 2: snippets failed, 3: snippets not sent. */
		__( 'Imported %1$d · Failed %2$d · Not sent %3$d', 'hooksmith' ),
		result.imported.size,
		result.failed.size,
		result.notSent.length
	);
}

/**
 * Download name for an export: hooksmith-{host}-{YYYY-MM-DD}.json, in local time.
 *
 * @param {string} host Site host.
 * @param {Date}   date Date.
 * @return {string} File name.
 */
export function exportFilename( host, date ) {
	const pad = ( n ) => String( n ).padStart( 2, '0' );
	return `hooksmith-${ host }-${ date.getFullYear() }-${ pad(
		date.getMonth() + 1
	) }-${ pad( date.getDate() ) }.json`;
}
