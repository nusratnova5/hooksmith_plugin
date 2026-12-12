import { describe, it, expect } from 'vitest';
import {
	FORMAT,
	IMPORT_FILE_MAX,
	BATCH_TARGET,
	ENVELOPE_RESERVE,
	fileSizeError,
	parseImportFile,
	byteLength,
	serialize,
	isTooLarge,
	packBatches,
	buildBody,
	titleKey,
	titleIndex,
	runImport,
	reconcile,
	importSummary,
	exportFilename,
} from './transfer';
import sanitizedTitles from '../tests/fixtures/sanitized-titles.json';

const item = ( index, bytes, title = `T${ index }` ) => ( {
	index,
	title,
	json: 'x'.repeat( bytes ),
	bytes,
} );
const file = ( snippets, o = {} ) =>
	JSON.stringify( { format: FORMAT, version: 1, snippets, ...o } );
const indexes = ( batches ) =>
	batches.map( ( b ) => b.map( ( i ) => i.index ) );

describe( 'file checks', () => {
	it( 'accepts export versions 1 and 2', () => {
		expect(
			parseImportFile( file( [], { version: 1 } ) ).error
		).toBeFalsy();
		expect(
			parseImportFile( file( [], { version: 2 } ) ).error
		).toBeFalsy();
	} );
	it( 'accepts 10 MB exactly and rejects one byte more', () => {
		expect( IMPORT_FILE_MAX ).toBe( 10485760 );
		expect( fileSizeError( 10485760 ) ).toBeNull();
		expect( fileSizeError( 10485761 ) ).toMatch( /10 MB/ );
	} );
	it( 'rejects bad JSON, format, version and too many snippets', () => {
		expect( parseImportFile( 'nope' ).error ).toBeTruthy();
		expect(
			parseImportFile( file( [], { format: 'other' } ) ).error
		).toBeTruthy();
		expect(
			parseImportFile( file( [], { version: 3 } ) ).error
		).toBeTruthy();
		expect(
			parseImportFile( file( Array( 201 ).fill( {} ) ) ).error
		).toMatch( /200/ );
		expect(
			parseImportFile( JSON.stringify( { format: FORMAT, version: 1 } ) )
				.error
		).toBeTruthy();
	} );
	it( 'returns the snippets of a good file', () => {
		expect( parseImportFile( file( [ { type: 'css' } ] ) ) ).toEqual( {
			snippets: [ { type: 'css' } ],
		} );
	} );
} );

describe( 'sizes', () => {
	it( 'counts UTF-8 bytes', () => {
		expect( byteLength( 'é😀' ) ).toBe( 6 );
	} );
	it( 'serializes once and measures the JSON', () => {
		const [ a ] = serialize( [ { title: 'Café', code: 'é' } ] );
		expect( a.index ).toBe( 0 );
		expect( a.title ).toBe( 'Café' );
		expect( a.json ).toBe( '{"title":"Café","code":"é"}' );
		expect( a.bytes ).toBe( byteLength( a.json ) );
	} );
	it( 'counts the envelope reserve in the too-large check', () => {
		expect( ENVELOPE_RESERVE ).toBe( 1024 );
		expect( isTooLarge( item( 0, 5000 - 1024 ), 5000 ) ).toBe( false );
		expect( isTooLarge( item( 0, 5000 - 1023 ), 5000 ) ).toBe( true );
	} );
} );

