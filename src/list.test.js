import { describe, it, expect } from 'vitest';
import {
	UNTAGGED,
	normalizeTags,
	allTags,
	filterSnippets,
	sortSnippets,
	groupByFolder,
	folderOrNone,
	folderToSend,
	pruneFilters,
} from './list';

const s = ( id, o = {} ) => ( {
	id,
	title: `S${ id }`,
	type: 'php',
	enabled: true,
	error: null,
	folder_id: 0,
	tags: [],
	updated_at: '2026-12-01 10:00:00',
	...o,
} );

const ALL = { type: 'all', status: 'all', folder: 'all', tag: 'all' };
const ids = ( list ) => list.map( ( x ) => x.id );

describe( 'normalizeTags', () => {
	it( 'trims, drops empties and dedupes ignoring case', () => {
		expect( normalizeTags( [ ' a', 'A', 'b', '', '  ' ] ) ).toEqual( [
			'a',
			'b',
		] );
	} );
} );

describe( 'allTags', () => {
	it( 'is unique ignoring case and sorted ignoring case', () => {
		expect(
			allTags( [
				s( 1, { tags: [ 'woo', 'Beta' ] } ),
				s( 2, { tags: [ 'WOO', 'alpha' ] } ),
			] )
		).toEqual( [ 'alpha', 'Beta', 'woo' ] );
	} );
} );

describe( 'filterSnippets', () => {
	const list = [
		s( 1, { type: 'css', folder_id: 2, tags: [ 'Woo' ] } ),
		s( 2, { enabled: false } ),
		s( 3, { enabled: false, error: { message: 'x', line: 1 } } ),
		s( 4, { enabled: true, error: { message: 'y', line: 1 } } ),
	];
	it( 'returns everything with no filters and no search', () => {
		expect( ids( filterSnippets( list, ALL, null ) ) ).toEqual( [
			1, 2, 3, 4,
		] );
	} );
	it( 'filters by type', () => {
		expect(
			ids( filterSnippets( list, { ...ALL, type: 'css' }, null ) )
		).toEqual( [ 1 ] );
	} );
	it( 'filters by status, error including switched-off snippets', () => {
		expect(
			ids( filterSnippets( list, { ...ALL, status: 'on' }, null ) )
		).toEqual( [ 1, 4 ] );
		expect(
			ids( filterSnippets( list, { ...ALL, status: 'off' }, null ) )
		).toEqual( [ 2, 3 ] );
		expect(
			ids( filterSnippets( list, { ...ALL, status: 'error' }, null ) )
		).toEqual( [ 3, 4 ] );
	} );
	it( 'filters by folder, 0 meaning no folder', () => {
		expect(
			ids( filterSnippets( list, { ...ALL, folder: 2 }, null ) )
		).toEqual( [ 1 ] );
		expect(
			ids( filterSnippets( list, { ...ALL, folder: 0 }, null ) )
		).toEqual( [ 2, 3, 4 ] );
	} );
	it( 'filters by tag ignoring case, and untagged', () => {
		expect(
			ids( filterSnippets( list, { ...ALL, tag: 'woo' }, null ) )
		).toEqual( [ 1 ] );
		expect(
			ids( filterSnippets( list, { ...ALL, tag: UNTAGGED }, null ) )
		).toEqual( [ 2, 3, 4 ] );
	} );
	it( 'narrows to search matches and combines filters', () => {
		expect(
			ids( filterSnippets( list, ALL, new Set( [ 2, 4 ] ) ) )
		).toEqual( [ 2, 4 ] );
		expect(
			ids(
				filterSnippets(
					list,
					{ ...ALL, status: 'off' },
					new Set( [ 2, 4 ] )
				)
			)
		).toEqual( [ 2 ] );
		expect( filterSnippets( list, ALL, new Set() ) ).toEqual( [] );
	} );
} );

