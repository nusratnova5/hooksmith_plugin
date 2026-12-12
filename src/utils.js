/**
 * Pure helpers for the Hooksmith admin app.
 */
import { __, _n, sprintf } from '@wordpress/i18n';

export const TYPES = [ 'php', 'css', 'js', 'html' ];

const ALL = TYPES;
const WEB = [ 'css', 'js', 'html' ];

/**
 * Placement presets (spec §7.10). `hook` '@custom' means "type a hook name".
 */
export const PRESETS = [
	{
		label: __( 'Root (runs before other plugins)', 'hooksmith' ),
		hook: '@root',
		priority: 10,
		types: [ 'php' ],
	},
	{
		label: __( 'Plugins loaded', 'hooksmith' ),
		hook: 'plugins_loaded',
		priority: 10,
		types: [ 'php' ],
	},
	{
		label: __( 'Init', 'hooksmith' ),
		hook: 'init',
		priority: 10,
		types: [ 'php' ],
	},
	{
		label: __( 'Frontend head', 'hooksmith' ),
		hook: 'wp_head',
		priority: 10,
		types: ALL,
	},
	{
		label: __( 'Head, after page builders', 'hooksmith' ),
		hook: 'wp_head',
		priority: 1000000,
		types: WEB,
	},
	{
		label: __( 'Body open', 'hooksmith' ),
		hook: 'wp_body_open',
		priority: 10,
		types: ALL,
	},
	{
		label: __( 'Frontend footer', 'hooksmith' ),
		hook: 'wp_footer',
		priority: 10,
		types: ALL,
	},
	{
		label: __( 'Admin head', 'hooksmith' ),
		hook: 'admin_head',
		priority: 10,
		types: ALL,
	},
	{
		label: __( 'Admin footer', 'hooksmith' ),
		hook: 'admin_footer',
		priority: 10,
		types: ALL,
	},
	{
		label: __( 'Login head', 'hooksmith' ),
		hook: 'login_head',
		priority: 10,
		types: ALL,
	},
	{
		label: __( 'Login footer', 'hooksmith' ),
		hook: 'login_footer',
		priority: 10,
		types: ALL,
	},
	{
		label: __( 'Shortcode', 'hooksmith' ),
		hook: '@shortcode',
		priority: 10,
		types: [ 'php', 'html' ],
	},
	{
		label: __( 'Custom hook', 'hooksmith' ),
		hook: '@custom',
		priority: 10,
		types: ALL,
	},
];

/**
 * Presets available for a snippet type.
 *
 * @param {string} type Snippet type.
 * @return {Array} Presets.
 */
export function presetsFor( type ) {
	return PRESETS.filter( ( p ) => p.types.includes( type ) );
}

/**
 * Index of the preset shown for a placement.
 *
 * @param {Array}   presets   Presets for the snippet type.
 * @param {Object}  placement Placement.
 * @param {boolean} custom    Whether the row is in "custom hook" mode, which a typed hook name must not leave.
 * @return {number} Preset index.
 */
export function presetIndex( presets, placement, custom = false ) {
	const customIndex = presets.findIndex( ( p ) => p.hook === '@custom' );
	if ( custom ) {
		return customIndex;
	}
	const exact = presets.findIndex(
		( p ) => p.hook === placement.hook && p.priority === placement.priority
	);
	if ( exact !== -1 ) {
		return exact;
	}
	const byHook = presets.findIndex( ( p ) => p.hook === placement.hook );
	return byHook !== -1 ? byHook : customIndex;
}

/**
 * Default placements for a new snippet of a type.
 *
 * @param {string} type Snippet type.
 * @return {Array} Placements.
 */
export function defaultPlacements( type ) {
	return [
		{
			hook: type === 'php' ? 'plugins_loaded' : 'wp_head',
			priority: 10,
			shortcode: '',
		},
	];
}

const FIELDS = [
	'title',
	'description',
	'type',
	'code',
	'placements',
	'enabled',
	'folder_id',
	'tags',
	'conditions',
];

