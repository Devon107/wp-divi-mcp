<?php
/**
 * Tests for icon alignment in layout trees and pages.
 *
 * @package WPDM
 */

use WPDM\Divi\D5;
use WPDM\Divi\IconAlign;
use WPDM\Divi\LayoutError;
use WPDM\Divi\LayoutTree;

class IconAlignTest extends WP_UnitTestCase {

	/** Alignment Divi will use for the first icon of a column with these args and children. */
	private static function side( array $children, array $column = array() ) {
		$icon = self::first_icon( array( 'column' => array_merge( $column, array( 'children' => $children ) ) ) );
		return $icon->attrs['icon']['advanced']['align']['desktop']['value'] ?? null;
	}

	private static function first_icon( array $node ) {
		$walk = static function ( $block ) use ( &$walk ) {
			if ( 'divi/icon' === $block->name ) {
				return $block;
			}
			foreach ( (array) $block->children as $child ) {
				$found = $walk( $child );
				if ( $found ) {
					return $found;
				}
			}
			return null;
		};
		return $walk( LayoutTree::build( array( 'blocks' => array( array( 'section' => array( 'children' => array( array( 'grid_row' => array( 'children' => array( $node ) ) ) ) ) ) ) ) )['blocks'][0] );
	}

	private static function icon( array $args = array() ): array {
		return array( 'icon' => array_merge( array( 'icon_value' => array( '$fa' => '&#xf0e0;' ) ), $args ) );
	}

	private static function layout( array $flex ): array {
		return array( 'attrs' => array( '$module_deco' => array( 'layout' => array( '$rv' => array( 'desktop' => array( '$flex' => $flex ) ) ) ) ) );
	}

	private static function text( string $align = '' ): array {
		return array( 'pattern' => 'body_text', 'args' => array_filter( array( 'html' => 'Hi', 'align' => $align ) ) );
	}

	public function test_align_option() {
		$this->assertSame( 'right', self::side( array( self::icon( array( 'align' => 'right' ) ) ) ) );
		$this->assertSame( 'center', self::side( array( self::icon( array( 'align' => 'center' ) ), self::text() ) ) );
		$this->expectException( LayoutError::class );
		$this->expectExceptionMessage( 'left, center or right' );
		self::side( array( self::icon( array( 'align' => 'middle' ) ) ) );
	}

	public function test_an_icon_follows_its_column() {
		$this->assertSame( 'left', self::side( array( self::icon(), self::text() ) ) );
		$this->assertNull( self::side( array( self::icon(), self::text() ), self::layout( array( 'direction' => 'column', 'align' => 'center' ) ) ) );
		$this->assertSame( 'right', self::side( array( self::icon(), self::text() ), self::layout( array( 'direction' => 'column', 'align' => 'flex-end' ) ) ) );
	}

	public function test_an_icon_follows_the_text_beside_it() {
		$this->assertNull( self::side( array( self::icon(), self::text( 'center' ) ) ) );
		$this->assertSame( 'right', self::side( array( self::icon(), self::text( 'right' ) ) ) );
		$this->assertNull( self::side( array( self::icon(), array( 'group' => array( 'direction' => 'column', 'children' => array( self::text( 'center' ) ) ) ) ) ) );
	}

	/** In a container that does not stretch its blocks, the text is as wide as its words. */
	public function test_text_alignment_does_not_count_where_blocks_are_not_stretched() {
		$this->assertSame( 'left', self::side( array( self::icon(), self::text( 'right' ) ), self::layout( array( 'direction' => 'column', 'align' => 'flex-start' ) ) ) );
	}

	public function test_an_icon_follows_a_heading() {
		$heading = static function ( array $args ) {
			return array( 'pattern' => 'heading_text', 'args' => $args + array( 'title' => 'T', 'level' => 'h3' ) );
		};
		$this->assertNull( self::side( array( self::icon(), $heading( array( 'align' => 'center' ) ) ) ) );
		$this->assertSame( 'left', self::side( array( self::icon(), $heading( array() ), self::text( 'center' ) ) ) );
	}