describe( 'sortSnippets', () => {
	it( 'sorts by name ignoring case, ties by lowest id', () => {
		const list = [
			s( 3, { title: 'b' } ),
			s( 1, { title: 'B' } ),
			s( 2, { title: 'a' } ),
		];
		expect( ids( sortSnippets( list, 'name' ) ) ).toEqual( [ 2, 1, 3 ] );
		expect( ids( list ) ).toEqual( [ 3, 1, 2 ] );
	} );
	it( 'sorts by last modified newest first, ties by highest id', () => {
		const list = [
			s( 1, { updated_at: '2026-12-01 10:00:00' } ),
			s( 2, { updated_at: '2026-12-02 10:00:00' } ),
			s( 3, { updated_at: '2026-12-02 10:00:00' } ),
			s( 4, { updated_at: '2026-11-01 10:00:00' } ),
		];
		expect( ids( sortSnippets( list, 'modified' ) ) ).toEqual( [
			3, 2, 1, 4,
		] );
	} );
} );

describe( 'groupByFolder', () => {
	const folders = [
		{ id: 2, name: 'Alpha' },
		{ id: 1, name: 'Beta' },
	];
	it( 'keeps folder order, puts No folder last and strays there', () => {
		const groups = groupByFolder(
			[ s( 1, { folder_id: 1 } ), s( 2, { folder_id: 9 } ), s( 3 ) ],
			folders,
			false
		);
		expect( groups.map( ( g ) => g.id ) ).toEqual( [ 2, 1, 0 ] );
		expect( groups[ 0 ].snippets ).toEqual( [] );
		expect( ids( groups[ 1 ].snippets ) ).toEqual( [ 1 ] );
		expect( ids( groups[ 2 ].snippets ) ).toEqual( [ 2, 3 ] );
		expect( groups[ 2 ].name ).toBe( 'No folder' );
	} );
	it( 'hides empty groups when asked', () => {
		const groups = groupByFolder(
			[ s( 1, { folder_id: 1 } ) ],
			folders,
			true
		);
		expect( groups.map( ( g ) => g.id ) ).toEqual( [ 1 ] );
	} );
} );

describe( 'folderOrNone', () => {
	const folders = [ { id: 2, name: 'A' } ];
	it( 'keeps a folder that exists and turns a missing one into 0', () => {
		expect( folderOrNone( 2, folders ) ).toBe( 2 );
		expect( folderOrNone( 9, folders ) ).toBe( 0 );
		expect( folderOrNone( 0, folders ) ).toBe( 0 );
	} );
} );

describe( 'folderToSend', () => {
	const folders = [ { id: 2, name: 'A' } ];
	it( 'leaves out an unchanged folder, even before the folder list has loaded', () => {
		expect( folderToSend( 2, 2, [] ) ).toBeUndefined();
		expect( folderToSend( 2, 2, folders ) ).toBeUndefined();
		expect( folderToSend( 9, 9, folders ) ).toBeUndefined();
		expect(
			JSON.stringify( { folder_id: folderToSend( 2, 2, [] ) } )
		).toBe( '{}' );
	} );
	it( 'sends a changed folder, or 0 when the chosen folder is gone', () => {
		expect( folderToSend( 2, 0, folders ) ).toBe( 2 );
		expect( folderToSend( 0, 2, folders ) ).toBe( 0 );
		expect( folderToSend( 9, 2, folders ) ).toBe( 0 );
	} );
	it( 'sends the folder of a snippet not saved yet', () => {
		expect( folderToSend( 2, null, folders ) ).toBe( 2 );
		expect( folderToSend( 0, null, [] ) ).toBe( 0 );
	} );
} );

describe( 'pruneFilters', () => {
	const folders = [ { id: 2, name: 'A' } ];
	const tags = [ 'woo/checkout' ];
	it( 'resets a folder or tag filter whose value is gone', () => {
		expect(
			pruneFilters( { ...ALL, folder: '9', tag: 'old' }, folders, tags )
		).toEqual( ALL );
	} );
	it( 'keeps values that exist, ignoring tag case', () => {
		const f = {
			type: 'css',
			status: 'on',
			folder: '2',
			tag: 'Woo/Checkout',
		};
		expect( pruneFilters( f, folders, tags ) ).toBe( f );
	} );
	it( 'always keeps "All", "No folder" and "Untagged"', () => {
		const f = { ...ALL, folder: '0', tag: UNTAGGED };
		expect( pruneFilters( f, [], [] ) ).toBe( f );
		expect( pruneFilters( ALL, [], [] ) ).toBe( ALL );
	} );
} );
