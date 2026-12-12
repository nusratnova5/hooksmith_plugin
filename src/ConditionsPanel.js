/**
 * Conditions: where, who, specific pages and specific URLs. The server checks every choice again on save.
 */
import { __, sprintf } from '@wordpress/i18n';
import { useEffect, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	CheckboxControl,
	Notice,
	RadioControl,
	TextareaControl,
	TextControl,
} from '@wordpress/components';
import {
	DEFAULT_CONDITIONS,
	conditionErrors,
	customHookPagesNote,
	showCacheWarning,
	urlsFromText,
	urlsToText,
} from './utils';

const same = ( a, b ) => JSON.stringify( a ) === JSON.stringify( b );

function PagePicker( { pages, onAdd } ) {
	const [ term, setTerm ] = useState( '' );
	const [ results, setResults ] = useState( [] );

	useEffect( () => {
		const search = term.trim();
		if ( search.length < 2 ) {
			setResults( [] );
			return;
		}
		let current = true;
		const timer = setTimeout( () => {
			apiFetch( {
				path: `/wp/v2/search?search=${ encodeURIComponent(
					search
				) }&type=post&per_page=20`,
			} )
				.then( ( found ) => current && setResults( found || [] ) )
				.catch( () => current && setResults( [] ) );
		}, 300 );
		return () => {
			current = false;
			clearTimeout( timer );
		};
	}, [ term ] );

	const chosen = new Set(
		pages.filter( ( p ) => p.id ).map( ( p ) => p.id )
	);
	const open = results.filter( ( r ) => ! chosen.has( r.id ) );

	return (
		<div className="hksm-page-picker">
			<TextControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				hideLabelFromVision
				label={ __( 'Search pages…', 'hooksmith' ) }
				placeholder={ __( 'Search pages…', 'hooksmith' ) }
				value={ term }
				onChange={ setTerm }
			/>
			{ open.length > 0 && (
				<ul className="hksm-page-results">
					{ open.map( ( r ) => (
						<li key={ r.id }>
							<Button
								variant="link"
								onClick={ () =>
									onAdd( r.id, r.title || `#${ r.id }` )
								}
							>
								{ r.title || `#${ r.id }` }
								<span className="hksm-page-type">
									{ r.subtype }
								</span>
							</Button>
						</li>
					) ) }
				</ul>
			) }
		</div>
	);
}

function pageLabel( page, labels ) {
	if ( page.missing ) {
		return page.missing.path
			? sprintf(
					/* translators: %s: page path from an imported file. */
					__( 'Page not found: %s', 'hooksmith' ),
					page.missing.path
				)
			: __( '(deleted page)', 'hooksmith' );
	}
	return labels[ page.id ] || `#${ page.id }`;
}

