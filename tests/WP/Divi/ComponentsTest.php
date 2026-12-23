<?php
/**
 * Tests for Components, against the real Divi theme.
 *
 * @package WPDM
 */

use WPDM\Divi\Components;
use WPDM\Divi\ComponentRef;

/**
 * @group divi
 */
class ComponentsTest extends WP_UnitTestCase {

	const TEXT = 'content.innerContent.desktop.value';

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		parent::tear_down();
		wp_set_current_user( 0 );
	}

	/** A component as Divi stores it. */
	public static function component( string $block, string $type = 'module', string $title = 'Card', array $post = array() ): int {
		$id = self::factory()->post->create(
			array_merge(
				array(
					'post_type'    => 'et_pb_layout',
					'post_status'  => 'publish',
					'post_title'   => $title,
					'post_content' => wp_slash( '<!-- wp:divi/placeholder -->' . $block . '<!-- /wp:divi/placeholder -->' ),
				),
				$post
			)
		);
		wp_set_object_terms( $id, 'global', 'scope' );
		wp_set_object_terms( $id, $type, 'layout_type' );
		wp_set_object_terms( $id, 'regular', 'module_width' );
		return $id;
	}

	public static function text( string $text, string $map = '' ): string {
		return '<!-- wp:divi/text {' . $map . '"builderVersion":"' . ET_BUILDER_VERSION . '","content":{"innerContent":{"desktop":{"value":"' . $text . '"}},"decoration":{"bodyFont":{"body":{"font":{"desktop":{"value":{"size":"43px"}}}}}}}} /-->';
	}

	public static function own_text( string $text ): string {
		return self::text( $text, '"localAttrsMap":[{"attrName":"content.innerContent"}],' );
	}

	public static function page( string $module, array $post = array() ): int {
		$v = '{"builderVersion":"' . ET_BUILDER_VERSION . '"}';
		return self::factory()->post->create(
			array_merge(
				array(
					'post_type'    => 'page',
					'post_status'  => 'publish',
					'post_content' => wp_slash( "<!-- wp:divi/placeholder --><!-- wp:divi/section $v --><!-- wp:divi/row $v --><!-- wp:divi/column $v -->$module<!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->" ),
				),
				$post
			)
		);
	}

	public static function ref( int $id, string $block = 'divi/text' ): string {
		return ComponentRef::markup( $id, $block, ET_BUILDER_VERSION, array(), array(), new stdClass() );
	}

	private static function ids( array $posts ): array {
		$ids = array_column( $posts, 'id' );
		sort( $ids );
		return $ids;
	}

	public function test_find() {
		$id    = self::component( self::own_text( 'Hi' ) );
		$found = Components::find( $id );
		$this->assertSame( array( $id, 'Card', 'module', 'divi/text', 'publish' ), array( $found['id'], $found['title'], $found['type'], $found['block'], $found['status'] ) );
		$this->assertSame( array( array( 'attrName' => 'content.innerContent' ) ), $found['map'] );
		$this->assertSame( 'section', Components::find( self::component( '<!-- wp:divi/section --><!-- /wp:divi/section -->', 'section' ) )['type'] );
		$this->assertSame( 'row', Components::find( self::component( '<!-- wp:divi/row --><!-- /wp:divi/row -->', 'row' ) )['type'] );

		$plain = self::component( self::text( 'x' ) );
		wp_set_object_terms( $plain, 'not_global', 'scope' );
		$this->assertNull( Components::find( $plain ) );
		$this->assertNull( Components::find( self::page( '' ) ) );
		$this->assertNull( Components::find( 99999999 ) );
	}

	public function test_only_published_components_can_be_used() {
		$id     = self::component( self::text( 'x' ) );
		$draft  = self::component( self::text( 'x' ), 'module', 'Draft', array( 'post_status' => 'draft' ) );
		$lookup = Components::lookup();
		$this->assertSame( $id, $lookup( $id )['id'] );
		$this->assertNull( $lookup( $draft ) );
		wp_trash_post( $id );
		$this->assertNull( Components::find( $id ) );
	}

	public function test_a_divi_4_component_has_no_block() {
		$id = self::component( '', 'module', 'Old', array( 'post_content' => '[et_pb_text]x[/et_pb_text]' ) );
		$this->assertSame( '', Components::find( $id )['block'] );
	}

	public function test_usage_counts_every_kind_of_content() {
		$id    = self::component( self::own_text( 'x' ) );
		$other = $id * 10;
		$pages = array(
			self::page( self::ref( $id ) ),
			self::page( str_replace( '"' . $id . '"', (string) $id, self::ref( $id ) ), array( 'post_status' => 'draft' ) ),
			self::page( '', array( 'post_content' => '[et_pb_section global_module="' . $id . '"][/et_pb_section]' ) ),
			self::page( self::ref( $id ), array( 'post_type' => 'et_header_layout' ) ),
		);
		self::page( self::ref( $other ) );
		self::page( self::text( 'globalModule: ' . $id . ' global_module=' . $id ) );
		self::page( self::ref( $id ), array( 'post_type' => 'wpdm_backup' ) );
		wp_save_post_revision( $pages[0] );
		$usage = Components::usage();
		$this->assertSame( $pages, self::ids( $usage[ $id ] ) );
		$this->assertCount( 1, $usage[ $other ] );
	}

	public function test_usage_says_which_pages_have_their_own_values() {
		$id    = self::component( self::own_text( 'x' ) );
		$found = Components::find( $id );
		$own   = self::page( ComponentRef::markup( $id, 'divi/text', ET_BUILDER_VERSION, array( self::TEXT => 'mine' ), $found['map'], new stdClass() ) );
		$plain = self::page( self::ref( $id ) );
		$this->assertSame( array( $plain => false, $own => true ), array_column( Components::usage()[ $id ], 'own', 'id' ) );
	}

	public function test_pages_that_show_it_through_another_component() {
		$inner = self::component( self::text( 'x' ) );
		$outer = self::component( '<!-- wp:divi/section -->' . self::ref( $inner ) . '<!-- /wp:divi/section -->', 'section', 'Outer' );
		$page  = self::page( self::ref( $outer, 'divi/section' ) );
		self::page( self::ref( $inner ), array( 'post_status' => 'draft' ) );
		$this->assertSame( array( $page ), self::ids( Components::shown_on( $inner ) ) );
		$this->assertTrue( Components::contains( self::ref( $outer ), $inner ) );
		$this->assertFalse( Components::contains( self::ref( $inner ), $outer ) );
	}

	public function test_existing_cycle_does_not_hang() {
		$a = self::component( self::text( 'x' ), 'module', 'A' );
		$b = self::component( self::ref( $a ), 'module', 'B' );
		wp_update_post( array( 'ID' => $a, 'post_content' => wp_slash( self::ref( $b ) ) ) );
		$this->assertSame( array(), Components::shown_on( $a ) );
		$this->assertTrue( Components::contains( self::ref( $a ), $b ) );
		$this->assertFalse( Components::contains( self::ref( $a ), 99999999 ) );
	}
}
