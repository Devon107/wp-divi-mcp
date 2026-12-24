<?php
/**
 * Unit tests for WPDM\Divi\LayoutEditor.
 *
 * @package WPDM
 */

use WPDM\Divi\AttrPath;
use WPDM\Divi\BlockIndex;
use WPDM\Divi\EditError;
use WPDM\Divi\LayoutEditor;
use WPDM\Divi\Loops;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

require_once __DIR__ . '/InspectorTest.php';

class LayoutEditorTest extends TestCase {

	const TEXT_PATH = 'content.innerContent.desktop.value';

	private static function edit( string $content, array ...$operations ): array {
		return ( new LayoutEditor( $content ) )->apply( $operations );
	}

	private function refuses( string $code, string $content, array ...$operations ): EditError {
		try {
			self::edit( $content, ...$operations );
		} catch ( EditError $e ) {
			$this->assertSame( $code, $e->error_code(), $e->getMessage() );
			return $e;
		}
		$this->fail( 'Expected ' . $code . ' for ' . json_encode( $operations ) );
	}

	// ----- update ----------------------------------------------------------

	public function test_update_changes_only_that_opening_comment() {
		$before = InspectorTest::PAGE;
		$node   = BlockIndex::parse( $before )->node( '1.1.1.2' );
		$out    = self::edit(
			$before,
			array(
				'op'  => 'update',
				'ref' => '1.1.1.2',
				'set' => array( self::TEXT_PATH => '<p>Ñandú 🙂</p>' ),
			)
		);
		$this->assertSame( substr( $before, 0, $node['start'] ), substr( $out['content'], 0, $node['start'] ) );
		$this->assertStringEndsWith( substr( $before, $node['end'] ), $out['content'] );
		$this->assertSame( '<p>Ñandú 🙂</p>', AttrPath::get( BlockIndex::parse( $out['content'] )->node( '1.1.1.2' )['attrs'], self::TEXT_PATH ) );
		$this->assertStringContainsString( 'gcid-brand', $out['content'] );
		$this->assertSame( array( array( 'op' => 'update', 'ref' => '1.1.1.2', 'name' => 'divi/text' ) ), $out['touched'] );
		$this->assertSame( array(), $out['warnings'] );
	}

	public function test_update_a_block_without_attributes() {
		$out = self::edit( '<!-- wp:divi/section --><!-- wp:divi/row /--><!-- /wp:divi/section -->', array( 'op' => 'update', 'ref' => '1', 'set' => array( 'a.b' => 1 ) ), array( 'op' => 'update', 'ref' => '1.1', 'set' => array( 'c' => 'd' ) ) );
		$this->assertSame( '<!-- wp:divi/section {"a":{"b":1}} --><!-- wp:divi/row {"c":"d"} /--><!-- /wp:divi/section -->', $out['content'] );
	}

	public function test_update_keeps_the_type_of_every_other_value() {
		$out = self::edit( '<!-- wp:divi/section {"o":{},"l":[],"i":1,"f":1.5,"w":2.0,"t":true,"n":null,"x":"a"} /-->', array( 'op' => 'update', 'ref' => '1', 'set' => array( 'x' => 'b' ) ) );
		$this->assertSame( '<!-- wp:divi/section {"o":{},"l":[],"i":1,"f":1.5,"w":2.0,"t":true,"n":null,"x":"b"} /-->', $out['content'] );
	}

	public function test_an_empty_value_keeps_the_kind_of_the_one_it_replaces() {
		$page = '<!-- wp:divi/section {"o":{"a":1},"l":[1],"d":{"o":{"a":1},"l":[1],"k":1}} /-->';
		$out  = self::edit( $page, array( 'op' => 'update', 'ref' => '1', 'set' => array( 'o' => array(), 'l' => array(), 'd' => array( 'o' => array(), 'l' => array() ) ) ) );
		$this->assertSame( '<!-- wp:divi/section {"o":{},"l":[],"d":{"o":{},"l":[]}} /-->', $out['content'] );
		// An empty object that arrives as one stays one, also where there was nothing.
		$out = self::edit( $page, array( 'op' => 'update', 'ref' => '1', 'set' => array( 'n' => new stdClass(), 'm' => array() ) ) );
		$this->assertStringContainsString( '"n":{},"m":[]', $out['content'] );
	}

	public function test_update_resolves_value_helpers() {
		$out   = self::edit( InspectorTest::PAGE, array( 'op' => 'update', 'ref' => '1', 'set' => array( 'module.decoration.background.desktop.value.color' => array( '$color_var' => 'gcid-brand' ) ) ) );
		$value = AttrPath::get( BlockIndex::parse( $out['content'] )->node( '1' )['attrs'], 'module.decoration.background.desktop.value.color' );
		$this->assertSame( WPDM\Divi\D5::color_var( 'gcid-brand' ), $value );
		$this->refuses( 'invalid_argument', InspectorTest::PAGE, array( 'op' => 'update', 'ref' => '1', 'set' => array( 'a' => array( '$nope' => 1 ) ) ) );
	}

	public function test_update_with_the_same_value_changes_nothing() {
		$out = self::edit( InspectorTest::PAGE, array( 'op' => 'update', 'ref' => '1', 'set' => array( 'module.meta.adminLabel.desktop.value' => 'Hero' ) ) );
		$this->assertSame( InspectorTest::PAGE, $out['content'] );
		$this->assertSame( '1', $out['touched'][0]['ref'] );
	}

	public function test_unset() {
		$out = self::edit( InspectorTest::PAGE, array( 'op' => 'update', 'ref' => '1', 'unset' => array( 'module.meta', 'module.nope' ) ) );
		$this->assertStringContainsString( '<!-- wp:divi/section {"module":{}} -->', $out['content'] );
		$this->assertCount( 1, $out['warnings'] );
		$this->assertStringContainsString( 'module.nope', $out['warnings'][0] );
	}

	public function test_unset_items_means_the_inspected_list() {
		$page = '<!-- wp:divi/section {"items":["0","1","2","3","4","5","6","7","8","9","10"],"o":[{"l":1},{"l":2},{"l":3}]} /-->';
		$out  = self::edit( $page, array( 'op' => 'update', 'ref' => '1', 'unset' => array( 'items.0', 'items.10', 'items.2', 'o.0', 'o.1.l' ) ) );
		$this->assertSame( '<!-- wp:divi/section {"items":["1","3","4","5","6","7","8","9"],"o":[{},{"l":3}]} /-->', $out['content'] );
	}

	/** @dataProvider bad_operations */
	public function test_bad_operations( array $operations, string $needle ) {
		$e = $this->refuses( 'invalid_argument', InspectorTest::PAGE, ...$operations );
		$this->assertStringContainsString( $needle, $e->getMessage() );
	}

