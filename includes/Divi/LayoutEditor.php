<?php
/**
 * Partial edits of a page's Divi markup.
 *
 * Pure PHP, no WordPress dependency.
 *
 * @package WPDM
 */

namespace WPDM\Divi;

/**
 * Turns a list of operations into text replacements at byte offsets. Blocks are never
 * re-serialized: everything outside the edited pieces stays byte for byte the same.
 *
 * Every ref in a call means the content as it was given, not the result of earlier operations.
 */
final class LayoutEditor {

	const MAX_OPERATIONS = 20;

	/** Allowed fields per operation, besides op. */
	const FIELDS = array(
		'update' => array( 'ref', 'set', 'unset' ),
	);

	/** @var BlockIndex */
	private $index;

	/** @var array[] Replacements: start, end, text, and the landing marks inside text. */
	private $splices = array();

	/** @var array[] Per touched block: op, and either 'at' (offset in the old content) or 'mark'. */
	private $touched = array();

	/** @var string[] */
	private $warnings = array();

	/**
	 * @param string $content Block markup.
	 * @throws EditError unsupported_content.
	 */
	public function __construct( string $content ) {
		$this->index = BlockIndex::parse( $content );
	}

	/**
	 * @param array $operations Operations.
	 * @return array{content: string, touched: array<int, array{op: string, ref: string, name: string}>, warnings: string[]}
	 *         touched has the refs in the new content.
	 * @throws EditError With the 0-based index of the operation in data 'operation'.
	 */
	public function apply( array $operations ): array {
		$this->splices  = array();
		$this->touched  = array();
		$this->warnings = array();
		$count          = count( $operations );
		if ( $count < 1 || $count > self::MAX_OPERATIONS ) {
			throw new EditError( 'operations must hold 1 to ' . self::MAX_OPERATIONS . ' operations; got ' . $count . '.', 'invalid_argument' );
		}
		$operations = array_values( $operations );
		$this->each( $operations, 'check_shape' );
		$this->each( $operations, 'run' );
		return $this->finish();
	}

	/**
	 * Call a method for every operation, naming the operation in its errors.
	 *
	 * @param array  $operations Operations.
	 * @param string $method     Method taking ( $operation, $i ).
	 * @return void
	 * @throws EditError Any.
	 */
	private function each( array $operations, string $method ): void {
		foreach ( $operations as $i => $op ) {
			try {
				$this->{$method}( $op, $i );
			} catch ( EditError $e ) {
				$prefix = "operations[{$i}]";
				$text   = 0 === strpos( $e->getMessage(), $prefix ) ? $e->getMessage() : $prefix . ': ' . $e->getMessage();
				throw new EditError( $text, $e->error_code(), array_merge( $e->data(), array( 'operation' => $i ) ) );
			}
		}
	}

	/**
	 * Known op, known fields, a ref.
	 *
	 * @param mixed $op Operation.
	 * @param int   $i  Index.
	 * @return void
	 * @throws EditError invalid_argument.
	 */
	private function check_shape( $op, int $i ): void {
		$at = "operations[{$i}]";
		if ( ! is_array( $op ) || ! isset( $op['op'] ) || ! is_string( $op['op'] ) || ! isset( self::FIELDS[ $op['op'] ] ) ) {
			throw self::argument( $at . '.op: expected one of ' . implode( ', ', array_keys( self::FIELDS ) ) );
		}
		foreach ( array_keys( $op ) as $field ) {
			if ( 'op' !== $field && ! in_array( $field, self::FIELDS[ $op['op'] ], true ) ) {
				throw self::argument( "{$at}.{$field}: unknown field for {$op['op']}. Allowed: " . implode( ', ', self::FIELDS[ $op['op'] ] ) );
			}
		}
		if ( ! isset( $op['ref'] ) || ! is_string( $op['ref'] ) ) {
			throw self::argument( $at . '.ref: expected a block ref from divi_inspect_page, e.g. "2.1.1.3"' );
		}
	}

	/**
	 * @param array $op Operation.
	 * @param int   $i  Index.
	 * @return void
	 * @throws EditError Any.
	 */
	private function run( array $op, int $i ): void {
		$node = $this->index->node( $op['ref'] );
		$this->update( $op, $node, $i );
	}

	/**
	 * Change attributes of one block.
	 *
	 * @param array $op   Operation.
	 * @param array $node Node.
	 * @param int   $i    Index.
	 * @return void
	 * @throws EditError Any.
	 */
	private function update( array $op, array $node, int $i ): void {
		$set   = $op['set'] ?? array();
		$unset = $op['unset'] ?? array();
		if ( ! is_array( $set ) || ! is_array( $unset ) || ( ! $set && ! $unset ) ) {
			throw self::argument( 'update needs set {path: value} and/or unset [paths]' );
		}
		$this->refuse_component( $node );
		foreach ( $unset as $path ) {
			if ( ! is_string( $path ) ) {
				throw self::argument( 'unset must be a list of attribute paths' );
			}
		}
		$paths = array_merge( array_map( 'strval', array_keys( $set ) ), array_values( $unset ) );
		sort( $paths, SORT_STRING );
		foreach ( $paths as $a => $path ) {
			foreach ( array_slice( $paths, $a + 1 ) as $other ) {
				if ( 0 === strpos( $other . '.', $path . '.' ) ) {
					throw self::argument( 'paths overlap: "' . $path . '" and "' . $other . '"; a value replaces everything under its path' );
				}
			}
		}
		$attrs = self::copy( $node['attrs'] );
		foreach ( $set as $path => $value ) {
			try {
				$value = LayoutTree::resolve_value( $value, "operations[{$i}].set.{$path}" );
			} catch ( LayoutError $e ) {
				throw self::argument( $e->getMessage() );
			}
			AttrPath::set( $attrs, (string) $path, $value );
		}
		foreach ( $unset as $path ) {
			if ( ! AttrPath::unset( $attrs, $path ) ) {
				$this->warnings[] = 'operations[' . $i . ']: ' . $node['ref'] . ' has no ' . $path . ' to unset';
			}
		}
		$this->write_attrs( $node, $attrs );
		$this->touched[] = array(
			'op' => $op['op'],
			'at' => $node['start'],
		);
	}