export default function ConditionsPanel( {
	conditions,
	placements,
	type,
	pageLabels,
	onChange,
} ) {
	const c = { ...DEFAULT_CONDITIONS, ...( conditions || {} ) };
	const [ labels, setLabels ] = useState( {} );
	const known = { ...( pageLabels || {} ), ...labels };
	const [ text, setText ] = useState( urlsToText( c.urls ) );

	// Show the server's normalized rules after a save; keep the user's own text while it says the same.
	const urlsKey = JSON.stringify( c.urls );
	useEffect( () => {
		const urls = JSON.parse( urlsKey ) || [];
		setText( ( current ) =>
			same( urlsFromText( current ), urls ) ? current : urlsToText( urls )
		);
	}, [ urlsKey ] );

	const set = ( changes ) => onChange( { ...c, ...changes } );
	const errors = conditionErrors( c, placements );
	const note = customHookPagesNote( c, placements, type );

	return (
		<fieldset className="hksm-conditions">
			<legend>{ __( 'Conditions', 'hooksmith' ) }</legend>

			<RadioControl
				label={ __( 'Where', 'hooksmith' ) }
				help={ __(
					'Where decides when the code runs, not who may run it. AJAX requests count as both. Snippets that handle AJAX or forms must still check permissions and nonces.',
					'hooksmith'
				) }
				selected={ c.where }
				options={ [
					{ label: __( 'Everywhere', 'hooksmith' ), value: 'any' },
					{
						label: __( 'Front end only', 'hooksmith' ),
						value: 'front',
					},
					{ label: __( 'Admin only', 'hooksmith' ), value: 'admin' },
				] }
				onChange={ ( where ) => set( { where } ) }
			/>

			<RadioControl
				label={ __( 'Who', 'hooksmith' ) }
				selected={ c.who }
				options={ [
					{ label: __( 'Everyone', 'hooksmith' ), value: 'any' },
					{ label: __( 'Logged in', 'hooksmith' ), value: 'in' },
					{ label: __( 'Logged out', 'hooksmith' ), value: 'out' },
				] }
				onChange={ ( who ) => set( { who } ) }
			/>
			{ showCacheWarning( c ) && (
				<Notice status="warning" isDismissible={ false }>
					<strong>
						{ __(
							'Page caching can show this to the wrong visitors.',
							'hooksmith'
						) }
					</strong>{ ' ' }
					{ __(
						"If this site uses a full-page cache (a caching plugin, your host's cache, or a CDN), a page built for one visitor can be stored and shown to others. Output meant only for logged-in users can then reach logged-out visitors, or be missing for logged-in ones. Most caches skip logged-in visitors, but check your cache settings. Never rely on this condition alone to hide private information on a cached site.",
						'hooksmith'
					) }
				</Notice>
			) }

			<CheckboxControl
				__nextHasNoMarginBottom
				label={ __( 'Only on specific pages', 'hooksmith' ) }
				checked={ c.pages !== null }
				onChange={ ( on ) => set( { pages: on ? [] : null } ) }
			/>
			{ c.pages !== null && (
				<div className="hksm-condition-body">
					<PagePicker
						pages={ c.pages }
						onAdd={ ( id, label ) => {
							setLabels( ( l ) => ( { ...l, [ id ]: label } ) );
							set( { pages: [ ...c.pages, { id } ] } );
						} }
					/>
					<ul className="hksm-page-chips">
						{ c.pages.map( ( page, i ) => (
							<li
								key={ page.id || `m${ i }` }
								className={
									page.missing ? 'is-missing' : undefined
								}
							>
								{ pageLabel( page, known ) }
								<Button
									size="small"
									icon="no-alt"
									label={ __( 'Remove', 'hooksmith' ) }
									onClick={ () =>
										set( {
											pages: c.pages.filter(
												( _, j ) => j !== i
											),
										} )
									}
								/>
							</li>
						) ) }
					</ul>
				</div>
			) }

			<CheckboxControl
				__nextHasNoMarginBottom
				label={ __( 'Only on specific URLs', 'hooksmith' ) }
				checked={ c.urls !== null }
				onChange={ ( on ) => {
					setText( '' );
					set( { urls: on ? [] : null } );
				} }
			/>
			{ c.urls !== null && (
				<div className="hksm-condition-body">
					<TextareaControl
						__nextHasNoMarginBottom
						hideLabelFromVision
						label={ __( 'Only on specific URLs', 'hooksmith' ) }
						help={ __(
							'One rule per line; * matches anything.',
							'hooksmith'
						) }
						placeholder="/shop/*"
						rows={ 3 }
						value={ text }
						onChange={ ( value ) => {
							setText( value );
							set( { urls: urlsFromText( value ) } );
						} }
					/>
				</div>
			) }

			{ errors.map( ( message ) => (
				<Notice key={ message } status="error" isDismissible={ false }>
					{ message }
				</Notice>
			) ) }
			{ note && (
				<Notice status="info" isDismissible={ false }>
					{ note }
				</Notice>
			) }
		</fieldset>
	);
}