	public static function bad_operations(): array {
		$ok = array( 'op' => 'update', 'ref' => '1', 'set' => array( 'a' => 1 ) );
		return array(
			'none'             => array( array(), 'operations' ),
			'too many'         => array( array_fill( 0, 21, $ok ), '20' ),
			'unknown op'       => array( array( array( 'op' => 'explode', 'ref' => '1' ) ), 'operations[0].op' ),
			'no op'            => array( array( array( 'ref' => '1' ) ), 'operations[0].op' ),
			'unknown field'    => array( array( $ok, array_merge( $ok, array( 'foo' => 1 ) ) ), 'operations[1].foo' ),
			'no ref'           => array( array( array( 'op' => 'update', 'set' => array( 'a' => 1 ) ) ), 'operations[0].ref' ),
			'nothing to do'    => array( array( array( 'op' => 'update', 'ref' => '1' ) ), 'set' ),
			'overlapping'      => array( array( array( 'op' => 'update', 'ref' => '1', 'set' => array( 'a.b' => 1 ), 'unset' => array( 'a' ) ) ), 'a.b' ),
			'set as a list'    => array( array( array( 'op' => 'update', 'ref' => '1', 'set' => array( 'a' ) ) ), 'set must be an object' ),
			'overlapping sets' => array( array( array( 'op' => 'update', 'ref' => '1', 'set' => array( 'a' => 1, 'a.b' => 1 ) ) ), 'a.b' ),
			'bad path'         => array( array( array( 'op' => 'update', 'ref' => '1', 'set' => array( 'a..b' => 1 ) ) ), 'a..b' ),
		);
	}

	public function test_error_data_names_the_operation() {
		$ok = array( 'op' => 'update', 'ref' => '1', 'set' => array( 'a' => 1 ) );
		$e  = $this->refuses( 'invalid_ref', InspectorTest::PAGE, $ok, array( 'op' => 'update', 'ref' => '8', 'set' => array( 'a' => 1 ) ) );
		$this->assertSame( 1, $e->data()['operation'] );
	}

	public function test_component_instances_cannot_be_edited_inside() {
		$page = '<!-- wp:divi/global-layout {"globalModule":"99","blockName":"divi/section"} --><!-- wp:divi/section {"globalParent":"99"} --><!-- wp:divi/row /--><!-- /wp:divi/section --><!-- /wp:divi/global-layout --><!-- wp:divi/section /-->';
		foreach ( array( '1', '1.1', '1.1.1' ) as $ref ) {
			$this->refuses( 'component_instance', $page, array( 'op' => 'update', 'ref' => $ref, 'set' => array( 'a' => 1 ) ) );
		}
		$this->assertStringContainsString( '{"a":1}', self::edit( $page, array( 'op' => 'update', 'ref' => '2', 'set' => array( 'a' => 1 ) ) )['content'] );
	}

	// ----- insert, move, duplicate, remove ------------------------------------

	/**
	 * Section 1: row with columns [a, b] and [void]; section 2: row, column [c]. A core block, text and
	 * newlines sit between blocks.
	 */
	const PAGE = "<!-- wp:divi/placeholder -->\n"
		. '<!-- wp:divi/section {"s":1} --><!-- wp:divi/row -->'
		. '<!-- wp:divi/column -->{A}{B}<!-- /wp:divi/column --><!-- wp:divi/column /-->'
		. "<!-- /wp:divi/row --><!-- /wp:divi/section -->\n<!-- wp:paragraph --><p>core</p><!-- /wp:paragraph --> stray \n"
		. '<!-- wp:divi/section {"s":2} --><!-- wp:divi/row --><!-- wp:divi/column -->{C}<!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section -->'
		. "\n<!-- /wp:divi/placeholder -->";

	const NEW_SECTION = '<!-- wp:divi/section --><!-- wp:divi/row --><!-- wp:divi/column /--><!-- /wp:divi/row --><!-- /wp:divi/section -->';

	private static function text( string $id ): string {
		return '<!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"' . $id . '"}}}} /-->';
	}

	private static function page( string $a = '', string $b = '', string $c = '' ): string {
		return strtr(
			self::PAGE,
			array(
				'{A}' => '' === $a ? self::text( 'a' ) : $a,
				'{B}' => '' === $b ? self::text( 'b' ) : $b,
				'{C}' => '' === $c ? self::text( 'c' ) : $c,
			)
		);
	}

	private static function insert( string $position, string $ref, string $markup ): array {
		return array( 'op' => 'insert', 'position' => $position, 'ref' => $ref, 'markup' => $markup );
	}

	/** Texts by ref, e.g. "1.1.1.1=a 1.1.1.2=b". */
	private static function map( string $content ): string {
		$out = array();
		foreach ( BlockIndex::parse( $content )->nodes() as $node ) {
			if ( 'divi/text' === $node['name'] ) {
				$out[] = $node['ref'] . '=' . AttrPath::get( $node['attrs'], self::TEXT_PATH );
			}
		}
		return implode( ' ', $out );
	}

	public function test_insert_section_between_two_leaves_the_rest_identical() {
		$page = InspectorTest::PAGE;
		$at   = BlockIndex::parse( $page )->node( '1' )['end'];
		$out  = self::edit( $page, self::insert( 'after', '1', self::NEW_SECTION ) );
		$this->assertSame( substr( $page, 0, $at ) . self::NEW_SECTION . substr( $page, $at ), $out['content'] );
		$this->assertSame( array( array( 'op' => 'insert', 'ref' => '2', 'name' => 'divi/section' ) ), $out['touched'] );
	}

	/** @dataProvider positions */
	public function test_insert_module_positions( string $position, string $ref, string $map, string $new_ref ) {
		$out = self::edit( self::page(), self::insert( $position, $ref, self::text( 'x' ) ) );
		$this->assertSame( $map, self::map( $out['content'] ) );
		$this->assertSame( $new_ref, $out['touched'][0]['ref'] );
		$this->assertStringContainsString( "<p>core</p><!-- /wp:paragraph --> stray \n", $out['content'] );
	}

	public static function positions(): array {
		return array(
			'before'                 => array( 'before', '1.1.1.2', '1.1.1.1=a 1.1.1.2=x 1.1.1.3=b 2.1.1.1=c', '1.1.1.2' ),
			'after'                  => array( 'after', '1.1.1.2', '1.1.1.1=a 1.1.1.2=b 1.1.1.3=x 2.1.1.1=c', '1.1.1.3' ),
			'first_child'            => array( 'first_child', '1.1.1', '1.1.1.1=x 1.1.1.2=a 1.1.1.3=b 2.1.1.1=c', '1.1.1.1' ),
			'last_child'             => array( 'last_child', '1.1.1', '1.1.1.1=a 1.1.1.2=b 1.1.1.3=x 2.1.1.1=c', '1.1.1.3' ),
			'first_child of a void'  => array( 'first_child', '1.1.2', '1.1.1.1=a 1.1.1.2=b 1.1.2.1=x 2.1.1.1=c', '1.1.2.1' ),
			'last_child of a void'   => array( 'last_child', '1.1.2', '1.1.1.1=a 1.1.1.2=b 1.1.2.1=x 2.1.1.1=c', '1.1.2.1' ),
		);
	}

