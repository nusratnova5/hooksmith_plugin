import { describe, it, expect } from 'vitest';
import {
	defaultPlacements,
	PRESETS,
	isDirty,
	errorFromResponse,
	presetsFor,
	presetIndex,
} from './utils';

describe( 'defaultPlacements', () => {
	it( 'uses plugins_loaded for PHP', () => {
		expect( defaultPlacements( 'php' ) ).toEqual( [
			{ hook: 'plugins_loaded', priority: 10, shortcode: '' },
		] );
	} );
	it( 'uses wp_head for other types', () => {
		expect( defaultPlacements( 'css' )[ 0 ].hook ).toBe( 'wp_head' );
		expect( defaultPlacements( 'html' ) ).toEqual( [
			{ hook: 'wp_head', priority: 10, shortcode: '' },
		] );
	} );
} );

describe( 'PRESETS', () => {
	it( 'has the after-page-builders head preset', () => {
		expect( PRESETS.find( ( p ) => p.priority === 1000000 ).hook ).toBe(
			'wp_head'
		);
	} );
	it( 'filters by type', () => {
		const css = presetsFor( 'css' ).map( ( p ) => p.hook );
		expect( css ).not.toContain( '@root' );
		expect( css ).not.toContain( '@shortcode' );
		expect( presetsFor( 'html' ).map( ( p ) => p.hook ) ).toContain(
			'@shortcode'
		);
		expect( presetsFor( 'php' ).map( ( p ) => p.hook ) ).toContain(
			'@root'
		);
	} );
} );

describe( 'isDirty', () => {
	it( 'detects a code change', () => {
		expect(
			isDirty( { title: 'a', code: 'x' }, { title: 'a', code: 'y' } )
		).toBe( true );
	} );
	it( 'is false for equal drafts, including placements', () => {
		const s = {
			title: 'a',
			code: 'x',
			placements: [ { hook: 'init', priority: 1, shortcode: '' } ],
			enabled: true,
		};
		expect( isDirty( s, JSON.parse( JSON.stringify( s ) ) ) ).toBe( false );
	} );
	it( 'detects a placement change', () => {
		expect(
			isDirty(
				{ placements: [ { hook: 'init' } ] },
				{ placements: [ { hook: 'wp_head' } ] }
			)
		).toBe( true );
	} );
	it( 'treats a new snippet with content as dirty', () => {
		expect( isDirty( null, { title: '', code: 'x' } ) ).toBe( true );
		expect(
			isDirty( null, { title: '', description: '', code: '' } )
		).toBe( false );
	} );
} );

describe( 'errorFromResponse', () => {
	it( 'reads message and line', () => {
		expect(
			errorFromResponse( { message: 'Bad', data: { line: 4 } } )
		).toEqual( { message: 'Bad', line: 4 } );
	} );
	it( 'defaults line to 0', () => {
		expect( errorFromResponse( { message: 'Bad' } ).line ).toBe( 0 );
	} );
} );

describe( 'presetIndex', () => {
	const presets = presetsFor( 'php' );
	const custom = presets.findIndex( ( p ) => p.hook === '@custom' );
	const init = presets.findIndex( ( p ) => p.hook === 'init' );

	it( 'matches a preset by hook', () => {
		expect( presetIndex( presets, { hook: 'init', priority: 10 } ) ).toBe(
			init
		);
	} );

	it( 'stays on custom while a custom hook name matches a preset', () => {
		expect(
			presetIndex( presets, { hook: 'init', priority: 10 }, true )
		).toBe( custom );
	} );

	it( 'falls back to custom for unknown hooks', () => {
		expect(
			presetIndex( presets, { hook: 'my_hook', priority: 10 } )
		).toBe( custom );
	} );
} );

describe( 'isDirty with Phase 2a fields', () => {
	it( 'is dirty when only tags change', () => {
		const saved = {
			title: 'a',
			description: '',
			type: 'css',
			code: '',
			placements: [],
			enabled: true,
			folder_id: 0,
			tags: [ 'x' ],
		};
		expect( isDirty( saved, { ...saved, tags: [ 'x', 'y' ] } ) ).toBe(
			true
		);
		expect( isDirty( saved, { ...saved, folder_id: 3 } ) ).toBe( true );
		expect( isDirty( saved, { ...saved } ) ).toBe( false );
	} );
} );
