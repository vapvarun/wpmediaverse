<?php
/**
 * MVS_CSS -- Server-side CSS generation for dynamic blocks.
 *
 * Mirrors the Pro counterpart at
 * `wpmediaverse-pro/includes/Blocks/MVS_CSS.php`. Both plugins share the
 * same `mvs` prefix and the same `.mvs-block-{uniqueId}` selector
 * convention, so a single `<style id="mvs-block-styles">` block in
 * `wp_footer` carries CSS for every Wbcom block on the page regardless of
 * which plugin emitted it.
 *
 * Originally ported from wbcom-essential v4.5.0
 * `plugins/gutenberg/includes/class-wbe-css.php`.
 *
 * @package WPMediaVerse
 */

namespace WPMediaVerse\Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * Per-instance CSS generator + collector.
 */
class MVS_CSS {

	/**
	 * Collected CSS rules per page load, keyed by block uniqueId so the
	 * same uniqueId rendered twice on a page only generates one style block.
	 *
	 * @var array<string, string>
	 */
	private static $styles = array();

	/**
	 * Hide-on toggle => the screen widths it hides the block at (desktop from 1025, tablet 768 to 1024, mobile to 767).
	 */
	private const HIDE_RANGES = array(
		'hideOnDesktop' => '(min-width: 1025px)',
		'hideOnTablet'  => '(min-width: 768px) and (max-width: 1024px)',
		'hideOnMobile'  => '(max-width: 767px)',
	);

	/**
	 * A CSS length unit from block attributes, or the default.
	 *
	 * Block attributes are author-controlled strings that land inside a <style>
	 * element, so an unvalidated unit closed the block and opened a <script>:
	 * "px} </style><script>...". Anyone who can edit post content could store it,
	 * and it ran for every visitor of that page, admins included. An allowlist is
	 * the whole fix - there are seven legal units and none of them need escaping.
	 *
	 * @since 2.5.1
	 *
	 * @param mixed  $raw     Attribute value as supplied by the block.
	 * @param string $default Unit to fall back to.
	 * @return string
	 */
	private static function unit( $raw, string $default = 'px' ): string {
		$mvs_unit = is_string( $raw ) ? strtolower( trim( $raw ) ) : '';

		return in_array( $mvs_unit, array( 'px', 'em', 'rem', '%', 'vh', 'vw', 'pt' ), true ) ? $mvs_unit : $default;
	}

	/**
	 * A text-valued style attribute, or '' when it is not a legal value.
	 *
	 * The same break-out class as unit(): these went through
	 * sanitize_text_field() only, which keeps ; { } and url(, so an Author could
	 * store `a;} body{display:none}` and blank every page the block appeared on
	 * (QA, 2.6.0). Each kind now has its own allowlist or shape.
	 *
	 * @since 2.6.0
	 *
	 * @param string $kind font-weight | text-transform | color | font-family.
	 * @param mixed  $raw  Attribute value as supplied by the block.
	 * @return string
	 */
	private static function style_value( string $kind, $raw ): string {
		$mvs_value = is_scalar( $raw ) ? trim( (string) $raw ) : '';

		switch ( $kind ) {
			case 'font-weight':
				return (bool) preg_match( '/^(normal|bold|lighter|bolder|[1-9]00)$/', $mvs_value ) ? $mvs_value : '';
			case 'text-transform':
				return in_array( $mvs_value, array( 'none', 'uppercase', 'lowercase', 'capitalize' ), true ) ? $mvs_value : '';
			case 'color':
				return (bool) preg_match( '/^(#[0-9a-f]{3,8}|(rgb|rgba|hsl|hsla)\([0-9.,%\s\/]+\)|var\(--[a-z0-9_-]+\)|[a-z]+)$/i', $mvs_value ) ? $mvs_value : '';
			case 'font-family':
				if ( preg_match( '/^var\(--[a-z0-9_-]+\)$/i', $mvs_value ) ) {
					return $mvs_value;
				}
				// Family names: letters, digits, spaces, commas, quotes, hyphens.
				return trim( (string) preg_replace( '/[^a-z0-9 ,\'"_-]/i', '', $mvs_value ) );
		}

		return '';
	}

