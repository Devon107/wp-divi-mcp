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

	// ----- divi_create_component -------------------------------------------

	private static function from( int $page, string $ref ): array {
		return array( 'post_id' => $page, 'ref' => $ref, 'base_hash' => hash( 'sha256', self::raw( $page ) ) );
	}

	private static function layouts(): int {
		return count( get_posts( array( 'post_type' => 'et_pb_layout', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids', 'suppress_filters' => true, 'lang' => '' ) ) );
	}

	/** @return array[] type, ref, main block. */
	public function kinds(): array {
		return array(
			'section' => array( 'section', '1', 'divi/section' ),
			'row'     => array( 'row', '1.1', 'divi/row' ),
			'module'  => array( 'module', '1.1.1.1', 'divi/text' ),
		);
	}

	/** @dataProvider kinds */
	public function test_create_a_component( string $type, string $ref, string $block ) {
		$page   = ComponentsTest::page( ComponentsTest::text( 'Hello \u003cb\u003eyou\u003c/b\u003e' ), array( 'post_status' => 'draft' ) );
		$before = self::raw( $page );
		$node   = WPDM\Divi\BlockIndex::parse( $before )->node( $ref );
		$bytes  = substr( $before, $node['start'], $node['end'] - $node['start'] );

		$out = $this->ok( 'divi_create_component', array( 'name' => 'New one', 'from' => self::from( $page, $ref ) ) );
		$id  = $out['component']['id'];
		$this->assertSame( array( 'id' => $id, 'title' => 'New one', 'type' => $type, 'block' => $block ), $out['component'] );
		$this->assertSame( '<!-- wp:divi/placeholder -->' . $bytes . '<!-- /wp:divi/placeholder -->', self::raw( $id ) );
		$this->assertSame( 'publish', get_post_status( $id ) );
		foreach ( array( 'scope' => 'global', 'layout_type' => $type, 'module_width' => 'regular' ) as $taxonomy => $term ) {
			$this->assertSame( array( $term ), wp_get_object_terms( $id, $taxonomy, array( 'fields' => 'slugs' ) ), $taxonomy );
		}
		$this->assertSame( array( 'on', 'on' ), array( get_post_meta( $id, '_et_pb_use_builder', true ), get_post_meta( $id, '_et_pb_use_divi_5', true ) ) );

		$after = self::raw( $page );
		$this->assertSame( substr( $before, 0, $node['start'] ) . ComponentsTest::ref( $id, $block ) . substr( $before, $node['end'] ), $after );
		$this->assertSame( hash( 'sha256', $after ), $out['content_hash'] );
		$this->assertGreaterThan( 0, $out['backup_id'] );
		$this->assertStringContainsString( 'Hello <b>you</b>', self::render( $after ) );
		$this->assertSame( trim( wp_strip_all_tags( self::render( $before ) ) ), trim( wp_strip_all_tags( self::render( $after ) ) ) );

		$listed = $this->ok( 'divi_list_components', array( 'type' => $type ) )['components'];
		$this->assertSame( array( array( $id, 1 ) ), array_map( null, array_column( $listed, 'id' ), array_column( $listed, 'used_by' ) ) );
	}

	public function test_create_without_changing_the_page() {
		$page   = ComponentsTest::page( ComponentsTest::text( 'Hello' ) );
		$before = self::raw( $page );
		$out    = $this->ok( 'divi_create_component', array( 'name' => 'A', 'from' => self::from( $page, '1' ), 'replace' => false ) );
		$this->assertSame( $before, self::raw( $page ) );
		$this->assertNull( $out['backup_id'] );
		$this->assertSame( 'publish', get_post_status( $out['component']['id'] ) );
	}

	public function test_create_dry_run_changes_nothing() {
		$page   = ComponentsTest::page( ComponentsTest::text( 'Hello' ), array( 'post_status' => 'draft' ) );
		$before = self::raw( $page );
		$count  = self::layouts();
		$out    = $this->ok( 'divi_create_component', array( 'name' => 'A', 'from' => self::from( $page, '1' ), 'dry_run' => true ) );
		$this->assertTrue( $out['dry_run'] );
		$this->assertSame( array( $before, $count ), array( self::raw( $page ), self::layouts() ) );
	}

	public function test_create_a_fullwidth_component() {
		$section = '<!-- wp:divi/section {"module":{"advanced":{"type":{"desktop":{"value":"fullwidth"}}}}} --><!-- wp:divi/fullwidth-header {"title":{"innerContent":{"desktop":{"value":"Hi"}}}} /--><!-- /wp:divi/section -->';
		$page    = ComponentsTest::page( '', array( 'post_status' => 'draft', 'post_content' => wp_slash( $section ) ) );
		foreach ( array( '1.1', '1' ) as $ref ) {
			$out = $this->ok( 'divi_create_component', array( 'name' => 'W' . $ref, 'from' => self::from( $page, $ref ), 'replace' => false ) );
			$this->assertSame( array( 'fullwidth' ), wp_get_object_terms( $out['component']['id'], 'module_width', array( 'fields' => 'slugs' ) ) );
		}
	}

	public function test_create_is_refused() {
		$old    = ComponentsTest::component( ComponentsTest::text( 'x' ), 'module', 'Taken' );
		$inside = '<!-- wp:divi/group --><!-- wp:divi/row --><!-- wp:divi/column /--><!-- /wp:divi/row --><!-- /wp:divi/group --><!-- wp:divi/accordion --><!-- wp:divi/accordion-item /--><!-- /wp:divi/accordion -->';
		$page   = ComponentsTest::page( ComponentsTest::ref( $old ) . $inside, array( 'post_status' => 'draft' ) );
		$live   = ComponentsTest::page( ComponentsTest::text( 'x' ) );
		$hash   = array( 'base_hash' => str_repeat( '0', 64 ) );
		$count  = self::layouts();
		foreach ( array(
			array( 'unsupported_content', 'A', self::from( $page, '1.1.1' ) ),       // Column.
			array( 'unsupported_content', 'A', self::from( $page, '1.1.1.2.1' ) ),   // Inner row.
			array( 'unsupported_content', 'A', self::from( $page, '1.1.1.3.1' ) ),   // Item of a module.
			array( 'unsupported_content', 'A', self::from( $page, '1.1.1.1' ) ),     // A component.
			array( 'unsupported_content', 'A', self::from( $page, '1' ) ),           // Contains one.
			array( 'unsupported_content', 'A', self::from( $old, '1' ) ),            // Main block of an original.
			array( 'invalid_ref', 'A', self::from( $page, '7' ) ),
			array( 'content_changed', 'A', $hash + self::from( $page, '1.1.1.2' ) ),
			array( 'duplicate_name', ' taken ', self::from( $page, '1.1.1.2' ) ),
			array( 'invalid_argument', ' ', self::from( $page, '1.1.1.2' ) ),
			array( 'confirmation_required', 'A', self::from( $live, '1.1.1.1' ) ),
		) as $case ) {
			$this->refuses( $case[0], 'divi_create_component', array( 'name' => $case[1], 'from' => $case[2] ) );
		}
		$this->assertSame( $count, self::layouts() );
		$this->ok( 'divi_create_component', array( 'name' => 'A', 'from' => self::from( $live, '1.1.1.1' ), 'confirm_published' => true ) );
	}

	public function test_create_needs_permission() {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$page   = ComponentsTest::page( ComponentsTest::text( 'x' ), array( 'post_status' => 'draft' ) );
		$args   = array( 'name' => 'A', 'from' => self::from( $page, '1' ) );
		foreach ( array( 'divi_library', 'edit_global_library' ) as $permission ) {
			$GLOBALS['et_pb_role_settings'] = array( 'editor' => array( $permission => 'off' ) );
			$this->refuses( 'forbidden', 'divi_create_component', $args, $editor );
		}
		unset( $GLOBALS['et_pb_role_settings'] );
		$this->refuses( 'forbidden', 'divi_create_component', $args, self::factory()->user->create( array( 'role' => 'author' ) ) );
	}

	public function test_create_from_a_block_with_a_script() {
		$author = self::factory()->user->create( array( 'role' => 'editor' ) );
		$deny   = static function ( $caps, $cap ) {
			return 'unfiltered_html' === $cap ? array( 'do_not_allow' ) : $caps;
		};
		$page   = ComponentsTest::page( ComponentsTest::text( '\u003cscript\u003ex()\u003c/script\u003e' ), array( 'post_status' => 'draft' ) );
		$clean  = ComponentsTest::page( ComponentsTest::text( '\u003cb\u003ex\u003c/b\u003e' ), array( 'post_status' => 'draft' ) );
		$node   = WPDM\Divi\BlockIndex::parse( self::raw( $clean ) )->node( '1' );
		$bytes  = substr( self::raw( $clean ), $node['start'], $node['end'] - $node['start'] );
		$count  = self::layouts();
		add_filter( 'map_meta_cap', $deny, 10, 2 );
		$this->refuses( 'forbidden', 'divi_create_component', array( 'name' => 'A', 'from' => self::from( $page, '1' ) ), $author );
		$this->assertSame( $count, self::layouts() );
		$result = $this->call( $author, 'divi_create_component', array( 'name' => 'B', 'from' => self::from( $clean, '1' ) ) );
		remove_filter( 'map_meta_cap', $deny );
		$this->assertArrayNotHasKey( 'isError', $result, $result['content'][0]['text'] );
		$this->assertStringContainsString( $bytes, self::raw( $result['structuredContent']['component']['id'] ) );
	}

	public function test_create_removes_the_component_when_the_page_is_not_written() {
		$page   = ComponentsTest::page( ComponentsTest::text( 'x' ), array( 'post_status' => 'draft' ) );
		$before = self::raw( $page );
		$count  = self::layouts();
		$fail   = static function ( $empty, $post ) use ( $page ) {
			return (int) ( $post['ID'] ?? 0 ) === $page ? true : $empty;
		};
		add_filter( 'wp_insert_post_empty_content', $fail, 10, 2 );
		$message = $this->refuses( 'update_failed', 'divi_create_component', array( 'name' => 'A', 'from' => self::from( $page, '1' ) ) );
		remove_filter( 'wp_insert_post_empty_content', $fail );
		$this->assertStringContainsString( 'component was not created', $message );
		$this->assertSame( array( $before, $count ), array( self::raw( $page ), self::layouts() ) );
	}

	public function test_create_when_the_page_changes_meanwhile() {
		$page  = ComponentsTest::page( ComponentsTest::text( 'x' ), array( 'post_status' => 'draft' ) );
		$count = self::layouts();
		$other = str_replace( '"x"', '"other"', self::raw( $page ) );
		add_action(
			'save_post_et_pb_layout',
			static function () use ( $page, $other ) {
				global $wpdb;
				$wpdb->update( $wpdb->posts, array( 'post_content' => $other ), array( 'ID' => $page ) );
			}
		);
		$this->refuses( 'content_changed', 'divi_create_component', array( 'name' => 'A', 'from' => self::from( $page, '1' ) ) );
		$this->assertSame( array( $other, $count ), array( self::raw( $page ), self::layouts() ) );
	}

	public function test_create_keeps_the_component_when_the_page_already_shows_it() {
		$page = ComponentsTest::page( ComponentsTest::text( 'x' ), array( 'post_status' => 'draft' ) );
		$fail = static function () {
			throw new RuntimeException( 'plugin failed after saving' );
		};
		add_action( 'save_post_page', $fail );
		$result = $this->call( $this->admin, 'divi_create_component', array( 'name' => 'A', 'from' => self::from( $page, '1' ) ) );
		remove_action( 'save_post_page', $fail );
		$this->assertTrue( $result['isError'] );
		$shown = WPDM\Divi\Components::references( self::raw( $page ) );
		$this->assertCount( 1, $shown );
		$this->assertSame( 'publish', get_post_status( $shown[0]['id'] ) );
	}
}
