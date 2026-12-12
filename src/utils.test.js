import { describe, it, expect } from 'vitest';
import {
	defaultPlacements,
	PRESETS,
	isDirty,
	errorFromResponse,
	presetsFor,
	presetIndex,
	NON_OUTPUT_HOOKS,
	NON_OUTPUT_PREFIXES,
	isNonOutputHook,
	outputHookError,
	placementHelp,
	reviewNotes,
	noticeText,
	restoreDraft,
	sameContent,
	splitNotices,
	placementSummary,
	saveNoticeText,
	EARLY_HOOKS,
	EARLY_PREFIXES,
	WHO_EARLY_HOOKS,
	DEFAULT_CONDITIONS,
	hasConditions,
	conditionErrors,
	customHookPagesNote,
	saveBlocked,
	showCacheWarning,
	urlsFromText,
	urlsToText,
} from './utils';
import fixture from '../tests/fixtures/non-output-hooks.json';
import conditionHooks from '../tests/fixtures/condition-hooks.json';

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

describe( 'Phase 2c helpers', () => {
	it( 'J-01 mirrors the server list', () => {
		expect( NON_OUTPUT_HOOKS ).toEqual( fixture.hooks );
		expect( NON_OUTPUT_PREFIXES ).toEqual( fixture.prefixes );
		expect( isNonOutputHook( 'wp_ajax_x' ) ).toBe( true );
		expect( isNonOutputHook( 'rest_pre_serve_request' ) ).toBe( true );
		expect( isNonOutputHook( 'init' ) ).toBe( true );
		expect( isNonOutputHook( 'wp_head' ) ).toBe( false );
		expect( outputHookError( 'css', 'init' ) ).toBe(
			'CSS can\'t run on "init": it would print before the page starts and break redirects, REST and login. Choose a page hook such as Frontend head.'
		);
		expect( outputHookError( 'php', 'init' ) ).toBeNull();
		expect( outputHookError( 'js', 'wp_footer' ) ).toBeNull();
	} );

	it( 'J-02 custom hook notice for css/js/html only', () => {
		const custom =
			'Custom hook: this prints wherever the hook runs. Use a hook that runs while the page is printing.';
		expect( placementHelp( 'css', 'my_hook' ) ).toBe( custom );
		expect( placementHelp( 'js', '' ) ).toBe( custom );
		expect( placementHelp( 'html', 'my_hook' ) ).toBe( custom );
		expect( placementHelp( 'css', 'wp_head' ) ).toBeNull();
		expect( placementHelp( 'css', 'init' ) ).toBeNull();
		expect( placementHelp( 'html', '@shortcode' ) ).toBeNull();
		expect( placementHelp( 'php', 'my_hook' ) ).toBe(
			'Return a value to change it (filters). Return nothing to leave it. To return null, use add_filter() in a Plugins loaded snippet.'
		);
		expect( placementHelp( 'php', '@shortcode' ) ).toBe(
			'$atts, $content and $tag are available. Echo or return the output.'
		);
	} );

	it( 'J-03 review notes', () => {
		const css = {
			type: 'css',
			placements: [
				{ hook: 'wp_head', priority: 10, shortcode: '' },
				{ hook: 'init', priority: 10, shortcode: '' },
			],
		};
		expect(
			reviewNotes( [ 'output_hook', 'wrapper', 'duplicate' ], css )
		).toEqual( [
			'CSS on "init" can print before the page starts. Move it to a page hook. Saving is refused until you do.',
			'The code is wrapped in <style> tags. Saving removes them.',
			'Two placements are the same. Saving merges them.',
		] );
		expect(
			reviewNotes( [ 'wrapper' ], { type: 'js', placements: [] } )
		).toEqual( [
			'The code is wrapped in <script> tags. Saving removes them.',
		] );
		const php = {
			type: 'php',
			placements: [
				{ hook: '@shortcode', priority: 10, shortcode: 'gallery' },
			],
		};
		expect(
			reviewNotes(
				[ 'returns_value', 'root_earlier', 'shortcode_clash' ],
				php
			)
		).toEqual( [
			'This snippet returns a value. Since this update, filters and shortcodes use it. Check it, then save to clear this note.',
			"Root now runs before other plugins load. Check it doesn't call another plugin's functions, then save to clear this note.",
			'[gallery] is also registered by WordPress, the theme or another plugin; one of them replaces the other. Rename it.',
		] );
		expect( reviewNotes( [ 'nope' ], php ) ).toEqual( [] );
		expect( reviewNotes( undefined, php ) ).toEqual( [] );
	} );

	it( 'J-04 Root preset label and help', () => {
		expect( PRESETS[ 0 ].hook ).toBe( '@root' );
		expect( PRESETS[ 0 ].label ).toBe( 'Root (runs before other plugins)' );
		expect( placementHelp( 'php', '@root' ) ).toBe(
			"Runs as Hooksmith loads, before other plugins on this site. Other plugins' functions aren't available yet: use Plugins loaded for that. Network-active plugins and mu-plugins always load earlier."
		);
	} );

	it( 'save notices', () => {
		expect( noticeText( 'wrapper_removed', 'css' ) ).toBe(
			'Removed the outer <style> tags. Hooksmith adds them when it prints the CSS.'
		);
		expect( noticeText( 'wrapper_removed', 'js' ) ).toBe(
			'Removed the outer <script> tags. Hooksmith adds them when it prints the JS.'
		);
		expect( noticeText( 'placements_merged', 'php' ) ).toBe(
			'Removed a duplicate placement.'
		);
		expect( noticeText( 'nope', 'php' ) ).toBeNull();
	} );
} );