	/**
	 * Replace the attributes in a block's opening comment.
	 *
	 * @param array     $node  Node.
	 * @param \stdClass $attrs New attributes.
	 * @return void
	 */
	private function write_attrs( array $node, \stdClass $attrs ): void {
		try {
			$json = D5::encode_attrs( $attrs );
		} catch ( \InvalidArgumentException $e ) {
			throw self::argument( $e->getMessage() );
		}
		if ( D5::encode_attrs( $node['attrs'] ) === $json ) {
			return;
		}
		$content = $this->index->content();
		if ( null === $node['raw'] ) {
			$at = strpos( $content, 'wp:' . $node['name'], $node['start'] ) + 3 + strlen( $node['name'] );
			$this->splice( $at, $at, ' ' . $json );
			return;
		}
		$raw = trim( $node['raw'] );
		$at  = strpos( $content, $raw, $node['start'] );
		$this->splice( $at, $at + strlen( $raw ), $json );
	}

	/**
	 * @param array $node Node.
	 * @return void
	 * @throws EditError component_instance when the node is a component instance or inside one.
	 */
	private function refuse_component( array $node ): void {
		while ( true ) {
			if ( $node['component'] ) {
				throw new EditError( 'Block ' . $node['ref'] . ' is an instance of a Divi component (global item), so its content belongs to the component and cannot be edited here. The whole instance can be moved, duplicated or removed.', 'component_instance', array( 'ref' => $node['ref'] ) );
			}
			if ( '' === $node['parent'] ) {
				return;
			}
			$node = $this->index->node( $node['parent'] );
		}
	}

	private function splice( int $start, int $end, string $text, array $marks = array() ): void {
		$this->splices[] = array(
			'start' => $start,
			'end'   => $end,
			'text'  => $text,
			'marks' => $marks,
			'order' => count( $this->splices ),
		);
	}

	/**
	 * Apply the replacements and find where each touched block landed.
	 *
	 * @return array Result of apply().
	 * @throws EditError unsupported_content.
	 */
	private function finish(): array {
		usort(
			$this->splices,
			static function ( $a, $b ) {
				// At the same offset: insertions first, in the order they were asked for.
				return array( $a['start'], $a['end'], $a['order'] ) <=> array( $b['start'], $b['end'], $b['order'] );
			}
		);
		$old   = $this->index->content();
		$new   = '';
		$pos   = 0;
		$marks = array();
		$moved = array(); // [ old offset from which it applies, new minus old ].
		foreach ( $this->splices as $s ) {
			$new .= substr( $old, $pos, $s['start'] - $pos );
			foreach ( $s['marks'] as $mark => $offset ) {
				$marks[ $mark ] = strlen( $new ) + $offset;
			}
			$new    .= $s['text'];
			$pos     = $s['end'];
			$moved[] = array( $pos, strlen( $new ) - $pos );
		}
		$new .= substr( $old, $pos );

		$refs  = array();
		$index = BlockIndex::parse( $new );
		foreach ( $index->nodes() as $node ) {
			$refs[ $node['start'] ] = $node;
		}
		$touched = array();
		foreach ( $this->touched as $t ) {
			if ( isset( $t['mark'] ) ) {
				$at = $marks[ $t['mark'] ];
			} else {
				$at = $t['at'];
				foreach ( $moved as $m ) {
					if ( $m[0] <= $t['at'] ) {
						$at = $t['at'] + $m[1];
					}
				}
			}
			$touched[] = array(
				'op'   => $t['op'],
				'ref'  => $refs[ $at ]['ref'],
				'name' => $refs[ $at ]['name'],
			);
		}
		return array(
			'content'  => $new,
			'touched'  => $touched,
			'warnings' => $this->warnings,
		);
	}

	/**
	 * Deep copy of decoded attributes.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function copy( $value ) {
		if ( $value instanceof \stdClass ) {
			$out = new \stdClass();
			foreach ( get_object_vars( $value ) as $k => $v ) {
				$out->{$k} = self::copy( $v );
			}
			return $out;
		}
		return is_array( $value ) ? array_map( array( self::class, 'copy' ), $value ) : $value;
	}

	private static function argument( string $message ): EditError {
		return new EditError( $message . '.', 'invalid_argument' );
	}
}