/**
 * Whether the draft differs from what was last saved.
 *
 * @param {Object|null} saved Saved snippet, or null for a new one.
 * @param {Object}      draft Current draft.
 * @return {boolean} Dirty.
 */
export function isDirty( saved, draft ) {
	if ( ! saved ) {
		return Boolean( draft.title || draft.description || draft.code );
	}
	return FIELDS.some(
		( key ) =>
			JSON.stringify( saved[ key ] ) !== JSON.stringify( draft[ key ] )
	);
}

/**
 * Message and editor line from an apiFetch rejection.
 *
 * @param {Object} err Error object from apiFetch.
 * @return {{message: string, line: number}} Error.
 */
export function errorFromResponse( err ) {
	return {
		message:
			( err && err.message ) ||
			__( 'Something went wrong.', 'hooksmith' ),
		line: ( err && err.data && Number( err.data.line ) ) || 0,
	};
}

/**
 * Hooks that run before the page starts printing (mirror of Rest::NON_OUTPUT_HOOKS; the server decides).
 */
export const NON_OUTPUT_HOOKS = [
	'muplugins_loaded',
	'plugins_loaded',
	'setup_theme',
	'after_setup_theme',
	'set_current_user',
	'init',
	'widgets_init',
	'wp_loaded',
	'parse_request',
	'send_headers',
	'wp',
	'template_redirect',
	'pre_get_posts',
	'admin_init',
	'admin_menu',
	'current_screen',
	'login_init',
	'rest_api_init',
	'shutdown',
];

export const NON_OUTPUT_PREFIXES = [ 'wp_ajax_', 'admin_post_', 'rest_' ];

/**
 * Whether CSS, JS or HTML on this hook would print before the page starts.
 *
 * @param {string} hook Hook name.
 * @return {boolean} Refused for output.
 */
export function isNonOutputHook( hook ) {
	return (
		NON_OUTPUT_HOOKS.includes( hook ) ||
		NON_OUTPUT_PREFIXES.some( ( prefix ) => hook.startsWith( prefix ) )
	);
}

/**
 * The save refusal for CSS, JS or HTML on a hook that runs before the page, or null.
 *
 * @param {string} type Snippet type.
 * @param {string} hook Hook name.
 * @return {string|null} Error text.
 */
export function outputHookError( type, hook ) {
	if ( type === 'php' || ! ( hook === '@root' || isNonOutputHook( hook ) ) ) {
		return null;
	}
	return sprintf(
		/* translators: 1: snippet type (CSS, JS or HTML), 2: hook name. */
		__(
			'%1$s can\'t run on "%2$s": it would print before the page starts and break redirects, REST and login. Choose a page hook such as Frontend head.',
			'hooksmith'
		),
		type.toUpperCase(),
		hook
	);
}

/**
 * Help text under a placement, or null.
 *
 * @param {string} type Snippet type.
 * @param {string} hook Hook name ('' while a custom hook is being typed).
 * @return {string|null} Help.
 */
export function placementHelp( type, hook ) {
	if ( type === 'php' ) {
		if ( hook === '@root' ) {
			return __(
				"Runs as Hooksmith loads, before other plugins on this site. Other plugins' functions aren't available yet: use Plugins loaded for that. Network-active plugins and mu-plugins always load earlier.",
				'hooksmith'
			);
		}
		if ( hook === '@shortcode' ) {
			return __(
				'$atts, $content and $tag are available. Echo or return the output.',
				'hooksmith'
			);
		}
		return __(
			'Return a value to change it (filters). Return nothing to leave it. To return null, use add_filter() in a Plugins loaded snippet.',
			'hooksmith'
		);
	}
	if (
		hook === '@shortcode' ||
		outputHookError( type, hook ) ||
		presetsFor( type ).some( ( p ) => p.hook === hook )
	) {
		return null;
	}
	return __(
		'Custom hook: this prints wherever the hook runs. Use a hook that runs while the page is printing.',
		'hooksmith'
	);
}

/**
 * Text for a snippet's review notes (server reason codes); unknown codes are skipped.
 *
 * @param {string[]|undefined} review  Reason codes.
 * @param {Object}             snippet Snippet with type and placements.
 * @return {string[]} Notes.
 */