	public function test_inserts_into_a_void_container_that_is_also_updated() {
		$out = self::edit(
			self::page(),
			self::insert( 'last_child', '1.1.2', self::text( 'x' ) ),
			self::insert( 'first_child', '1.1.2', self::text( 'y' ) ),
			array( 'op' => 'update', 'ref' => '1.1.2', 'set' => array( 'k' => 'v' ) ),
			self::insert( 'last_child', '1.1.2', self::text( 'z' ) )
		);
		$this->assertSame( '1.1.1.1=a 1.1.1.2=b 1.1.2.1=y 1.1.2.2=x 1.1.2.3=z 2.1.1.1=c', self::map( $out['content'] ) );
		$this->assertStringContainsString( '<!-- wp:divi/column {"k":"v"} -->', $out['content'] );
		$this->assertSame( array( '1.1.2.2', '1.1.2.1', '1.1.2', '1.1.2.3' ), array_column( $out['touched'], 'ref' ) );
	}

	public function test_first_and_last_child_of_an_empty_container_keep_their_place() {
		$page = str_replace( '<!-- wp:divi/column /-->', '<!-- wp:divi/column --><!-- /wp:divi/column -->', self::page() );
		$out  = self::edit(
			$page,
			self::insert( 'last_child', '1.1.2', self::text( 'x' ) ),
			self::insert( 'first_child', '1.1.2', self::text( 'y' ) ),
			self::insert( 'last_child', '1.1.2', self::text( 'z' ) )
		);
		$this->assertSame( '1.1.1.1=a 1.1.1.2=b 1.1.2.1=y 1.1.2.2=x 1.1.2.3=z 2.1.1.1=c', self::map( $out['content'] ) );
		$this->assertSame( array( '1.1.2.2', '1.1.2.1', '1.1.2.3' ), array_column( $out['touched'], 'ref' ) );
	}

	public function test_inserts_at_the_same_point_keep_call_order() {
		$out = self::edit( self::page(), self::insert( 'after', '1.1.1.1', self::text( 'x' ) . self::text( 'y' ) ), self::insert( 'after', '1.1.1.1', self::text( 'z' ) ) );
		$this->assertSame( '1.1.1.1=a 1.1.1.2=x 1.1.1.3=y 1.1.1.4=z 1.1.1.5=b 2.1.1.1=c', self::map( $out['content'] ) );
		$this->assertSame( array( '1.1.1.2', '1.1.1.3', '1.1.1.4' ), array_column( $out['touched'], 'ref' ) );
	}

	public function test_insert_accepts_a_placeholder_wrapper_and_refuses_nothing_to_insert() {
		$out = self::edit( self::page(), self::insert( 'after', '2', '<!-- wp:divi/placeholder -->' . self::NEW_SECTION . '<!-- /wp:divi/placeholder -->' ) );
		$this->assertSame( '3', $out['touched'][0]['ref'] );
		$this->assertSame( 2, substr_count( $out['content'], 'wp:divi/placeholder' ) );
		foreach ( array( '', ' ', '<p>x</p>', '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->' ) as $markup ) {
			$this->refuses( 'invalid_argument', self::page(), self::insert( 'after', '1', $markup ) );
		}
		$this->refuses( 'invalid_argument', self::page(), self::insert( 'after', '1', '<!-- wp:divi/section -->' ) );
		$this->refuses( 'invalid_argument', self::page(), self::insert( 'beside', '1', self::NEW_SECTION ) );
	}

	public function test_move() {
		$out = self::edit( self::page(), array( 'op' => 'move', 'ref' => '1.1.1.1', 'position' => 'last_child', 'to' => '2.1.1' ) );
		$this->assertSame( '1.1.1.1=b 2.1.1.1=c 2.1.1.2=a', self::map( $out['content'] ) );
		$this->assertSame( array( array( 'op' => 'move', 'ref' => '2.1.1.2', 'name' => 'divi/text' ) ), $out['touched'] );

		$page    = self::page();
		$section = BlockIndex::parse( $page )->node( '2' );
		$bytes   = substr( $page, $section['start'], $section['end'] - $section['start'] );
		$out     = self::edit( $page, array( 'op' => 'move', 'ref' => '2', 'position' => 'before', 'to' => '1' ) );
		$this->assertSame( '1.1.1.1=c 2.1.1.1=a 2.1.1.2=b', self::map( $out['content'] ) );
		$this->assertSame( 1, substr_count( $out['content'], $bytes ) );
		$this->assertSame( strlen( $page ), strlen( $out['content'] ) );
	}

	public function test_move_next_to_or_into_itself_is_refused() {
		foreach ( array( array( '1.1.1.1', 'after', '1.1.1.1' ), array( '1', 'last_child', '1' ), array( '1', 'after', '1.1' ) ) as $m ) {
			$this->refuses( 'invalid_position', self::page(), array( 'op' => 'move', 'ref' => $m[0], 'position' => $m[1], 'to' => $m[2] ) );
		}
	}

	public function test_duplicate() {
		$out = self::edit( self::page(), array( 'op' => 'duplicate', 'ref' => '1.1.1.1' ) );
		$this->assertSame( '1.1.1.1=a 1.1.1.2=a 1.1.1.3=b 2.1.1.1=c', self::map( $out['content'] ) );
		$this->assertSame( '1.1.1.2', $out['touched'][0]['ref'] );
		$out = self::edit( self::page(), array( 'op' => 'duplicate', 'ref' => '1', 'position' => 'after', 'to' => '2' ) );
		$this->assertSame( '1.1.1.1=a 1.1.1.2=b 2.1.1.1=c 3.1.1.1=a 3.1.1.2=b', self::map( $out['content'] ) );
		$this->refuses( 'invalid_argument', self::page(), array( 'op' => 'duplicate', 'ref' => '1', 'to' => '2' ) );
	}

	public function test_remove() {
		$page = self::page();
		$out  = self::edit( $page, array( 'op' => 'remove', 'ref' => '1.1.1.1' ) );
		$this->assertSame( str_replace( self::text( 'a' ), '', $page ), $out['content'] );
		$this->assertSame( array(), $out['touched'] );
		$this->refuses( 'invalid_position', '<!-- wp:divi/placeholder -->' . self::NEW_SECTION . '<!-- /wp:divi/placeholder -->', array( 'op' => 'remove', 'ref' => '1' ) );
		$this->refuses( 'invalid_position', $page, array( 'op' => 'remove', 'ref' => '1' ), array( 'op' => 'remove', 'ref' => '2' ) );
	}

