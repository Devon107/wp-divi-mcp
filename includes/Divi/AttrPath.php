<?php
/**
 * Dotted paths into decoded block attributes.
 *
 * Pure PHP, no WordPress dependency.
 *
 * @package WPDM
 */

namespace WPDM\Divi;

/**
 * Attributes are decoded as objects (\stdClass) and lists (array), so {} and [] stay different.
 * Paths are the ones Inspector::paths() shows, with list items by number: "items.0.label".
 */
final class AttrPath {

	/**
	 * @param \stdClass $attrs Attributes.
	 * @param string    $path  Path.
	 * @return mixed|null Null when missing.
	 */
	public static function get( \stdClass $attrs, string $path ) {
		$node = $attrs;
		foreach ( self::keys( $path ) as $key ) {
			if ( $node instanceof \stdClass && property_exists( $node, $key ) ) {
				$node = $node->{$key};
			} elseif ( is_array( $node ) && array_key_exists( $key, $node ) ) {
				$node = $node[ $key ];
			} else {
				return null;
			}
		}
		return $node;
	}

	/**
	 * Replace everything under a path, creating the objects on the way.
	 *
	 * @param \stdClass $attrs Attributes, changed in place.
	 * @param string    $path  Path.
	 * @param mixed     $value Value.
	 * @return void
	 * @throws EditError invalid_argument.
	 */
	public static function set( \stdClass $attrs, string $path, $value ): void {
		$node = &$attrs;
		foreach ( self::keys( $path ) as $key ) {
			// PHP code often stores an empty object as []: naming a key in it makes it an object.
			if ( null === $node || ( array() === $node && ! ctype_digit( $key ) ) ) {
				$node = new \stdClass();
			}
			if ( $node instanceof \stdClass ) {
				if ( ! property_exists( $node, $key ) ) {
					$node->{$key} = null;
				}
				$node = &$node->{$key};
			} elseif ( is_array( $node ) ) {
				if ( ! array_key_exists( $key, $node ) ) {
					throw self::error( $path, 'there is no list item ' . $key . ' (the list has ' . count( $node ) . '); set the whole list to add items' );
				}
				$node = &$node[ $key ];
			} else {
				throw self::error( $path, 'the value before "' . $key . '" is not an object' );
			}
		}
		$node = $value;
	}

	/**
	 * @param \stdClass $attrs Attributes, changed in place.
	 * @param string    $path  Path.
	 * @return bool False when it was not there.
	 * @throws EditError invalid_argument.
	 */
	public static function unset( \stdClass $attrs, string $path ): bool {
		$keys = self::keys( $path );
		$last = array_pop( $keys );
		$node = &$attrs;
		foreach ( $keys as $key ) {
			if ( $node instanceof \stdClass && property_exists( $node, $key ) ) {
				$node = &$node->{$key};
			} elseif ( is_array( $node ) && array_key_exists( $key, $node ) ) {
				$node = &$node[ $key ];
			} else {
				return false;
			}
		}
		if ( $node instanceof \stdClass && property_exists( $node, $last ) ) {
			unset( $node->{$last} );
			return true;
		}
		if ( is_array( $node ) && array_key_exists( $last, $node ) ) {
			array_splice( $node, (int) $last, 1 );
			return true;
		}
		return false;
	}

	/**
	 * Refuse set and unset lists that are not lists of separate paths.
	 *
	 * @param array $set   {path: value}.
	 * @param array $unset Paths.
	 * @return void
	 * @throws EditError invalid_argument.
	 */
	public static function check_list( array $set, array $unset ): void {
		foreach ( $unset as $path ) {
			if ( ! is_string( $path ) ) {
				throw new EditError( 'unset must be a list of attribute paths.', 'invalid_argument' );
			}
		}
		$paths = array_merge( array_map( 'strval', array_keys( $set ) ), array_values( $unset ) );
		sort( $paths, SORT_STRING );
		foreach ( $paths as $a => $path ) {
			foreach ( array_slice( $paths, $a + 1 ) as $other ) {
				if ( 0 === strpos( $other . '.', $path . '.' ) ) {
					throw new EditError( 'paths overlap: "' . $path . '" and "' . $other . '"; a value replaces everything under its path.', 'invalid_argument' );
				}
			}
		}
	}

	/**
	 * Order for unsetting paths: last list items first, so every number means the item in the
	 * original list.
	 *
	 * @param string[] $paths Paths.
	 * @return string[]
	 */
	public static function last_first( array $paths ): array {
		usort(
			$paths,
			static function ( $a, $b ) {
				return strnatcmp( $b, $a );
			}
		);
		return $paths;
	}

	/**
	 * @param string $path Path.
	 * @return string[]
	 * @throws EditError invalid_argument.
	 */
	private static function keys( string $path ): array {
		$keys = explode( '.', $path );
		if ( in_array( '', $keys, true ) ) {
			throw self::error( $path, 'expected names separated by single dots, e.g. content.innerContent.desktop.value' );
		}
		return $keys;
	}

	private static function error( string $path, string $why ): EditError {
		return new EditError( 'Invalid attribute path "' . $path . '": ' . $why . '.', 'invalid_argument', array( 'path' => $path ) );
	}

	private function __construct() {}
}
