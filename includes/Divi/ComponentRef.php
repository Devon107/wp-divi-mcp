<?php
/**
 * The block that shows a component (a global item of the Divi Library) on a page.
 *
 * Pure PHP, no WordPress dependency.
 *
 * @package WPDM
 */

namespace WPDM\Divi;

/**
 * Reads and writes `divi/global-layout` blocks.
 *
 * The component's main block lists in `localAttrsMap` the fields that a page may change. The page
 * keeps its values in `localAttrs`. Divi 5.21 uses only the paths in `localAttrOverridePaths`
 * (without that key it takes every mapped value it finds); Divi 5.9 does not know the key and
 * replaces the whole mapped attribute with the one in `localAttrs`. What this class writes means
 * the same in both.
 */
final class ComponentRef {

	const BLOCK = 'divi/global-layout';

	const VALUES = 'localAttrs';

	const PATHS = 'localAttrOverridePaths';

	const MAP = 'localAttrsMap';

	/** Keys that tie a block to a component. */
	const MARKS = array( 'globalModule', 'globalParent', 'globalModuleTemplate', self::MAP, self::VALUES, self::PATHS, 'syncNodeId', 'localModule', 'localChildren', 'blockName' );

	/** What Divi stores about an image file, next to its src. */
	const IMAGE_FILE = array( 'id', 'srcset', 'sizes', 'width', 'height' );

	/**
	 * May a page change this path? Existing references may hold shorter ones, see reads().
	 *
	 * @param string $path Attribute path.
	 * @param array  $map  The component's own fields: list of {attrName, subName?}.
	 * @return bool
	 */
	public static function allowed( string $path, array $map ): bool {
		return null !== self::field( $path, $map );
	}