	public function test_replace_is_remove_plus_insert_next_to_it() {
		$out = self::edit( self::page(), array( 'op' => 'remove', 'ref' => '1.1.1.1' ), self::insert( 'after', '1.1.1.1', self::text( 'x' ) ) );
		$this->assertSame( '1.1.1.1=x 1.1.1.2=b 2.1.1.1=c', self::map( $out['content'] ) );
	}

	public function test_all_refs_mean_the_inspected_content() {
		$out = self::edit(
			self::page(),
			self::insert( 'before', '1', self::NEW_SECTION ),
			array( 'op' => 'update', 'ref' => '1.1.1.2', 'set' => array( self::TEXT_PATH => 'B' ) ),
			array( 'op' => 'remove', 'ref' => '2' )
		);
		$this->assertSame( '2.1.1.1=a 2.1.1.2=B', self::map( $out['content'] ) );
		$this->assertSame( array( '1', '2.1.1.2' ), array_column( $out['touched'], 'ref' ) );
	}

	public function test_conflicts() {
		$update = array( 'op' => 'update', 'ref' => '1.1.1.1', 'set' => array( 'a' => 1 ) );
		$remove = array( 'op' => 'remove', 'ref' => '1' );
		$move   = array( 'op' => 'move', 'ref' => '1.1', 'position' => 'last_child', 'to' => '2' );
		foreach ( array(
			array( $update, $update ),
			array( $update, $remove ),
			array( $remove, $update ),
			array( $move, $update ),
			array( $remove, self::insert( 'last_child', '1.1.1', self::text( 'x' ) ) ),
			array( $remove, self::insert( 'last_child', '1', '<!-- wp:divi/row /-->' ) ),
			array( $remove, array( 'op' => 'move', 'ref' => '2.1.1.1', 'position' => 'after', 'to' => '1.1.1.1' ) ),
		) as $operations ) {
			$e = $this->refuses( 'conflicting_operations', self::page(), ...$operations );
			$this->assertSame( 1, $e->data()['operation'] );
		}
		// A container and a block inside it can both be updated.
		$this->assertCount( 2, self::edit( self::page(), $update, array( 'op' => 'update', 'ref' => '1', 'set' => array( 'a' => 1 ) ) )['touched'] );
	}

	/** @dataProvider bad_places */
	public function test_placement( array $operation, string $needle ) {
		$e = $this->refuses( 'invalid_position', self::page(), $operation );
		$this->assertStringContainsString( $needle, $e->getMessage() );
	}

	public static function bad_places(): array {
		$row    = '<!-- wp:divi/row /-->';
		$column = '<!-- wp:divi/column /-->';
		return array(
			'row in a column'      => array( self::insert( 'last_child', '1.1.1', $row ), 'inside a section' ),
			'module in a row'      => array( self::insert( 'last_child', '1.1', self::text( 'x' ) ), 'text cannot go directly in a row; put it in one of its columns (1.1.1, 1.1.2)' ),
			'module between cols'  => array( self::insert( 'after', '1.1.1', self::text( 'x' ) ), 'put it in one of its columns' ),
			'module moved to row'  => array( array( 'op' => 'move', 'ref' => '2.1.1.1', 'position' => 'last_child', 'to' => '1.1' ), 'put it in one of its columns' ),
			'section in a section' => array( self::insert( 'last_child', '1', self::NEW_SECTION ), 'top level' ),
			'module at the top'    => array( self::insert( 'after', '1', self::text( 'x' ) ), 'sections' ),
			'module in a section'  => array( self::insert( 'last_child', '1', self::text( 'x' ) ), 'column' ),
			'column insert'        => array( self::insert( 'after', '1.1.1', $column ), 'new row' ),
			'column move'          => array( array( 'op' => 'move', 'ref' => '1.1.1', 'position' => 'last_child', 'to' => '2.1' ), 'new row' ),
			'column duplicate'     => array( array( 'op' => 'duplicate', 'ref' => '1.1.1' ), 'new row' ),
			'column remove'        => array( array( 'op' => 'remove', 'ref' => '1.1.1' ), 'new row' ),
			'module moved to top'  => array( array( 'op' => 'move', 'ref' => '1.1.1.1', 'position' => 'before', 'to' => '1' ), 'sections' ),
		);
	}

	public function test_fullwidth_module_goes_in_a_section() {
		$page = '<!-- wp:divi/section --><!-- wp:divi/fullwidth-header /--><!-- /wp:divi/section -->';
		$out  = self::edit( $page, array( 'op' => 'duplicate', 'ref' => '1.1' ), self::insert( 'last_child', '1', '<!-- wp:divi/fullwidth-image /-->' ) );
		$this->assertCount( 4, BlockIndex::parse( $out['content'] )->nodes() );
	}

	public function test_a_nested_row_can_be_duplicated_where_it_is() {
		$page = self::page( '<!-- wp:divi/group --><!-- wp:divi/row /--><!-- /wp:divi/group -->' );
		$out  = self::edit( $page, array( 'op' => 'duplicate', 'ref' => '1.1.1.1.1' ) );
		$this->assertSame( '1.1.1.1.2', $out['touched'][0]['ref'] );
	}

	public function test_component_instances_move_as_a_whole() {
		$component = '<!-- wp:divi/global-layout {"globalModule":"99","blockName":"divi/section"} --><!-- wp:divi/section {"globalParent":"99"} --><!-- wp:divi/row /--><!-- /wp:divi/section --><!-- /wp:divi/global-layout -->';
		$page      = $component . self::NEW_SECTION;
		$this->assertSame( self::NEW_SECTION . $component, self::edit( $page, array( 'op' => 'move', 'ref' => '1', 'position' => 'after', 'to' => '2' ) )['content'] );
		$this->assertSame( $component . $component . self::NEW_SECTION, self::edit( $page, array( 'op' => 'duplicate', 'ref' => '1' ) )['content'] );
		$this->assertSame( self::NEW_SECTION, self::edit( $page, array( 'op' => 'remove', 'ref' => '1' ) )['content'] );
		$this->refuses( 'component_instance', $page, self::insert( 'last_child', '1', self::NEW_SECTION ) );
		$this->refuses( 'component_instance', $page, self::insert( 'after', '1.1', self::NEW_SECTION ) );
		$this->refuses( 'component_instance', $page, array( 'op' => 'remove', 'ref' => '1.1' ) );
		$this->refuses( 'invalid_position', $page, array( 'op' => 'move', 'ref' => '1', 'position' => 'last_child', 'to' => '2.1.1' ) );
	}

