/**
 * Pure helpers for the Hooksmith admin app.
 */
import { __ } from '@wordpress/i18n';

export const TYPES = [ 'php', 'css', 'js', 'html' ];

const ALL = TYPES;
const WEB = [ 'css', 'js', 'html' ];

/**
 * Placement presets (spec §7.10). `hook` '@custom' means "type a hook name".
 */
export const PRESETS = [
	{
		label: __( 'Root (runs immediately)', 'hooksmith' ),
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