	/**
	 * One device's font-size declaration, with its --mvs-font-size variable.
	 *
	 * A block's buttons and fields keep their own size and weight through the browser's form styles,
	 * so they read the --mvs-* variables instead (font-size as a share of the block size), and fall
	 * back to their usual look when nothing is set.
	 *
	 * @param array<string, mixed> $attrs Block attributes.
	 * @param string               $key   fontSize, fontSizeTablet or fontSizeMobile.
	 * @return string[] The declaration, or none when the size is not set.
	 */
	private static function font_size_rule( $attrs, string $key ): array {
		if ( ! isset( $attrs[ $key ] ) || '' === $attrs[ $key ] ) {
			return array();
		}
		$unit = self::unit( $attrs['fontSizeUnit'] ?? '', 'px' );
		return array( sprintf( 'font-size: %1$s%2$s; --mvs-font-size: %1$s%2$s;', floatval( $attrs[ $key ] ), $unit ) );
	}

	/**
	 * Generate scoped CSS for a block instance.
	 *
	 * @param string               $unique_id Block unique ID.
	 * @param array<string, mixed> $attrs     Block attributes.
	 * @return string CSS string.
	 */
	public static function generate( $unique_id, $attrs ) {
		if ( empty( $unique_id ) || ! is_scalar( $unique_id ) ) {
			// A non-scalar id reached sanitize_html_class() and emitted a PHP
			// "Array to string conversion" warning plus a .mvs-block-Array
			// selector. No render path passes one, but a block attribute is
			// author-controlled and this is cheaper than trusting that. 2.5.1.
			return '';
		}

		$selector = '.mvs-block-' . sanitize_html_class( (string) $unique_id );
		$desktop  = array();
		$tablet   = array();
		$mobile   = array();

		// Padding.
		if ( ! empty( $attrs['padding'] ) && is_array( $attrs['padding'] ) ) {
			$unit      = self::unit( $attrs['paddingUnit'] ?? '', 'px' );
			$p         = $attrs['padding'];
			$desktop[] = sprintf(
				'padding: %s%s %s%s %s%s %s%s;',
				absint( $p['top'] ?? 0 ),
				$unit,
				absint( $p['right'] ?? 0 ),
				$unit,
				absint( $p['bottom'] ?? 0 ),
				$unit,
				absint( $p['left'] ?? 0 ),
				$unit
			);
		}

		if ( ! empty( $attrs['paddingTablet'] ) && is_array( $attrs['paddingTablet'] ) ) {
			$unit      = self::unit( $attrs['paddingUnit'] ?? '', 'px' );
			$p        = $attrs['paddingTablet'];
			$tablet[] = sprintf(
				'padding: %s%s %s%s %s%s %s%s;',
				absint( $p['top'] ?? 0 ),
				$unit,
				absint( $p['right'] ?? 0 ),
				$unit,
				absint( $p['bottom'] ?? 0 ),
				$unit,
				absint( $p['left'] ?? 0 ),
				$unit
			);
		}

		if ( ! empty( $attrs['paddingMobile'] ) && is_array( $attrs['paddingMobile'] ) ) {
			$unit      = self::unit( $attrs['paddingUnit'] ?? '', 'px' );
			$p        = $attrs['paddingMobile'];
			$mobile[] = sprintf(
				'padding: %s%s %s%s %s%s %s%s;',
				absint( $p['top'] ?? 0 ),
				$unit,
				absint( $p['right'] ?? 0 ),
				$unit,
				absint( $p['bottom'] ?? 0 ),
				$unit,
				absint( $p['left'] ?? 0 ),
				$unit
			);
		}

		// Margin.
		if ( ! empty( $attrs['margin'] ) && is_array( $attrs['margin'] ) ) {
			$unit      = self::unit( $attrs['marginUnit'] ?? '', 'px' );
			$m         = $attrs['margin'];
			$desktop[] = sprintf(
				'margin: %s%s %s%s %s%s %s%s;',
				intval( $m['top'] ?? 0 ),
				$unit,
				intval( $m['right'] ?? 0 ),
				$unit,
				intval( $m['bottom'] ?? 0 ),
				$unit,
				intval( $m['left'] ?? 0 ),
				$unit
			);
		}

		if ( ! empty( $attrs['marginTablet'] ) && is_array( $attrs['marginTablet'] ) ) {
			$unit      = self::unit( $attrs['marginUnit'] ?? '', 'px' );
			$m        = $attrs['marginTablet'];
			$tablet[] = sprintf(
				'margin: %s%s %s%s %s%s %s%s;',
				intval( $m['top'] ?? 0 ),
				$unit,
				intval( $m['right'] ?? 0 ),
				$unit,
				intval( $m['bottom'] ?? 0 ),
				$unit,
				intval( $m['left'] ?? 0 ),
				$unit
			);
		}

		if ( ! empty( $attrs['marginMobile'] ) && is_array( $attrs['marginMobile'] ) ) {
			$unit      = self::unit( $attrs['marginUnit'] ?? '', 'px' );
			$m        = $attrs['marginMobile'];
			$mobile[] = sprintf(
				'margin: %s%s %s%s %s%s %s%s;',
				intval( $m['top'] ?? 0 ),
				$unit,
				intval( $m['right'] ?? 0 ),
				$unit,
				intval( $m['bottom'] ?? 0 ),
				$unit,
				intval( $m['left'] ?? 0 ),
				$unit
			);
		}

		// Border radius.
		if ( ! empty( $attrs['borderRadius'] ) && is_array( $attrs['borderRadius'] ) ) {
			$unit      = self::unit( $attrs['borderRadiusUnit'] ?? '', 'px' );
			$r         = $attrs['borderRadius'];
			$desktop[] = sprintf(
				'border-radius: %s%s %s%s %s%s %s%s;',
				absint( $r['top'] ?? 0 ),
				$unit,
				absint( $r['right'] ?? 0 ),
				$unit,
				absint( $r['bottom'] ?? 0 ),
				$unit,
				absint( $r['left'] ?? 0 ),
				$unit
			);
		}

		// Box shadow.
		if ( ! empty( $attrs['boxShadow'] ) ) {
			$h = intval( $attrs['shadowHorizontal'] ?? 0 );
			$v = intval( $attrs['shadowVertical'] ?? 4 );
			$b = absint( $attrs['shadowBlur'] ?? 8 );
			$s = intval( $attrs['shadowSpread'] ?? 0 );
			$c = self::style_value( 'color', $attrs['shadowColor'] ?? '' );
			$c = '' !== $c ? $c : 'rgba(0,0,0,0.12)';

			$desktop[] = sprintf( 'box-shadow: %dpx %dpx %dpx %dpx %s;', $h, $v, $b, $s, $c );
		}

		// Font size (responsive). Each typography value is also set as a --mvs-* variable: see font_size_rule().
		$desktop = array_merge( $desktop, self::font_size_rule( $attrs, 'fontSize' ) );
		$tablet  = array_merge( $tablet, self::font_size_rule( $attrs, 'fontSizeTablet' ) );
		$mobile  = array_merge( $mobile, self::font_size_rule( $attrs, 'fontSizeMobile' ) );

		// Font family.
		$mvs_font_family = self::style_value( 'font-family', $attrs['fontFamily'] ?? '' );
		if ( '' !== $mvs_font_family ) {
			$desktop[] = sprintf( 'font-family: %s;', $mvs_font_family );
		}

		// Font weight.
		$mvs_font_weight = self::style_value( 'font-weight', $attrs['fontWeight'] ?? '' );
		if ( '' !== $mvs_font_weight ) {
			$desktop[] = sprintf( 'font-weight: %1$s; --mvs-font-weight: %1$s;', $mvs_font_weight );
		}

		// Line height.
		if ( isset( $attrs['lineHeight'] ) && '' !== $attrs['lineHeight'] ) {
			// Unitless line-height is legal CSS, so '' is the default here.
			$unit      = self::unit( $attrs['lineHeightUnit'] ?? '', '' );
			$desktop[] = sprintf( 'line-height: %s%s;', floatval( $attrs['lineHeight'] ), $unit );
		}

		// Letter spacing.
		if ( isset( $attrs['letterSpacing'] ) && '' !== $attrs['letterSpacing'] ) {
			$desktop[] = sprintf( 'letter-spacing: %1$spx; --mvs-letter-spacing: %1$spx;', floatval( $attrs['letterSpacing'] ) );
		}

		// Text transform.
		$mvs_text_transform = self::style_value( 'text-transform', $attrs['textTransform'] ?? '' );
		if ( '' !== $mvs_text_transform ) {
			$desktop[] = sprintf( 'text-transform: %1$s; --mvs-text-transform: %1$s;', $mvs_text_transform );
		}

		return self::rules( $selector, $desktop, $tablet, $mobile ) . self::hide_rules( $selector, $attrs );
	}

