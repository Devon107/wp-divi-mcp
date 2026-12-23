<?php
/**
 * The Divi blocks of a page, addressable by ref and byte offset.
 *
 * Pure PHP, no WordPress dependency.
 *
 * @package WPDM
 */

namespace WPDM\Divi;

/**
 * A ref is the 1-based position at each level: "3.1.2" is the second column of the first row of
 * the third section. Only divi/ blocks count, inside divi/placeholder when it is the single
 * top-level one: the same numbering as Inspector::tree(). Unlike Inspector, this parser refuses
 * damaged content, because its offsets are used to cut the page.
 */
final class BlockIndex {

	const WRAPPER = 'divi/placeholder';

	/** @var string */
	private $content;

	/** @var array<int|string, array> Ref => node, in document order. */
	private $nodes = array();

	/**
	 * @param string $content Block markup.
	 */
	private function __construct( string $content ) {
		$this->content = $content;
	}

	/**
	 * @param string $content Block markup.
	 * @return self
	 * @throws EditError unsupported_content.
	 */
	public static function parse( string $content ): self {
		if ( 1 !== preg_match( '//u', $content ) ) {
			throw self::unsupported( 'it is not valid UTF-8' );
		}
		$flat  = array();
		$roots = array();
		$stack = array(); // Indexes of open blocks.
		foreach ( BlockScanner::scan( $content ) as $m ) {
			if ( 0 !== strpos( $m['name'], 'divi/' ) ) {
				continue;
			}
			if ( $m['closer'] ) {
				$open = array_pop( $stack );
				if ( null === $open || $flat[ $open ]['name'] !== $m['name'] ) {
					throw self::unsupported( 'a closing ' . $m['name'] . ( null === $open ? ' has no opening block' : ' was found while ' . $flat[ $open ]['name'] . ' is open' ) );
				}
				$flat[ $open ]['close_start'] = $m['start'];
				$flat[ $open ]['end']         = $m['end'];
				continue;
			}
			$attrs = new \stdClass();
			if ( null !== $m['raw'] ) {
				$attrs = json_decode( $m['raw'] );
				if ( ! $attrs instanceof \stdClass ) {
					throw self::unsupported( 'the attributes of a ' . $m['name'] . ' block are not a JSON object' );
				}
			}
			$i      = count( $flat );
			$flat[] = array(
				'ref'         => '',
				'name'        => $m['name'],
				'parent'      => '',
				'children'    => array(),
				'start'       => $m['start'],
				'end'         => $m['end'],
				'open_end'    => $m['end'],
				'close_start' => null,
				'void'        => $m['void'],
				'raw'         => $m['raw'],
				'attrs'       => $attrs,
				'component'   => 'divi/global-layout' === $m['name'] || ! empty( $attrs->globalModule ),
			);
			if ( $stack ) {
				$flat[ end( $stack ) ]['children'][] = $i;
			} else {
				$roots[] = $i;
			}
			if ( ! $m['void'] ) {
				$stack[] = $i;
			}
		}
		if ( $stack ) {
			throw self::unsupported( 'a ' . $flat[ end( $stack ) ]['name'] . ' block is never closed' );
		}
		if ( 1 === count( $roots ) && self::WRAPPER === $flat[ $roots[0] ]['name'] ) {
			$roots = $flat[ $roots[0] ]['children'];
		}
		$index = new self( $content );
		$index->number( $flat, $roots, '' );
		return $index;
	}

	/**
	 * Every node by ref, in document order. PHP turns the keys of top-level refs into integers;
	 * use the node's own 'ref' when a string is needed.
	 *
	 * @return array<int|string, array{ref: string, name: string, parent: string, children: string[], start: int, end: int, open_end: int, close_start: int|null, void: bool, raw: string|null, attrs: \stdClass, component: bool}>
	 */
	public function nodes(): array {
		return $this->nodes;
	}

	/**
	 * @param string $ref Ref.
	 * @return array Node.
	 * @throws EditError invalid_ref.
	 */
	public function node( string $ref ): array {
		if ( isset( $this->nodes[ $ref ] ) ) {
			return $this->nodes[ $ref ];
		}
		$hint = 'Refs look like 3 or 3.1.2.4';
		if ( preg_match( '/\A[1-9]\d*(?:\.[1-9]\d*)*\z/', $ref ) ) {
			$known = $ref;
			do {
				$dot   = strrpos( $known, '.' );
				$known = false === $dot ? '' : substr( $known, 0, $dot );
			} while ( '' !== $known && ! isset( $this->nodes[ $known ] ) );
			$hint = '' === $known
				? 'The page has ' . count( $this->children_of( '' ) ) . ' top-level block(s)'
				: $known . ' (' . $this->nodes[ $known ]['name'] . ') has ' . count( $this->nodes[ $known ]['children'] ) . ' child block(s)';
		}
		throw new EditError( 'There is no block with ref "' . $ref . '". ' . $hint . '; see divi_inspect_page mode=tree.', 'invalid_ref', array( 'ref' => $ref ) );
	}

	/**
	 * Refs of the children of a node, or of the top level for ''.
	 *
	 * @param string $ref Ref or ''.
	 * @return string[]
	 */
	public function children_of( string $ref ): array {
		if ( '' !== $ref ) {
			return $this->node( $ref )['children'];
		}
		$out = array();
		foreach ( $this->nodes as $node ) {
			if ( '' === $node['parent'] ) {
				$out[] = $node['ref'];
			}
		}
		return $out;
	}

	public function content(): string {
		return $this->content;
	}

	/**
	 * Assign refs, depth first.
	 *
	 * @param array[] $flat    Blocks.
	 * @param int[]   $indexes Siblings.
	 * @param string  $parent  Parent ref.
	 * @return string[] Refs of the siblings.
	 */
	private function number( array $flat, array $indexes, string $parent ): array {
		$refs = array();
		foreach ( $indexes as $n => $i ) {
			$ref                             = ( '' === $parent ? '' : $parent . '.' ) . ( $n + 1 );
			$refs[]                          = $ref;
			$node                            = $flat[ $i ];
			$node['ref']                     = $ref;
			$node['parent']                  = $parent;
			$this->nodes[ $ref ]             = $node;
			$this->nodes[ $ref ]['children'] = $this->number( $flat, $node['children'], $ref );
		}
		return $refs;
	}

	private static function unsupported( string $why ): EditError {
		return new EditError( 'The content of this page cannot be edited by parts: ' . $why . '. Nothing was changed. Open and save it in the Visual Builder, or replace the design with divi_apply_layout.', 'unsupported_content' );
	}
}
