<?php
/**
 * Unit tests for WPDM\Divi\ComponentRef.
 *
 * @package WPDM
 */

use WPDM\Divi\AttrPath;
use WPDM\Divi\BlockIndex;
use WPDM\Divi\ComponentRef;
use WPDM\Divi\D5;
use WPDM\Divi\EditError;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

class ComponentRefTest extends TestCase {

	const TEXT = 'content.innerContent.desktop.value';
	const MAP  = array( array( 'attrName' => 'content.innerContent' ) );

	/** A text component: desktop and phone text, 43px. */
	const ORIGINAL = '<!-- wp:divi/text {"localAttrsMap":[{"attrName":"content.innerContent"}],"builderVersion":"5.21.0","content":{"innerContent":{"desktop":{"value":"Base"},"phone":{"value":"Small"}},"decoration":{"size":"43px"}}} /-->';

	private static function attrs( string $json ): \stdClass {
		return json_decode( $json );
	}

	private static function original( string $markup = self::ORIGINAL ): \stdClass {
		return BlockIndex::parse( $markup )->node( '1' )['attrs'];
	}

	private static function change( string $json, array $set, array $unset = array(), array $map = self::MAP ): \stdClass {
		return ComponentRef::change( self::attrs( $json ), $set, $unset, $map, self::original() );
	}

	private function refuses( string $code, callable $run ): EditError {
		try {
			$run();
		} catch ( EditError $e ) {
			$this->assertSame( $code, $e->error_code(), $e->getMessage() );
			return $e;
		}
		$this->fail( 'Expected ' . $code );
	}

	public function test_allowed_paths() {
		$this->assertTrue( ComponentRef::allowed( self::TEXT, self::MAP ) );
		$this->assertTrue( ComponentRef::allowed( 'content.innerContent.phone.hover', self::MAP ) );
		foreach ( array( 'content.innerContent', 'content.innerContent.desktop', 'content.innerContentX.desktop.value', 'content.decoration.bodyFont.body.font.desktop.value.size' ) as $path ) {
			$this->assertFalse( ComponentRef::allowed( $path, self::MAP ), $path );
		}
		$sub = array( array( 'attrName' => 'button.innerContent', 'subName' => 'text' ) );
		$this->assertTrue( ComponentRef::allowed( 'button.innerContent.desktop.value.text', $sub ) );
		$this->assertFalse( ComponentRef::allowed( 'button.innerContent.desktop.value.linkUrl', $sub ) );
		$this->assertFalse( ComponentRef::allowed( 'button.innerContent.desktop.value', $sub ) );
		$this->assertFalse( ComponentRef::allowed( self::TEXT, array() ) );
	}

	public function test_markup_without_own_values() {
		$this->assertSame(
			'<!-- wp:divi/global-layout {"globalModule":"34","blockName":"divi/section","builderVersion":"5.21.0"} /-->',
			ComponentRef::markup( 34, 'divi/section', '5.21.0', array(), array(), new \stdClass() )
		);
	}

	public function test_markup_with_an_own_value_keeps_the_other_breakpoints() {
		$markup = ComponentRef::markup( 35, 'divi/text', '5.21.0', array( self::TEXT => 'Mine' ), self::MAP, self::original() );
		$attrs  = BlockIndex::parse( $markup )->node( '1' )['attrs'];
		$this->assertSame( array( self::TEXT ), $attrs->localAttrOverridePaths );
		// Divi 5.9 takes the whole attribute from here, so the phone text has to be in it.
		$this->assertSame( '{"content":{"innerContent":{"desktop":{"value":"Mine"},"phone":{"value":"Small"}}}}', D5::encode_attrs( $attrs->localAttrs ) );
	}

	public function test_own_values() {
		$listed = self::attrs( '{"localAttrs":{"content":{"innerContent":{"desktop":{"value":"Mine"},"phone":{"value":"Copy"}},"decoration":{"size":"9px"}}},"localAttrOverridePaths":["content.innerContent.desktop.value","content.decoration.size"]}' );
		$this->assertSame( array( self::TEXT => 'Mine' ), ComponentRef::own( $listed, self::MAP ) );
		$listed->localAttrOverridePaths = array();
		$this->assertSame( array(), ComponentRef::own( $listed, self::MAP ) );
		unset( $listed->localAttrOverridePaths );
		$this->assertSame( array( self::TEXT => 'Mine', 'content.innerContent.phone.value' => 'Copy' ), ComponentRef::own( $listed, self::MAP ) );
		$this->assertSame( array(), ComponentRef::own( new \stdClass(), self::MAP ) );
	}

	public function test_change_writes_leaf_paths() {
		$map = array( array( 'attrName' => 'image.innerContent' ) );
		$new = ComponentRef::change( self::attrs( '{"globalModule":"9"}' ), array( 'image.innerContent.desktop.value' => array( 'src' => 'a.png', 'tags' => array( 'x', 'y' ) ) ), array(), $map, new \stdClass() );
		$this->assertSame( array( 'image.innerContent.desktop.value.src', 'image.innerContent.desktop.value.tags' ), $new->localAttrOverridePaths );
	}

	public function test_change_keeps_the_values_divi_infers() {
		$new = self::change( '{"localAttrs":{"content":{"innerContent":{"phone":{"value":"Old"}}}}}', array( self::TEXT => 'New' ) );
		$this->assertSame( array( self::TEXT => 'New', 'content.innerContent.phone.value' => 'Old' ), ComponentRef::own( $new, self::MAP ) );
	}

