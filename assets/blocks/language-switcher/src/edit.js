import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { PanelBody, SelectControl, ToggleControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

export default function Edit( { attributes, setAttributes } ) {
	const { show = 'native', flags, style, hideCurrent = false } = attributes;
	const blockProps = useBlockProps( {
		className: 'wakalang-switcher-block-editor',
	} );

	return (
		<>
			<InspectorControls>
				<PanelBody title={ __( 'Language Switcher', 'wakalang' ) }>
					<SelectControl
						label={ __( 'Label display', 'wakalang' ) }
						value={ show }
						options={ [
							{
								label: __( 'Native name', 'wakalang' ),
								value: 'native',
							},
							{ label: __( 'Name', 'wakalang' ), value: 'name' },
							{
								label: __( 'Language code', 'wakalang' ),
								value: 'code',
							},
						] }
						onChange={ ( value ) =>
							setAttributes( { show: value } )
						}
					/>
					<SelectControl
						label={ __( 'Flag display', 'wakalang' ) }
						value={ flags ?? '' }
						options={ [
							{
								label: __( 'Use site setting', 'wakalang' ),
								value: '',
							},
							{
								label: __( 'Language name only', 'wakalang' ),
								value: 'name',
							},
							{
								label: __( 'Flag only', 'wakalang' ),
								value: 'flag',
							},
							{
								label: __( 'Flag and name', 'wakalang' ),
								value: 'flag_and_name',
							},
						] }
						onChange={ ( value ) =>
							setAttributes( { flags: value || undefined } )
						}
					/>
					<SelectControl
						label={ __( 'Switcher style', 'wakalang' ) }
						value={ style ?? '' }
						options={ [
							{
								label: __( 'Use site setting', 'wakalang' ),
								value: '',
							},
							{ label: __( 'List', 'wakalang' ), value: 'list' },
							{
								label: __( 'Dropdown', 'wakalang' ),
								value: 'dropdown',
							},
						] }
						onChange={ ( value ) =>
							setAttributes( { style: value || undefined } )
						}
					/>
					<ToggleControl
						label={ __( 'Hide current language', 'wakalang' ) }
						checked={ hideCurrent }
						onChange={ ( value ) =>
							setAttributes( { hideCurrent: value } )
						}
					/>
				</PanelBody>
			</InspectorControls>
			<div { ...blockProps }>
				<strong>{ __( 'Language Switcher', 'wakalang' ) }</strong>
				<p>
					{ __(
						'The switcher is rendered on the front end using the current page language.',
						'wakalang'
					) }
				</p>
			</div>
		</>
	);
}