export function reviewNotes( review, snippet ) {
	const placements = snippet.placements || [];
	const tag = snippet.type === 'js' ? 'script' : 'style';
	const notes = {
		output_hook: () => {
			const refused = placements.find( ( p ) =>
				outputHookError( snippet.type, p.hook )
			);
			return sprintf(
				/* translators: 1: snippet type (CSS, JS or HTML), 2: hook name. */
				__(
					'%1$s on "%2$s" can print before the page starts. Move it to a page hook. Saving is refused until you do.',
					'hooksmith'
				),
				snippet.type.toUpperCase(),
				refused ? refused.hook : ''
			);
		},
		wrapper: () =>
			sprintf(
				/* translators: %s: tag name, style or script. */
				__(
					'The code is wrapped in <%s> tags. Saving removes them.',
					'hooksmith'
				),
				tag
			),
		duplicate: () =>
			__(
				'Two placements are the same. Saving merges them.',
				'hooksmith'
			),
		returns_value: () =>
			__(
				'This snippet returns a value. Since this update, filters and shortcodes use it. Check it, then save to clear this note.',
				'hooksmith'
			),
		root_earlier: () =>
			__(
				"Root now runs before other plugins load. Check it doesn't call another plugin's functions, then save to clear this note.",
				'hooksmith'
			),
		pages_missing: () => {
			const pages =
				( snippet.conditions && snippet.conditions.pages ) || [];
			const missing = pages.filter( ( p ) => p && p.missing ).length;
			return sprintf(
				/* translators: 1: pages not found, 2: pages chosen. */
				_n(
					"%1$d of %2$d page wasn't found on this site. Choose it again or remove it.",
					"%1$d of %2$d pages weren't found on this site. Choose them again or remove them.",
					missing,
					'hooksmith'
				),
				missing,
				pages.length
			);
		},
		shortcode_clash: () => {
			const shortcode = placements.find(
				( p ) => p.hook === '@shortcode'
			);
			return sprintf(
				/* translators: %s: shortcode name. */
				__(
					'[%s] is also registered by WordPress, the theme or another plugin; one of them replaces the other. Rename it.',
					'hooksmith'
				),
				shortcode ? shortcode.shortcode : ''
			);
		},
	};
	return ( review || [] )
		.filter( ( code ) => Object.hasOwn( notes, code ) )
		.map( ( code ) => notes[ code ]() );
}

/**
 * Text for a save notice code from the server, or null.
 *
 * @param {string} code Notice code.
 * @param {string} type Snippet type.
 * @return {string|null} Text.
 */
export function noticeText( code, type ) {
	if ( code === 'wrapper_removed' ) {
		return type === 'js'
			? __(
					'Removed the outer <script> tags. Hooksmith adds them when it prints the JS.',
					'hooksmith'
				)
			: __(
					'Removed the outer <style> tags. Hooksmith adds them when it prints the CSS.',
					'hooksmith'
				);
	}
	if ( code === 'placements_merged' ) {
		return __( 'Removed a duplicate placement.', 'hooksmith' );
	}
	if ( code === 'history_failed' ) {
		return __(
			"The snippet was saved, but this version couldn't be added to its history.",
			'hooksmith'
		);
	}
	return null;
}

const WARNING_NOTICES = [ 'history_failed' ];

/**
 * A revision time (ISO 8601 UTC) in the browser's time zone and locale.
 *
 * @param {string} iso Time, e.g. 2026-12-12T10:04:00Z.
 * @return {string} Formatted time.
 */
export function formatTime( iso ) {
	return new Intl.DateTimeFormat( undefined, {
		dateStyle: 'medium',
		timeStyle: 'short',
	} ).format( new Date( iso ) );
}

/**
 * Save notices split into those joined to "Snippet saved." and those shown as a separate warning.
 *
 * @param {string[]|undefined} codes Notice codes from a save response.
 * @return {{info: string[], warning: string[]}} Codes by kind.
 */