	/** Divi does not print the body font's textAlign of a Text module; its Text Alignment is another setting. */
	public function test_body_text_alignment_uses_the_setting_divi_prints() {
		$find = static function ( array $node ) {
			$column = array( 'column' => array( 'children' => array( $node ) ) );
			$tree   = array( 'blocks' => array( array( 'section' => array( 'children' => array( array( 'row' => array( 'children' => array( $column ) ) ) ) ) ) ) );
			return LayoutTree::build( $tree )['blocks'][0]->children[0]->children[0]->children;
		};
		$text = $find( self::text( 'center' ) )[0];
		$this->assertSame( 'center', $text->attrs['module']['advanced']['text']['text']['desktop']['value']['orientation'] );
		$this->assertArrayNotHasKey( 'textAlign', $text->attrs['content']['decoration']['bodyFont']['body']['font']['desktop']['value'] );

		$header = $find( array( 'pattern' => 'section_header', 'args' => array( 'eyebrow_label' => 'E', 'title' => 'T', 'intro' => 'I', 'align' => 'center' ) ) );
		$this->assertSame( 'center', $header[1]->attrs['module']['advanced']['text']['text']['desktop']['value']['orientation'] );

		$this->assertSame( 'center', $header[0]->children[0]->attrs['module']['advanced']['text']['text']['desktop']['value']['orientation'], 'the small label follows its heading' );
		$plain = $find( array( 'pattern' => 'section_header', 'args' => array( 'eyebrow_label' => 'E', 'title' => 'T' ) ) );
		$this->assertArrayNotHasKey( 'module', $plain[0]->children[0]->attrs );
		$untitled = $find( array( 'pattern' => 'section_header', 'args' => array( 'eyebrow_label' => '', 'title' => 'T', 'align' => 'right' ) ) );
		$this->assertArrayNotHasKey( 'module', $untitled[0]->children[0]->attrs, 'a heading keeps its own alignment' );

		$own  = json_decode(
			'{"text": {"html": "<p>x</p>", "attrs": {
				"content": {"decoration": {"bodyFont": {"body": {"font": {"$rv": {"desktop": {"textAlign": "center"}, "phone": {"textAlign": "left"}}}}}}},
				"module": {"advanced": {"text": {"text": {"$rv": {"desktop": {"orientation": "right"}}}}}}
			}}}',
			true
		);
		$text = $find( $own )[0]->attrs['module']['advanced']['text']['text'];
		$this->assertSame( 'right', $text['desktop']['value']['orientation'], 'an explicit setting wins' );
		$this->assertSame( 'left', $text['phone']['value']['orientation'] );
	}

	public function test_an_icon_in_a_horizontal_group_or_a_grid_is_left_alone() {
		$this->assertNull( self::side( array( array( 'group' => array( 'direction' => 'row', 'children' => array( self::icon(), self::text() ) ) ) ) ) );
		$this->assertNull( self::side( array( array( 'group' => array( 'layout' => array( '$grid' => array( 'columns' => 2 ) ), 'children' => array( self::icon(), self::text() ) ) ) ) ) );
		$this->assertSame( 'left', self::side( array( array( 'group' => array( 'children' => array( self::icon(), self::text() ) ) ) ) ) );
	}

	public function test_settings_that_already_align_the_icon_win() {
		$own = array( '$module_deco' => array( 'sizing' => array( '$rv' => array( 'desktop' => array( 'alignSelf' => 'flex-end' ) ) ) ) );
		$this->assertNull( self::side( array( self::icon( array( 'attrs' => $own ) ), self::text() ) ) );
	}

	/** A badge has a fixed width: aligning its content would push the symbol out of the circle's center. */
	public function test_a_badge_moves_as_a_whole() {
		foreach ( array( array( 'pattern' => 'icon_card', 'args' => array( 'icon_value' => array( '$fa' => '&#xf0e0;' ), 'title' => 'T' ) ), array( 'column' => array( 'children' => array( array( 'pattern' => 'icon_badge', 'args' => array( 'icon_value' => array( '$fa' => '&#xf0e0;' ) ) ), self::text() ) ) ) ) as $node ) {
			$icon = self::first_icon( $node );
			$this->assertArrayNotHasKey( 'align', $icon->attrs['icon']['advanced'] );
			$this->assertSame( 'flex-start', $icon->attrs['module']['decoration']['sizing']['desktop']['value']['alignSelf'] );
			$this->assertSame( '52px', $icon->attrs['module']['decoration']['sizing']['desktop']['value']['width'] );
		}
	}

	public function test_warns_about_icons_in_markup() {
		$icon = '<!-- wp:divi/icon {"icon":{"innerContent":{"desktop":{"value":{"unicode":"&#xf0e0;","type":"fa","weight":"900"}}}}} /-->';
		$text = '<!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"x"}}}} /-->';
		$page = static function ( string $modules, string $column = '' ) {
			return "<!-- wp:divi/placeholder -->\n<!-- wp:divi/section --><!-- wp:divi/row --><!-- wp:divi/column" . $column . ' -->' . $modules . '<!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->';
		};
		$warnings = IconAlign::warnings( $page( $icon . $text ) );
		$this->assertCount( 1, $warnings );
		$this->assertStringStartsWith( 'content line 2 divi/icon: ', $warnings[0] );
		$this->assertStringContainsString( 'icon.advanced.align.desktop.value', $warnings[0] );

		$this->assertSame( array(), IconAlign::warnings( $page( $icon . $text, ' {"module":{"decoration":{"layout":{"desktop":{"value":{"alignItems":"center"}}}}}}' ) ) );
		$this->assertSame( array(), IconAlign::warnings( $page( $icon ) ), 'nothing to line up with' );
		$this->assertSame( array(), IconAlign::warnings( $page( str_replace( '{"icon":{', '{"modulePreset":["abc"],"icon":{', $icon ) . $text ) ), 'a preset may align it' );
		$this->assertSame( array(), IconAlign::warnings( $page( str_replace( '"icon":{', '"icon":{"advanced":{"align":{"desktop":{"value":"left"}}},', $icon ) . $text ) ) );
		$this->assertSame( array(), IconAlign::warnings( 'not blocks' ) );
	}

	public function test_a_built_layout_has_no_icon_warning() {
		$out = LayoutTree::build( array( 'blocks' => array( array( 'section' => array( 'children' => array( array( 'grid_row' => array( 'children' => array( array( 'pattern' => 'icon_card', 'args' => array( 'icon_value' => array( '$fa' => '&#xf0e0;' ), 'title' => 'T' ) ), array( 'column' => array( 'children' => array( self::icon(), self::text() ) ) ) ) ) ) ) ) ) ) ) );
		$this->assertSame( array(), IconAlign::warnings( $out['content'] ) );
	}
}
