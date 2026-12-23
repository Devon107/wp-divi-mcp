<?php
/**
 * Tests for PresetStyle (which attributes of a module go into a preset).
 *
 * @package WPDM
 */

use WPDM\Divi\PresetStyle;

class PresetStyleTest extends WP_UnitTestCase {

	/** Entries in the form of Divi's Conversion::get_preset_attrs_mapping(). */
	private static function map(): array {
		$entry = static function ( string $name, $preset, ?string $sub = null ) {
			return array_filter( array( 'attrName' => $name, 'subName' => $sub, 'preset' => $preset ) );
		};
		return array(
			'font__size'        => $entry( 'content.decoration.bodyFont.body.font', array( 'style' ), 'size' ),
			'font__style'       => $entry( 'content.decoration.bodyFont.body.font', array( 'style' ), 'style' ),
			'spacing'           => $entry( 'module.decoration.spacing', array( 'style' ) ),
			'display'           => $entry( 'module.decoration.layout', array( 'style', 'html' ), 'display' ),
			'css'               => $entry( 'css', array( 'style' ), 'mainElement' ),
			'orientation'       => $entry( 'module.advanced.text.text', array( 'html' ), 'orientation' ),
			'alignment'         => $entry( 'module.advanced.alignment', array( 'html' ) ),
			'animation'         => $entry( 'module.decoration.animation', array( 'script' ), 'style' ),
			'scroll'            => $entry( 'module.decoration.scroll', array( 'script' ), 'fade.enable' ),
			'sticky'            => $entry( 'module.decoration.sticky', array( 'script' ), 'position' ),
			'video'             => $entry( 'module.decoration.background', array( 'html' ), 'video.mp4' ),
			'color'             => $entry( 'module.decoration.background', array( 'style' ), 'color' ),
			'content'           => $entry( 'content.innerContent', 'content' ),
			'url'               => $entry( 'button.innerContent', array( 'html' ), 'rel' ),
			'loop'              => $entry( 'module.advanced.loop', array( 'html' ) ),
			'class'             => $entry( 'module.advanced.htmlAttributes', 'content', 'class' ),
			'attributes'        => $entry( 'module.decoration.attributes', array( 'html' ) ),
			'conditions'        => $entry( 'module.decoration.conditions', array( 'html' ) ),
			'interactions'      => $entry( 'module.decoration.interactions', array( 'script' ) ),
			'element'           => $entry( 'module.advanced.html', array( 'html' ), 'elementType' ),
			'flex'              => $entry( 'module.decoration.sizing', array( 'html' ), 'flexType' ),
			'width'             => $entry( 'module.decoration.sizing', array( 'style' ), 'width' ),
			'heading'           => $entry( 'title.decoration.font.font', array( 'html' ), 'headingLevel' ),
			'label'             => $entry( 'module.meta.adminLabel', 'content' ),
		);
	}

	private static function v( $value ): array {
		return array( 'desktop' => array( 'value' => $value ) );
	}

	public function test_style_goes_in_and_content_stays_out() {
		$font    = array( 'decoration' => array( 'bodyFont' => array( 'body' => array( 'font' => self::v( array( 'size' => '18px', 'style' => array( 'italic', 'uppercase' ) ) ) ) ) ) );
		$spacing = array( 'decoration' => array( 'spacing' => array( 'desktop' => array( 'hover' => array( 'padding' => array( 'top' => '4px' ) ) ), 'phone' => array( 'value' => array( 'padding' => array( 'top' => '0' ) ) ) ) ) );
		$out     = PresetStyle::split(
			array(
				'content' => $font + array( 'innerContent' => self::v( '<p>Hi</p>' ) ),
				'module'  => $spacing,
				'button'  => array( 'innerContent' => self::v( array( 'rel' => array( 'nofollow' ) ) ) ),
				'css'     => self::v( array( 'mainElement' => 'color:red' ) ),
			),
			self::map()
		);
		$style   = array( 'content' => $font, 'module' => $spacing, 'css' => self::v( array( 'mainElement' => 'color:red' ) ) );
		$this->assertSame( $style, $out['attrs'] );
		$this->assertSame( $style, $out['styleAttrs'] );
		$this->assertSame( array(), $out['renderAttrs'] );
		$this->assertSame( array( 'content.innerContent.desktop.value', 'button.innerContent.desktop.value.rel' ), $out['left_out'] );
	}

	public function test_alignment_and_animation_go_to_render_attrs() {
		$render = array(
			'module' => array(
				'advanced'   => array(
					'text'      => array( 'text' => self::v( array( 'orientation' => 'center' ) ) ),
					'alignment' => self::v( 'right' ),
				),
				'decoration' => array(
					'animation'  => self::v( array( 'style' => 'fade' ) ),
					'scroll'     => self::v( array( 'fade' => array( 'enable' => 'on' ) ) ),
					'sticky'     => self::v( array( 'position' => 'top' ) ),
					'background' => self::v( array( 'video' => array( 'mp4' => 'https://example.com/a.mp4' ) ) ),
				),
			),
		);
		$attrs  = $render;
		$attrs['module']['decoration']['background']['desktop']['value']['color'] = '#fff';
		$out    = PresetStyle::split( $attrs, self::map() );
		$this->assertSame( $attrs, $out['attrs'] );
		$this->assertSame( $render, $out['renderAttrs'] );
		$this->assertSame( array( 'module' => array( 'decoration' => array( 'background' => self::v( array( 'color' => '#fff' ) ) ) ) ), $out['styleAttrs'] );
		$this->assertSame( array(), $out['left_out'] );
	}

