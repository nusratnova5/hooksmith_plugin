import { describe, it, expect } from 'vitest';
import {
	BULK_MAX,
	deleteConfirmText,
	enableConfirmText,
	bulkResult,
	exportNotices,
} from './bulk';

const row = ( id, title, enabled = false ) => ( { id, title, enabled } );

describe( 'BULK_MAX', () => {
	it( 'is 500', () => expect( BULK_MAX ).toBe( 500 ) );
} );

describe( 'deleteConfirmText', () => {
	it( 'counts, lists titles and warns about enabled ones', () => {
		const text = deleteConfirmText( [
			row( 1, 'A', true ),
			row( 2, 'B' ),
			row( 3, 'C', true ),
		] );
		expect( text ).toContain( "Delete 3 snippets? This can't be undone." );
		expect( text ).toContain( 'A\nB\nC' );
		expect( text ).toContain(
			'2 of them are switched on and will stop running.'
		);
		expect( text ).not.toContain( 'more' );
	} );
	it( 'lists five titles then the rest as a count', () => {
		const rows = [ 1, 2, 3, 4, 5, 6, 7 ].map( ( i ) =>
			row( i, `T${ i }` )
		);
		const text = deleteConfirmText( rows );
		expect( text ).toContain( 'Delete 7 snippets?' );
		expect( text ).toContain( 'T5\n+ 2 more' );
		expect( text ).not.toContain( 'T6' );
		expect( text ).not.toContain( 'switched on' );
	} );
	it( 'uses the singular for one', () => {
		expect( deleteConfirmText( [ row( 1, 'A' ) ] ) ).toContain(
			"Delete 1 snippet? This can't be undone."
		);
	} );
} );

describe( 'enableConfirmText', () => {
	it( 'counts', () =>
		expect( enableConfirmText( 4 ) ).toBe( 'Enable 4 snippets?' ) );
} );

describe( 'bulkResult', () => {
	const titles = new Map( [
		[ 1, 'One' ],
		[ 2, 'Login logo' ],
	] );
	it( 'reports full success', () => {
		const r = bulkResult(
			'delete',
			[ 1, 2 ],
			{ done: [ 1, 2 ], failed: [] },
			titles
		);
		expect( r.text ).toBe( 'Deleted 2 of 2 snippets.' );
		expect( r.failures ).toEqual( [] );
		expect( r.keepSelected ).toEqual( [] );
	} );
	it( 'lists failures with title and reason and keeps them selected', () => {
		const r = bulkResult(
			'enable',
			[ 1, 2, 9 ],
			{
				done: [ 1 ],
				failed: [
					{
						id: 2,
						code: 'hksm_not_found',
						message: 'No longer exists.',
					},
					{ id: 9, code: 'x', message: 'Boom.' },
				],
			},
			titles
		);
		expect( r.text ).toBe( 'Enabled 1 of 3 snippets.' );
		expect( r.failures ).toEqual( [
			"'Login logo': No longer exists.",
			"'#9': Boom.",
		] );
		expect( r.keepSelected ).toEqual( [ 2, 9 ] );
	} );
	it( 'has a verb per action', () => {
		const verbs = [ 'disable', 'move', 'add_tag', 'remove_tag' ].map(
			( a ) =>
				bulkResult( a, [ 1 ], { done: [ 1 ], failed: [] }, titles ).text
		);
		expect( verbs ).toEqual( [
			'Disabled 1 of 1 snippet.',
			'Moved 1 of 1 snippet.',
			'Tagged 1 of 1 snippet.',
			'Untagged 1 of 1 snippet.',
		] );
	} );
} );

describe( 'exportNotices', () => {
	it( 'says how many were exported', () => {
		expect( exportNotices( 3, 3, null ) ).toEqual( [
			'Exported 3 snippets.',
		] );
	} );
	it( 'says how many no longer exist', () => {
		expect( exportNotices( 5, 3, null ) ).toEqual( [
			'Exported 3 of 5. 2 no longer exist.',
		] );
	} );
	it( 'warns about unsaved changes', () => {
		expect( exportNotices( 2, 2, 'Logo' ) ).toEqual( [
			'Exported 2 snippets.',
			"Unsaved changes in 'Logo' are not in the file.",
		] );
	} );
} );