	public function test_change_inside_an_own_object() {
		$map = array( array( 'attrName' => 'image.innerContent' ) );
		$ref = '{"localAttrs":{"image":{"innerContent":{"desktop":{"value":{"src":"a","alt":"b"}}}}}}';
		$new = ComponentRef::change( self::attrs( $ref ), array( 'image.innerContent.desktop.value.src' => 'c' ), array( 'image.innerContent.desktop.value.alt' ), $map, self::attrs( '{"image":{"innerContent":{"desktop":{"value":{"src":"o","alt":"p"}}}}}' ) );
		$this->assertSame( array( 'image.innerContent.desktop.value.src' => 'c' ), ComponentRef::own( $new, $map ) );
		$this->assertSame( 'p', $new->localAttrs->image->innerContent->desktop->value->alt );
	}

	public function test_unset_removes_value_and_path() {
		$own = '{"globalModule":"35","localAttrs":{"content":{"innerContent":{"desktop":{"value":"Mine"},"phone":{"value":"Small"}}}},"localAttrOverridePaths":["content.innerContent.desktop.value"]}';
		$new = self::change( $own, array(), array( self::TEXT ) );
		$this->assertSame( '{"globalModule":"35","localAttrOverridePaths":[]}', D5::encode_attrs( $new ) );
	}

	public function test_change_on_a_visual_builder_copy() {
		$ref = '{"globalModule":"35","blockName":"divi/text","localAttrs":{"builderVersion":"5.21.0","content":{"innerContent":{"desktop":{"value":"Base"},"phone":{"value":"Small"}},"decoration":{"size":"43px"}}},"localAttrOverridePaths":[]}';
		$new = self::change( $ref, array( self::TEXT => 'Mine' ) );
		$this->assertSame( str_replace( array( '"Base"', 'Paths":[]' ), array( '"Mine"', 'Paths":["' . self::TEXT . '"]' ), $ref ), D5::encode_attrs( $new ) );
	}

	public function test_change_refuses_other_paths() {
		$e = $this->refuses(
			'component_instance',
			static function () {
				self::change( '{}', array( 'content.decoration.size' => '9px' ) );
			}
		);
		$this->assertStringContainsString( 'content.innerContent.<breakpoint>.<state>', $e->getMessage() );
	}

	public function test_detach_applies_own_values_and_cleans_marks() {
		$original = '<!-- wp:divi/placeholder --><!-- wp:divi/section {"localAttrsMap":[{"attrName":"module.meta"}],"module":{"meta":{"desktop":{"value":"A"}}}} --><!-- wp:divi/row {"syncNodeId":"u1","b":1} --><!-- wp:divi/column {"c":  2} --><!-- wp:divi/global-layout {"globalModule":"7","blockName":"divi/text","syncNodeId":"u2"} /--><!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->';
		$ref      = self::attrs( '{"globalModule":"35","localAttrs":{"module":{"meta":{"desktop":{"value":"B"}}}},"localAttrOverridePaths":["module.meta.desktop.value"]}' );
		$this->assertSame(
			'<!-- wp:divi/section {"module":{"meta":{"desktop":{"value":"B"}}}} --><!-- wp:divi/row {"b":1} --><!-- wp:divi/column {"c":  2} --><!-- wp:divi/global-layout {"globalModule":"7","blockName":"divi/text","syncNodeId":"u2"} /--><!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section -->',
			ComponentRef::detach( $ref, $original, array( array( 'attrName' => 'module.meta' ) ) )
		);
	}

	public function test_detach_with_another_image_drops_the_old_measures() {
		$map      = array( array( 'attrName' => 'image.innerContent', 'subName' => 'src' ) );
		$original = '<!-- wp:divi/image {"image":{"innerContent":{"desktop":{"value":{"src":"a","width":"10","srcset":"a 1x","alt":"t"}}}}} /-->';
		$ref      = self::attrs( '{"localAttrs":{"image":{"innerContent":{"desktop":{"value":{"src":"b"}}}}}}' );
		$this->assertSame( '<!-- wp:divi/image {"image":{"innerContent":{"desktop":{"value":{"src":"b","alt":"t"}}}}} /-->', ComponentRef::detach( $ref, $original, $map ) );
	}

	public function test_unusual_references_are_refused() {
		foreach ( array( '{"localAttrs":{"localAttrs":{"a":1}}}', '{"localModule":true}', '{"localChildren":true}' ) as $json ) {
			$this->refuses(
				'unsupported_content',
				static function () use ( $json ) {
					self::change( $json, array( self::TEXT => 'x' ) );
				}
			);
			$this->refuses(
				'unsupported_content',
				static function () use ( $json ) {
					ComponentRef::detach( self::attrs( $json ), self::ORIGINAL, self::MAP );
				}
			);
		}
	}

	public function test_special_characters_survive() {
		$value  = '<p class="a">C:\\new \' "ñ" 🙂 {} --> $variable({"type":"content"})$</p>';
		$markup = ComponentRef::markup( 35, 'divi/text', '5.21.0', array( self::TEXT => $value ), self::MAP, self::original() );
		$attrs  = BlockIndex::parse( $markup )->node( '1' )['attrs'];
		$this->assertSame( array( self::TEXT => $value ), ComponentRef::own( $attrs, self::MAP ) );
		$copy = ComponentRef::detach( $attrs, self::ORIGINAL, self::MAP );
		$this->assertSame( $value, AttrPath::get( BlockIndex::parse( $copy )->node( '1' )['attrs'], self::TEXT ) );
	}
}