	/**
	 * Write the collected declarations as CSS: desktop first, then the tablet and mobile media queries.
	 *
	 * @param string   $selector Block selector.
	 * @param string[] $desktop  Desktop declarations.
	 * @param string[] $tablet   Tablet declarations.
	 * @param string[] $mobile   Mobile declarations.
	 * @return string
	 */
	private static function rules( string $selector, array $desktop, array $tablet, array $mobile ): string {
		$css = '';

		if ( ! empty( $desktop ) ) {
			$css .= $selector . " {\n  " . implode( "\n  ", $desktop ) . "\n}\n";
		}

		if ( ! empty( $tablet ) ) {
			$css .= "@media (max-width: 1024px) {\n  " . $selector . " {\n    " . implode( "\n    ", $tablet ) . "\n  }\n}\n";
		}

		if ( ! empty( $mobile ) ) {
			$css .= "@media (max-width: 767px) {\n  " . $selector . " {\n    " . implode( "\n    ", $mobile ) . "\n  }\n}\n";
		}

		return $css;
	}

	/**
	 * The block's Hide on Desktop / Tablet / Mobile toggles as CSS.
	 *
	 * @param string               $selector Block selector.
	 * @param array<string, mixed> $attrs    Block attributes.
	 * @return string
	 */
	private static function hide_rules( string $selector, $attrs ): string {
		$css = '';

		// Hide on Desktop / Tablet / Mobile, at the same three ranges as the spacing above. Written here, for this
		// block only, so every Free and Pro block that writes its CSS through MVS_CSS honours the toggle.
		foreach ( self::HIDE_RANGES as $flag => $media ) {
			if ( ! empty( $attrs[ $flag ] ) ) {
				$css .= '@media ' . $media . " {\n  " . $selector . " {\n    display: none !important;\n  }\n}\n";
			}
		}

		return $css;
	}

