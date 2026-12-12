/**
 * Placement rows: preset, custom hook, priority, shortcode.
 */
import { __ } from '@wordpress/i18n';
import { useState } from '@wordpress/element';
import {
	Button,
	Notice,
	SelectControl,
	TextControl,
} from '@wordpress/components';
import {
	outputHookError,
	placementHelp,
	presetIndex,
	presetsFor,
} from './utils';

export default function PlacementsField( { type, value, onChange } ) {
	const presets = presetsFor( type );
	// Rows the user switched to "custom hook": typing a preset's hook name must not switch them back.
	const [ customRows, setCustomRows ] = useState( [] );

	const update = ( index, changes ) =>
		onChange(
			value.map( ( p, i ) => ( i === index ? { ...p, ...changes } : p ) )
		);

	return (
		<fieldset className="hksm-placements">
			<legend>{ __( 'Placements', 'hooksmith' ) }</legend>
			{ value.map( ( placement, index ) => {
				const selected = presetIndex(
					presets,
					placement,
					customRows.includes( index )
				);
				const isCustom = presets[ selected ]?.hook === '@custom';
				const refused = outputHookError( type, placement.hook );
				const help = placementHelp( type, placement.hook );
				return (
					<div className="hksm-placement" key={ index }>
						<SelectControl
							__next40pxDefaultSize
							__nextHasNoMarginBottom
							label={ __( 'Where', 'hooksmith' ) }
							value={ String( selected ) }
							options={ presets.map( ( p, i ) => ( {
								label: p.label,
								value: String( i ),
							} ) ) }
							onChange={ ( v ) => {
								const preset = presets[ Number( v ) ];
								setCustomRows( ( rows ) =>
									preset.hook === '@custom'
										? [ ...rows, index ]
										: rows.filter( ( r ) => r !== index )
								);
								update( index, {
									hook:
										preset.hook === '@custom'
											? ''
											: preset.hook,
									priority: preset.priority,
								} );
							} }
						/>
						{ isCustom && (
							<TextControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								label={ __( 'Hook name', 'hooksmith' ) }
								value={ placement.hook }
								onChange={ ( hook ) =>
									update( index, { hook: hook.trim() } )
								}
							/>
						) }
						{ placement.hook === '@shortcode' ? (
							<TextControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								label={ __( 'Shortcode name', 'hooksmith' ) }
								value={ placement.shortcode }
								onChange={ ( shortcode ) =>
									update( index, {
										shortcode: shortcode.toLowerCase(),
									} )
								}
							/>
						) : (
							placement.hook !== '@root' && (
								<TextControl
									__next40pxDefaultSize
									__nextHasNoMarginBottom
									type="number"
									className="hksm-priority"
									label={ __( 'Priority', 'hooksmith' ) }
									value={ String( placement.priority ) }
									onChange={ ( v ) =>
										update( index, {
											priority: parseInt( v, 10 ) || 0,
										} )
									}
								/>
							)
						) }
						<Button
							__next40pxDefaultSize
							icon="no-alt"
							label={ __( 'Remove placement', 'hooksmith' ) }
							disabled={ value.length < 2 }
							onClick={ () => {
								setCustomRows( ( rows ) =>
									rows
										.filter( ( r ) => r !== index )
										.map( ( r ) =>
											r > index ? r - 1 : r
										)
								);
								onChange(
									value.filter( ( p, i ) => i !== index )
								);
							} }
						/>
						{ refused && (
							<Notice
								className="hksm-placement-help"
								status="error"
								isDismissible={ false }
							>
								{ refused }
							</Notice>
						) }
						{ ! refused && help && (
							<p className="hksm-placement-help description">
								{ help }
							</p>
						) }
					</div>
				);
			} ) }
			<Button
				variant="secondary"
				onClick={ () =>
					onChange( [
						...value,
						{ ...value[ value.length - 1 ], shortcode: '' },
					] )
				}
			>
				{ __( 'Add placement', 'hooksmith' ) }
			</Button>
		</fieldset>
	);
}