	public function test_warns_about_repeated_ids_and_lost_targets() {
		$target = '<!-- wp:divi/text {"module":{"advanced":{"htmlAttributes":{"desktop":{"value":{"id":"faq"}}}},"decoration":{"interactionTarget":"abc123"}}} /-->';
		$link   = '<!-- wp:divi/link {"content":{"innerContent":{"desktop":{"value":{"linkUrl":"#faq"}}}}} /-->';
		$button = '<!-- wp:divi/button {"module":{"decoration":{"interactions":{"desktop":{"value":{"interactions":[{"target":{"targetClass":"et-interaction-target-abc123"}}]}}}}}} /-->';
		$page   = self::page( $target, $link, $button );

		$dup = self::edit( $page, array( 'op' => 'duplicate', 'ref' => '1.1.1.1' ) );
		$this->assertCount( 1, $dup['warnings'] );
		$this->assertStringContainsString( '"faq"', $dup['warnings'][0] );

		$gone = self::edit( $page, array( 'op' => 'remove', 'ref' => '1.1.1.1' ) )['warnings'];
		$this->assertCount( 2, $gone );
		$this->assertStringContainsString( '1.1.1.1 ', implode( ' ', $gone ) . ' ' );
		$this->assertStringContainsString( '2.1.1.1', implode( ' ', $gone ) );
		$this->assertSame( array(), self::edit( $page, array( 'op' => 'remove', 'ref' => '1.1.1.2' ) )['warnings'] );
		$this->assertSame( array(), self::edit( $page, array( 'op' => 'move', 'ref' => '1.1.1.1', 'position' => 'last_child', 'to' => '2.1.1' ) )['warnings'] );
	}

	/** @dataProvider links_to_an_id */
	public function test_warns_about_links_inside_text( string $html, bool $warns ) {
		$target = '<!-- wp:divi/text {"module":{"advanced":{"htmlAttributes":{"desktop":{"value":{"id":"faq"}}}}}} /-->';
		$link   = '<!-- wp:divi/text ' . \WPDM\Divi\D5::encode_attrs( array( 'content' => array( 'innerContent' => array( 'desktop' => array( 'value' => $html ) ) ) ) ) . ' /-->';
		$this->assertCount( $warns ? 1 : 0, self::edit( self::page( $target, $link ), array( 'op' => 'remove', 'ref' => '1.1.1.1' ) )['warnings'] );
	}

	public static function links_to_an_id(): array {
		return array(
			'double quotes' => array( '<p><a href="#faq">x</a></p>', true ),
			'single quotes' => array( "<p><a href='#faq'>x</a></p>", true ),
			'no quotes'     => array( '<p><a href=#faq>x</a></p>', true ),
			'with a page'   => array( '<p><a class="b" href="/help/#faq">x</a></p>', true ),
			'plain value'   => array( '/help/#faq', true ),
			'longer id'     => array( '<p><a href="#faq-2">x</a></p>', false ),
			'accented id'   => array( '<p><a href="#faqñ">x</a></p>', false ),
			'only text'     => array( '<p>Use #faq on social media</p>', false ),
		);
	}

	public function test_duplicate_gives_interactions_their_own_ids() {
		$popup  = '<!-- wp:divi/text {"module":{"decoration":{"interactionTarget":"abc123"}}} /-->';
		$button = '<!-- wp:divi/button {"module":{"decoration":{"interactionTrigger":"trg1","interactions":{"desktop":{"value":{"interactions":[{"id":"int1","triggerClass":"et-interaction-trigger-trg1","target":{"targetClass":"et-interaction-target-abc123,et-interaction-target-other"}}]}}}}}} /-->';
		$out    = self::edit( self::page( $popup, $button, self::text( 'c' ) ), array( 'op' => 'duplicate', 'ref' => '1' ) );
		$this->assertSame( array(), $out['warnings'] );
		$index  = BlockIndex::parse( $out['content'] );
		$target = AttrPath::get( $index->node( '2.1.1.1' )['attrs'], 'module.decoration.interactionTarget' );
		$deco   = AttrPath::get( $index->node( '2.1.1.2' )['attrs'], 'module.decoration' );
		$action = $deco->interactions->desktop->value->interactions[0];
		$this->assertMatchesRegularExpression( '/^[a-z0-9]{10}$/', $target );
		$this->assertSame( 'et-interaction-target-' . $target . ',et-interaction-target-other', $action->target->targetClass );
		$this->assertNotSame( 'trg1', $deco->interactionTrigger );
		$this->assertSame( 'et-interaction-trigger-' . $deco->interactionTrigger, $action->triggerClass );
		$this->assertNotSame( 'int1', $action->id );
		$this->assertStringContainsString( $popup . $button, $out['content'], 'the original stays' );

		// A copied button alone still opens the original popup.
		$out    = self::edit( self::page( $popup, $button, self::text( 'c' ) ), array( 'op' => 'duplicate', 'ref' => '1.1.1.2' ) );
		$action = AttrPath::get( BlockIndex::parse( $out['content'] )->node( '1.1.1.3' )['attrs'], 'module.decoration.interactions.desktop.value.interactions.0' );
		$this->assertStringStartsWith( 'et-interaction-target-abc123,', $action->target->targetClass );
	}

	public function test_parent_for() {
		$editor = new LayoutEditor( self::page() );
		$this->assertNull( $editor->parent_for( array( 'position' => 'after', 'ref' => '1' ) ) );
		$this->assertSame( 'divi/section', $editor->parent_for( array( 'position' => 'last_child', 'ref' => '1' ) ) );
		$this->assertSame( 'divi/column', $editor->parent_for( array( 'position' => 'before', 'ref' => '1.1.1.1' ) ) );
	}

	// ----- set_loop --------------------------------------------------------

	private static function loop( string $ref, $loop ): array {
		return array( 'op' => 'set_loop', 'ref' => $ref, 'loop' => $loop );
	}

	private static function loop_at( string $content, string $ref ) {
		return AttrPath::get( BlockIndex::parse( $content )->node( $ref )['attrs'], Loops::PATH );
	}

	/** Column 2.1.1 of page() loops. */
	private static function looped( string $id = 'loop-aaaaaaaaaa' ): string {
		$i = strrpos( self::page(), '<!-- wp:divi/column -->' );
		return substr_replace( self::page(), '<!-- wp:divi/column {"module":{"advanced":{"loop":{"desktop":{"value":{"enable":"on","loopId":"' . $id . '","postPerPage":"8"}}}}}} -->', $i, strlen( '<!-- wp:divi/column -->' ) );
	}

	private static function nav( string $id ): string {
		return '<!-- wp:divi/post-nav {"module":{"advanced":{"targetLoop":{"desktop":{"value":"' . $id . '"}}}}} /-->';
	}