describe( 'revisions (2b)', () => {
	const draft = {
		title: 'T',
		description: 'D',
		type: 'php',
		code: 'a',
		placements: [ { hook: 'plugins_loaded', priority: 10, shortcode: '' } ],
		enabled: true,
		folder_id: 3,
		tags: [ 'x' ],
	};
	const css = {
		id: 9,
		type: 'css',
		code: 'b{}',
		placements: [ { hook: 'wp_head', priority: 10, shortcode: '' } ],
	};

	it( 'J-05 restoreDraft replaces code, type and placements only', () => {
		expect( restoreDraft( draft, css ) ).toEqual( {
			...draft,
			type: 'css',
			code: 'b{}',
			placements: css.placements,
		} );
		expect( draft.type ).toBe( 'php' );
	} );

	it( 'J-06 restoring the saved version is not dirty', () => {
		const edited = { ...draft, code: 'changed' };
		const savedAsRevision = {
			id: 1,
			type: draft.type,
			code: draft.code,
			placements: draft.placements,
		};
		expect( isDirty( draft, edited ) ).toBe( true );
		expect(
			isDirty( draft, restoreDraft( edited, savedAsRevision ) )
		).toBe( false );
	} );

	it( 'sameContent compares type, code and placements only', () => {
		expect( sameContent( draft, { ...draft, title: 'Other' } ) ).toBe(
			true
		);
		expect( sameContent( draft, css ) ).toBe( false );
		expect(
			sameContent( draft, {
				...draft,
				placements: [ { hook: 'init', priority: 10, shortcode: '' } ],
			} )
		).toBe( false );
	} );

	it( 'J-07 history_failed text', () => {
		expect( noticeText( 'history_failed' ) ).toBe(
			"The snippet was saved, but this version couldn't be added to its history."
		);
	} );

	it( 'J-08 splitNotices', () => {
		expect(
			splitNotices( [
				'wrapper_removed',
				'history_failed',
				'placements_merged',
			] )
		).toEqual( {
			info: [ 'wrapper_removed', 'placements_merged' ],
			warning: [ 'history_failed' ],
		} );
		expect( splitNotices( undefined ) ).toEqual( {
			info: [],
			warning: [],
		} );
	} );

	it( 'J-09 placementSummary', () => {
		expect(
			placementSummary(
				{ hook: 'plugins_loaded', priority: 10, shortcode: '' },
				'php'
			)
		).toBe( 'Plugins loaded' );
		expect(
			placementSummary(
				{ hook: 'my_hook', priority: 5, shortcode: '' },
				'php'
			)
		).toBe( 'my_hook (priority 5)' );
		expect(
			placementSummary(
				{ hook: 'my_hook', priority: 10, shortcode: '' },
				'php'
			)
		).toBe( 'my_hook' );
		expect(
			placementSummary(
				{ hook: '@shortcode', priority: 10, shortcode: 'my_tag' },
				'php'
			)
		).toBe( '[my_tag]' );
	} );
} );

describe( 'saveNoticeText', () => {
	it( 'uses the snippet type and the saved prefix', () => {
		expect(
			saveNoticeText( [ 'wrapper_removed', 'history_failed' ], 'js' )
		).toEqual( {
			notice: 'Snippet saved. Removed the outer <script> tags. Hooksmith adds them when it prints the JS.',
			warnings: [ 'history_failed' ],
		} );
		expect( saveNoticeText( undefined, 'css' ) ).toEqual( {
			notice: 'Snippet saved.',
			warnings: [],
		} );
	} );
} );

const on = ( hook ) => [ { hook, priority: 10, shortcode: '' } ];
const cond = ( c ) => ( { ...DEFAULT_CONDITIONS, ...c } );