	public function test_a_setting_can_be_both_style_and_render() {
		$attrs = array( 'module' => array( 'decoration' => array( 'layout' => self::v( array( 'display' => 'grid' ) ) ) ) );
		$out   = PresetStyle::split( $attrs, self::map() );
		$this->assertSame( $attrs, $out['styleAttrs'] );
		$this->assertSame( $attrs, $out['renderAttrs'] );
	}

	/** @dataProvider refused */
	public function test_structure_identity_and_unknown_settings_are_left_out( string $path ) {
		$attrs = 'x';
		foreach ( array_reverse( explode( '.', $path ) ) as $key ) {
			$attrs = array( $key => $attrs );
		}
		$out = PresetStyle::split( $attrs, self::map() );
		$this->assertSame( array(), $out['attrs'] );
		$this->assertSame( array( $path ), $out['left_out'] );
		$this->assertTrue( PresetStyle::refused_path( $path, self::map() ) );
	}

	public static function refused(): array {
		$out = array();
		foreach (
			array(
				'module.advanced.loop.desktop.value.enable',
				'module.advanced.htmlAttributes.desktop.value.class',
				'module.advanced.html.desktop.value.elementType',
				'module.decoration.attributes.desktop.value.attributes',
				'module.decoration.conditions.desktop.value',
				'module.decoration.interactions.desktop.value.interactions',
				'module.decoration.sizing.desktop.value.flexType',
				'module.meta.adminLabel.desktop.value',
				'title.decoration.font.font.desktop.value.headingLevel',
				'content.innerContent.desktop.value',
				'module.decoration.nope.desktop.value',
				'module.decoration.spacingExtra.desktop.value.padding',
				'content.decoration.bodyFont.body.font.desktop.value.sizeExtra',
				'modulePreset',
				'builderVersion',
			) as $path
		) {
			$out[ $path ] = array( $path );
		}
		return $out;
	}

	public function test_refused_path_accepts_style_paths_at_any_depth() {
		foreach ( array( 'module.decoration.sizing.desktop.value.width', 'module.decoration.spacing.phone.value.padding.top', 'module.decoration.spacing.desktop.hover', 'module.decoration.animation.desktop.value.style' ) as $path ) {
			$this->assertFalse( PresetStyle::refused_path( $path, self::map() ), $path );
		}
	}

	public function test_paths_stop_at_lists_and_skip_empty_values() {
		$this->assertSame(
			array( 'a.b', 'a.c', 'd' ),
			PresetStyle::paths( array( 'a' => array( 'b' => array( 'x', 'y' ), 'c' => '' , 'e' => array() ), 'd' => 1 ) )
		);
	}

	public function test_without_removes_only_the_given_leaves_and_empty_parents() {
		$attrs = array( 'a' => array( 'b' => array( 'c' => 1, 'd' => 2 ), 'e' => array( 'f' => 3 ), 'z' => array() ), 'g' => 4 );
		$this->assertSame(
			array( 'a' => array( 'b' => array( 'd' => 2 ), 'z' => array() ), 'g' => 4 ),
			PresetStyle::without( $attrs, array( 'a.b.c', 'a.e.f', 'nope.x', 'g.h' ) )
		);
	}

	/** Values that a preset made in Divi holds and we would not put there stay, in the same parts. */
	public function test_update_touches_only_what_changed() {
		$level   = array( 'title' => array( 'decoration' => array( 'font' => array( 'font' => self::v( array( 'headingLevel' => 'h3' ) ) ) ) ) );
		$box     = static function ( string $width, array $more = array() ) {
			return array( 'module' => array( 'decoration' => array( 'sizing' => self::v( array_merge( array( 'width' => $width ), $more ) ) ) ) );
		};
		$current = array(
			'attrs'       => $level + $box( '10px', array( 'maxWidth' => '9px' ) ),
			'styleAttrs'  => $box( '10px', array( 'maxWidth' => '9px' ) ),
			'renderAttrs' => $level,
		);
		$new     = $level + $box( '20px', array( 'maxWidth' => '9px' ) );
		$new['module']['advanced']['text']['text'] = self::v( array( 'orientation' => 'center' ) );

		$out = PresetStyle::update( $current, $new, self::map() );
		$this->assertEquals( $new, $out['attrs'] );
		$this->assertEquals( $box( '20px', array( 'maxWidth' => '9px' ) ), $out['styleAttrs'] );
		$this->assertEquals( $level + array( 'module' => array( 'advanced' => array( 'text' => array( 'text' => self::v( array( 'orientation' => 'center' ) ) ) ) ) ), $out['renderAttrs'] );

		$out = PresetStyle::update( $current, $box( '10px' ), self::map() );
		$this->assertSame( array( 'attrs' => $box( '10px' ), 'styleAttrs' => $box( '10px' ), 'renderAttrs' => array() ), $out );
	}

	/** Divi keeps these empty lists: they cancel the value of a larger screen. */
	public function test_empty_lists_that_cancel_a_value_are_values() {
		$font  = static function ( $phone ) {
			return array( 'title' => array( 'decoration' => array( 'font' => array( 'font' => array( 'desktop' => array( 'value' => array( 'style' => array( 'bold' ) ) ), 'phone' => array( 'value' => array( 'style' => $phone, 'junk' => array() ) ) ) ) ) ) );
		};
		$paths = array( 'title.decoration.font.font.desktop.value.style', 'title.decoration.font.font.phone.value.style' );
		$this->assertSame( $paths, PresetStyle::paths( $font( array() ) ) );
		$this->assertSame( array( $paths[1] ), PresetStyle::changes( $font( array( 'bold' ) ), $font( array() ) ) );
		$this->assertSame( array( 'module.decoration.sizing.phone.value.size' ), PresetStyle::paths( array( 'module' => array( 'decoration' => array( 'sizing' => array( 'phone' => array( 'value' => array( 'size' => array() ) ) ) ) ) ) ) );
	}
}
