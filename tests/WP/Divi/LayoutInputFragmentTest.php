<?php
/**
 * Tests for LayoutInput::fragment() (the content of an insert operation).
 *
 * @package WPDM
 */

use WPDM\Divi\LayoutInput;
use WPDM\Mcp\ToolError;

class LayoutInputFragmentTest extends WP_UnitTestCase {

	private function refuses( string $code, array $operation, ?string $parent = 'divi/column' ): void {
		try {
			LayoutInput::fragment( $operation, $parent );
		} catch ( ToolError $e ) {
			$this->assertSame( $code, $e->error_code(), $e->getMessage() );
			return;
		}
		$this->fail( 'accepted ' . wp_json_encode( $operation ) );
	}

	public function test_layout() {
		$color = array( 'gcid-x', array( 'color' => '#111111', 'status' => 'active', 'label' => 'X' ) );
		$out   = LayoutInput::fragment(
			array(
				'layout' => array(
					'global_colors' => array( $color ),
					'blocks'        => array( array( 'image' => array( 'src' => 'https://x.test/a.png' ) ), array( 'text' => array( 'html' => '<p>x</p>' ) ) ),
				),
			),
			'divi/column'
		);
		$this->assertStringStartsWith( '<!-- wp:divi/image ', $out['markup'] );
		$this->assertStringNotContainsString( 'placeholder', $out['markup'] );
		$this->assertSame( array( 'https://x.test/a.png' ), $out['images'] );
		$this->assertSame( array( $color ), $out['envelope']['global_colors'] );
	}

	public function test_markup() {
		$out = LayoutInput::fragment( array( 'markup' => '<!-- wp:divi/text /-->' ), 'divi/column' );
		$this->assertSame( '<!-- wp:divi/text /-->', $out['markup'] );
		$this->assertSame( array(), $out['images'] );
		$this->assertSame( array(), $out['envelope']['global_colors'] );
	}

	public function test_refusals() {
		$blocks = array( array( 'text' => array( 'html' => '<p>x</p>' ) ) );
		$this->refuses( 'invalid_input', array() );
		$this->refuses( 'invalid_input', array( 'layout' => array( 'blocks' => $blocks ), 'markup' => 'x' ) );
		$this->refuses( 'invalid_input', array( 'portability' => array() ) );
		$this->refuses( 'invalid_input', array( 'markup' => 5 ) );
		$this->refuses( 'invalid_input', array( 'layout' => array( 'blocks' => $blocks, 'custom_css' => '.a{}' ) ) );
		$this->refuses( 'invalid_layout', array( 'layout' => array( 'blocks' => $blocks ) ), null );
	}
}
