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
	/** @var string[] CSS files to remove. */
	private $css = array();
	/** @var string[] 'all' each time the CSS of the whole site is cleared. */
	private $cleared = array();

	public function set_up() {
		parent::set_up();
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $this->admin );
		}
		wp_set_current_user( $this->admin );
		$this->css     = array();
		$this->cleared = array();
		add_action(
			'et_core_static_resources_removed',
			function ( $post_id ) {
				if ( ! $post_id ) {
					$this->cleared[] = 'all';
				}
			}
		);
	}

	public function tear_down() {
		foreach ( $this->css as $file ) {
			if ( file_exists( $file ) ) {
				unlink( $file );
			}
			if ( is_dir( dirname( $file ) ) && 2 === count( scandir( dirname( $file ) ) ) ) {
				rmdir( dirname( $file ) );
			}
		}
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
		wpdm_test_polylang_languages(); // The suite deletes them after each class.
		$text = ComponentsTest::component( ComponentsTest::text( 'Hola' ) );
		$page = ComponentsTest::page( '', array( 'post_status' => 'draft' ) );
		pll_set_post_language( $text, 'fr' );
		pll_set_post_language( $page, 'en' );
		$this->assertSame( 'fr', $this->ok( 'divi_list_components', array( 'id' => $text ) )['components'][0]['language'] );
		$out = $this->ok( 'divi_apply_layout', array( 'post_id' => $page, 'layout' => self::tree( array( 'component' => array( 'id' => $text ) ) ) ) );
		$this->assertCount( 1, preg_grep( '/is in fr and the page is in en/', $out['warnings'] ) );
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

	/** A plugin can fail while WordPress saves the original, when nobody knows its id yet. */
	public function test_create_leaves_nothing_when_a_plugin_fails_while_saving() {
		$page   = ComponentsTest::page( ComponentsTest::text( 'x' ), array( 'post_status' => 'draft' ) );
		$before = self::raw( $page );
		$count  = self::layouts();
		$fail   = static function () {
			throw new RuntimeException( 'plugin failed' );
		};
		foreach ( array( 'save_post_et_pb_layout', 'set_object_terms' ) as $hook ) {
			add_action( $hook, $fail );
			$message = $this->refuses( 'create_failed', 'divi_create_component', array( 'name' => 'A', 'from' => self::from( $page, '1' ) ) );
			remove_action( $hook, $fail );
			$this->assertStringContainsString( 'plugin failed', $message );
			$this->assertSame( array( $before, $count ), array( self::raw( $page ), self::layouts() ), $hook );
		}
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

	// ----- changing an original --------------------------------------------

	const SIZE = 'content.decoration.bodyFont.body.font.desktop.value.size';

	/** A change of the font size through each tool. */
	private static function size_change( string $tool, int $id, string $size ): array {
		$new = preg_replace( '/"size":"\w+"/', '"size":"' . $size . '"', self::raw( $id ) );
		switch ( $tool ) {
			case 'divi_edit_layout':
				return self::edit_args( $id, array( array( 'op' => 'update', 'ref' => '1', 'set' => array( self::SIZE => $size ) ) ) );
			case 'update_post':
				return array( 'id' => $id, 'content' => $new, 'force' => true );
			case 'edit_post_content':
				preg_match( '/"size":"\w+"/', self::raw( $id ), $m );
				return array( 'id' => $id, 'edits' => array( array( 'old_string' => $m[0], 'new_string' => '"size":"' . $size . '"' ) ) );
			default:
				$backup = WPDM\Divi\Backups::save( 'post_content', $id, $new, array( 'post_type' => 'et_pb_layout' ), '' );
				return array( 'backup_id' => $backup );
		}
	}

	/** @return array[] */
	public function writers(): array {
		return array_map(
			static function ( $tool ) {
				return array( $tool );
			},
			array( 'divi_edit_layout', 'update_post', 'edit_post_content', 'divi_restore_backup' )
		);
	}

	/** A CSS file as Divi leaves it for a page, older than any clearing in this test. */
	private function css_file( int $page ): string {
		$dir = ET_Core_PageResource::get_cache_directory() . '/' . $page;
		wp_mkdir_p( $dir );
		$file = $dir . '/et-core-unified-' . $page . '.min.css';
		file_put_contents( $file, 'a{}' );
		touch( $file, time() - 60 );
		$this->css[] = $file;
		return $file;
	}

	/** 5.9 deletes the files; 5.21 notes when it cleared all of them. */
	private static function is_stale( string $file ): bool {
		clearstatcache();
		$note = ET_Core_PageResource::get_cache_directory() . '/.cache-cleared-at';
		return ! file_exists( $file ) || ( file_exists( $note ) && (int) file_get_contents( $note ) >= filemtime( $file ) );
	}

	/** @dataProvider writers */
	public function test_every_writer_warns_and_clears_the_css( string $tool ) {
		$text    = ComponentsTest::component( ComponentsTest::text( 'Base' ), 'module', 'Notice' );
		$section = ComponentsTest::component( '<!-- wp:divi/section -->' . ComponentsTest::ref( $text ) . '<!-- /wp:divi/section -->', 'section', 'Footer CTA' );
		$direct  = ComponentsTest::page( ComponentsTest::ref( $text ), array( 'post_title' => 'Home' ) );
		$through = ComponentsTest::page( '', array( 'post_title' => 'About', 'post_content' => wp_slash( ComponentsTest::ref( $section, 'divi/section' ) ) ) );
		ComponentsTest::page( ComponentsTest::ref( $text ), array( 'post_title' => 'Hidden draft', 'post_status' => 'draft' ) );
		$files   = array( $this->css_file( $direct ), $this->css_file( $through ) );
		$before  = self::raw( $text );

		$message = $this->refuses( 'confirmation_required', $tool, self::size_change( $tool, $text, '51px' ) );
		foreach ( array( 'component', "\"Home\" ($direct)", "\"About\" ($through)", '2 published' ) as $part ) {
			$this->assertStringContainsString( $part, $message );
		}
		$this->assertStringNotContainsString( 'Hidden draft', $message );
		$this->assertSame( $before, self::raw( $text ) );

		$this->cleared = array(); // Divi also clears when a post is created.
		$this->ok( $tool, self::size_change( $tool, $text, '51px' ) + array( 'confirm_published' => true ) );
		$this->assertStringContainsString( '"size":"51px"', self::raw( $text ) );
		$this->assertSame( array( true, true ), array_map( array( self::class, 'is_stale' ), $files ) );
		$this->assertSame( array( 'all' ), $this->cleared );
	}

	/** @dataProvider writers */
	public function test_a_normal_page_has_no_component_notice( string $tool ) {
		$page = ComponentsTest::page( ComponentsTest::text( 'x' ) );
		$file = $this->css_file( self::factory()->post->create() );
		touch( $file, time() + 60 );
		$args = 'divi_edit_layout' === $tool
			? self::edit_args( $page, array( array( 'op' => 'update', 'ref' => self::REF_AT, 'set' => array( self::SIZE => '51px' ) ) ) )
			: self::size_change( $tool, $page, '51px' );
		$this->assertStringNotContainsString( 'component', $this->refuses( 'confirmation_required', $tool, $args ) );
		$this->cleared = array();
		$this->ok( $tool, $args + array( 'confirm_published' => true ) );
		$this->assertFileExists( $file );
		$this->assertSame( array(), $this->cleared );
	}

	/** @dataProvider writers */
	public function test_every_writer_needs_the_permission_for_originals( string $tool ) {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$text   = ComponentsTest::component( ComponentsTest::text( 'Base' ) );
		$args   = self::size_change( $tool, $text, '51px' ) + array( 'confirm_published' => true );
		$before = self::raw( $text );
		$GLOBALS['et_pb_role_settings'] = array( 'editor' => array( 'edit_global_library' => 'off' ) );
		$this->refuses( 'forbidden', $tool, $args, $editor );
		$this->assertSame( $before, self::raw( $text ) );
	}

	/** Divi hides its library from a role without the permission: new uses and detaching need it. */
	public function test_using_a_component_needs_the_library_permission() {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$text   = ComponentsTest::component( ComponentsTest::own_text( 'Base' ) );
		$page   = ComponentsTest::page( ComponentsTest::ref( $text ) . ComponentsTest::text( 'x' ), array( 'post_status' => 'draft' ) );
		$node   = array( 'component' => array( 'id' => $text ) );
		$before = self::raw( $page );
		$pages  = wp_count_posts( 'page' );
		$ops    = array(
			array( 'op' => 'detach', 'ref' => self::REF_AT ),
			array( 'op' => 'insert', 'ref' => self::REF_AT, 'position' => 'after', 'layout' => array( 'blocks' => array( $node ) ) ),
			array( 'op' => 'insert', 'ref' => self::REF_AT, 'position' => 'after', 'markup' => ComponentsTest::ref( $text ) ),
		);
		$GLOBALS['et_pb_role_settings'] = array( 'editor' => array( 'divi_library' => 'off' ) );
		foreach ( $ops as $op ) {
			$this->refuses( 'forbidden', 'divi_edit_layout', self::edit_args( $page, array( $op ) ), $editor );
		}
		$blank = ComponentsTest::page( '', array( 'post_status' => 'draft' ) );
		$this->refuses( 'forbidden', 'divi_apply_layout', array( 'post_id' => $blank, 'layout' => self::tree( $node ) ), $editor );
		$this->refuses( 'forbidden', 'divi_create_page', array( 'title' => 'T', 'layout' => self::tree( $node ) ), $editor );
		$this->assertSame( $before, self::raw( $page ) );
		$this->assertEquals( (int) $pages->draft + 1, (int) wp_count_posts( 'page' )->draft );

		// What the page already shows does not get in the way of other changes.
		$update = array( 'op' => 'update', 'ref' => '1.1.1.2', 'set' => array( self::TEXT => 'New' ) );
		foreach ( array(
			array( 'divi_edit_layout', self::edit_args( $page, array( $update ) ) ),
			array( 'divi_apply_layout', array( 'post_id' => $page, 'layout' => self::tree( $node ) ) ),
		) as list( $tool, $args ) ) {
			$result = $this->call( $editor, $tool, $args );
			$this->assertArrayNotHasKey( 'isError', $result, $result['content'][0]['text'] );
		}
		$GLOBALS['et_pb_role_settings'] = array();
		$result = $this->call( $editor, 'divi_edit_layout', self::edit_args( $page, array( $ops[0] ) ) );
		$this->assertArrayNotHasKey( 'isError', $result, $result['content'][0]['text'] );
	}

	public function test_theme_builder_layouts_need_the_library_permission_too() {
		$section  = ComponentsTest::component( '<!-- wp:divi/section -->' . ComponentsTest::text( 'x' ) . '<!-- /wp:divi/section -->', 'section' );
		$template = $this->ok( 'divi_create_theme_builder_template', array( 'title' => 'Sandbox' ) );
		$args     = array( 'template_id' => $template['template_id'], 'layout_type' => 'header', 'markup' => ComponentsTest::ref( $section, 'divi/section' ) );

		$GLOBALS['et_pb_role_settings'] = array( 'administrator' => array( 'divi_library' => 'off' ) );
		$message = $this->refuses( 'forbidden', 'divi_set_theme_builder_layout', $args );
		$this->assertStringContainsString( 'Divi Library', $message );
		$GLOBALS['et_pb_role_settings'] = array();
		$this->ok( 'divi_set_theme_builder_layout', $args );
	}

	public function test_an_original_keeps_one_main_block_of_its_type() {
		$text   = ComponentsTest::component( ComponentsTest::own_text( 'Base' ) );
		$one    = ComponentsTest::own_text( 'x' );
		$before = self::raw( $text );
		foreach ( array(
			$one . $one                                               => 'invalid_position',
			'<!-- wp:divi/section --><!-- /wp:divi/section -->'        => 'invalid_position',
			'<p>x</p>'                                                 => 'invalid_position',
			ComponentsTest::text( 'no map' )                           => 'invalid_argument',
		) as $content => $code ) {
			$this->refuses( $code, 'update_post', array( 'id' => $text, 'content' => $content, 'force' => true, 'confirm_published' => true ) );
		}
		$backup = WPDM\Divi\Backups::save( 'post_content', $text, $one . $one, array(), '' );
		$this->refuses( 'invalid_position', 'divi_restore_backup', array( 'backup_id' => $backup, 'confirm_published' => true ) );
		$this->refuses( 'invalid_position', 'divi_edit_layout', self::edit_args( $text, array( array( 'op' => 'remove', 'ref' => '1' ) ), array( 'confirm_published' => true ) ) );
		$this->refuses( 'invalid_argument', 'edit_post_content', array( 'id' => $text, 'edits' => array( array( 'old_string' => 'content.innerContent', 'new_string' => 'content.other' ) ), 'confirm_published' => true ) );
		$this->refuses( 'unsupported_content', 'divi_apply_layout', array( 'post_id' => $text, 'layout' => self::tree( array( 'text' => array( 'html' => 'x' ) ) ), 'confirm_published' => true ) );
		$this->assertSame( $before, self::raw( $text ) );
	}

	public function test_a_component_cannot_contain_itself() {
		$group = ComponentsTest::component( '<!-- wp:divi/group --><!-- /wp:divi/group -->', 'module', 'Inner' );
		$outer = ComponentsTest::component( '<!-- wp:divi/group -->' . ComponentsTest::ref( $group, 'divi/group' ) . '<!-- /wp:divi/group -->', 'module', 'Outer' );
		foreach ( array( $group, $outer ) as $id ) {
			$insert = array( 'op' => 'insert', 'ref' => '1', 'position' => 'last_child', 'layout' => array( 'blocks' => array( array( 'component' => array( 'id' => $id ) ) ) ) );
			$this->refuses( 'component_loop', 'divi_edit_layout', self::edit_args( $group, array( $insert ), array( 'confirm_published' => true ) ) );
		}
	}

	public function test_an_edit_names_the_pages_that_keep_their_own_value() {
		$text = ComponentsTest::component( ComponentsTest::own_text( 'Base' ) );
		$map  = array( array( 'attrName' => 'content.innerContent' ) );
		$own  = ComponentsTest::page( ComponentRef::markup( $text, 'divi/text', ET_BUILDER_VERSION, array( self::TEXT => 'mine' ), $map, new stdClass() ), array( 'post_title' => 'Own' ) );
		ComponentsTest::page( ComponentsTest::ref( $text ) );
		$edit = static function ( array $set ) use ( $text ) {
			return self::edit_args( $text, array( array( 'op' => 'update', 'ref' => '1', 'set' => $set ) ), array( 'confirm_published' => true ) );
		};
		$out = $this->ok( 'divi_edit_layout', $edit( array( self::TEXT => 'New' ) ) );
		$this->assertSame( array( 'total' => 1, 'posts' => array( array( 'id' => $own, 'title' => 'Own' ) ) ), $out['keep_own_value'] );
		$this->assertArrayNotHasKey( 'keep_own_value', $this->ok( 'divi_edit_layout', $edit( array( self::SIZE => '51px' ) ) ) );
	}

	public function test_an_original_in_use_stays_published() {
		$text = ComponentsTest::component( ComponentsTest::text( 'Base' ) );
		$free = ComponentsTest::component( ComponentsTest::text( 'Base' ), 'module', 'Free' );
		ComponentsTest::page( ComponentsTest::ref( $text ), array( 'post_status' => 'draft', 'post_title' => 'Draft with it' ) );
		$this->assertStringContainsString( 'Draft with it', $this->refuses( 'component_in_use', 'trash_post', array( 'id' => $text ) ) );
		foreach ( array( 'draft', 'private', 'pending' ) as $status ) {
			$this->refuses( 'component_in_use', 'update_post', array( 'id' => $text, 'status' => $status ) );
		}
		$this->refuses( 'component_in_use', 'update_post', array( 'id' => $text, 'terms' => array( 'scope' => array( 'not_global' ) ) ) );
		$this->ok( 'update_post', array( 'id' => $text, 'title' => 'Renamed' ) );
		$this->assertSame( 'publish', get_post_status( $text ) );
		$this->ok( 'update_post', array( 'id' => $free, 'status' => 'draft' ) );
		$this->ok( 'trash_post', array( 'id' => $free ) );
	}

	public function test_a_component_used_only_in_the_trash_says_what_to_do() {
		$text = ComponentsTest::component( ComponentsTest::text( 'Base' ) );
		$gone = ComponentsTest::page( ComponentsTest::ref( $text ), array( 'post_status' => 'draft', 'post_title' => 'Thrown away' ) );
		wp_trash_post( $gone );
		$message = $this->refuses( 'component_in_use', 'trash_post', array( 'id' => $text ) );
		$this->assertStringContainsString( 'In the trash: "Thrown away" (' . $gone . ')', $message );
		$this->assertStringContainsString( 'restore_post', $message );
		$this->assertStringNotContainsString( 'Used by', $message );

		ComponentsTest::page( ComponentsTest::ref( $text ), array( 'post_status' => 'draft', 'post_title' => 'Still here' ) );
		$message = $this->refuses( 'component_in_use', 'trash_post', array( 'id' => $text ) );
		$this->assertStringContainsString( 'Used by: "Still here"', $message );
		$this->assertStringContainsString( 'In the trash: "Thrown away"', $message );
	}

	/** The main block of an original has no parent, whatever its type. */
	public function test_the_main_block_of_an_original_is_not_an_error() {
		$row = '<!-- wp:divi/row --><!-- wp:divi/column -->' . ComponentsTest::text( 'x' ) . '<!-- /wp:divi/column --><!-- /wp:divi/row -->';
		foreach ( array( '1.1.1' => ComponentsTest::component( $row, 'row' ), '1' => ComponentsTest::component( ComponentsTest::text( 'x' ) ) ) as $ref => $id ) {
			$args = self::edit_args( $id, array( array( 'op' => 'update', 'ref' => (string) $ref, 'set' => array( self::TEXT => 'New' ) ) ), array( 'confirm_published' => true ) );
			$this->assertSame( 0, $this->ok( 'divi_edit_layout', $args )['existing_errors'] );
		}
		// A module loose in a page is still one.
		$page = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_content' => wp_slash( '<!-- wp:divi/placeholder -->' . ComponentsTest::text( 'x' ) . '<!-- /wp:divi/placeholder -->' ) ) );
		$this->assertSame( 1, $this->ok( 'divi_edit_layout', self::edit_args( $page, array( array( 'op' => 'update', 'ref' => '1', 'set' => array( self::TEXT => 'New' ) ) ) ) )['existing_errors'] );
	}

	// ----- as Divi does it ------------------------------------------------

	public static function operations_on_a_component(): array {
		return array(
			'detach' => array( static function () {
				return array( 'op' => 'detach', 'ref' => self::REF_AT );
			} ),
			'update' => array( static function () {
				return array( 'op' => 'update', 'ref' => self::REF_AT, 'set' => array( self::TEXT => 'Mine' ) );
			} ),
			'insert' => array( static function ( $id ) {
				return array( 'op' => 'insert', 'ref' => self::REF_AT, 'position' => 'after', 'layout' => array( 'blocks' => array( array( 'component' => array( 'id' => $id ) ) ) ) );
			} ),
		);
	}

	/** @dataProvider operations_on_a_component */
	public function test_an_original_trashed_or_changed_during_the_edit( callable $operation ) {
		foreach ( array( array( 'post_status' => 'trash' ), array( 'post_content' => ComponentsTest::own_text( 'Changed' ) ) ) as $change ) {
			$text = ComponentsTest::component( ComponentsTest::own_text( 'Base' ) );
			$page = ComponentsTest::page( ComponentsTest::ref( $text ), array( 'post_status' => 'draft' ) );
			$old  = self::raw( $page );
			$hook = static function () use ( $text, $change ) {
				global $wpdb;
				$wpdb->update( $wpdb->posts, $change, array( 'ID' => $text ) );
			};
			add_action( 'save_post_wpdm_backup', $hook );
			$this->refuses( 'content_changed', 'divi_edit_layout', self::edit_args( $page, array( $operation( $text ) ) ) );
			remove_action( 'save_post_wpdm_backup', $hook );
			$this->assertSame( $old, self::raw( $page ) );
		}
	}

	/** Our copy has the same attributes as Divi's own detach (5.21). */
	public function test_detach_equals_the_one_of_divi() {
		$divi = 'ET\Builder\Packages\GlobalLayout\GlobalLayout';
		if ( ! method_exists( $divi, 'detach_component_references' ) ) {
			$this->markTestSkipped( 'This Divi has no detach of its own on the server.' );
		}
		$text   = ComponentsTest::component( ComponentsTest::own_text( 'Base' ) );
		$image  = ComponentsTest::component( '<!-- wp:divi/image {"localAttrsMap":[{"attrName":"image.innerContent"}],"builderVersion":"' . ET_BUILDER_VERSION . '","image":{"innerContent":{"desktop":{"value":{"src":"http://x.test/a.jpg","id":"5","width":"10","height":"11"}}}}} /-->' );
		$legacy = ComponentsTest::component( 'x' );
		$d4     = '[et_pb_section fb_built="1" _builder_version="4.27.0"][et_pb_row _builder_version="4.27.0"][et_pb_column type="4_4" _builder_version="4.27.0"][et_pb_text _builder_version="4.27.0"]<p>Base</p>[/et_pb_text][/et_pb_column][/et_pb_row][/et_pb_section]';
		$new    = ET\Builder\Packages\Conversion\Conversion::maybeConvertContent( $d4, true, $legacy );
		$this->assertStringContainsString( 'globalParent', $new );
		wp_update_post( wp_slash( array( 'ID' => $legacy, 'post_content' => $new ) ) );

		$mine  = array( 'content' => array( 'innerContent' => array( 'desktop' => array( 'value' => 'MINE' ) ) ) );
		$file  = array( 'src' => 'http://x.test/b.jpg', 'id' => '9', 'alt' => 'B', 'width' => '99' );
		$paths = array();
		foreach ( array_keys( $file ) as $key ) {
			$paths[] = 'image.innerContent.desktop.value.' . $key;
		}
		foreach ( array(
			'legacy' => array( $legacy, 'divi/section', array() ),
			'preset' => array( $text, 'divi/text', array( 'localAttrs' => array( 'localModulePreset' => array( 'abc' ), 'localGroupPreset' => array( 'g' => array( 'groupName' => 'n', 'presetId' => array( 'p' ) ) ) ) + $mine, 'localAttrOverridePaths' => array( self::TEXT ) ) ),
			'whole'  => array( $text, 'divi/text', array( 'localAttrs' => $mine, 'localAttrOverridePaths' => array( 'content.innerContent' ) ) ),
			'image'  => array( $image, 'divi/image', array( 'localAttrs' => array( 'image' => array( 'innerContent' => array( 'desktop' => array( 'value' => $file ) ) ) ), 'localAttrOverridePaths' => $paths ) ),
		) as $name => list( $id, $block, $attrs ) ) {
			$ref  = '<!-- wp:divi/global-layout ' . wp_json_encode( array( 'globalModule' => (string) $id, 'blockName' => $block, 'builderVersion' => ET_BUILDER_VERSION ) + $attrs ) . ' /-->';
			$page = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_content' => wp_slash( '<!-- wp:divi/placeholder -->' . ( 'legacy' === $name ? $ref : ComponentsTest::ref( $id ) ) . '<!-- /wp:divi/placeholder -->' ) ) );
			if ( 'legacy' !== $name ) {
				$page = ComponentsTest::page( $ref, array( 'post_status' => 'draft' ) );
			}
			$theirs = self::blocks( $divi::detach_component_references( self::raw( $page ), $id, $page ) );
			$this->ok( 'divi_edit_layout', self::edit_args( $page, array( array( 'op' => 'detach', 'ref' => 'legacy' === $name ? '1' : self::REF_AT ) ) ) );
			if ( 'legacy' === $name ) { // Divi's one also converts it to the current format.
				$this->assertSame( array_column( $theirs, 0 ), array_column( self::blocks( self::raw( $page ) ), 0 ) );
				$this->assertStringNotContainsString( 'global', self::raw( $page ) );
				continue;
			}
			foreach ( $theirs as $block ) {
				unset( $block[1]->localModulePreset, $block[1]->localGroupPreset ); // Divi leaves them; they mean nothing outside a component.
			}
			$this->assertEquals( $theirs, self::blocks( self::raw( $page ) ), $name );
		}
	}

	/** Names and attributes of all blocks. */
	private static function blocks( string $content ): array {
		$out = array();
		foreach ( \WPDM\Divi\BlockIndex::parse( $content )->nodes() as $node ) {
			$out[] = array( $node['name'], $node['attrs'] );
		}
		return $out;
	}

	public function test_a_new_original_has_no_ties_to_another_component() {
		$block = '<!-- wp:divi/group {"globalParent":77,"a":1} --><!-- wp:divi/text {"syncNodeId":"u","globalParent":77,"b":  2} /--><!-- /wp:divi/group -->';
		$page  = ComponentsTest::page( $block, array( 'post_status' => 'draft' ) );
		$out   = $this->ok( 'divi_create_component', array( 'name' => 'Clean', 'from' => self::from( $page, self::REF_AT ) ) );
		$this->assertSame( array(), $out['warnings'] );
		$this->assertStringContainsString( '<!-- wp:divi/group {"a":1} --><!-- wp:divi/text {"b":2} /--><!-- /wp:divi/group -->', self::raw( $out['component']['id'] ) );
	}

	// ----- guide -----------------------------------------------------------

	/** Every example of the guide is a call that works, one after the other, on this page. */
	public function test_components_guide_examples_work() {
		$text = (string) file_get_contents( WPDM_DIR . 'knowledge/components.md' );
		preg_match_all( '/^`(divi_\w+)`:\n\n```json\n(.*?)\n```$/ms', $text, $m, PREG_SET_ORDER );
		$this->assertSame( substr_count( $text, '```json' ), count( $m ), 'each example names its tool' );
		$page = ComponentsTest::page( ComponentsTest::text( 'a' ) . ComponentsTest::text( 'b' ), array( 'post_status' => 'draft' ) );
		$id   = 0;
		$seen = array();
		foreach ( $m as $example ) {
			$json = strtr(
				preg_replace( '/: 34\b/', ': ' . $id, preg_replace( '/"post_id": 12\b/', '"post_id": ' . $page, $example[2] ) ),
				array(
					'<content_hash>'   => hash( 'sha256', self::raw( $page ) ),
					'<component_hash>' => $id ? hash( 'sha256', self::raw( $id ) ) : '',
				)
			);
			$args = json_decode( $json, true );
			$this->assertIsArray( $args, $json );
			$out = $this->ok( $example[1], $args );
			$this->assertSame( array(), $out['warnings'] ?? array(), $json );
			foreach ( $args['operations'] ?? array() as $op ) {
				$seen[] = $op['op'];
			}
			$seen[] = $example[1];
			if ( isset( $out['component']['id'] ) ) {
				$id = $out['component']['id'];
				// What the user does in Divi: allow the text to differ.
				wp_update_post( array( 'ID' => $id, 'post_content' => wp_slash( str_replace( 'wp:divi/text {', 'wp:divi/text {"localAttrsMap":[{"attrName":"content.innerContent"}],', self::raw( $id ) ) ) ) );
			}
		}
		$this->assertSame( array(), array_diff( array( 'divi_list_components', 'divi_create_component', 'insert', 'update', 'detach' ), $seen ) );
		foreach ( array( 'unknown_component', 'component_instance', 'component_in_use', 'component_loop', 'duplicate_name', 'unsupported_content', 'content_changed', 'confirmation_required', 'forbidden', 'invalid_position' ) as $code ) {
			$this->assertStringContainsString( '`' . $code . '`', $text );
		}
	}
}
