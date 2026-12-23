<?php
/**
 * Unit tests for WPDM\Divi\Inspector (port of inspect_layout.py).
 *
 * @package WPDM
 */

use WPDM\Divi\Inspector;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

class InspectorTest extends TestCase {

	const PAGE = '<!-- wp:divi/placeholder -->'
		. '<!-- wp:divi/section {"module":{"meta":{"adminLabel":{"desktop":{"value":"Hero"}}}}} -->'
		. '<!-- wp:divi/row {"module":{"advanced":{"columnStructure":{"desktop":{"value":"1_2,1_2"}}}}} -->'
		. '<!-- wp:divi/column -->'
		. '<!-- wp:divi/heading {"title":{"innerContent":{"desktop":{"value":"Big &amp; bold"}}}} /-->'
		. '<!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"<p>Some <strong>text</strong> here</p>"}}},"module":{"decoration":{"background":{"desktop":{"value":{"color":"$variable({\u0022type\u0022:\u0022color\u0022,\u0022value\u0022:{\u0022name\u0022:\u0022gcid-brand\u0022}})$"}}}}}} /-->'
		. '<!-- /wp:divi/column -->'
		. '<!-- /wp:divi/row -->'
		. '<!-- /wp:divi/section -->'
		. '<!-- wp:divi/section {"module":{"decoration":{"disabledOn":{"desktop":{"value":"on"},"tablet":{"value":"on"},"phone":{"value":"on"}}}}} -->'
		. '<!-- wp:divi/row --><!-- wp:divi/column --><!-- wp:divi/image {"image":{"innerContent":{"desktop":{"value":{"src":"https://x.test/a.png"}}}},"gap":"$variable({\u0022type\u0022:\u0022content\u0022,\u0022value\u0022:{\u0022name\u0022:\u0022gvid-gap\u0022}})$"} /--><!-- /wp:divi/column --><!-- /wp:divi/row -->'
		. '<!-- /wp:divi/section -->'
		. '<!-- /wp:divi/placeholder -->';

	public function test_tree() {
		$expected = implode(
			"\n",
			array(
				'1  SECTION 1  [Hero]',
				'  1.1  row (1_2,1_2)',
				'    1.1.1  column',
				'      1.1.1.1  heading  Big & bold',
				'      1.1.1.2  text  Some text here',
				'2  SECTION 2 [HIDDEN]',
				'  2.1  row',
				'    2.1.1  column',
				'      2.1.1.1  image  https://x.test/a.png',
			)
		);
		$this->assertSame( $expected, Inspector::tree( self::PAGE, 6 ) );
		$this->assertSame( "1  SECTION 1  [Hero]\n  1.1  row (1_2,1_2)\n2  SECTION 2 [HIDDEN]\n  2.1  row", Inspector::tree( self::PAGE, 2 ) );
	}

	public function test_block() {
		$block = Inspector::block( self::PAGE, '1.1' );
		$this->assertSame( '1.1', $block['ref'] );
		$this->assertSame( 'divi/row', $block['name'] );
		$this->assertSame( '1_2,1_2', $block['attrs']->module->advanced->columnStructure->desktop->value );
		$this->assertSame( array( array( 'ref' => '1.1.1', 'name' => 'divi/column' ) ), $block['children'] );
		$this->assertNull( $block['component'] );
	}

	public function test_block_names_the_component_instance() {
		$page = '<!-- wp:divi/section {"globalModule":"5"} --><!-- wp:divi/row /--><!-- /wp:divi/section -->';
		$this->assertSame( '1', Inspector::block( $page, '1' )['component'] );
		$this->assertSame( '1', Inspector::block( $page, '1.1' )['component'] );
	}

	public function test_section_example_paths_globals() {
		$section = Inspector::section( self::PAGE, 1 );
		$this->assertSame( 'divi/section', $section['name'] );
		$this->assertSame( 'Hero', $section['attrs']['module']['meta']['adminLabel']['desktop']['value'] );
		$this->assertSame( array( 'divi/heading', 'divi/text' ), array_column( $section['children'][0]['children'][0]['children'], 'name' ) );

		try {
			Inspector::section( self::PAGE, 3 );
			$this->fail( 'Expected OutOfRangeException' );
		} catch ( OutOfRangeException $e ) {
			$this->assertStringContainsString( '2 section', $e->getMessage() );
		}

		$ex = Inspector::example( self::PAGE, 'divi/column', 5 );
		$this->assertSame( 2, $ex['count'] );
		$this->assertCount( 2, $ex['examples'] );
		$this->assertSame( array( 'divi/heading', 'divi/text' ), $ex['examples'][0]['children'] );

		$paths = Inspector::paths( self::PAGE, '' );
		$this->assertSame( array( 'divi/heading', 'divi/image', 'divi/row', 'divi/section', 'divi/text' ), array_keys( $paths ) );
		$this->assertSame( '1_2,1_2', $paths['divi/row']['module.advanced.columnStructure.desktop.value'] );
		$this->assertSame( array( 'gap', 'image.innerContent.desktop.value.src' ), array_keys( Inspector::paths( self::PAGE, 'divi/image' )['divi/image'] ) );

		$this->assertSame(
			array(
				'colors'    => array( 'gcid-brand' ),
				'variables' => array( 'gvid-gap' ),
			),
			Inspector::globals( self::PAGE )
		);
	}

	public function test_large_attributes_do_not_hit_pcre_limits() {
		$big  = str_repeat( '} ', 600000 );
		$page = '<!-- wp:divi/placeholder --><!-- wp:divi/section --><!-- wp:divi/row --><!-- wp:divi/column --><!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"' . $big . '"}}}} /--><!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->';
		$tree = Inspector::tree( $page, 6 );
		$this->assertStringStartsWith( '1  SECTION 1', $tree );
		$this->assertStringContainsString( '      1.1.1.1  text  } } }', $tree );
	}
}