	public function test_set_loop_on_and_off() {
		$out  = self::edit( self::page(), self::loop( '2.1.1', array( 'postPerPage' => '3' ) ) );
		$loop = self::loop_at( $out['content'], '2.1.1' );
		$this->assertSame( array( 'on', '3' ), array( $loop->enable, $loop->postPerPage ) );
		$this->assertMatchesRegularExpression( '/\Aloop-[a-z0-9]{10}\z/', $loop->loopId );
		$this->assertSame( array( array( 'op' => 'set_loop', 'ref' => '2.1.1', 'name' => 'divi/column' ) ), $out['touched'] );

		$off = self::edit( self::looped(), self::loop( '2.1.1', null ) );
		$this->assertSame( '{"postPerPage":"8"}', json_encode( self::loop_at( $off['content'], '2.1.1' ) ) );
		$this->assertSame( array(), $off['warnings'] );

		$none = self::edit( self::page(), self::loop( '2.1.1', null ) );
		$this->assertSame( self::page(), $none['content'] );
		$this->assertStringContainsString( 'no loop', $none['warnings'][0] );
		$this->refuses( 'invalid_argument', self::page(), array( 'op' => 'set_loop', 'ref' => '2.1.1' ) );
		$this->refuses( 'invalid_argument', self::page(), self::loop( '2.1.1', 'on' ) );
	}

	public function test_a_loop_inside_a_loop_is_refused() {
		$page = self::looped();
		$this->refuses( 'unsupported_content', $page, self::loop( '2.1', array() ) );
		$this->refuses( 'unsupported_content', $page, self::loop( '2.1.1.1', array() ) );
		$e = $this->refuses( 'unsupported_content', $page, self::loop( '1.1', array() ), self::loop( '1.1.1', array() ) );
		$this->assertContains( $e->data()['operation'], array( 0, 1 ) );
		$row = substr( $page, BlockIndex::parse( $page )->node( '2.1' )['start'], BlockIndex::parse( $page )->node( '2.1' )['end'] - BlockIndex::parse( $page )->node( '2.1' )['start'] );
		$e   = $this->refuses( 'unsupported_content', self::edit( self::page(), self::loop( '1', array() ) )['content'], array( 'op' => 'update', 'ref' => '2', 'set' => array( 'a' => 1 ) ), self::insert( 'last_child', '1', $row ) );
		$this->assertSame( 1, $e->data()['operation'] );
		// Moving the loop from the inner to the outer block in one call.
		$out = self::edit( $page, self::loop( '2.1.1', null ), self::loop( '2', array() ) );
		$this->assertSame( 'on', self::loop_at( $out['content'], '2' )->enable );
	}

	public function test_nested_loops_the_page_already_had_do_not_block() {
		$page = str_replace( '<!-- wp:divi/section {"s":2} -->', '<!-- wp:divi/section {"module":{"advanced":{"loop":{"desktop":{"value":{"enable":"on"}}}}}} -->', self::looped() );
		$this->assertStringContainsString( '"postPerPage":"4"', self::edit( $page, self::loop( '2.1.1', array( 'postPerPage' => '4' ) ) )['content'] );
	}

	public function test_warns_when_the_copies_would_share_one_line() {
		$path = 'module.decoration.layout.desktop.value.flexWrap';
		$loop = self::loop( '2.1.1', array() );
		$out  = self::edit( self::page(), $loop );
		$this->assertCount( 1, $out['warnings'] );
		$this->assertStringContainsString( '2.1 ', $out['warnings'][0] );
		$this->assertStringContainsString( $path, $out['warnings'][0] );
		$layout = static function ( array $value ) {
			return array( 'op' => 'update', 'ref' => '2.1', 'set' => array( 'module.decoration.layout.desktop.value' => $value ) );
		};
		foreach ( array( array( 'flexWrap' => 'wrap' ), array( 'display' => 'grid' ), array( 'display' => 'block' ), array( 'flexDirection' => 'column' ) ) as $value ) {
			$this->assertSame( array(), self::edit( self::page(), $loop, $layout( $value ) )['warnings'], json_encode( $value ) );
		}
		// A section is a block container unless it says flex.
		$this->assertSame( array(), self::edit( self::page(), self::loop( '2.1', array() ) )['warnings'] );
		$this->assertCount( 1, self::edit( self::page(), self::loop( '2.1', array() ), array( 'op' => 'update', 'ref' => '2', 'set' => array( 'module.decoration.layout.desktop.value.display' => 'flex' ) ) )['warnings'] );
	}

	public function test_a_copied_loop_gets_its_own_id() {
		$out    = self::edit( self::looped(), array( 'op' => 'duplicate', 'ref' => '2' ) );
		$first  = self::loop_at( $out['content'], '2.1.1' );
		$second = self::loop_at( $out['content'], '3.1.1' );
		$this->assertSame( 'loop-aaaaaaaaaa', $first->loopId );
		$this->assertNotSame( $first->loopId, $second->loopId );
	}

	public function test_loop_targets() {
		$page = str_replace( self::text( 'a' ), self::nav( 'loop-aaaaaaaaaa' ) . self::nav( 'loop-gone000000' ), self::looped() );
		foreach ( array( self::loop( '2.1.1', null ), array( 'op' => 'remove', 'ref' => '2' ) ) as $operation ) {
			$warnings = self::edit( $page, $operation )['warnings'];
			$this->assertCount( 1, $warnings );
			$this->assertStringContainsString( '1.1.1.1 ', $warnings[0] );
		}
		$this->assertSame( array(), self::edit( $page, array( 'op' => 'update', 'ref' => '1', 'set' => array( 'a' => 1 ) ) )['warnings'] );
	}

	// ----- set_preset ------------------------------------------------------

	const STYLED = '<!-- wp:divi/section --><!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"Hi"}},"decoration":{"bodyFont":{"body":{"font":{"desktop":{"value":{"size":"20px","color":"#111111"}}}}}}},"empty":{},"modulePreset":"old"} /--><!-- wp:divi/text {"a":{}} /--><!-- /wp:divi/section -->';

	private static function preset( string $ref, $preset, array $more = array() ): array {
		return array( 'op' => 'set_preset', 'ref' => $ref, 'preset' => $preset ) + $more;
	}

	private static function preset_edit( string $content, array ...$operations ): array {
		$font   = array( 'content' => array( 'decoration' => array( 'bodyFont' => array( 'body' => array( 'font' => array( 'desktop' => array( 'value' => array( 'size' => '30px' ) ) ) ) ) ) ) );
		$color  = array( 'content' => array( 'decoration' => array( 'bodyFont' => array( 'body' => array( 'font' => array( 'desktop' => array( 'value' => array( 'color' => '#222222' ) ) ) ) ) ) ) );
		$lookup = static function ( string $module, string $id ) use ( $font, $color ) {
			return array( 'divi/text' => array( 'size' => $font, 'color' => $color ) )[ $module ][ $id ] ?? null;
		};
		return ( new LayoutEditor( $content, null, $lookup ) )->apply( $operations );
	}

