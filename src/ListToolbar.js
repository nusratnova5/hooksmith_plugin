/**
 * Search, filters, sort and "select all" above the snippet list.
 */
import { __, sprintf } from '@wordpress/i18n';
import {
	CheckboxControl,
	SearchControl,
	SelectControl,
} from '@wordpress/components';
import { TYPES } from './utils';
import { UNTAGGED } from './list';

export default function ListToolbar( {
	search,
	onSearch,
	filters,
	onFilters,
	sort,
	onSort,
	folders,
	tags,
	shownCount,
	allShownSelected,
	onSelectAll,
} ) {
	const select = ( key, label, options ) => (
		<SelectControl
			__next40pxDefaultSize
			__nextHasNoMarginBottom
			label={ label }
			value={ String( filters[ key ] ) }
			options={ options }
			onChange={ ( value ) =>
				onFilters( { ...filters, [ key ]: value } )
			}
		/>
	);

	return (
		<div className="hksm-toolbar">
			<SearchControl
				__nextHasNoMarginBottom
				label={ __( 'Search snippets', 'hooksmith' ) }
				placeholder={ __( 'Search title, code, tags…', 'hooksmith' ) }
				value={ search }
				onChange={ onSearch }
			/>
			<div className="hksm-filters">
				{ select( 'type', __( 'Type', 'hooksmith' ), [
					{ label: __( 'All types', 'hooksmith' ), value: 'all' },
					...TYPES.map( ( t ) => ( {
						label: t.toUpperCase(),
						value: t,
					} ) ),
				] ) }
				{ select( 'status', __( 'Status', 'hooksmith' ), [
					{ label: __( 'Any status', 'hooksmith' ), value: 'all' },
					{ label: __( 'On', 'hooksmith' ), value: 'on' },
					{ label: __( 'Off', 'hooksmith' ), value: 'off' },
					{ label: __( 'Error', 'hooksmith' ), value: 'error' },
				] ) }
				{ select( 'folder', __( 'Folder', 'hooksmith' ), [
					{ label: __( 'All folders', 'hooksmith' ), value: 'all' },
					...folders.map( ( f ) => ( {
						label: f.name,
						value: String( f.id ),
					} ) ),
					{ label: __( 'No folder', 'hooksmith' ), value: '0' },
				] ) }
				{ select( 'tag', __( 'Tag', 'hooksmith' ), [
					{ label: __( 'All tags', 'hooksmith' ), value: 'all' },
					...tags.map( ( t ) => ( { label: t, value: t } ) ),
					{ label: __( 'Untagged', 'hooksmith' ), value: UNTAGGED },
				] ) }
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Sort', 'hooksmith' ) }
					value={ sort }
					options={ [
						{ label: __( 'Name', 'hooksmith' ), value: 'name' },
						{
							label: __( 'Last modified', 'hooksmith' ),
							value: 'modified',
						},
					] }
					onChange={ onSort }
				/>
			</div>
			<CheckboxControl
				__nextHasNoMarginBottom
				label={ sprintf(
					/* translators: %d: number of snippets shown. */
					__( 'Select all (%d shown)', 'hooksmith' ),
					shownCount
				) }
				checked={ shownCount > 0 && allShownSelected }
				disabled={ shownCount === 0 }
				onChange={ onSelectAll }
			/>
		</div>
	);
}
