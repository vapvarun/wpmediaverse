/**
 * Typography for a block: size per device, weight, line height, letter
 * spacing and case. MVS_CSS::generate() writes them on the block wrapper,
 * where they reach the text that inherits its size (body text, captions);
 * headings and labels with a fixed size keep it.
 */
import { __ } from '@wordpress/i18n';
import {
	SelectControl,
	__experimentalNumberControl as NumberControl,
	Flex,
	FlexItem,
} from '@wordpress/components';

import ResponsiveControl from './ResponsiveControl';

const SIZE_KEYS = {
	Desktop: 'fontSize',
	Tablet: 'fontSizeTablet',
	Mobile: 'fontSizeMobile',
};

const toNumber = ( val ) =>
	val !== '' && val !== undefined ? Number( val ) : undefined;

export default function TypographyControl( { attributes, setAttributes } ) {
	const {
		fontSizeUnit = 'px',
		fontWeight,
		lineHeight,
		letterSpacing,
		textTransform,
	} = attributes;

	return (
		<>
			<ResponsiveControl label={ __( 'Font Size', 'wpmediaverse' ) }>
				{ ( device ) => {
					const key = SIZE_KEYS[ device ] || 'fontSize';
					return (
						<Flex align="flex-end" gap={ 2 }>
							<FlexItem isBlock>
								<NumberControl
									label={ __( 'Size', 'wpmediaverse' ) }
									hideLabelFromVision
									value={ attributes[ key ] ?? '' }
									onChange={ ( val ) =>
										setAttributes( {
											[ key ]: toNumber( val ),
										} )
									}
									min={ 0 }
									max={ 200 }
								/>
							</FlexItem>
							<FlexItem>
								<SelectControl
									label={ __( 'Unit', 'wpmediaverse' ) }
									hideLabelFromVision
									value={ fontSizeUnit }
									options={ [
										{ label: 'px', value: 'px' },
										{ label: 'em', value: 'em' },
										{ label: 'rem', value: 'rem' },
									] }
									onChange={ ( val ) =>
										setAttributes( { fontSizeUnit: val } )
									}
									__nextHasNoMarginBottom
								/>
							</FlexItem>
						</Flex>
					);
				} }
			</ResponsiveControl>
			<SelectControl
				label={ __( 'Weight', 'wpmediaverse' ) }
				value={ fontWeight || '' }
				options={ [
					{ label: __( 'Default', 'wpmediaverse' ), value: '' },
					...[ '300', '400', '500', '600', '700', '800' ].map(
						( w ) => ( { label: w, value: w } )
					),
				] }
				onChange={ ( val ) => setAttributes( { fontWeight: val } ) }
				__nextHasNoMarginBottom
			/>
			<Flex align="flex-end" gap={ 2 }>
				<FlexItem isBlock>
					<NumberControl
						label={ __( 'Line Height', 'wpmediaverse' ) }
						value={ lineHeight ?? '' }
						onChange={ ( val ) =>
							setAttributes( { lineHeight: toNumber( val ) } )
						}
						min={ 0 }
						max={ 10 }
						step={ 0.1 }
					/>
				</FlexItem>
				<FlexItem isBlock>
					<NumberControl
						label={ __( 'Letter Spacing (px)', 'wpmediaverse' ) }
						value={ letterSpacing ?? '' }
						onChange={ ( val ) =>
							setAttributes( { letterSpacing: toNumber( val ) } )
						}
						min={ -5 }
						max={ 20 }
						step={ 0.1 }
					/>
				</FlexItem>
			</Flex>
			<SelectControl
				label={ __( 'Letter Case', 'wpmediaverse' ) }
				value={ textTransform || '' }
				options={ [
					{ label: __( 'Default', 'wpmediaverse' ), value: '' },
					{
						label: __( 'Uppercase', 'wpmediaverse' ),
						value: 'uppercase',
					},
					{
						label: __( 'Lowercase', 'wpmediaverse' ),
						value: 'lowercase',
					},
					{
						label: __( 'Capitalize', 'wpmediaverse' ),
						value: 'capitalize',
					},
					{ label: __( 'None', 'wpmediaverse' ), value: 'none' },
				] }
				onChange={ ( val ) => setAttributes( { textTransform: val } ) }
				__nextHasNoMarginBottom
			/>
		</>
	);
}