describe( 'packBatches', () => {
	it( 'puts many small items in one batch, in order', () => {
		const items = [ 0, 1, 2 ].map( ( i ) => item( i, 100 ) );
		expect( indexes( packBatches( items, 8388608 ) ) ).toEqual( [
			[ 0, 1, 2 ],
		] );
	} );
	it( 'caps a batch at 200 snippets', () => {
		const items = Array.from( { length: 450 }, ( _, i ) => item( i, 10 ) );
		expect(
			packBatches( items, 8388608 ).map( ( b ) => b.length )
		).toEqual( [ 200, 200, 50 ] );
	} );
	it( 'starts a new batch at the 1 MB target', () => {
		expect( BATCH_TARGET ).toBe( 1048576 );
		const half = ( BATCH_TARGET - ENVELOPE_RESERVE ) / 2;
		const items = [ item( 0, half ), item( 1, half ), item( 2, 1 ) ];
		expect( indexes( packBatches( items, 8388608 ) ) ).toEqual( [
			[ 0, 1 ],
			[ 2 ],
		] );
	} );
	it( 'sends an item over the target alone, keeping order', () => {
		const big = BATCH_TARGET - ENVELOPE_RESERVE + 1;
		const items = [ item( 0, 10 ), item( 1, big ), item( 2, 10 ) ];
		expect( indexes( packBatches( items, 8388608 ) ) ).toEqual( [
			[ 0 ],
			[ 1 ],
			[ 2 ],
		] );
	} );
	it( 'uses the server limit when it is below the target', () => {
		// 1024 + 400 + 400 = 1824 is over the 1700 limit, though far under the 1 MB target.
		const items = [ item( 0, 400 ), item( 1, 400 ) ];
		expect( indexes( packBatches( items, 1700 ) ) ).toEqual( [
			[ 0 ],
			[ 1 ],
		] );
	} );
	it( 'allows an exact fit and excludes an item that only fits without the envelope', () => {
		const max = 2000000;
		expect(
			indexes( packBatches( [ item( 0, max - 1024 ) ], max ) )
		).toEqual( [ [ 0 ] ] );
		expect( packBatches( [ item( 0, max - 1023 ) ], max ) ).toEqual( [] );
	} );
	it( 'never builds a body over the server limit', () => {
		let seed = 7;
		const rand = () =>
			( seed = ( seed * 48271 ) % 2147483647 ) / 2147483647;
		const max = 1500000;
		const items = Array.from( { length: 300 }, ( _, i ) =>
			item( i, Math.floor( rand() * 600000 ) + 1 )
		).filter( ( i ) => ! isTooLarge( i, max ) );
		for ( const batch of packBatches( items, max ) ) {
			expect( byteLength( buildBody( batch ) ) ).toBeLessThanOrEqual(
				max
			);
		}
	} );
	it( 'builds the body from the measured strings', () => {
		const body = buildBody( serialize( [ { a: 1 }, { b: 'é' } ] ) );
		expect( body ).toBe(
			'{"format":"hooksmith-snippets","version":2,"snippets":[{"a":1},{"b":"é"}]}'
		);
		expect( JSON.parse( body ).snippets ).toHaveLength( 2 );
	} );
} );

describe( 'titles', () => {
	it( 'match ignoring case and surrounding spaces', () => {
		expect( titleKey( ' Foo ' ) ).toBe( titleKey( 'foo' ) );
		const index = titleIndex( [
			{ id: 4, title: 'Foo' },
			{ id: 9, title: 'foo' },
		] );
		expect( index.get( titleKey( ' FOO' ) ).id ).toBe( 4 );
	} );
} );

describe( 'titleKey and the server', () => {
	it.each( sanitizedTitles )(
		'cleans %j the way the server stores it',
		( input, stored ) => {
			expect( titleKey( input ) ).toBe( stored.toLowerCase() );
			expect( titleKey( stored ) ).toBe( stored.toLowerCase() );
		}
	);
} );

describe( 'reconcile', () => {
	it( 'matches new snippets one to one by title', () => {
		const batch = [
			item( 3, 1, 'Same' ),
			item( 4, 1, 'Same' ),
			item( 5, 1, 'Gone' ),
		];
		const list = [
			{ id: 5, title: 'Same' },
			{ id: 11, title: 'same' },
			{ id: 12, title: 'Other' },
		];
		const r = reconcile( batch, 10, new Set( [ 12 ] ), list, 'HTTP 500' );
		expect( [ ...r.imported ] ).toEqual( [ [ 3, 11 ] ] );
		expect( [ ...r.failed.keys() ] ).toEqual( [ 4, 5 ] );
		expect( r.failed.get( 5 ) ).toBe(
			'The request failed before this snippet was confirmed: HTTP 500'
		);
	} );
	it( 'matches a title the server cleaned', () => {
		const batch = [ item( 0, 1, 'Add <meta>  tag' ) ];
		const list = [ { id: 11, title: 'Add tag' } ];
		const r = reconcile( batch, 10, new Set(), list, 'HTTP 500' );
		expect( [ ...r.imported ] ).toEqual( [ [ 0, 11 ] ] );
		expect( r.failed.size ).toBe( 0 );
	} );
} );

