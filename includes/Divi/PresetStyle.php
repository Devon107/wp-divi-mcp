<?php
/**
 * Which attributes of a module are style, and so belong in a preset.
 *
 * Pure PHP, no WordPress dependency.
 *
 * @package WPDM
 */

namespace WPDM\Divi;

/**
 * Works on attributes as nested arrays and on Divi's own map of each module's settings,
 * Conversion::get_preset_attrs_mapping(): {key: {attrName, subName?, preset}}, where preset
 * names the parts of a preset that hold the setting: style, html, script or content.
 *
 * A value sits at attrName.<breakpoint>.<state>[.subName], or below it.
 */
final class PresetStyle {

	/** Empty lists that Divi keeps, because they cancel the value of a larger screen. */
	const EMPTY_VALUES = '/(^|\.)(font\.[^.]+\.[^.]+\.style|sizing\.[^.]+\.[^.]+\.size|layout\.[^.]+\.value\.(loopLayoutRules|gridOffsetRules)\.rules|decoration\.background\.[^.]+\.[^.]+\.(mask|pattern)\.transform)$/';

	/**
	 * Settings that look like style to a person, although Divi applies them with HTML or scripts:
	 * text and module alignment, light or dark text, animation, scroll effects, sticky position
	 * and background video.
	 */
	const RENDERED = '/(?:\.advanced\.(?:text\.text|text|alignment)(?:__(?:orientation|color))?|\.decoration\.(?:animation|scroll|sticky)(?:__.*)?|\.decoration\.background__video.*)\z/';

	/**
	 * Split attributes into the parts of a preset.
	 *
	 * @param array $attrs Module attributes.
	 * @param array $map   Divi's map for the module.
	 * @return array{attrs: array, styleAttrs: array, renderAttrs: array, left_out: string[]}
	 */
	public static function split( array $attrs, array $map ): array {
		$out = array(
			'attrs'       => array(),
			'styleAttrs'  => array(),
			'renderAttrs' => array(),
			'left_out'    => array(),
		);
		foreach ( self::leaves( $attrs ) as list( $keys, $value ) ) {
			$parts = self::parts( implode( '.', $keys ), $map );
			if ( ! $parts ) {
				$out['left_out'][] = implode( '.', $keys );
				continue;
			}
			self::put( $out['attrs'], $keys, $value );
			foreach ( $parts as $part ) {
				self::put( $out[ $part ], $keys, $value );
			}
		}
		return $out;
	}

	/**
	 * @param string $path Path of one value.
	 * @param array  $map  Divi's map for the module.
	 * @return bool Whether the value may not go into a preset.
	 */
	public static function refused_path( string $path, array $map ): bool {
		return ! self::parts( $path, $map );
	}

	/**
	 * Paths of the values in some attributes. A list is one value; empty objects have none, and
	 * neither do empty lists, except the ones in EMPTY_VALUES.
	 *
	 * @param array $attrs Attributes.
	 * @return string[]
	 */
	public static function paths( array $attrs ): array {
		$out = array();
		foreach ( self::leaves( $attrs ) as $leaf ) {
			$out[] = implode( '.', $leaf[0] );
		}
		return $out;
	}

	/**
	 * Remove values, and the objects that this leaves empty.
	 *
	 * @param array    $attrs Attributes.
	 * @param string[] $paths Paths; the ones that are not there are ignored.
	 * @return array
	 */
	public static function without( array $attrs, array $paths ): array {
		foreach ( $paths as $path ) {
			self::remove( $attrs, explode( '.', $path ) );
		}
		return $attrs;
	}

	/**
	 * Give a preset new attributes. Only the parts that hold a changed value change, so whatever
	 * else Divi stored in the preset stays where it was.
	 *
	 * @param array $current Preset, or an empty array for a new one.
	 * @param array $attrs   All of its new attributes.
	 * @param array $map     Divi's map for the module.
	 * @return array{attrs: array, styleAttrs: array, renderAttrs: array}
	 */
	public static function update( array $current, array $attrs, array $map ): array {
		$old     = self::by_path( (array) ( $current['attrs'] ?? array() ) );
		$changed = array();
		$gone    = array_keys( array_diff_key( $old, self::by_path( $attrs ) ) );
		foreach ( self::leaves( $attrs ) as list( $keys, $value ) ) {
			$path = implode( '.', $keys );
			if ( ! array_key_exists( $path, $old ) || $old[ $path ] !== $value ) {
				self::put( $changed, $keys, $value );
				$gone[] = $path;
			}
		}
		$split = self::split( $changed, $map );
		$out   = array();
		foreach ( array( 'attrs', 'styleAttrs', 'renderAttrs' ) as $part ) {
			$out[ $part ] = self::without( (array) ( $current[ $part ] ?? array() ), $gone );
			foreach ( self::leaves( $split[ $part ] ) as list( $keys, $value ) ) {
				self::put( $out[ $part ], $keys, $value );
			}
		}
		return $out;
	}

