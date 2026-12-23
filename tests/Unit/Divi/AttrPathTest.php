<?php
/**
 * Unit tests for WPDM\Divi\AttrPath.
 *
 * @package WPDM
 */

use WPDM\Divi\AttrPath;
use WPDM\Divi\EditError;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

class AttrPathTest extends TestCase {

	private static function attrs(): stdClass {
		return json_decode( '{"a":{"b":"x"},"items":[{"label":"one"},{"label":"two"}],"empty":{},"none":[]}' );
	}

	public function test_get() {
		$this->assertSame( 'x', AttrPath::get( self::attrs(), 'a.b' ) );
		$this->assertSame( 'two', AttrPath::get( self::attrs(), 'items.1.label' ) );
		$this->assertNull( AttrPath::get( self::attrs(), 'a.b.c' ) );
		$this->assertNull( AttrPath::get( self::attrs(), 'items.7' ) );
	}

	public function test_set_creates_objects() {
		$attrs = self::attrs();
		AttrPath::set( $attrs, 'm.n.o', 5 );
		$this->assertSame( '{"a":{"b":"x"},"items":[{"label":"one"},{"label":"two"}],"empty":{},"none":[],"m":{"n":{"o":5}}}', json_encode( $attrs ) );
	}

	public function test_set_changes_a_list_item_and_replaces_everything_under_the_path() {
		$attrs = self::attrs();
		AttrPath::set( $attrs, 'items.0.label', 'uno' );
		AttrPath::set( $attrs, 'a', 'flat' );
		$this->assertSame( '{"a":"flat","items":[{"label":"uno"},{"label":"two"}],"empty":{},"none":[]}', json_encode( $attrs ) );
	}

	public function test_set_inside_an_empty_list_makes_an_object() {
		$attrs = self::attrs();
		AttrPath::set( $attrs, 'none.desktop', 'x' );
		$this->assertSame( 'x', $attrs->none->desktop );
	}

	/** @dataProvider bad_paths */
	public function test_set_refuses( string $path ) {
		try {
			AttrPath::set( self::attrs(), $path, 1 );
		} catch ( EditError $e ) {
			$this->assertSame( 'invalid_argument', $e->error_code() );
			return;
		}
		$this->fail( 'accepted ' . $path );
	}

	public static function bad_paths(): array {
		return array( array( 'items.5.label' ), array( 'items.x' ), array( 'a.b.c' ), array( '' ), array( 'a..b' ), array( 'a.' ), array( '.a' ) );
	}

	public function test_unset() {
		$attrs = self::attrs();
		$this->assertTrue( AttrPath::unset( $attrs, 'a.b' ) );
		$this->assertFalse( AttrPath::unset( $attrs, 'a.b' ) );
		$this->assertFalse( AttrPath::unset( $attrs, 'x.y' ) );
		$this->assertTrue( AttrPath::unset( $attrs, 'items.0' ) );
		$this->assertSame( '{"a":{},"items":[{"label":"two"}],"empty":{},"none":[]}', json_encode( $attrs ) );
	}
}