	public function test_set_preset() {
		$out = self::preset_edit( self::STYLED, self::preset( '1.1', 'size' ) );
		$this->assertSame( str_replace( '"modulePreset":"old"', '"modulePreset":["size"]', self::STYLED ), $out['content'] );
		$this->assertSame( array( array( 'op' => 'set_preset', 'ref' => '1.1', 'name' => 'divi/text' ) ), $out['touched'] );
		$this->assertCount( 1, $out['warnings'] );
		$this->assertStringContainsString( '1 value', $out['warnings'][0] );
		$this->assertStringContainsString( 'clear_styles', $out['warnings'][0] );

		$out = self::preset_edit( self::STYLED, self::preset( '1.1', array( 'size', 'color' ), array( 'clear_styles' => true ) ), self::preset( '1.2', array( 'size' ) ) );
		$this->assertSame( '<!-- wp:divi/section --><!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"Hi"}}},"empty":{},"modulePreset":["size","color"]} /--><!-- wp:divi/text {"a":{},"modulePreset":["size"]} /--><!-- /wp:divi/section -->', $out['content'] );
		$this->assertSame( array(), $out['warnings'] );
	}

	public function test_remove_the_preset() {
		$out = self::preset_edit( self::STYLED, self::preset( '1.1', null ), self::preset( '1.2', null ) );
		$this->assertSame( str_replace( ',"modulePreset":"old"', '', self::STYLED ), $out['content'] );
		$this->assertCount( 2, $out['warnings'] );
		$this->assertStringContainsString( 'default preset', $out['warnings'][0] );
		$this->assertStringContainsString( 'has no preset', $out['warnings'][1] );
	}

	public function test_set_preset_refusals() {
		$cases = array(
			array( 'unknown_preset', self::STYLED, self::preset( '1.1', 'nope' ) ),
			array( 'unknown_preset', self::STYLED, self::preset( '1', 'size' ) ), // For another module type.
			array( 'unknown_preset', self::STYLED, self::preset( '1.1', array( 'size', 'nope' ) ) ),
			array( 'invalid_argument', self::STYLED, array( 'op' => 'set_preset', 'ref' => '1.1' ) ),
			array( 'invalid_argument', self::STYLED, self::preset( '1.1', array() ) ),
			array( 'invalid_argument', self::STYLED, self::preset( '1.1', 5 ) ),
			array( 'invalid_argument', self::STYLED, self::preset( '1.1', null, array( 'clear_styles' => true ) ) ),
			array( 'invalid_argument', self::STYLED, self::preset( '1.1', 'size', array( 'clear_styles' => 'yes' ) ) ),
			array( 'conflicting_operations', self::STYLED, self::preset( '1.1', 'size' ), array( 'op' => 'update', 'ref' => '1.1', 'set' => array( 'x' => 1 ) ) ),
			array( 'component_instance', '<!-- wp:divi/global-layout {"globalModule":"9","blockName":"divi/text"} --><!-- wp:divi/text /--><!-- /wp:divi/global-layout -->', self::preset( '1.1', 'size' ) ),
		);
		foreach ( $cases as $case ) {
			try {
				self::preset_edit( $case[1], ...array_slice( $case, 2 ) );
			} catch ( EditError $e ) {
				$this->assertSame( $case[0], $e->error_code(), $e->getMessage() );
				continue;
			}
			$this->fail( 'accepted ' . json_encode( $case ) );
		}
	}

	// ----- components ------------------------------------------------------

	const ORIGINAL = '<!-- wp:divi/text {"localAttrsMap":[{"attrName":"content.innerContent"}],"content":{"innerContent":{"desktop":{"value":"Base"}},"size":"43px"}} /-->';

	/** Text component 35 with own text; section component 36 without own fields. */
	private static function components( int $id ): ?array {
		$all = array(
			35 => array( 'id' => 35, 'title' => 'Notice', 'block' => 'divi/text', 'content' => self::ORIGINAL, 'map' => array( array( 'attrName' => 'content.innerContent' ) ) ),
			37 => array( 'id' => 37, 'title' => 'Card', 'block' => 'divi/section', 'content' => '<!-- wp:divi/section {"localChildren":true} --><!-- wp:divi/row /--><!-- /wp:divi/section -->', 'map' => array() ),
			38 => array( 'id' => 38, 'title' => 'Slot', 'block' => 'divi/section', 'content' => '<!-- wp:divi/section --><!-- wp:divi/row --><!-- wp:divi/column --><!-- wp:divi/global-slot {"slotId":"s"} /--><!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section -->', 'map' => array() ),
			36 => array( 'id' => 36, 'title' => 'Footer', 'block' => 'divi/section', 'content' => '<!-- wp:divi/section {"a":1} --><!-- wp:divi/row {"module":{"advanced":{"loop":{"desktop":{"value":{"enable":"on","loopId":"L1"}}}}}} /--><!-- /wp:divi/section -->', 'map' => array() ),
		);
		return $all[ $id ] ?? null;
	}

	private static function edit_components( string $content, array ...$operations ): array {
		return ( new LayoutEditor( $content, null, null, array( self::class, 'components_lookup' ) ) )->apply( $operations );
	}

	public static function components_lookup( int $id ): ?array {
		return self::components( $id );
	}

	private function component_error( string $code, string $content, array ...$operations ): string {
		try {
			self::edit_components( $content, ...$operations );
		} catch ( EditError $e ) {
			$this->assertSame( $code, $e->error_code(), $e->getMessage() );
			return $e->getMessage();
		}
		$this->fail( 'Expected ' . $code );
	}

	private static function in_page( string $ref ): string {
		return '<!-- wp:divi/section -->  <!-- wp:divi/row --><!-- wp:divi/column -->' . $ref . '<!-- wp:divi/text {"x": 1} /--><!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section -->';
	}

	const REF = '<!-- wp:divi/global-layout {"globalModule":"35","blockName":"divi/text"} /-->';

	public function test_own_values_of_a_component() {
		$page = self::in_page( self::REF );
		$out  = self::edit_components( $page, array( 'op' => 'update', 'ref' => '1.1.1.1', 'set' => array( self::TEXT_PATH => 'Mine' ) ) );
		$own  = '<!-- wp:divi/global-layout {"globalModule":"35","blockName":"divi/text","localAttrs":{"content":{"innerContent":{"desktop":{"value":"Mine"}}}},"localAttrOverridePaths":["' . self::TEXT_PATH . '"]} /-->';
		$this->assertSame( str_replace( self::REF, $own, $page ), $out['content'] );
		$this->assertSame( array( array( 'op' => 'update', 'ref' => '1.1.1.1', 'name' => 'divi/global-layout' ) ), $out['touched'] );

		$back = self::edit_components( $out['content'], array( 'op' => 'update', 'ref' => '1.1.1.1', 'unset' => array( self::TEXT_PATH ) ) );
		$this->assertStringNotContainsString( 'Mine', $back['content'] );
		$this->assertSame( array(), $back['warnings'] );
		$again = self::edit_components( $back['content'], array( 'op' => 'update', 'ref' => '1.1.1.1', 'unset' => array( self::TEXT_PATH ) ) );
		$this->assertStringContainsString( 'has no own ' . self::TEXT_PATH, implode( $again['warnings'] ) );
	}

