<?php
/**
 * Tests for the component tools, and for components in the other tools, through a real Server.
 *
 * @package WPDM
 */

use WPDM\Divi\ComponentRef;
use WPDM\Mcp\Context;
use WPDM\Mcp\Registry;
use WPDM\Mcp\Server;
use WPDM\Tools\Divi\Registrar;

require_once __DIR__ . '/../Divi/ComponentsTest.php';

/**
 * @group divi
 */
class ComponentToolsTest extends WP_UnitTestCase {

	const TEXT = ComponentsTest::TEXT;

	/** @var int */
	private $admin;

	public function set_up() {
		parent::set_up();
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $this->admin );
		}
		wp_set_current_user( $this->admin );
	}

	public function tear_down() {
		parent::tear_down();
		unset( $GLOBALS['et_pb_role_settings'] );
		wp_set_current_user( 0 );
	}

	// ----- helpers ---------------------------------------------------------

	private function call( int $user_id, string $tool, array $args ): array {
		wp_set_current_user( $user_id );
		$registry = Registrar::add( new Registry() );
		$registry = \WPDM\Tools\WordPress\Registrar::add( $registry );
		$response = ( new Server( $registry, '' ) )->handle(
			array(
				'jsonrpc' => '2.0',
				'id'      => 1,
				'method'  => 'tools/call',
				'params'  => array( 'name' => $tool, 'arguments' => $args ),
			),
			new Context( $user_id, array( 'id' => 'c1', 'label' => 'Test', 'mode' => 'full' ) )
		);
		return json_decode( wp_json_encode( $response['result'] ), true );
	}

	private function ok( string $tool, array $args ): array {
		$result = $this->call( $this->admin, $tool, $args );
		$this->assertArrayNotHasKey( 'isError', $result, $result['content'][0]['text'] ?? '' );
		return $result['structuredContent'];
	}

	private function refuses( string $code, string $tool, array $args, int $user = 0 ): string {
		$result = $this->call( $user ? $user : $this->admin, $tool, $args );
		$this->assertTrue( $result['isError'] ?? false, 'accepted' );
		$this->assertSame( $code, $result['structuredContent']['error'], $result['content'][0]['text'] );
		return $result['content'][0]['text'];
	}

	// ----- divi_list_components --------------------------------------------

	public function test_list() {
		$text    = ComponentsTest::component( ComponentsTest::own_text( 'Hi' ), 'module', 'Notice' );
		$section = ComponentsTest::component( '<!-- wp:divi/section -->' . ComponentsTest::ref( $text ) . '<!-- /wp:divi/section -->', 'section', 'Footer CTA' );
		ComponentsTest::page( ComponentsTest::ref( $text ) );

		$all = $this->ok( 'divi_list_components', array() )['components'];
		$this->assertSame( array( 'Footer CTA', 'Notice' ), array_column( $all, 'title' ) );
		$this->assertSame( array( 'id' => $text, 'title' => 'Notice', 'type' => 'module', 'block' => 'divi/text', 'status' => 'publish', 'used_by' => 2 ), $all[1] );
		$this->assertSame( array( $section ), array_column( $this->ok( 'divi_list_components', array( 'type' => 'section' ) )['components'], 'id' ) );
	}

	public function test_one_component_in_detail() {
		$text    = ComponentsTest::component( ComponentsTest::own_text( 'Hi' ), 'module', 'Notice' );
		$section = ComponentsTest::component( '<!-- wp:divi/section -->' . ComponentsTest::ref( $text ) . '<!-- /wp:divi/section -->', 'section', 'Footer CTA' );
		$page    = ComponentsTest::page( ComponentRef::markup( $text, 'divi/text', ET_BUILDER_VERSION, array( self::TEXT => 'mine' ), array( array( 'attrName' => 'content.innerContent' ) ), new stdClass() ), array( 'post_title' => 'Home' ) );

		$one = $this->ok( 'divi_list_components', array( 'id' => $text ) )['components'][0];
		$this->assertSame( array( array( 'path' => 'content.innerContent.<breakpoint>.<state>', 'values' => array( self::TEXT => 'Hi' ) ) ), $one['own_fields'] );
		$this->assertSame( 2, $one['usage']['total'] );
		$this->assertContains( array( 'id' => $page, 'title' => 'Home', 'type' => 'page', 'status' => 'publish', 'own_values' => true ), $one['usage']['posts'] );
		$this->assertSame( array( array( 'id' => $section, 'title' => 'Footer CTA' ) ), $one['inside'] );
		$this->refuses( 'unknown_component', 'divi_list_components', array( 'id' => $page ) );
	}

	public function test_list_does_not_name_posts_the_user_cannot_read() {
		$text = ComponentsTest::component( ComponentsTest::text( 'Hi' ) );
		ComponentsTest::page( ComponentsTest::ref( $text ), array( 'post_status' => 'private', 'post_title' => 'Secret' ) );
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$result = $this->call( $author, 'divi_list_components', array( 'id' => $text ) );
		$usage  = $result['structuredContent']['components'][0]['usage'];
		$this->assertSame( array( 1, array() ), array( $usage['total'], $usage['posts'] ) );
		$this->refuses( 'forbidden', 'divi_list_components', array(), self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
	}

	public function test_list_follows_the_divi_role_editor() {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$GLOBALS['et_pb_role_settings'] = array( 'editor' => array( 'divi_library' => 'off' ) );
		$this->refuses( 'forbidden', 'divi_list_components', array(), $editor );
	}

	// ----- components in layouts -------------------------------------------

	private static function tree( array $module ): array {
		return array( 'blocks' => array( array( 'section' => array( 'children' => array( array( 'row' => array( 'children' => array( array( 'column' => array( 'children' => array( $module ) ) ) ) ) ) ) ) ) ) );
	}

	/** What visitors get. */
	private static function render( string $content ): string {
		return do_blocks( $content );
	}

	public function test_create_a_page_with_components() {
		$text = ComponentsTest::component( ComponentsTest::own_text( 'Base' ) );
		$args = array( 'title' => 'P', 'layout' => self::tree( array( 'component' => array( 'id' => $text, 'set' => array( self::TEXT => 'Mine' ) ) ) ) );
		$out  = $this->ok( 'divi_create_page', $args );
		$this->assertSame( array(), preg_grep( '/component|global-layout/', $out['warnings'] ) );
		$html = self::render( get_post( $out['post_id'] )->post_content );
		$this->assertStringContainsString( 'Mine', $html );
		$this->assertStringNotContainsString( 'Base', $html );

		$args['layout'] = self::tree( array( 'component' => array( 'id' => $text ) ) );
		$out            = $this->ok( 'divi_create_page', $args );
		$this->assertStringContainsString( 'Base', self::render( get_post( $out['post_id'] )->post_content ) );
	}

	public function test_other_tools_accept_component_nodes() {
		$section = ComponentsTest::component( '<!-- wp:divi/section {"builderVersion":"' . ET_BUILDER_VERSION . '"} --><!-- /wp:divi/section -->', 'section' );
		$layout  = array( 'blocks' => array( array( 'component' => array( 'id' => $section ) ) ) );
		$this->assertTrue( $this->ok( 'divi_validate_layout', array( 'layout' => $layout ) )['ok'] );
		$page = ComponentsTest::page( '', array( 'post_status' => 'draft' ) );
		$this->ok( 'divi_apply_layout', array( 'post_id' => $page, 'layout' => $layout ) );
		$this->assertStringContainsString( '"globalModule":"' . $section . '"', get_post( $page )->post_content );
	}

	public function test_components_that_cannot_be_used() {
		$draft = ComponentsTest::component( ComponentsTest::text( 'x' ), 'module', 'D', array( 'post_status' => 'draft' ) );
		$trash = ComponentsTest::component( ComponentsTest::text( 'x' ) );
		wp_trash_post( $trash );
		foreach ( array( $draft, $trash, 99999999 ) as $id ) {
			$this->refuses( 'unknown_component', 'divi_create_page', array( 'title' => 'P', 'layout' => self::tree( array( 'component' => array( 'id' => $id ) ) ) ) );
		}
		$warnings = implode( ' ', $this->ok( 'divi_validate_layout', array( 'markup' => ComponentsTest::ref( $draft ) ) )['report']['warnings'] );
		$this->assertStringContainsString( "component $draft is missing or not published", $warnings );
	}

	public function test_language_of_a_component() {
		if ( ! function_exists( 'pll_set_post_language' ) ) {
			$this->markTestSkipped( 'Needs WPDM_TEST_POLYLANG=1.' );
		}
		foreach ( array( 'en' => 'English', 'es' => 'Español' ) as $slug => $name ) {
			PLL()->model->add_language( array( 'name' => $name, 'slug' => $slug, 'locale' => 'en' === $slug ? 'en_US' : 'es_ES', 'rtl' => 0, 'term_group' => 0 ) );
		}
		$text = ComponentsTest::component( ComponentsTest::text( 'Hola' ) );
		$page = ComponentsTest::page( '', array( 'post_status' => 'draft' ) );
		pll_set_post_language( $text, 'es' );
		pll_set_post_language( $page, 'en' );
		$this->assertSame( 'es', $this->ok( 'divi_list_components', array( 'id' => $text ) )['components'][0]['language'] );
		$out = $this->ok( 'divi_apply_layout', array( 'post_id' => $page, 'layout' => self::tree( array( 'component' => array( 'id' => $text ) ) ) ) );
		$this->assertCount( 1, preg_grep( '/is in es and the page is in en/', $out['warnings'] ) );
	}

	// ----- own values and detach -------------------------------------------

	const REF_AT = '1.1.1.1';

	private static function raw( int $id ): string {
		clean_post_cache( $id );
		return (string) get_post_field( 'post_content', $id, 'raw' );
	}

	private static function edit_args( int $id, array $operations, array $more = array() ): array {
		return $more + array( 'post_id' => $id, 'base_hash' => hash( 'sha256', self::raw( $id ) ), 'operations' => $operations );
	}

	public function test_own_value_and_detach_on_a_page() {
		$text = ComponentsTest::component( ComponentsTest::own_text( 'Base' ) );
		$page = ComponentsTest::page( ComponentsTest::ref( $text ), array( 'post_status' => 'draft' ) );
		$this->ok( 'divi_edit_layout', self::edit_args( $page, array( array( 'op' => 'update', 'ref' => self::REF_AT, 'set' => array( self::TEXT => '<p>Mine & "yours"</p>' ) ) ) ) );
		$this->assertStringContainsString( '<p>Mine & "yours"</p>', self::render( self::raw( $page ) ) );

		$this->ok( 'divi_edit_layout', self::edit_args( $page, array( array( 'op' => 'detach', 'ref' => self::REF_AT ) ) ) );
		$this->assertStringNotContainsString( 'global', self::raw( $page ) );
		$this->assertStringNotContainsString( 'localAttrs', self::raw( $page ) );
		wp_update_post( array( 'ID' => $text, 'post_content' => wp_slash( ComponentsTest::own_text( 'Later' ) ) ) );
		$this->assertStringContainsString( '<p>Mine & "yours"</p>', self::render( self::raw( $page ) ) );
	}

	public function test_insert_a_component_in_a_page() {
		$text = ComponentsTest::component( ComponentsTest::text( 'Base' ) );
		$page = ComponentsTest::page( ComponentsTest::text( 'Other' ), array( 'post_status' => 'draft' ) );
		$this->ok( 'divi_edit_layout', self::edit_args( $page, array( array( 'op' => 'insert', 'ref' => self::REF_AT, 'position' => 'after', 'layout' => array( 'blocks' => array( array( 'component' => array( 'id' => $text ) ) ) ) ) ) ) );
		$this->assertStringContainsString( 'Base', self::render( self::raw( $page ) ) );
	}

	public function test_an_original_that_changes_during_the_edit() {
		$text = ComponentsTest::component( ComponentsTest::own_text( 'Base' ) );
		$page = ComponentsTest::page( ComponentsTest::ref( $text ), array( 'post_status' => 'draft' ) );
		$old  = self::raw( $page );
		// The backup is the last step before the write.
		add_action(
			'save_post_wpdm_backup',
			static function () use ( $text ) {
				global $wpdb;
				$wpdb->update( $wpdb->posts, array( 'post_content' => ComponentsTest::own_text( 'Changed' ) ), array( 'ID' => $text ) );
			}
		);
		$this->refuses( 'content_changed', 'divi_edit_layout', self::edit_args( $page, array( array( 'op' => 'detach', 'ref' => self::REF_AT ) ) ) );
		$this->assertSame( $old, self::raw( $page ) );
	}
}