	/**
	 * Add block CSS to the page collection.
	 *
	 * @param string               $unique_id Block unique ID.
	 * @param array<string, mixed> $attrs     Block attributes.
	 */
	public static function add( $unique_id, $attrs ) {
		$css = self::generate( $unique_id, $attrs );
		if ( $css ) {
			self::$styles[ $unique_id ] = $css;
		}
	}

	/**
	 * Output all collected CSS in the footer.
	 *
	 * Printed as inline style on the `mvs-block-styles` handle, which WordPress prints with the late (footer)
	 * styles. Pro's blocks add their rules through this same collector, so one block carries both.
	 */
	public static function output() {
		if ( empty( self::$styles ) ) {
			return;
		}

		// Belt and braces: values are allowlisted or absint()ed on the way in, and
		// no selector this generator emits contains an angle bracket, so stripping
		// them here closes the whole "break out of <style>" class rather than the
		// instances known today.
		// A footer-enqueued handle prints with the late styles. Free and Pro share the handle: the second
		// registration is ignored and its rules are appended, so there is still one block per page.
		wp_register_style( 'mvs-block-styles', false, array(), MVS_VERSION );
		wp_enqueue_style( 'mvs-block-styles' );
		wp_add_inline_style( 'mvs-block-styles', str_replace( array( '<', '>' ), '', implode( "\n", self::$styles ) ) );
	}

	/**
	 * Initialize -- hook CSS output to footer.
	 */
	public static function init() {
		add_action( 'wp_footer', array( __CLASS__, 'output' ) );
	}
}
