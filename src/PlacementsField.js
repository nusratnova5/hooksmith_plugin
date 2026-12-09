/**
 * Placement rows: preset, custom hook, priority, shortcode.
 */
import { __ } from '@wordpress/i18n';
import { Button, SelectControl, TextControl } from '@wordpress/components';
import { presetsFor } from './utils';

function presetIndex( presets, placement ) {
	const exact = presets.findIndex(
		( p ) => p.hook === placement.hook && p.priority === placement.priority
	);
	if ( exact !== -1 ) {
		return exact;
	}
	const byHook = presets.findIndex( ( p ) => p.hook === placement.hook );
	return byHook !== -1
		? byHook
		: presets.findIndex( ( p ) => p.hook === '@custom' );
}

export default function PlacementsField( { type, value, onChange } ) {
	const presets = presetsFor( type );

	const update = ( index, changes ) =>
		onChange(
			value.map( ( p, i ) => ( i === index ? { ...p, ...changes } : p ) )
		);

	return (
		<fieldset className="hksm-placements">
			<legend>{ __( 'Placements', 'hooksmith' ) }</legend>
			{ value.map( ( placement, index ) => {
				const selected = presetIndex( presets, placement );
				const isCustom = presets[ selected ]?.hook === '@custom';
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
							onClick={ () =>
								onChange(
									value.filter( ( p, i ) => i !== index )
								)
							}
						/>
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