	public function test_paths_a_component_does_not_allow() {
		$message = $this->component_error( 'component_instance', self::in_page( self::REF ), array( 'op' => 'update', 'ref' => '1.1.1.1', 'set' => array( 'content.size' => '1px' ) ) );
		$this->assertStringContainsString( 'content.innerContent.<breakpoint>.<state>', $message );
		$section = '<!-- wp:divi/global-layout {"globalModule":"36","blockName":"divi/section"} --><!-- wp:divi/row /--><!-- /wp:divi/global-layout -->';
		$message = $this->component_error( 'component_instance', $section, array( 'op' => 'update', 'ref' => '1', 'set' => array( 'a' => 2 ) ) );
		$this->assertStringContainsString( 'every page shows the same', $message );
		$message = $this->component_error( 'component_instance', $section, array( 'op' => 'update', 'ref' => '1.1', 'set' => array( 'a' => 2 ) ) );
		$this->assertStringContainsString( '"Footer" (36)', $message );
		$this->assertStringContainsString( 'post_id 36', $message );
		$this->assertStringContainsString( 'detach', $message );
	}

	public function test_a_plain_block_with_the_mark_of_a_component() {
		$page = self::in_page( '<!-- wp:divi/text {"globalModule":"35"} /-->' );
		foreach ( array(
			array( 'component_instance', array( 'op' => 'update', 'ref' => '1.1.1.1', 'set' => array( 'a' => 1 ) ) ),
			array( 'invalid_argument', array( 'op' => 'detach', 'ref' => '1.1.1.1' ) ),
		) as $case ) {
			$message = $this->component_error( $case[0], $page, $case[1] );
			$this->assertStringNotContainsString( 'use the operation detach', $message );
			$this->assertStringContainsString( 'Visual Builder', $message );
		}
	}

	public function test_detach() {
		$page = self::in_page( str_replace( '"} /-->', '","localAttrs":{"content":{"innerContent":{"desktop":{"value":"Mine"}}}}} /-->', self::REF ) );
		$out  = self::edit_components( $page, array( 'op' => 'detach', 'ref' => '1.1.1.1' ) );
		$this->assertSame( self::in_page( '<!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"Mine"}},"size":"43px"}} /-->' ), $out['content'] );
		$this->assertSame( array( array( 'op' => 'detach', 'ref' => '1.1.1.1', 'name' => 'divi/text' ) ), $out['touched'] );
	}

	public function test_detach_gives_new_loop_ids() {
		$out = self::edit_components( '<!-- wp:divi/global-layout {"globalModule":"36","blockName":"divi/section"} --><!-- wp:divi/row /--><!-- /wp:divi/global-layout -->', array( 'op' => 'detach', 'ref' => '1' ) );
		$this->assertStringStartsWith( '<!-- wp:divi/section {"a":1} --><!-- wp:divi/row {', $out['content'] );
		$this->assertStringContainsString( '"loopId":"', $out['content'] );
		$this->assertStringNotContainsString( '"L1"', $out['content'] );
	}

	public function test_detach_is_refused() {
		$page = self::in_page( self::REF );
		$this->component_error( 'invalid_argument', $page, array( 'op' => 'detach', 'ref' => '1' ) );
		$this->component_error( 'unknown_component', str_replace( '"35"', '"99"', $page ), array( 'op' => 'detach', 'ref' => '1.1.1.1' ) );
		$this->component_error( 'conflicting_operations', $page, array( 'op' => 'detach', 'ref' => '1.1.1.1' ), array( 'op' => 'update', 'ref' => '1.1.1.1', 'set' => array( self::TEXT_PATH => 'x' ) ) );
		$inner = '<!-- wp:divi/global-layout {"globalModule":"36","blockName":"divi/section"} --><!-- wp:divi/row {"localAttrOverridePaths":["a.desktop.value"]} /--><!-- /wp:divi/global-layout -->';
		$this->component_error( 'unsupported_content', $inner, array( 'op' => 'detach', 'ref' => '1' ) );
		// Saved by an older Divi, which has no list of own paths.
		$this->component_error( 'unsupported_content', str_replace( '"localAttrOverridePaths":["a.desktop.value"]', '"localAttrsMap":[{"attrName":"a"}]', $inner ), array( 'op' => 'detach', 'ref' => '1' ) );
		// What is inside belongs to each page: a copy of the original would lose it.
		foreach ( array( 37, 38 ) as $id ) {
			$this->component_error( 'unsupported_content', '<!-- wp:divi/global-layout {"globalModule":"' . $id . '","blockName":"divi/section"} --><!-- wp:divi/row /--><!-- /wp:divi/global-layout -->', array( 'op' => 'detach', 'ref' => '1' ) );
		}
		$this->refuses( 'component_instance', $page, array( 'op' => 'detach', 'ref' => '1.1.1.1' ) );
	}

	public function test_the_main_block_of_a_component_stays() {
		$content = '<!-- wp:divi/placeholder --><!-- wp:divi/section {"localAttrsMap":[]} --><!-- wp:divi/row /--><!-- wp:divi/row /--><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->';
		$editor  = new LayoutEditor( $content );
		$editor->protect_root();
		foreach ( array(
			array( 'invalid_position', array( 'op' => 'remove', 'ref' => '1' ) ),
			array( 'invalid_position', array( 'op' => 'duplicate', 'ref' => '1' ) ),
			array( 'invalid_position', array( 'op' => 'move', 'ref' => '1', 'position' => 'last_child', 'to' => '1.1' ) ),
			array( 'invalid_position', array( 'op' => 'detach', 'ref' => '1' ) ),
			array( 'invalid_position', self::insert( 'after', '1', self::NEW_SECTION ) ),
			array( 'invalid_position', self::insert( 'before', '1', self::NEW_SECTION ) ),
			array( 'invalid_position', array( 'op' => 'move', 'ref' => '1.1', 'position' => 'after', 'to' => '1' ) ),
			array( 'invalid_argument', array( 'op' => 'update', 'ref' => '1', 'set' => array( 'localAttrsMap' => array() ) ) ),
			array( 'invalid_argument', array( 'op' => 'update', 'ref' => '1', 'unset' => array( 'localAttrsMap' ) ) ),
			array( 'invalid_argument', array( 'op' => 'update', 'ref' => '1', 'set' => array( 'globalModule' => '3' ) ) ),
		) as $case ) {
			try {
				$editor->apply( array( $case[1] ) );
				$this->fail( 'accepted ' . json_encode( $case[1] ) );
			} catch ( EditError $e ) {
				$this->assertSame( $case[0], $e->error_code(), $e->getMessage() );
			}
		}
		$this->assertStringContainsString( '"a":1', $editor->apply( array( array( 'op' => 'update', 'ref' => '1', 'set' => array( 'a' => 1 ) ) ) )['content'] );
		$editor->apply( array( array( 'op' => 'remove', 'ref' => '1.2' ), array( 'op' => 'duplicate', 'ref' => '1.1' ) ) );
	}
}