describe( 'runImport', () => {
	const ok = ( batchBody, nextId ) => {
		const n = JSON.parse( batchBody ).snippets.length;
		return {
			status: 200,
			data: {
				created: Array.from( { length: n }, ( _, i ) => ( {
					index: i,
					id: nextId + i,
				} ) ),
				failed: [],
			},
		};
	};
	const total = ( r ) => r.imported.size + r.failed.size + r.notSent.length;

	it( 'imports everything when every batch succeeds', async () => {
		let id = 100;
		const items = serialize( [ { title: 'a' }, { title: 'b' } ] );
		const r = await runImport( {
			items,
			importRequestMax: 8388608,
			send: async ( body ) => {
				const res = ok( body, id );
				id += 10;
				return res;
			},
			reload: async () => [],
			maxIdBefore: 99,
		} );
		expect( [ ...r.imported ] ).toEqual( [
			[ 0, 100 ],
			[ 1, 101 ],
		] );
		expect( total( r ) ).toBe( 2 );
	} );

	it( 'J-10 counts snippets whose history could not be saved', async () => {
		const items = serialize( [ { title: 'a' }, { title: 'b' } ] );
		const r = await runImport( {
			items,
			importRequestMax: 8388608,
			send: async () => ( {
				status: 200,
				data: {
					created: [
						{ index: 0, id: 5, history_failed: true },
						{ index: 1, id: 6 },
					],
					failed: [],
				},
			} ),
			reload: async () => [],
			maxIdBefore: 4,
		} );
		expect( r.imported.size ).toBe( 2 );
		expect( r.historyFailed ).toBe( 1 );
	} );

	it( 'maps per-snippet failures to file positions', async () => {
		const items = serialize( [ { title: 'a' }, { title: 'b' } ] );
		const r = await runImport( {
			items,
			importRequestMax: 8388608,
			send: async () => ( {
				status: 200,
				data: {
					created: [ { index: 0, id: 7 } ],
					failed: [
						{
							index: 1,
							code: 'hksm_syntax_error',
							message: 'Line 2',
						},
					],
				},
			} ),
			reload: async () => [],
			maxIdBefore: 1,
		} );
		expect( r.failed.get( 1 ) ).toBe( 'Line 2' );
		expect( r.imported.get( 0 ) ).toBe( 7 );
	} );

	it( 'puts the line in front of a failure that has one', async () => {
		const r = await runImport( {
			items: serialize( [ { title: 'a' }, { title: 'b' } ] ),
			importRequestMax: 8388608,
			send: async () => ( {
				status: 200,
				data: {
					created: [],
					failed: [
						{
							index: 0,
							code: 'hksm_syntax_error',
							message: 'Boom',
							line: 2,
						},
						{ index: 1, code: 'x', message: 'No line', line: 0 },
					],
				},
			} ),
			reload: async () => [],
			maxIdBefore: 0,
		} );
		expect( r.failed.get( 0 ) ).toBe( 'Line 2: Boom' );
		expect( r.failed.get( 1 ) ).toBe( 'No line' );
	} );

	it( 'splits a batch on HTTP 413 and fails a single snippet that still gets it', async () => {
		const items = serialize( [ { t: 1 }, { t: 2 }, { t: 3 }, { t: 4 } ] );
		const sizes = [];
		let id = 1;
		const r = await runImport( {
			items,
			importRequestMax: 8388608,
			send: async ( body ) => {
				const n = JSON.parse( body ).snippets.length;
				sizes.push( n );
				if ( n > 2 || body.includes( '"t":4' ) ) {
					return { status: 413, data: null };
				}
				const res = ok( body, id );
				id += n;
				return res;
			},
			reload: async () => [],
			maxIdBefore: 0,
		} );
		expect( sizes ).toEqual( [ 4, 2, 2, 1, 1 ] );
		expect( r.imported.size ).toBe( 3 );
		expect( r.failed.get( 3 ) ).toMatch( /HTTP 413/ );
		expect( total( r ) ).toBe( 4 );
	} );

	it( 'stops on another error, reconciles the failed batch and marks the rest not sent', async () => {
		const big = 'x'.repeat( 400000 );
		const items = serialize(
			[ 'A', 'B', 'C', 'D', 'E', 'F' ].map( ( title ) => ( {
				title,
				code: big,
			} ) )
		);
		const calls = [];
		const r = await runImport( {
			items,
			importRequestMax: 8388608,
			send: async ( body ) => {
				calls.push(
					JSON.parse( body ).snippets.map( ( x ) => x.title )
				);
				if ( calls.length === 1 ) {
					return ok( body, 50 );
				}
				return { status: 500, data: { message: 'Server error' } };
			},
			reload: async () => [
				{ id: 50, title: 'A' },
				{ id: 51, title: 'B' },
				{ id: 52, title: 'C' },
			],
			maxIdBefore: 40,
		} );
		expect( calls ).toEqual( [
			[ 'A', 'B' ],
			[ 'C', 'D' ],
		] );
		expect( [ ...r.imported ] ).toEqual( [
			[ 0, 50 ],
			[ 1, 51 ],
			[ 2, 52 ],
		] );
		expect( r.failed.get( 3 ) ).toBe(
			'The request failed before this snippet was confirmed: Server error'
		);
		expect( r.notSent ).toEqual( [ 4, 5 ] );
		expect( total( r ) ).toBe( 6 );
	} );

	it( 'treats a 2xx answer that is not JSON like a failed request', async () => {
		const big = 'x'.repeat( 600000 );
		const items = serialize(
			[ 'A', 'B', 'C' ].map( ( title ) => ( { title, code: big } ) )
		);
		const calls = [];
		const r = await runImport( {
			items,
			importRequestMax: 8388608,
			send: async ( body ) => {
				calls.push( body );
				return { status: 200, data: null };
			},
			reload: async () => [ { id: 50, title: 'A' } ],
			maxIdBefore: 40,
		} );
		expect( calls ).toHaveLength( 1 );
		expect( [ ...r.imported ] ).toEqual( [ [ 0, 50 ] ] );
		expect( r.failed.size ).toBe( 0 );
		expect( r.notSent ).toEqual( [ 1, 2 ] );
	} );

	it( 'treats a network error like a failed request', async () => {
		const r = await runImport( {
			items: serialize( [ { title: 'A' } ] ),
			importRequestMax: 8388608,
			send: async () => {
				throw new Error( 'offline' );
			},
			reload: async () => [],
			maxIdBefore: 0,
		} );
		expect( r.failed.get( 0 ) ).toBe(
			'The request failed before this snippet was confirmed: offline'
		);
	} );

	it( 'reports progress per request', async () => {
		const seen = [];
		await runImport( {
			items: serialize( [ { a: 1 } ] ),
			importRequestMax: 8388608,
			send: async ( body ) => ok( body, 1 ),
			reload: async () => [],
			maxIdBefore: 0,
			onProgress: ( n, of ) => seen.push( [ n, of ] ),
		} );
		expect( seen ).toEqual( [ [ 1, 1 ] ] );
	} );
} );

describe( 'texts', () => {
	it( 'summarizes the three groups', () => {
		expect(
			importSummary( {
				imported: new Map( [ [ 0, 1 ] ] ),
				failed: new Map( [
					[ 1, 'x' ],
					[ 2, 'y' ],
				] ),
				notSent: [ 3, 4, 5 ],
			} )
		).toBe( 'Imported 1 · Failed 2 · Not sent 3' );
	} );
	it( 'names the export file', () => {
		expect(
			exportFilename( 'example.org', new Date( 2026, 11, 11 ) )
		).toBe( 'hooksmith-example.org-2026-12-11.json' );
	} );
} );