	/**
	 * Paths whose value is not the same in both; missing counts as different.
	 *
	 * @param array $a Attributes.
	 * @param array $b Attributes.
	 * @return string[]
	 */
	public static function changes( array $a, array $b ): array {
		$a   = self::by_path( $a );
		$b   = self::by_path( $b );
		$out = array_keys( array_diff_key( $b, $a ) );
		foreach ( $a as $path => $value ) {
			if ( ! array_key_exists( $path, $b ) || $b[ $path ] !== $value ) {
				$out[] = $path;
			}
		}
		return $out;
	}

	/**
	 * @param array $attrs Attributes.
	 * @return array Path => value.
	 */
	private static function by_path( array $attrs ): array {
		$out = array();
		foreach ( self::leaves( $attrs ) as $leaf ) {
			$out[ implode( '.', $leaf[0] ) ] = $leaf[1];
		}
		return $out;
	}

	/**
	 * Parts of a preset that hold a value: styleAttrs and/or renderAttrs; none = not style.
	 *
	 * @param string $path Path of the value.
	 * @param array  $map  Map.
	 * @return string[]
	 */
	private static function parts( string $path, array $map ): array {
		$best   = 0;
		$preset = array();
		foreach ( $map as $entry ) {
			$name = (string) ( $entry['attrName'] ?? '' );
			$sub  = (string) ( $entry['subName'] ?? '' );
			$size = strlen( $name ) + strlen( $sub );
			if ( '' === $name || $size <= $best || 0 !== strpos( $path . '.', $name . '.' ) || false !== strpos( $name . '.', '.innerContent.' ) ) {
				continue;
			}
			if ( '' !== $sub ) {
				// After the attribute name: breakpoint, state, then the setting.
				$rest = explode( '.', substr( $path, strlen( $name ) + 1 ), 3 );
				if ( ! isset( $rest[2] ) || 0 !== strpos( $rest[2] . '.', $sub . '.' ) ) {
					continue;
				}
			}
			$best   = $size;
			$preset = array();
			$types  = (array) ( $entry['preset'] ?? array() );
			if ( in_array( 'style', $types, true ) ) {
				$preset[] = 'styleAttrs';
			}
			if ( array_intersect( array( 'html', 'script' ), $types ) && ( $preset || preg_match( self::RENDERED, $name . ( '' === $sub ? '' : '__' . $sub ) ) ) ) {
				$preset[] = 'renderAttrs';
			}
		}
		return $preset;
	}

	/**
	 * @param array    $node Attributes.
	 * @param string[] $keys Keys of $node.
	 * @return array[] List of [keys, value].
	 */
	private static function leaves( array $node, array $keys = array() ): array {
		$out = array();
		foreach ( $node as $key => $value ) {
			$path = array_merge( $keys, array( (string) $key ) );
			if ( array() === $value ) {
				if ( preg_match( self::EMPTY_VALUES, implode( '.', $path ) ) ) {
					$out[] = array( $path, $value );
				}
				continue;
			}
			if ( is_array( $value ) && array_values( $value ) !== $value ) {
				$out = array_merge( $out, self::leaves( $value, $path ) );
			} else {
				$out[] = array( $path, $value );
			}
		}
		return $out;
	}

	private static function put( array &$node, array $keys, $value ): void {
		foreach ( $keys as $key ) {
			$node = &$node[ $key ];
		}
		$node = $value;
	}

	/**
	 * @param array    $node Attributes, changed in place.
	 * @param string[] $keys Path.
	 * @return void
	 */
	private static function remove( array &$node, array $keys ): void {
		$key = array_shift( $keys );
		if ( ! array_key_exists( $key, $node ) ) {
			return;
		}
		if ( ! $keys ) {
			unset( $node[ $key ] );
		} elseif ( is_array( $node[ $key ] ) && $node[ $key ] ) {
			self::remove( $node[ $key ], $keys );
			if ( ! $node[ $key ] ) {
				unset( $node[ $key ] );
			}
		}
	}

	private function __construct() {}
}
