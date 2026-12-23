<?php
/**
 * Unit tests for WPDM\Divi\Loops (the parts that do not need the site).
 *
 * @package WPDM
 */

use WPDM\Divi\EditError;
use WPDM\Divi\Loops;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

class LoopsTest extends TestCase {

	/** Loop as Divi 5.18 stores it: no queryType. */
	const OLD = '{"enable":"on","loopId":"loop-aaaaaaaaaa","subTypes":[{"value":"post","label":"Posts"}],"postPerPage":"8","postOffset":"1","ignoreStickysPost":"on","custom":{}}';

	private static function ids(): callable {
		$n = 0;
		return static function () use ( &$n ) {
			return 'loop-new000000' . ( ++$n );
		};
	}

	public function test_new_loop() {
		$loop = Loops::merge( null, array( 'postPerPage' => '3' ), self::ids() );
		$this->assertSame(
			'{"enable":"on","loopId":"loop-new0000001","queryType":"post_types","subTypes":[{"value":"post","label":"Posts"}],"postPerPage":"3"}',
			json_encode( $loop )
		);
	}

	public function test_changes_one_setting_and_keeps_the_rest() {
		$loop = Loops::merge( json_decode( self::OLD ), array( 'postOffset' => '4' ), self::ids() );
		$this->assertSame( str_replace( '"postOffset":"1"', '"postOffset":"4"', self::OLD ), json_encode( $loop ) );
	}

	public function test_turns_on_again_with_the_kept_settings() {
		$loop = Loops::merge( json_decode( '{"postPerPage":"8","subTypes":[{"value":"event","label":"Events"}]}' ), array(), self::ids() );
		$this->assertSame( 'on', $loop->enable );
		$this->assertSame( 'loop-new0000001', $loop->loopId );
		$this->assertSame( 'post_types', $loop->queryType );
		$this->assertSame( 'event', $loop->subTypes[0]->value );
		$this->assertSame( '8', $loop->postPerPage );
	}

	public function test_refuses_loops_of_other_kinds() {
		try {
			Loops::merge( json_decode( '{"enable":"on","queryType":"user_roles"}' ), array( 'postPerPage' => '3' ), self::ids() );
		} catch ( EditError $e ) {
			$this->assertSame( 'unsupported_content', $e->error_code() );
			$this->assertStringContainsString( 'user_roles', $e->getMessage() );
			$this->assertSame( '3', Loops::merge( json_decode( '{"enable":"on","queryType":"post_type"}' ), array( 'postPerPage' => '3' ), self::ids() )->postPerPage );
			return;
		}
		$this->fail( 'accepted' );
	}

	public function test_new_id() {
		$this->assertMatchesRegularExpression( '/\Aloop-[a-z0-9]{10}\z/', Loops::new_id() );
		$this->assertNotSame( Loops::new_id(), Loops::new_id() );
	}

	public function test_remap_ids() {
		$row    = '<!-- wp:divi/row {"module":{"advanced":{"loop":{"desktop":{"value":' . self::OLD . '}}}}} /-->';
		$nav    = '<!-- wp:divi/post-nav {"module":{"advanced":{"targetLoop":{"desktop":{"value":"%s"}}}}} /-->';
		$text   = '<!-- wp:divi/text {"content":"loop-aaaaaaaaaa"} /-->';
		$markup = $row . sprintf( $nav, 'loop-aaaaaaaaaa' ) . sprintf( $nav, 'loop-gone000000' ) . $text;
		$this->assertSame(
			str_replace( 'loop-aaaaaaaaaa', 'loop-new0000001', $row . sprintf( $nav, 'loop-aaaaaaaaaa' ) ) . sprintf( $nav, 'loop-gone000000' ) . $text,
			Loops::remap_ids( $markup, self::ids() )
		);
	}
}