export function splitNotices( codes ) {
	const all = codes || [];
	return {
		info: all.filter( ( code ) => ! WARNING_NOTICES.includes( code ) ),
		warning: all.filter( ( code ) => WARNING_NOTICES.includes( code ) ),
	};
}

/**
 * What a save response says: "Snippet saved." plus its info notices, and the separate warnings.
 *
 * @param {string[]|undefined} codes  Notice codes from a save response.
 * @param {string}             type   Snippet type.
 * @param {boolean}            prefix Whether to start with "Snippet saved.".
 * @return {{notice: string, warnings: string[]}} Notice text and warning codes.
 */
export function saveNoticeText( codes, type, prefix = true ) {
	const { info, warning } = splitNotices( codes );
	return {
		notice: [
			prefix ? __( 'Snippet saved.', 'hooksmith' ) : '',
			...info.map( ( code ) => noticeText( code, type ) ),
		]
			.filter( Boolean )
			.join( ' ' ),
		warnings: warning,
	};
}

/**
 * Whether two snippets or versions hold the same code, type and placements.
 *
 * @param {Object} a Snippet, draft or revision.
 * @param {Object} b Snippet, draft or revision.
 * @return {boolean} Same content.
 */
export function sameContent( a, b ) {
	return (
		a.type === b.type &&
		a.code === b.code &&
		JSON.stringify( a.placements ) === JSON.stringify( b.placements )
	);
}

/**
 * A draft with a revision's code, type and placements; everything else is kept.
 *
 * @param {Object} draft    Editor draft.
 * @param {Object} revision Revision with code.
 * @return {Object} New draft.
 */
export function restoreDraft( draft, revision ) {
	return {
		...draft,
		type: revision.type,
		code: revision.code,
		placements: revision.placements,
	};
}

/**
 * A placement in words: its preset label, or the hook name and priority.
 *
 * @param {Object} placement Placement.
 * @param {string} type      Snippet type.
 * @return {string} Summary.
 */
export function placementSummary( placement, type ) {
	if ( placement.hook === '@shortcode' ) {
		return `[${ placement.shortcode }]`;
	}
	const preset = presetsFor( type ).find(
		( p ) => p.hook === placement.hook && p.priority === placement.priority
	);
	if ( preset ) {
		return preset.label;
	}
	return placement.priority === 10
		? placement.hook
		: sprintf(
				/* translators: 1: hook name, 2: priority. */
				__( '%1$s (priority %2$d)', 'hooksmith' ),
				placement.hook,
				placement.priority
			);
}

/**
 * Placements that run before WordPress knows the page (mirror of Conditions::EARLY_HOOKS; the server decides).
 */
export const EARLY_HOOKS = [
	'@root',
	'muplugins_loaded',
	'plugins_loaded',
	'setup_theme',
	'after_setup_theme',
	'set_current_user',
	'init',
	'widgets_init',
	'wp_loaded',
	'parse_request',
	'send_headers',
	'pre_get_posts',
	'admin_init',
	'admin_menu',
	'current_screen',
	'login_init',
	'rest_api_init',
];

export const EARLY_PREFIXES = [ 'wp_ajax_', 'admin_post_', 'rest_' ];

/**
 * Placements that run before WordPress identifies the visitor (mirror of Conditions::WHO_EARLY_HOOKS).
 */
export const WHO_EARLY_HOOKS = [
	'@root',
	'muplugins_loaded',
	'plugins_loaded',
	'setup_theme',
	'after_setup_theme',
];

export const DEFAULT_CONDITIONS = {
	where: 'any',
	who: 'any',
	pages: null,
	urls: null,
};

const conditionsOf = ( c ) => ( { ...DEFAULT_CONDITIONS, ...( c || {} ) } );

/**
 * Whether any condition is set.
 *
 * @param {Object|undefined} c Conditions.
 * @return {boolean} Has conditions.
 */
export function hasConditions( c ) {
	const all = conditionsOf( c );
	return (
		all.where !== 'any' ||
		all.who !== 'any' ||
		all.pages !== null ||
		all.urls !== null
	);
}

