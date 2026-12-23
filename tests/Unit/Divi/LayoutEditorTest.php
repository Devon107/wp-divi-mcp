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
}
