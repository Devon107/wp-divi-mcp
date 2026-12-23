<?php
/**
 * Unit tests for WPDM\Divi\BlockIndex.
 *
 * @package WPDM
 */

use WPDM\Divi\BlockIndex;
use WPDM\Divi\EditError;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

require_once __DIR__ . '/InspectorTest.php';

class BlockIndexTest extends TestCase {

	const REFS = array( '1', '1.1', '1.1.1', '1.1.1.1', '1.1.1.2', '2', '2.1', '2.1.1', '2.1.1.1' );

	private static function refs( string $content ): array {
		return array_map( 'strval', array_keys( BlockIndex::parse( $content )->nodes() ) );
	}

	private function assert_code( string $code, callable $fn ): EditError {
		try {
			$fn();
		} catch ( EditError $e ) {
			$this->assertSame( $code, $e->error_code(), $e->getMessage() );
			return $e;
		}
		$this->fail( 'Expected EditError ' . $code );
	}

	public function test_refs_and_offsets() {
		$page = InspectorTest::PAGE;
		$this->assertSame( self::REFS, self::refs( $page ) );
		$index = BlockIndex::parse( $page );
		$this->assertSame( $page, $index->content() );
		$node = $index->node( '1.1.1.2' );
		$this->assertSame( 'divi/text', $node['name'] );
		$this->assertSame( '1.1.1', $node['parent'] );
		$this->assertTrue( $node['void'] );
		$this->assertNull( $node['close_start'] );
		$this->assertStringStartsWith( '<!-- wp:divi/text ', substr( $page, $node['start'], $node['end'] - $node['start'] ) );
		$section = $index->node( '2' );
		$this->assertSame( '', $section['parent'] );
		$this->assertSame( array( '2.1' ), $section['children'] );
		$this->assertStringEndsWith( '<!-- /wp:divi/section -->', substr( $page, $section['start'], $section['end'] - $section['start'] ) );
		$this->assertSame( '<!-- /wp:divi/section -->', substr( $page, $section['close_start'], $section['end'] - $section['close_start'] ) );
		$this->assertStringEndsWith( '} -->', substr( $page, $section['start'], $section['open_end'] - $section['start'] ) );
	}

	public function test_without_placeholder_refs_match() {
		$bare = str_replace( array( '<!-- wp:divi/placeholder -->', '<!-- /wp:divi/placeholder -->' ), '', InspectorTest::PAGE );
		$this->assertSame( self::REFS, self::refs( $bare ) );
	}

	public function test_foreign_blocks_are_not_counted() {
		$page = str_replace( '<!-- wp:divi/placeholder -->', '<!-- wp:divi/placeholder --><!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->', InspectorTest::PAGE );
		$this->assertSame( self::REFS, self::refs( $page ) );
		$this->assertSame( self::REFS, self::refs( '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->' . InspectorTest::PAGE ) );
	}

	public function test_empty_object_and_list_stay_different() {
		$attrs = BlockIndex::parse( '<!-- wp:divi/section {"a":{},"b":[]} /-->' )->node( '1' )['attrs'];
		$this->assertEquals( new stdClass(), $attrs->a );
		$this->assertSame( array(), $attrs->b );
		$this->assertEquals( new stdClass(), BlockIndex::parse( '<!-- wp:divi/section /-->' )->node( '1' )['attrs'] );
	}

	public function test_component_flag() {
		$index = BlockIndex::parse( '<!-- wp:divi/global-layout {"globalModule":"99"} /--><!-- wp:divi/section {"globalModule":"7"} /--><!-- wp:divi/section {"globalModule":""} /-->' );
		$this->assertTrue( $index->node( '1' )['component'] );
		$this->assertTrue( $index->node( '2' )['component'] );
		$this->assertFalse( $index->node( '3' )['component'] );
	}

	/** @dataProvider unsupported */
	public function test_unsupported_content( string $content ) {
		$this->assert_code(
			'unsupported_content',
			static function () use ( $content ) {
				BlockIndex::parse( $content );
			}
		);
	}

	public static function unsupported(): array {
		return array(
			'invalid utf-8'   => array( "<!-- wp:divi/section /-->\xff" ),
			'never closed'    => array( '<!-- wp:divi/section -->' ),
			'closer only'     => array( '<!-- /wp:divi/section -->' ),
			'crossed'         => array( '<!-- wp:divi/section --><!-- wp:divi/row --><!-- /wp:divi/section --><!-- /wp:divi/row -->' ),
			'broken json'     => array( '<!-- wp:divi/section {"a":} /-->' ),
		);
	}

	public function test_invalid_refs() {
		$index = BlockIndex::parse( InspectorTest::PAGE );
		foreach ( array( '9', '1.1.9', '0', '1..2', 'abc', '', '01', '1.' ) as $ref ) {
			$this->assert_code(
				'invalid_ref',
				static function () use ( $index, $ref ) {
					$index->node( $ref );
				}
			);
		}
		$e = $this->assert_code(
			'invalid_ref',
			static function () use ( $index ) {
				$index->node( '1.1.9' );
			}
		);
		$this->assertStringContainsString( '1.1 (divi/row) has 1', $e->getMessage() );
	}
}
