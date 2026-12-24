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
		'insert'     => array( 'position', 'ref', 'layout', 'markup' ),
		'update'     => array( 'ref', 'set', 'unset' ),
		'move'       => array( 'ref', 'position', 'to' ),
		'duplicate'  => array( 'ref', 'position', 'to' ),
		'remove'     => array( 'ref' ),
		'set_loop'   => array( 'ref', 'loop' ),
		'set_preset' => array( 'ref', 'preset', 'clear_styles' ),
		'detach'     => array( 'ref' ),
	);

	const POSITIONS = array( 'before', 'after', 'first_child', 'last_child' );

	/** Operations that take a whole block with everything in it. */
	const WHOLE = array( 'move', 'duplicate', 'remove', 'detach' );

	/** Said of a block with globalModule that is not the block Divi 5 shows components with. */
	const MARKED = ' carries the mark of a component (globalModule) without being the block that Divi 5 shows components with, so it can be neither edited nor detached here. Change it in the Visual Builder. The whole block can be moved, duplicated or removed.';

	/** @var BlockIndex */
	private $index;

	/** @var array[] Replacements: start, end, text, and the landing marks inside text. */
	private $splices = array();

	/** @var int Index of the operation being handled. */
	private $current = 0;

	/** @var array[] Operations of this call. */
	private $operations = array();

	/** @var array<string, array> Pieces to put into self-closing containers, by ref: first and last. */
	private $filled = array();

	/** @var int Next landing mark. */
	private $next_mark = 0;

	/** @var array[] Per touched block: op, and either 'at' (offset in the old content) or 'mark'. */
	private $touched = array();

	/** @var string[] */
	private $warnings = array();

	/** @var callable|null fn( string $block_name, mixed $value ): mixed, run on every value of set. */
	private $clean;

	/** @var callable|null fn( string $module, string $id ): ?array, the attributes of a preset. */
	private $presets;

	/** @var callable|null fn( int $id ): ?array, a published component of the site. */
	private $components;

	/** @var bool See protect_root(). */
	private $protected = false;

	/**
	 * @param string        $content Block markup.
	 * @param callable|null $clean   fn( string $block_name, mixed $value ): mixed. Makes the values
	 *                               of set safe to store; a changed value gives a warning.
	 * @param callable|null $presets fn( string $module, string $id ): ?array, the attributes of a
	 *                               preset of the site. Without it, ids are written unchecked.
	 * @param callable|null $components fn( int $id ): ?array, a published component of the site
	 *                               (Components::find()). Without it, components cannot be changed.
	 * @throws EditError unsupported_content.
	 */
	public function __construct( string $content, ?callable $clean = null, ?callable $presets = null, ?callable $components = null ) {
		$this->presets = $presets;
		$this->components = $components;
		$this->clean = $clean;
		$this->index = BlockIndex::parse( $content );
		if ( ! $this->index->nodes() ) {
			throw new EditError( 'This page has no Divi 5 blocks to edit. Use divi_apply_layout to give it a design.', 'unsupported_content' );
		}
	}

	/**
	 * Name of the block that will hold what an operation inserts or places.
	 *
	 * @param array $operation Operation with position and to, or ref for an insert.
	 * @return string|null Null for the page itself.
	 * @throws EditError invalid_argument, invalid_ref.
	 */
	public function parent_for( array $operation ): ?string {
		$parent = $this->target( $operation )['parent'];
		return null === $parent ? null : $parent['name'];
	}

	/**
	 * The content is the original of a component: it keeps exactly one main block, and what
	 * Divi stores in it about components does not change.
	 *
	 * @return void
	 */
	public function protect_root(): void {
		$this->protected = true;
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
		$this->filled   = array();
		$count          = count( $operations );
		if ( $count < 1 || $count > self::MAX_OPERATIONS ) {
			throw new EditError( 'operations must hold 1 to ' . self::MAX_OPERATIONS . ' operations; got ' . $count . '.', 'invalid_argument' );
		}
		$operations = array_values( $operations );
		$this->each( $operations, 'check_shape' );
		$this->operations = $operations;
		$this->each( $operations, 'check_conflicts' );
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
			$this->current = $i;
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
		if ( $this->protected && '' === $node['parent'] ) {
			$this->check_main( $op );
		}
		switch ( $op['op'] ) {
			case 'insert':
				$this->insert( $op );
				break;
			case 'move':
			case 'duplicate':
				$this->place( $op, $node, $i );
				break;
			case 'set_loop':
				$this->set_loop( $op, $node, $i );
				break;
			case 'set_preset':
				$this->set_preset( $op, $node, $i );
				break;
			case 'detach':
				$this->detach( $node );
				break;
			case 'remove':
				$this->check_whole( $node );
				$this->splice( $node['start'], $node['end'], '' );
				$this->warn_lost( $this->ids( $node ), 'the removed block', $i );
				break;
			default:
				$this->update( $op, $node, $i );
		}
	}

	/**
	 * Refuse what a component's main block does not allow.
	 *
	 * @param array $op Operation on it.
	 * @return void
	 * @throws EditError invalid_position, invalid_argument.
	 */
	private function check_main( array $op ): void {
		if ( in_array( $op['op'], self::WHOLE, true ) ) {
			throw self::main_error();
		}
		$paths = 'update' === $op['op'] ? array_merge( array_keys( (array) ( $op['set'] ?? array() ) ), array_values( (array) ( $op['unset'] ?? array() ) ) ) : array();
		foreach ( $paths as $path ) {
			if ( is_string( $path ) && in_array( explode( '.', $path )[0], ComponentRef::MARKS, true ) ) {
				throw self::argument( $path . ' belongs to Divi and cannot change here. The fields that each page may change are chosen in Divi, in the original of the component' );
			}
		}
	}

	private static function main_error(): EditError {
		return new EditError( 'This is the original of a component, which has exactly one main block (ref 1): it cannot be moved, duplicated, removed or detached, and nothing can go next to it. Put new blocks inside it (first_child, last_child).', 'invalid_position' );
	}

	/**
	 * Refuse an operation that clashes with an earlier one. Refs mean the original content, so
	 * the result of changing a block that another operation moves, copies or removes would be
	 * ambiguous.
	 *
	 * @param array $op Operation.
	 * @param int   $i  Index.
	 * @return void
	 * @throws EditError conflicting_operations, invalid_ref, invalid_argument.
	 */
	private function check_conflicts( array $op, int $i ): void {
		$mine = $this->claims( $op );
		foreach ( array_slice( $this->operations, 0, $i ) as $j => $other ) {
			$theirs = $this->claims( $other );
			$clash  = null;
			if ( null !== $mine['edits'] && $mine['edits'] === $theirs['edits'] ) {
				$clash = $mine['edits'];
			}
			foreach ( array( array( $mine, $theirs ), array( $theirs, $mine ) ) as $pair ) {
				if ( null === $pair[0]['whole'] ) {
					continue;
				}
				foreach ( array( 'edits', 'inside' ) as $key ) {
					if ( null !== $pair[1][ $key ] && self::within( $pair[1][ $key ], $pair[0]['whole'] ) ) {
						$clash = $pair[1][ $key ];
					}
				}
			}
			if ( null !== $clash ) {
				throw new EditError( "it clashes with operations[{$j}]: both concern block {$clash} or something inside it. Do them in separate calls.", 'conflicting_operations', array( 'ref' => $clash ) );
			}
		}
	}

	/**
	 * What an operation works on.
	 *
	 * @param array $op Operation.
	 * @return array{edits: string|null, whole: string|null, inside: string|null} edits: the block
	 *         it is about; whole: that block when everything in it is taken; inside: the block
	 *         something is put into.
	 * @throws EditError invalid_ref, invalid_argument.
	 */
	private function claims( array $op ): array {
		$target = 'insert' === $op['op'] || isset( $op['position'] ) || isset( $op['to'] ) ? $this->target( $op ) : null;
		return array(
			'edits'  => 'insert' === $op['op'] ? null : $this->index->node( $op['ref'] )['ref'],
			'whole'  => in_array( $op['op'], self::WHOLE, true ) ? $op['ref'] : null,
			'inside' => $target && $target['parent'] ? $target['parent']['ref'] : null,
		);
	}

	private static function within( string $ref, string $ancestor ): bool {
		return 0 === strpos( $ref . '.', $ancestor . '.' );
	}

	/**
	 * Where an operation puts something.
	 *
	 * @param array $op Operation.
	 * @return array{position: string, anchor: array, parent: array|null}
	 * @throws EditError invalid_argument, invalid_ref.
	 */
	private function target( array $op ): array {
		$position = $op['position'] ?? null;
		if ( ! in_array( $position, self::POSITIONS, true ) ) {
			throw self::argument( 'position must be one of ' . implode( ', ', self::POSITIONS ) );
		}
		$key = 'insert' === ( $op['op'] ?? 'insert' ) ? 'ref' : 'to';
		if ( ! isset( $op[ $key ] ) || ! is_string( $op[ $key ] ) ) {
			throw self::argument( $key . ' must be the ref of the block to place it next to or into' );
		}
		$anchor = $this->index->node( $op[ $key ] );
		$parent = $anchor;
		if ( 'before' === $position || 'after' === $position ) {
			$parent = '' === $anchor['parent'] ? null : $this->index->node( $anchor['parent'] );
		}
		if ( $this->protected && null === $parent ) {
			throw self::main_error();
		}
		return array(
			'position' => $position,
			'anchor'   => $anchor,
			'parent'   => $parent,
		);
	}

	/**
	 * Insert new markup.
	 *
	 * @param array $op Operation, with markup.
	 * @return void
	 * @throws EditError Any.
	 */
	private function insert( array $op ): void {
		$target = $this->target( $op );
		if ( ! isset( $op['markup'] ) || ! is_string( $op['markup'] ) ) {
			throw self::argument( 'insert needs layout (a layout tree with the new blocks) or markup (block markup)' );
		}
		$markup = self::unwrap( trim( $op['markup'] ) );
		try {
			$new = BlockIndex::parse( $markup );
		} catch ( EditError $e ) {
			throw self::argument( 'the markup to insert is damaged (unbalanced blocks, invalid attributes or invalid UTF-8)' );
		}
		$starts = array();
		foreach ( $new->children_of( '' ) as $ref ) {
			$node = $new->node( $ref );
			$this->check_place( $node, $target['parent'], false );
			$starts[] = $node['start'];
		}
		if ( ! $starts ) {
			throw self::argument( 'there is no Divi block in the markup to insert' );
		}
		$this->put( $target, $markup, $starts, $op['op'] );
	}

	/**
	 * Move or copy a block.
	 *
	 * @param array $op   Operation.
	 * @param array $node Block.
	 * @param int   $i    Index.
	 * @return void
	 * @throws EditError Any.
	 */
	private function place( array $op, array $node, int $i ): void {
		$copy = 'duplicate' === $op['op'];
		if ( $copy && ! isset( $op['position'] ) && ! isset( $op['to'] ) ) {
			$op['position'] = 'after';
			$op['to']       = $node['ref'];
		}
		$target = $this->target( $op );
		$this->check_whole( $node );
		if ( ! $copy && self::within( $target['anchor']['ref'], $node['ref'] ) ) {
			throw new EditError( 'block ' . $node['ref'] . ' cannot be moved next to or into itself.', 'invalid_position' );
		}
		$old_parent = '' === $node['parent'] ? null : $this->index->node( $node['parent'] );
		$same       = $old_parent && $target['parent'] && $old_parent['name'] === $target['parent']['name'];
		$this->check_place( $node, $target['parent'], $same );
		$text = substr( $this->index->content(), $node['start'], $node['end'] - $node['start'] );
		if ( $copy ) {
			$text = Interactions::remap_ids( Loops::remap_ids( $text, array( Loops::class, 'new_id' ) ) );
			$ids  = array_unique( array_column( $this->ids( $node ), 'html' ) );
			if ( $ids ) {
				$this->warnings[] = 'operations[' . $i . ']: the copy repeats the HTML id(s) "' . implode( '", "', $ids ) . '"; give the copy other ids (module.advanced.htmlAttributes.desktop.value.id)';
			}
		} else {
			$this->splice( $node['start'], $node['end'], '' );
		}
		$this->put( $target, $text, array( 0 ), $op['op'] );
	}

	/**
	 * Put text at a target and note where its blocks land.
	 *
	 * @param array  $target From target().
	 * @param string $text   Markup.
	 * @param int[]  $starts Offsets in $text of its top-level blocks.
	 * @param string $op     Operation name.
	 * @return void
	 */
	private function put( array $target, string $text, array $starts, string $op ): void {
		$marks = array();
		foreach ( $starts as $start ) {
			$marks[ $this->next_mark ] = $start;
			$this->touched[]           = array(
				'op'   => $op,
				'i'    => $this->current,
				'mark' => $this->next_mark++,
			);
		}
		$anchor = $target['anchor'];
		switch ( $target['position'] ) {
			case 'before':
				$this->splice( $anchor['start'], $anchor['start'], $text, $marks );
				return;
			case 'after':
				$this->splice( $anchor['end'], $anchor['end'], $text, $marks );
				return;
		}
		if ( $anchor['void'] ) {
			$this->filled[ $anchor['ref'] ][ $target['position'] ][] = array( $text, $marks );
			return;
		}
		$last = 'last_child' === $target['position'];
		$at   = $last ? $anchor['close_start'] : $anchor['open_end'];
		// In an empty container both places are the same offset: what goes last stays last.
		$this->splice( $at, $at, $text, $marks, $last && $anchor['open_end'] === $anchor['close_start'] ? 1 : 0 );
	}

	/**
	 * Open the self-closing containers that got children: `/-->` becomes `-->...<!-- /wp:name -->`.
	 *
	 * @return void
	 */
	private function fill_containers(): void {
		foreach ( $this->filled as $ref => $pieces ) {
			$node  = $this->index->node( (string) $ref );
			$text  = '-->';
			$marks = array();
			foreach ( array_merge( $pieces['first_child'] ?? array(), $pieces['last_child'] ?? array() ) as $piece ) {
				foreach ( $piece[1] as $mark => $offset ) {
					$marks[ $mark ] = strlen( $text ) + $offset;
				}
				$text .= $piece[0];
			}
			$this->splice( $node['end'] - strlen( '/-->' ), $node['end'], $text . '<!-- /wp:' . $node['name'] . ' -->', $marks );
		}
	}

	/**
	 * A block that is moved, copied or removed whole: not a column, not part of a component.
	 *
	 * @param array $node Block.
	 * @return void
	 * @throws EditError invalid_position, component_instance.
	 */
	private function check_whole( array $node ): void {
		if ( '' !== $node['parent'] ) {
			$this->refuse_component( $this->index->node( $node['parent'] ) );
		}
		self::refuse_column( self::placed_name( $node ) );
	}

	/**
	 * May this block go in this parent?
	 *
	 * @param array      $node        Block.
	 * @param array|null $parent      Parent; null = the page.
	 * @param bool       $same_parent It already lives in a parent of this kind.
	 * @return void
	 * @throws EditError invalid_position, component_instance.
	 */
	private function check_place( array $node, ?array $parent, bool $same_parent ): void {
		if ( $parent ) {
			$this->refuse_component( $parent );
		}
		$name = self::placed_name( $node );
		self::refuse_column( $name );
		if ( $parent && in_array( $parent['name'], array( 'divi/row', 'divi/row-inner' ), true ) ) {
			$columns = implode( ', ', $this->index->children_of( $parent['ref'] ) );
			throw new EditError( substr( $name, 5 ) . ' cannot go directly in a row; put it in one of its columns' . ( '' === $columns ? '' : ' (' . $columns . ')' ) . '.', 'invalid_position' );
		}
		if ( $same_parent ) {
			return;
		}
		if ( $parent && 'divi/section' === $parent['name'] && 'divi/row' !== $name && 'divi/section' !== $name && 0 !== strpos( $name, 'divi/fullwidth-' ) ) {
			throw new EditError( substr( $name, 5 ) . ' cannot go directly in a section; put it in a column, or insert a row with a column that holds it.', 'invalid_position' );
		}
		try {
			LayoutTree::assert_placement( $name, $parent && BlockIndex::WRAPPER !== $parent['name'] ? $parent['name'] : null );
		} catch ( LayoutError $e ) {
			throw new EditError( $e->getMessage() . '.', 'invalid_position' );
		}
	}

	private static function refuse_column( string $name ): void {
		if ( 'divi/column' === $name || 'divi/column-inner' === $name ) {
			throw self::column_error();
		}
	}

	private static function column_error(): EditError {
		return new EditError( 'columns cannot be inserted, moved, duplicated or removed, because the column structure of the row would have to change with them. Insert a new row with the columns you need, and remove the old one.', 'invalid_position' );
	}

	/**
	 * Name that decides where a block may go: a component instance stands for its own block.
	 *
	 * @param array $node Block.
	 * @return string
	 */
	private static function placed_name( array $node ): string {
		$name = $node['attrs']->blockName ?? null;
		return 'divi/global-layout' === $node['name'] && is_string( $name ) ? $name : $node['name'];
	}

	/**
	 * Remove the divi/placeholder wrapper of markup to insert.
	 *
	 * @param string $markup Markup.
	 * @return string
	 */
	private static function unwrap( string $markup ): string {
		if ( preg_match( '/\A<!--\s+wp:divi\/placeholder\s+-->(.*)<!--\s+\/wp:divi\/placeholder\s+-->\z/s', $markup, $m ) ) {
			return trim( $m[1] );
		}
		return $markup;
	}

	/**
	 * Ids by which other blocks can refer to a block or to something inside it.
	 *
	 * @param array $node Block.
	 * @return array[] Each {ref, html}, {ref, interaction} or {ref, loop}.
	 */
	private function ids( array $node ): array {
		$out = array();
		foreach ( $this->index->nodes() as $n ) {
			if ( ! self::within( $n['ref'], $node['ref'] ) ) {
				continue;
			}
			foreach ( array(
				'html'        => 'module.advanced.htmlAttributes.desktop.value.id',
				'interaction' => 'module.decoration.interactionTarget',
				'loop'        => Loops::PATH . '.loopId',
			) as $kind => $path ) {
				$id = AttrPath::get( $n['attrs'], $path );
				if ( is_string( $id ) && '' !== $id ) {
					$out[] = array(
						'ref' => $n['ref'],
						$kind => $id,
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Warn when blocks that stay point to something that goes.
	 *
	 * @param array[] $ids  What goes, as ids() returns it.
	 * @param string  $what Words before the ref of the lost block.
	 * @param int     $i    Index.
	 * @return void
	 */
	private function warn_lost( array $ids, string $what, int $i ): void {
		if ( ! $ids ) {
			return;
		}
		foreach ( $this->index->nodes() as $n ) {
			if ( null === $n['raw'] || $this->is_removed( $n['ref'] ) ) {
				continue;
			}
			$json    = D5::encode_attrs( $n['attrs'] );
			$strings = self::strings( $n['attrs'] );
			foreach ( $ids as $id ) {
				if ( isset( $id['html'] ) ) {
					$found = array() !== preg_grep( self::link_to( $id['html'] ), $strings );
				} elseif ( isset( $id['loop'] ) ) {
					$found = AttrPath::get( $n['attrs'], Loops::TARGET_PATH ) === $id['loop'];
				} else {
					$found = false !== strpos( str_replace( '"interactionTarget":"' . $id['interaction'] . '"', '', $json ), $id['interaction'] );
				}
				if ( $found ) {
					$this->warnings[] = 'operations[' . $i . ']: block ' . $n['ref'] . ' (' . $n['name'] . ', ref before this edit) still points to ' . $what . ' ' . $id['ref'] . ( isset( $id['html'] ) ? ' (#' . $id['html'] . ')' : '' );
				}
			}
		}
	}

	/**
	 * Pattern of a value that links to an HTML id: a URL on its own, or a link inside HTML.
	 *
	 * @param string $id HTML id.
	 * @return string
	 */
	private static function link_to( string $id ): string {
		return '/(?:\A[^\s<>]*#' . preg_quote( $id, '/' ) . '\z|\bhref\s*=\s*["\']?[^\s"\'<>]*#' . preg_quote( $id, '/' ) . '(?=["\'\s>]))/u';
	}

	/**
	 * Every string in some attributes.
	 *
	 * @param mixed $value Value.
	 * @return string[]
	 */
	private static function strings( $value ): array {
		if ( is_string( $value ) ) {
			return array( $value );
		}
		$out = array();
		foreach ( is_array( $value ) || $value instanceof \stdClass ? (array) $value : array() as $item ) {
			$out = array_merge( $out, self::strings( $item ) );
		}
		return $out;
	}

	private function is_removed( string $ref ): bool {
		foreach ( $this->operations as $op ) {
			if ( 'remove' === $op['op'] && self::within( $ref, $op['ref'] ) ) {
				return true;
			}
		}
		return false;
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
		if ( $set && D5::is_list( $set ) ) {
			throw self::argument( 'set must be an object {path: value}, not a list' );
		}
		AttrPath::check_list( $set, $unset );
		if ( $this->components && ComponentRef::BLOCK === $node['name'] && ( '' === $node['parent'] || ! $this->component_around( $this->index->node( $node['parent'] ) ) ) ) {
			$this->update_own( $node, $this->values( $set, self::placed_name( $node ), $i ), array_values( $unset ), $i );
			return;
		}
		$this->refuse_component( $node );
		$attrs = self::copy( $node['attrs'] );
		foreach ( $this->values( $set, $node['name'], $i ) as $path => $value ) {
			AttrPath::set( $attrs, (string) $path, self::like( $value, AttrPath::get( $attrs, (string) $path ) ) );
		}
		foreach ( AttrPath::last_first( $unset ) as $path ) {
			if ( ! AttrPath::unset( $attrs, $path ) ) {
				$this->warnings[] = 'operations[' . $i . ']: ' . $node['ref'] . ' has no ' . $path . ' to unset';
			}
		}
		$this->write_attrs( $node, $attrs );
		$this->touched[] = array(
			'op' => $op['op'],
			'i'  => $i,
			'at' => $node['start'],
		);
	}

	/**
	 * A new value whose empty arrays are objects where the old value has objects: decoded JSON
	 * does not tell {} from [].
	 *
	 * @param mixed $value New value.
	 * @param mixed $old   Value it replaces.
	 * @return mixed
	 */
	private static function like( $value, $old ) {
		if ( array() === $value ) {
			return $old instanceof \stdClass ? new \stdClass() : $value;
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		$old = (array) $old;
		foreach ( $value as $key => $item ) {
			$value[ $key ] = self::like( $item, $old[ $key ] ?? null );
		}
		return $value;
	}

	/**
	 * Values of set, ready to store.
	 *
	 * @param array  $set  {path: value} as given.
	 * @param string $name Block name.
	 * @param int    $i    Index of the operation.
	 * @return array {path: value}
	 * @throws EditError invalid_argument.
	 */
	private function values( array $set, string $name, int $i ): array {
		foreach ( $set as $path => $value ) {
			try {
				$value = LayoutTree::resolve_value( $value, "operations[{$i}].set.{$path}" );
			} catch ( LayoutError $e ) {
				throw self::argument( $e->getMessage() );
			}
			if ( $this->clean ) {
				$clean = ( $this->clean )( $name, $value );
				if ( D5::encode_attrs( (object) array( 'v' => $clean ) ) !== D5::encode_attrs( (object) array( 'v' => $value ) ) ) {
					$this->warnings[] = 'operations[' . $i . ']: HTML that your account cannot save was changed or removed in ' . $path;
				}
				$value = $clean;
			}
			$set[ $path ] = $value;
		}
		return $set;
	}

	/**
	 * Change the values that this page has of its own for a component.
	 *
	 * @param array    $node  The block that shows the component.
	 * @param array    $set   {path: value}.
	 * @param string[] $unset Paths.
	 * @param int      $i     Index.
	 * @return void
	 * @throws EditError component_instance, unknown_component, unsupported_content.
	 */
	private function update_own( array $node, array $set, array $unset, int $i ): void {
		$found = $this->original( $node );
		$own   = array_keys( ComponentRef::own( $node['attrs'], $found['map'] ) );
		$new   = ComponentRef::change( $node['attrs'], $set, $unset, $found['map'], BlockIndex::parse( $found['content'] )->node( '1' )['attrs'] );
		foreach ( $unset as $path ) {
			$had = array_filter(
				$own,
				static function ( $have ) use ( $path ) {
					return self::within( $have, $path ) || self::within( $path, $have );
				}
			);
			if ( ! $had ) {
				$this->warnings[] = 'operations[' . $i . ']: ' . $node['ref'] . ' has no own ' . $path . '; it already shows the value of the component';
			}
		}
		$this->write_attrs( $node, $new );
		$this->touched[] = array(
			'op' => 'update',
			'i'  => $i,
			'at' => $node['start'],
		);
	}

	/**
	 * Replace the block that shows a component with an independent copy.
	 *
	 * @param array $node Block.
	 * @return void
	 * @throws EditError invalid_argument, component_instance, unknown_component, unsupported_content.
	 */
	private function detach( array $node ): void {
		$this->check_whole( $node );
		if ( ComponentRef::BLOCK !== $node['name'] ) {
			throw self::argument( 'block ' . $node['ref'] . ( $node['component'] ? rtrim( self::MARKED, '.' ) : ' does not show a component, so there is nothing to detach' ) );
		}
		$found = $this->original( $node );
		foreach ( $this->index->nodes() as $inner ) {
			if ( $inner['ref'] === $node['ref'] || ! self::within( $inner['ref'], $node['ref'] ) ) {
				continue;
			}
			// Before 5.21 there is no list of own paths: having fields for them is all that shows.
			$own = $inner['attrs']->{ComponentRef::PATHS} ?? $inner['attrs']->{ComponentRef::MAP} ?? null;
			if ( $own ) {
				throw new EditError( 'Block ' . $inner['ref'] . ' inside this component has values of its own on this page, and a copy would lose them. Detach it in the Visual Builder.', 'unsupported_content', array( 'ref' => $inner['ref'] ) );
			}
		}
		$text   = ComponentRef::detach( $node['attrs'], $found['content'], $found['map'] );
		$text   = Interactions::remap_ids( Loops::remap_ids( $text, array( Loops::class, 'new_id' ) ) );
		$target = array(
			'position' => 'before',
			'anchor'   => $node,
			'parent'   => null,
		);
		$this->splice( $node['start'], $node['end'], '' );
		$this->put( $target, $text, array( 0 ), 'detach' );
	}

	/**
	 * The component that a block shows.
	 *
	 * @param array $node Block.
	 * @return array See Components::find().
	 * @throws EditError component_instance, unknown_component.
	 */
	private function original( array $node ): array {
		if ( ! $this->components ) {
			$this->refuse_component( $node );
		}
		$id    = $node['attrs']->globalModule ?? null;
		$id    = is_scalar( $id ) ? (int) $id : 0;
		$found = ( $this->components )( $id );
		if ( ! $found ) {
			throw new EditError( 'Block ' . $node['ref'] . ' shows component ' . $id . ', which this site does not have, is not published or is in Divi 4 format.', 'unknown_component', array( 'ref' => $node['ref'], 'id' => $id ) );
		}
		return $found;
	}

	/**
	 * Turn a loop on, change it or turn it off.
	 *
	 * @param array $op   Operation; loop has stored keys (Loops::from_input()), or is null.
	 * @param array $node Block.
	 * @param int   $i    Index.
	 * @return void
	 * @throws EditError Any.
	 */
	private function set_loop( array $op, array $node, int $i ): void {
		if ( ! array_key_exists( 'loop', $op ) || ( null !== $op['loop'] && ! is_array( $op['loop'] ) ) ) {
			throw self::argument( 'set_loop needs loop: an object with the settings, or null to turn the loop off' );
		}
		$this->refuse_component( $node );
		$attrs = self::copy( $node['attrs'] );
		$loop  = AttrPath::get( $attrs, Loops::PATH );
		$loop  = $loop instanceof \stdClass ? $loop : null;
		if ( null !== $op['loop'] ) {
			AttrPath::set( $attrs, Loops::PATH, Loops::merge( $loop, $op['loop'], array( Loops::class, 'new_id' ) ) );
		} elseif ( ! Loops::is_on( $attrs ) ) {
			$this->warnings[] = 'operations[' . $i . ']: block ' . $node['ref'] . ' has no loop to turn off';
		} else {
			Loops::refuse_other_kinds( $loop );
			$id = $loop->loopId ?? null;
			unset( $loop->enable, $loop->loopId );
			if ( is_string( $id ) ) {
				$this->warn_lost( array( array( 'ref' => $node['ref'], 'loop' => $id ) ), 'the loop that was turned off in', $i );
			}
		}
		$this->write_attrs( $node, $attrs );
		$this->touched[] = array(
			'op' => $op['op'],
			'i'  => $i,
			'at' => $node['start'],
		);
	}

	/**
	 * Make a module use presets, or none.
	 *
	 * @param array $op   Operation.
	 * @param array $node Block.
	 * @param int   $i    Index of the operation.
	 * @return void
	 * @throws EditError invalid_argument, unknown_preset, component_instance.
	 */
	private function set_preset( array $op, array $node, int $i ): void {
		$clear = $op['clear_styles'] ?? false;
		$ids   = Presets::input( $op['preset'] ?? null );
		if ( ! array_key_exists( 'preset', $op ) || ( null !== $op['preset'] && ! $ids ) || ! is_bool( $clear ) ) {
			throw self::argument( 'set_preset needs preset: an id from divi_list_presets, a list of ids, or null for none; clear_styles is true or false' );
		}
		if ( $clear && ! $ids ) {
			throw self::argument( 'clear_styles needs a preset: it removes the values that the preset sets' );
		}
		$this->refuse_component( $node );
		$at    = 'operations[' . $i . ']: ' . $node['ref'];
		$attrs = self::copy( $node['attrs'] );
		if ( $ids ) {
			$hidden = $this->own_values( $node, $attrs, $ids );
			foreach ( $clear ? $hidden : array() as $path ) {
				self::prune( $attrs, $path );
			}
			if ( $hidden && ! $clear ) {
				$this->warnings[] = $at . ' has ' . count( $hidden ) . ' value(s) of its own that win over the preset. Pass clear_styles=true to remove them.';
			}
			$attrs->modulePreset = $ids;
		} elseif ( isset( $attrs->modulePreset ) ) {
			unset( $attrs->modulePreset );
			$this->warnings[] = $at . ' lost the style of its preset. It now shows its own values and the default preset of its type, if there is one.';
		} else {
			$this->warnings[] = $at . ' has no preset to remove';
		}
		$this->write_attrs( $node, $attrs );
		$this->touched[] = array(
			'op' => $op['op'],
			'i'  => $i,
			'at' => $node['start'],
		);
	}

	/**
	 * Paths of a block's own values that some presets set too.
	 *
	 * @param array     $node  Block.
	 * @param \stdClass $attrs Its attributes.
	 * @param string[]  $ids   Preset ids.
	 * @return string[]
	 * @throws EditError unknown_preset.
	 */
	private function own_values( array $node, \stdClass $attrs, array $ids ): array {
		$module = Presets::owner( $node['name'], (array) json_decode( (string) $node['raw'], true ) );
		$paths  = array();
		foreach ( $this->presets ? $ids : array() as $id ) {
			$preset = ( $this->presets )( $module, $id );
			if ( null === $preset ) {
				throw new EditError( 'This site has no ' . $module . ' preset with id "' . $id . '". divi_list_presets with module="' . $module . '" gives the ids.', 'unknown_preset', array( 'id' => $id ) );
			}
			$paths = array_merge( $paths, PresetStyle::paths( $preset ) );
		}
		return array_values(
			array_filter(
				array_unique( $paths ),
				static function ( $path ) use ( $attrs ) {
					return null !== AttrPath::get( $attrs, $path );
				}
			)
		);
	}

	/**
	 * Remove a value and the objects this leaves empty.
	 *
	 * @param \stdClass $attrs Attributes, changed in place.
	 * @param string    $path  Path of the value.
	 * @return void
	 */
	private static function prune( \stdClass $attrs, string $path ): void {
		do {
			AttrPath::unset( $attrs, $path );
			$end    = strrpos( $path, '.' );
			$path   = false === $end ? '' : substr( $path, 0, $end );
			$parent = '' === $path ? null : AttrPath::get( $attrs, $path );
		} while ( $parent instanceof \stdClass && ! get_object_vars( $parent ) );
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
		$around = $this->component_around( $node );
		if ( ! $around ) {
			return;
		}
		if ( ComponentRef::BLOCK !== $around['name'] ) {
			throw new EditError( 'Block ' . $around['ref'] . self::MARKED, 'component_instance', array( 'ref' => $around['ref'] ) );
		}
		$id    = $around['attrs']->globalModule ?? null;
		$id    = is_scalar( $id ) ? (int) $id : 0;
		$found = $this->components ? ( $this->components )( $id ) : null;
		$what  = $found ? 'the component "' . $found['title'] . '" (' . $id . ')' : 'a Divi component (global item)';
		$next  = $found
			? 'To change it on every page, edit the original: divi_edit_layout with post_id ' . $id . '. To make this one independent, use the operation detach.'
			: 'The whole instance can be moved, duplicated or removed.';
		throw new EditError( 'Block ' . $around['ref'] . ' shows ' . $what . ', so its content cannot be edited here. ' . $next, 'component_instance', array( 'ref' => $around['ref'] ) );
	}

	/**
	 * @param array $node Node.
	 * @return array|null The node itself or the nearest one around it that is a component instance.
	 */
	private function component_around( array $node ): ?array {
		while ( ! $node['component'] ) {
			if ( '' === $node['parent'] ) {
				return null;
			}
			$node = $this->index->node( $node['parent'] );
		}
		return $node;
	}

	/**
	 * Note a replacement for finish().
	 *
	 * @param int    $start First byte to replace.
	 * @param int    $end   Byte after the last one; the same as $start to insert.
	 * @param string $text  New text.
	 * @param array  $marks Mark => offset in $text.
	 * @param int    $rank  Order among insertions at the same offset, before the order of the call.
	 * @return void
	 */
	private function splice( int $start, int $end, string $text, array $marks = array(), int $rank = 0 ): void {
		$this->splices[] = array(
			'start' => $start,
			'end'   => $end,
			'text'  => $text,
			'marks' => $marks,
			'rank'  => $rank,
			'order' => count( $this->splices ),
		);
	}

	/**
	 * Apply the replacements and find where each touched block landed.
	 *
	 * @return array Result of apply().
	 * @throws EditError invalid_position, unsupported_content.
	 */
	private function finish(): array {
		$this->fill_containers();
		usort(
			$this->splices,
			static function ( $a, $b ) {
				// At the same offset: insertions first, in the order they were asked for.
				return array( $a['start'], $a['end'], $a['rank'], $a['order'] ) <=> array( $b['start'], $b['end'], $b['rank'], $b['order'] );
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
		if ( ! $index->nodes() ) {
			throw new EditError( 'This would leave the page without any section. Insert the new section in the same call, or use divi_apply_layout to replace the design.', 'invalid_position' );
		}
		foreach ( $index->nodes() as $node ) {
			$refs[ $node['start'] ] = $node;
		}
		$touched = array();
		$landed  = array();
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
			if ( in_array( $t['op'], array( 'set_loop', 'insert' ), true ) ) {
				foreach ( $index->nodes() as $node ) {
					if ( $node['ref'] === $refs[ $at ]['ref'] || ( 'insert' === $t['op'] && self::within( $node['ref'], $refs[ $at ]['ref'] ) ) ) {
						$row = Loops::crowded_row( $index, $node );
						if ( null !== $row ) {
							$this->warnings[] = 'operations[' . $t['i'] . ']: all the copies will share one line, because the parent block ' . $row . ' (ref after this edit) does not wrap. Set ' . Loops::WRAP_PATH . ' to "wrap" on it.';
						}
					}
				}
			}
			$landed[]  = array( $t['i'], $refs[ $at ]['ref'] );
			$touched[] = array(
				'op'   => $t['op'],
				'ref'  => $refs[ $at ]['ref'],
				'name' => $refs[ $at ]['name'],
			);
		}
		$this->refuse_nested_loops( $index, $landed );
		return array(
			'content'  => $new,
			'touched'  => $touched,
			'warnings' => $this->warnings,
		);
	}

	/**
	 * Refuse the edit when it puts a loop inside another one. Nested loops the page already had
	 * do not count.
	 *
	 * @param BlockIndex $index  Result.
	 * @param array[]    $landed Touched blocks: [ operation index, ref in the result ].
	 * @return void
	 * @throws EditError unsupported_content.
	 */
	private function refuse_nested_loops( BlockIndex $index, array $landed ): void {
		$pairs = self::nested_loops( $index );
		if ( count( $pairs ) <= count( self::nested_loops( $this->index ) ) ) {
			return;
		}
		foreach ( $landed as $block ) {
			foreach ( $pairs as $pair ) {
				if ( self::within( $pair[1], $block[1] ) || $pair[0] === $block[1] ) {
					throw new EditError( "operations[{$block[0]}]: this would put a loop (block {$pair[1]} of the result) inside another loop (block {$pair[0]}). Divi does not support nested loops.", 'unsupported_content', array( 'operation' => $block[0] ) );
				}
			}
		}
		throw new EditError( 'This would put a loop inside another loop. Divi does not support nested loops.', 'unsupported_content' );
	}

	/**
	 * @param BlockIndex $index Blocks.
	 * @return array[] Each [ outer ref, inner ref ].
	 */
	private static function nested_loops( BlockIndex $index ): array {
		$loops = array();
		foreach ( $index->nodes() as $node ) {
			if ( Loops::is_on( $node['attrs'] ) ) {
				$loops[] = $node['ref'];
			}
		}
		$pairs = array();
		foreach ( $loops as $outer ) {
			foreach ( $loops as $inner ) {
				if ( $outer !== $inner && self::within( $inner, $outer ) ) {
					$pairs[] = array( $outer, $inner );
				}
			}
		}
		return $pairs;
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