describe( 'conditions', () => {
	it( 'J-11 mirrors the server hook lists', () => {
		expect( EARLY_HOOKS ).toEqual( conditionHooks.early );
		expect( EARLY_PREFIXES ).toEqual( conditionHooks.early_prefixes );
		expect( WHO_EARLY_HOOKS ).toEqual( conditionHooks.who_early );
	} );

	it( 'J-12 blocks saving a ticked, empty list', () => {
		expect( saveBlocked( cond( { pages: [] } ) ) ).toBe(
			'Choose at least one page'
		);
		expect( saveBlocked( cond( { urls: [] } ) ) ).toBe(
			'Add at least one URL rule'
		);
		expect( saveBlocked( DEFAULT_CONDITIONS ) ).toBeNull();
		expect(
			saveBlocked( cond( { pages: [ { id: 1 } ], urls: [ '/a' ] } ) )
		).toBeNull();
	} );

	it( 'J-13 shows the server refusals first', () => {
		const pages = cond( { pages: [ { id: 1 } ] } );
		expect( conditionErrors( pages, on( 'init' ), 'php' ) ).toEqual( [
			"Specific pages can't be used with Init: WordPress doesn't know the page yet. Use a later placement such as Frontend head.",
		] );
		expect(
			conditionErrors( pages, on( 'wp_ajax_x' ), 'php' )[ 0 ]
		).toContain( 'used with wp_ajax_x:' );
		expect(
			conditionErrors(
				{ ...pages, where: 'admin' },
				on( 'wp_head' ),
				'css'
			)
		).toEqual( [
			"Specific pages can't be used with Admin only: no page is viewed in the admin.",
		] );
		expect(
			conditionErrors(
				cond( { who: 'in' } ),
				on( 'plugins_loaded' ),
				'php'
			)
		).toEqual( [
			"Logged in / Logged out can't be used with Plugins loaded: WordPress hasn't identified the visitor yet. Use Init or a later placement.",
		] );
		expect(
			conditionErrors( cond( { who: 'out' } ), on( '@root' ), 'php' )[ 0 ]
		).toContain( 'used with Root:' );
		expect(
			conditionErrors( cond( { who: 'in' } ), on( 'init' ), 'php' )
		).toEqual( [] );
		expect( conditionErrors( pages, on( 'my_hook' ), 'php' ) ).toEqual(
			[]
		);
		expect( customHookPagesNote( pages, on( 'my_hook' ), 'php' ) ).toBe(
			"If this hook runs before WordPress knows which page is being viewed, Specific pages won't match."
		);
		expect(
			customHookPagesNote( pages, on( 'wp_head' ), 'css' )
		).toBeNull();
		expect(
			customHookPagesNote( DEFAULT_CONDITIONS, on( 'my_hook' ), 'php' )
		).toBeNull();
	} );

	it( 'J-14 warns about page caches only for Who', () => {
		expect( showCacheWarning( cond( { who: 'in' } ) ) ).toBe( true );
		expect( showCacheWarning( cond( { who: 'out' } ) ) ).toBe( true );
		expect( showCacheWarning( DEFAULT_CONDITIONS ) ).toBe( false );
		expect(
			showCacheWarning( cond( { where: 'front', urls: [ '/a' ] } ) )
		).toBe( false );
	} );

	it( 'J-15 reads and writes the URL box', () => {
		expect( urlsFromText( '/a\n\n /b \n' ) ).toEqual( [ '/a', '/b' ] );
		expect( urlsFromText( '' ) ).toEqual( [] );
		expect( urlsFromText( '/a\r\n/b' ) ).toEqual( [ '/a', '/b' ] );
		expect( urlsToText( [ '/a', '/b' ] ) ).toBe( '/a\n/b' );
		expect( urlsToText( null ) ).toBe( '' );
	} );

	it( 'J-16 counts conditions, dirtiness and the missing-pages note', () => {
		expect( hasConditions( DEFAULT_CONDITIONS ) ).toBe( false );
		expect( hasConditions( undefined ) ).toBe( false );
		expect( hasConditions( cond( { where: 'front' } ) ) ).toBe( true );
		expect( hasConditions( cond( { urls: [] } ) ) ).toBe( true );
		const saved = {
			title: 'T',
			description: '',
			type: 'css',
			code: 'a{}',
			placements: on( 'wp_head' ),
			enabled: true,
			folder_id: 0,
			tags: [],
			conditions: DEFAULT_CONDITIONS,
		};
		expect( isDirty( saved, { ...saved } ) ).toBe( false );
		expect(
			isDirty( saved, { ...saved, conditions: cond( { who: 'in' } ) } )
		).toBe( true );
		const pages = [
			{ id: 4 },
			{ missing: { type: 'page', path: 'a' } },
			{ missing: { type: 'page', path: 'b' } },
		];
		expect(
			reviewNotes( [ 'pages_missing' ], {
				...saved,
				conditions: cond( { pages } ),
			} )
		).toEqual( [
			"2 of 3 pages weren't found on this site. Choose them again or remove them.",
		] );
		expect(
			reviewNotes( [ 'pages_missing' ], {
				...saved,
				conditions: cond( { pages: pages.slice( 0, 2 ) } ),
			} )
		).toEqual( [
			"1 of 2 page wasn't found on this site. Choose it again or remove it.",
		] );
	} );
} );