const isEarly = ( hook ) =>
	EARLY_HOOKS.includes( hook ) ||
	EARLY_PREFIXES.some( ( prefix ) => hook.startsWith( prefix ) );

const placementLabel = ( hook ) =>
	( {
		'@root': __( 'Root', 'hooksmith' ),
		plugins_loaded: __( 'Plugins loaded', 'hooksmith' ),
		after_setup_theme: __( 'After setup theme', 'hooksmith' ),
		init: __( 'Init', 'hooksmith' ),
	} )[ hook ] || hook;

/**
 * Choices the save would refuse, in the server's words (Conditions::placement_clash; the server decides).
 *
 * @param {Object}   c          Conditions.
 * @param {Object[]} placements Placements.
 * @return {string[]} Errors (at most one, as the server reports the first).
 */
export function conditionErrors( c, placements ) {
	const all = conditionsOf( c );
	const pages = all.pages !== null;
	if ( pages && all.where === 'admin' ) {
		return [
			__(
				"Specific pages can't be used with Admin only: no page is viewed in the admin.",
				'hooksmith'
			),
		];
	}
	for ( const { hook } of placements || [] ) {
		if ( all.who !== 'any' && WHO_EARLY_HOOKS.includes( hook ) ) {
			return [
				sprintf(
					/* translators: %s: placement name. */
					__(
						"Logged in / Logged out can't be used with %s: WordPress hasn't identified the visitor yet. Use Init or a later placement.",
						'hooksmith'
					),
					placementLabel( hook )
				),
			];
		}
		if ( pages && isEarly( hook ) ) {
			return [
				sprintf(
					/* translators: %s: placement name. */
					__(
						"Specific pages can't be used with %s: WordPress doesn't know the page yet. Use a later placement such as Frontend head.",
						'hooksmith'
					),
					placementLabel( hook )
				),
			];
		}
	}
	return [];
}

/**
 * The note for Specific pages on a custom hook the editor can't place in time, or null.
 *
 * @param {Object}   c          Conditions.
 * @param {Object[]} placements Placements.
 * @param {string}   type       Snippet type.
 * @return {string|null} Note.
 */
export function customHookPagesNote( c, placements, type ) {
	if ( conditionsOf( c ).pages === null ) {
		return null;
	}
	const custom = ( placements || [] ).some(
		( { hook } ) =>
			hook &&
			hook !== '@shortcode' &&
			! isEarly( hook ) &&
			! presetsFor( type ).some( ( p ) => p.hook === hook )
	);
	return custom
		? __(
				"If this hook runs before WordPress knows which page is being viewed, Specific pages won't match.",
				'hooksmith'
			)
		: null;
}

/**
 * Why Save is off: a ticked list with nothing in it. Null when saving is allowed.
 *
 * @param {Object} c Conditions.
 * @return {string|null} Hint.
 */
export function saveBlocked( c ) {
	const all = conditionsOf( c );
	if ( Array.isArray( all.pages ) && all.pages.length === 0 ) {
		return __( 'Choose at least one page', 'hooksmith' );
	}
	if ( Array.isArray( all.urls ) && all.urls.length === 0 ) {
		return __( 'Add at least one URL rule', 'hooksmith' );
	}
	return null;
}

/**
 * Whether to show the page-cache warning: only for Logged in / Logged out.
 *
 * @param {Object} c Conditions.
 * @return {boolean} Show.
 */
export function showCacheWarning( c ) {
	return conditionsOf( c ).who !== 'any';
}

/**
 * URL rules from the box: one per line, trimmed, blank lines dropped. The server normalizes them.
 *
 * @param {string} text Box text.
 * @return {string[]} Rules.
 */
export function urlsFromText( text ) {
	return String( text || '' )
		.split( /\r?\n/ )
		.map( ( line ) => line.trim() )
		.filter( Boolean );
}

/**
 * The box text for saved rules.
 *
 * @param {string[]|null} urls Rules.
 * @return {string} Text.
 */
export function urlsToText( urls ) {
	return ( urls || [] ).join( '\n' );
}