	/**
	 * The own fields as path patterns, for messages.
	 *
	 * @param array $map Own fields.
	 * @return string[]
	 */
	public static function fields( array $map ): array {
		$out = array();
		foreach ( $map as $entry ) {
			$out[] = $entry['attrName'] . '.<breakpoint>.<state>' . ( '' === self::sub_name( $entry ) ? '' : '.' . self::sub_name( $entry ) );
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * A new block that shows a component.
	 *
	 * @param int       $id         Component id.
	 * @param string    $block_name Its main block.
	 * @param string    $version    Builder version.
	 * @param array     $set        {path: value} for this page.
	 * @param array     $map        Own fields.
	 * @param \stdClass $original   Attributes of the component's main block.
	 * @return string
	 * @throws EditError component_instance, invalid_argument.
	 */
	public static function markup( int $id, string $block_name, string $version, array $set, array $map, \stdClass $original ): string {
		$attrs                 = new \stdClass();
		$attrs->globalModule   = (string) $id;
		$attrs->blockName      = $block_name;
		$attrs->builderVersion = $version;
		if ( $set ) {
			$attrs = self::change( $attrs, $set, array(), $map, $original );
		}
		return '<!-- wp:' . self::BLOCK . ' ' . D5::encode_attrs( $attrs ) . ' /-->';
	}

	/**
	 * The values that a page has of its own.
	 *
	 * @param \stdClass $attrs Attributes of the reference.
	 * @param array     $map   Own fields.
	 * @return array {path: value}, sorted by path.
	 */
	public static function own( \stdClass $attrs, array $map ): array {
		$values = $attrs->{self::VALUES} ?? null;
		if ( ! $values instanceof \stdClass ) {
			return array();
		}
		$paths = $attrs->{self::PATHS} ?? null;
		if ( ! is_array( $paths ) ) {
			$paths = self::inferred( $values, $map );
		}
		$out = array();
		foreach ( $paths as $path ) {
			if ( is_string( $path ) && ! in_array( '', explode( '.', $path ), true ) && self::reads( $path, $map ) ) {
				$value = AttrPath::get( $values, $path );
				if ( null !== $value ) {
					$out[ $path ] = $value;
				}
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Does the page have anything of its own: values, or presets that it adds?
	 *
	 * @param \stdClass $attrs Attributes of the reference.
	 * @param array     $map   Own fields.
	 * @return bool
	 */
	public static function has_own( \stdClass $attrs, array $map ): bool {
		$values = $attrs->{self::VALUES} ?? null;
		return self::own( $attrs, $map ) || ( $values instanceof \stdClass && ( ! empty( $values->localModulePreset ) || self::vars( $values->localGroupPreset ?? null ) || self::vars( $values->localVariableModes ?? null ) ) );
	}

	/**
	 * Change the page's own values.
	 *
	 * @param \stdClass $attrs    Attributes of the reference.
	 * @param array     $set      {path: value}.
	 * @param string[]  $unset    Paths that go back to the component's value.
	 * @param array     $map      Own fields.
	 * @param \stdClass $original Attributes of the component's main block.
	 * @return \stdClass New attributes.
	 * @throws EditError component_instance, unsupported_content, invalid_argument.
	 */
	public static function change( \stdClass $attrs, array $set, array $unset, array $map, \stdClass $original ): \stdClass {
		self::refuse_unusual( $attrs );
		$own = self::own( $attrs, $map );
		foreach ( array_merge( array_map( 'strval', array_keys( $set ) ), array_diff( $unset, array_keys( $own ) ) ) as $path ) {
			if ( ! self::allowed( $path, $map ) ) {
				throw new EditError( self::not_allowed( $path, $map ), 'component_instance', array( 'path' => $path ) );
			}
		}
		foreach ( $unset as $path ) {
			$own = self::without( $own, $path );
		}
		foreach ( $set as $path => $value ) {
			$own = self::with( $own, (string) $path, $value );
		}
		ksort( $own );

		$new    = self::copy( $attrs );
		$values = $new->{self::VALUES} ?? null;
		$values = $values instanceof \stdClass ? $values : new \stdClass();
		foreach ( $map as $entry ) {
			$name = $entry['attrName'];
			$mine = array_filter(
				$own,
				static function ( $path ) use ( $name ) {
					return 0 === strpos( $path . '.', $name . '.' );
				},
				ARRAY_FILTER_USE_KEY
			);
			if ( ! $mine ) {
				self::remove( $values, $name );
				continue;
			}
			// The whole attribute goes in: Divi 5.9 replaces the component's one with it.
			$whole = AttrPath::get( $original, $name );
			AttrPath::set( $values, $name, $whole instanceof \stdClass ? self::copy( $whole ) : new \stdClass() );
			foreach ( $mine as $path => $value ) {
				AttrPath::set( $values, $path, $value );
			}
		}
		if ( get_object_vars( $values ) ) {
			$new->{self::VALUES} = $values;
		} else {
			unset( $new->{self::VALUES} );
		}
		$new->{self::PATHS} = array_map( 'strval', array_keys( $own ) );
		return $new;
	}

	/**
	 * An independent copy of the component as this page shows it.
	 *
	 * @param \stdClass $attrs    Attributes of the reference.
	 * @param string    $original Content of the component.
	 * @param array     $map      Own fields.
	 * @return string Markup of one block.
	 * @throws EditError unsupported_content.
	 */
	public static function detach( \stdClass $attrs, string $original, array $map ): string {
		self::refuse_unusual( $attrs );
		if ( self::has_page_content( $original ) ) {
			throw new EditError( 'This component has content of its own on each page, and a copy would lose it. Detach it in the Visual Builder.', 'unsupported_content' );
		}
		return self::clean(
			$original,
			static function ( \stdClass $root ) use ( $attrs, $map ) {
				self::apply( $root, self::own( $attrs, $map ) );
				self::add_presets( $root, $attrs->{self::VALUES} ?? null );
			}
		);
	}

	/**
	 * The first block of some content, without what ties it and its inner blocks to a component.
	 * Components inside it stay as they are.
	 *
	 * @param string        $content Markup.
	 * @param callable|null $change  fn( \stdClass $attrs ): void, changes the first block.
	 * @return string Markup of one block; blocks without ties stay byte for byte.
	 */
	public static function clean( string $content, ?callable $change = null ): string {
		$index = BlockIndex::parse( $content );
		$root  = $index->node( '1' );
		$out   = '';
		$pos   = $root['start'];
		$skip  = null; // Ref of a component inside this one: it stays a component.
		foreach ( $index->nodes() as $node ) {
			if ( null !== $skip && 0 === strpos( $node['ref'], $skip . '.' ) ) {
				continue;
			}
			$is_root = $node['ref'] === $root['ref'];
			if ( ! $is_root && $node['component'] ) {
				$skip = $node['ref'];
				continue;
			}
			if ( null === $node['raw'] && ! $is_root ) {
				continue;
			}
			$new = self::copy( $node['attrs'] );
			foreach ( self::MARKS as $key ) {
				unset( $new->{$key} );
			}
			if ( $is_root && $change ) {
				$change( $new );
			}
			if ( D5::encode_attrs( $new ) === D5::encode_attrs( $node['attrs'] ) ) {
				continue;
			}
			$tag  = substr( $content, $node['start'], $node['open_end'] - $node['start'] );
			$raw  = null === $node['raw'] ? '' : trim( $node['raw'] );
			$from = '' === $raw ? strlen( '<!-- wp:' . $node['name'] ) : strpos( $tag, $raw );
			$out .= substr( $content, $pos, $node['start'] - $pos ) . substr( $tag, 0, $from ) . ( '' === $raw ? ' ' : '' ) . D5::encode_attrs( $new ) . substr( $tag, $from + strlen( $raw ) );
			$pos  = $node['open_end'];
		}
		return $out . substr( $content, $pos, $root['end'] - $pos );
	}

	/**
	 * Does each page fill some part of this component? Divi then keeps those blocks in the
	 * page (localChildren, or a slot since 5.21), and shows nothing there without them.
	 *
	 * @param string $original Content of the component.
	 * @return bool
	 */
	public static function has_page_content( string $original ): bool {
		foreach ( BlockIndex::parse( $original )->nodes() as $node ) {
			if ( 'divi/global-slot' === $node['name'] || ! empty( $node['attrs']->localChildren ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Put own values over the component's, as Divi does.
	 *
	 * @param \stdClass $attrs Attributes, changed in place.
	 * @param array     $own   {path: value}.
	 * @return void
	 */
	private static function apply( \stdClass $attrs, array $own ): void {
		foreach ( $own as $path => $value ) {
			$leaf = substr( $path, 0, -4 );
			if ( preg_match( '/\A(?:image|imageIcon)\.innerContent\.[^.]+\.[^.]+\.src\z/', $path ) && AttrPath::get( $attrs, $path ) !== $value ) {
				foreach ( self::IMAGE_FILE as $key ) {
					$old      = AttrPath::get( $attrs, $leaf . '.' . $key );
					$designed = in_array( $key, array( 'width', 'height' ), true ) && null !== $old && ! is_numeric( $old ); // Such as 50%.
					if ( ! $designed && ! array_key_exists( $leaf . '.' . $key, $own ) ) {
						AttrPath::unset( $attrs, $leaf . '.' . $key ); // They describe the other file.
					}
				}
			}
			AttrPath::set( $attrs, $path, $value );
		}
	}

	/**
	 * Add the presets and color modes that the page gives to the component, after its own ones.
	 * Divi keeps them apart from the own fields.
	 *
	 * @param \stdClass $attrs  Attributes, changed in place.
	 * @param mixed     $values localAttrs.
	 * @return void
	 */
	private static function add_presets( \stdClass $attrs, $values ): void {
		if ( ! $values instanceof \stdClass ) {
			return;
		}
		$ids = self::preset_ids( $values->localModulePreset ?? null );
		if ( $ids ) {
			$attrs->modulePreset = array_values( array_unique( array_merge( self::preset_ids( $attrs->modulePreset ?? null ), $ids ) ) );
		}
		foreach ( self::vars( $values->localGroupPreset ?? null ) as $group => $preset ) {
			$ids = $preset instanceof \stdClass ? self::preset_ids( $preset->presetId ?? null ) : array();
			if ( ! $ids ) {
				continue;
			}
			if ( ! ( $attrs->groupPreset ?? null ) instanceof \stdClass ) {
				$attrs->groupPreset = new \stdClass();
			}
			$have                           = $attrs->groupPreset->{$group} ?? null;
			$have                           = $have instanceof \stdClass ? $have : new \stdClass();
			$both                           = (object) array_merge( get_object_vars( $preset ), get_object_vars( $have ) );
			$both->presetId                 = array_values( array_unique( array_merge( self::preset_ids( $have->presetId ?? null ), $ids ) ) );
			$attrs->groupPreset->{$group} = $both;
		}
		if ( self::vars( $values->localVariableModes ?? null ) ) {
			$attrs->localVariableModes = $values->localVariableModes;
		}
	}

	/**
	 * @param mixed $value One id or a list.
	 * @return string[]
	 */
	private static function preset_ids( $value ): array {
		return array_values(
			array_filter(
				(array) $value,
				static function ( $id ) {
					return is_string( $id ) && ! in_array( trim( $id ), array( '', 'default', '_initial' ), true );
				}
			)
		);
	}

	/**
	 * Own paths of a reference that does not list them, as Divi infers them.
	 *
	 * @param \stdClass $values localAttrs.
	 * @param array     $map    Own fields.
	 * @return string[]
	 */
	private static function inferred( \stdClass $values, array $map ): array {
		$out = array();
		foreach ( $map as $entry ) {
			$sub   = '' === self::sub_name( $entry ) ? '' : '.' . self::sub_name( $entry );
			$found = array();
			foreach ( self::vars( AttrPath::get( $values, $entry['attrName'] ) ) as $breakpoint => $states ) {
				foreach ( array_keys( self::vars( $states ) ) as $state ) {
					$path = $entry['attrName'] . '.' . $breakpoint . '.' . $state . $sub;
					if ( null !== AttrPath::get( $values, $path ) ) {
						$found[] = $path;
					}
				}
			}
			$out = array_merge( $out, $found ? $found : array( $entry['attrName'] . $sub ) ); // A field without breakpoints.
		}
		return array_unique( $out );
	}

	/**
	 * Own values with one more. A value that holds the path is changed inside.
	 *
	 * @param array  $own   {path: value}.
	 * @param string $path  Path.
	 * @param mixed  $value Value.
	 * @return array
	 */
	private static function with( array $own, string $path, $value ): array {
		foreach ( $own as $key => $holder ) {
			if ( 0 === strpos( $path, $key . '.' ) && $holder instanceof \stdClass ) {
				$own[ $key ] = self::copy( $holder );
				AttrPath::set( $own[ $key ], substr( $path, strlen( $key ) + 1 ), $value );
				return $own;
			}
		}
		return self::without( $own, $path ) + self::leaves( $path, $value );
	}

	/**
	 * Own values without those at or under a path. A value that holds the path is split first.
	 *
	 * @param array  $own  {path: value}.
	 * @param string $path Path.
	 * @return array
	 */
	private static function without( array $own, string $path ): array {
		$out = array();
		foreach ( $own as $key => $value ) {
			if ( 0 === strpos( $path, $key . '.' ) ) {
				$out += self::without( self::leaves( $key, $value ), $path );
			} elseif ( 0 !== strpos( $key . '.', $path . '.' ) ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}

	/**
	 * @param string $path  Path.
	 * @param mixed  $value Value; objects are split, lists are one value.
	 * @return array {path: value}
	 */
	private static function leaves( string $path, $value ): array {
		$vars = self::vars( $value );
		if ( ! $vars ) {
			return array( $path => $value );
		}
		$out = array();
		foreach ( $vars as $key => $item ) {
			$out += self::leaves( $path . '.' . $key, $item );
		}
		return $out;
	}

	/**
	 * @param mixed $value Value.
	 * @return array Members of an object; empty for anything else, lists included.
	 */
	private static function vars( $value ): array {
		if ( $value instanceof \stdClass ) {
			return get_object_vars( $value );
		}
		return is_array( $value ) && array_keys( $value ) !== range( 0, count( $value ) - 1 ) ? $value : array();
	}

	/**
	 * @param string $path Path.
	 * @param array  $map  Own fields.
	 * @return array|null The own field that covers the path.
	 */
	private static function field( string $path, array $map ): ?array {
		$keys = explode( '.', $path );
		foreach ( $map as $entry ) {
			$name = explode( '.', $entry['attrName'] );
			$sub  = '' === self::sub_name( $entry ) ? array() : explode( '.', self::sub_name( $entry ) );
			$at   = count( $name ) + 2;
			if ( count( $keys ) >= $at + count( $sub ) && array_slice( $keys, 0, count( $name ) ) === $name && array_slice( $keys, $at, count( $sub ) ) === $sub ) {
				return $entry;
			}
		}
		return null;
	}

	/**
	 * Does Divi use this path of a reference? It also accepts the whole attribute, and its member
	 * without breakpoint and state.
	 *
	 * @param string $path Path.
	 * @param array  $map  Own fields.
	 * @return bool
	 */
	private static function reads( string $path, array $map ): bool {
		foreach ( $map as $entry ) {
			$sub = self::sub_name( $entry );
			if ( 0 === strpos( $path . '.', $entry['attrName'] . '.' . ( '' === $sub ? '' : $sub . '.' ) ) ) {
				return true;
			}
		}
		return self::allowed( $path, $map );
	}

	private static function sub_name( array $entry ): string {
		return is_string( $entry['subName'] ?? null ) ? $entry['subName'] : '';
	}

	/**
	 * @param string $path Path.
	 * @param array  $map  Own fields.
	 * @return string
	 */
	public static function not_allowed( string $path, array $map ): string {
		return $path . ' cannot have its own value on a page. ' . ( $map
			? 'This component allows: ' . implode( ', ', self::fields( $map ) ) . '.'
			: 'This component allows none: every page shows the same.' );
	}

	/**
	 * @param \stdClass $attrs Attributes of the reference.
	 * @return void
	 * @throws EditError unsupported_content.
	 */
	private static function refuse_unusual( \stdClass $attrs ): void {
		$values = $attrs->{self::VALUES} ?? null;
		if ( ! empty( $attrs->localModule ) || ! empty( $attrs->localChildren ) || ( $values instanceof \stdClass && isset( $values->{self::VALUES} ) ) ) {
			throw new EditError( 'This component was partly separated from its original in a way that only the Visual Builder can change. Open the page there.', 'unsupported_content' );
		}
	}

	/**
	 * Remove a value and the objects this leaves empty.
	 *
	 * @param \stdClass $attrs Attributes, changed in place.
	 * @param string    $path  Path.
	 * @return void
	 */
	private static function remove( \stdClass $attrs, string $path ): void {
		while ( AttrPath::unset( $attrs, $path ) ) {
			$end = strrpos( $path, '.' );
			if ( false === $end ) {
				return;
			}
			$path = substr( $path, 0, $end );
			if ( self::vars( AttrPath::get( $attrs, $path ) ) ) {
				return;
			}
		}
	}

	private static function copy( \stdClass $value ): \stdClass {
		return unserialize( serialize( $value ), array( 'allowed_classes' => array( \stdClass::class ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	private function __construct() {}
}
