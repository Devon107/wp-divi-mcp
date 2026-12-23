<?php
/**
 * Tests for divi_edit_layout, through a real Server.
 *
 * @package WPDM
 */

use ET\Builder\Packages\GlobalData\GlobalData;
use WPDM\Divi\AttrPath;
use WPDM\Divi\Backups;
use WPDM\Divi\BlockIndex;
use WPDM\Divi\Globals;
use WPDM\Mcp\Context;
use WPDM\Mcp\Registry;
use WPDM\Mcp\Server;
use WPDM\Tools\Divi\Registrar;

/**
 * @group divi
 */
class EditLayoutTest extends WP_UnitTestCase {

	const TEXT_PATH = 'content.innerContent.desktop.value';

	/** 1x1 transparent PNG. */
	const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

	/** Text with every character that slashing, JSON or kses could damage. */
	const TRICKY = '<p>Ñandú 🙂 "comillas" \\ una \\\\ dos &amp; <a href="/x?a=1&amp;b=2">más</a></p>';

	/** @var int */
	private $admin;
	/** @var int */
	private $editor;
	/** @var int */
	private $author;
	/** @var array */
	private $before;

	public function set_up() {
		parent::set_up();
		$this->admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->editor = self::factory()->user->create( array( 'role' => 'editor', 'display_name' => 'Ana Editora' ) );
		$this->author = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_set_current_user( $this->admin );
		$this->before = Globals::read();
	}

	public function tear_down() {
		wp_set_current_user( $this->admin );
		Globals::restore( $this->before );
		parent::tear_down();
		global $et_theme_options;
		$et_theme_options = null;
		wp_cache_flush();
		$prop = new ReflectionProperty( GlobalData::class, '_cached_data' );
		$prop->setAccessible( true );
		$prop->setValue( null, array_fill_keys( array_keys( $prop->getValue() ), null ) );
		wp_set_current_user( 0 );
	}

	// ----- helpers ---------------------------------------------------------

	private function call( int $user_id, string $tool, array $args ): array {
		wp_set_current_user( $user_id );
		$response = ( new Server( Registrar::add( new Registry() ), '' ) )->handle(
			array(
				'jsonrpc' => '2.0',
				'id'      => 1,
				'method'  => 'tools/call',
				'params'  => array(
					'name'      => $tool,
					'arguments' => $args,
				),
			),
			new Context( $user_id, array( 'id' => 'c1', 'label' => 'Test', 'mode' => 'full' ) )
		);
		return json_decode( wp_json_encode( $response['result'] ), true );
	}

	private function ok( int $user_id, string $tool, array $args ): array {
		$result = $this->call( $user_id, $tool, $args );
		$this->assertArrayNotHasKey( 'isError', $result, $result['content'][0]['text'] ?? '' );
		return $result['structuredContent'];
	}

	private function edit( int $user_id, int $id, array $operations, array $more = array() ): array {
		return $this->ok( $user_id, 'divi_edit_layout', self::args( $id, $operations, $more ) );
	}

	private function refuses( string $code, int $user_id, int $id, array $operations, array $more = array() ): array {
		$result = $this->call( $user_id, 'divi_edit_layout', self::args( $id, $operations, $more ) );
		$this->assertTrue( $result['isError'] ?? false, 'accepted' );
		$this->assertSame( $code, $result['structuredContent']['error'], $result['content'][0]['text'] );
		return $result['structuredContent'];
	}

	private static function args( int $id, array $operations, array $more ): array {
		return array_merge(
			array(
				'post_id'    => $id,
				'base_hash'  => hash( 'sha256', self::raw( $id ) ),
				'operations' => $operations,
			),
			$more
		);
	}

	private static function raw( int $id ): string {
		clean_post_cache( $id );
		return (string) get_post_field( 'post_content', $id, 'raw' );
	}

	private static function text( string $html ): string {
		return '<!-- wp:divi/text ' . \WPDM\Divi\D5::encode_attrs( array( 'content' => array( 'innerContent' => array( 'desktop' => array( 'value' => $html ) ) ) ) ) . ' /-->';
	}

	private static function section( string $modules, string $attrs = '' ): string {
		return '<!-- wp:divi/section' . $attrs . ' --><!-- wp:divi/row --><!-- wp:divi/column -->' . $modules . '<!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section -->';
	}

	private static function wrap( string $sections ): string {
		return '<!-- wp:divi/placeholder -->' . $sections . '<!-- /wp:divi/placeholder -->';
	}

	private static function big_page(): string {
		$out = '';
		for ( $i = 1; $i <= 12; $i++ ) {
			$out .= self::section( self::text( self::TRICKY ) . self::text( '<p>' . $i . str_repeat( ' lorem ipsum', 1400 ) . '</p>' ) ) . "\n";
		}
		return self::wrap( $out );
	}

	private function page( string $content, string $status = 'draft', int $author = 0 ): int {
		return self::factory()->post->create(
			array(
				'post_type'    => $author ? 'post' : 'page',
				'post_status'  => $status,
				'post_content' => wp_slash( $content ),
				'post_author'  => $author ? $author : $this->admin,
			)
		);
	}

	private static function section_tree( string $html, array $top = array() ): array {
		return array_merge(
			$top,
			array(
				'blocks' => array( array( 'section' => array( 'children' => array( array( 'row' => array( 'children' => array( array( 'column' => array( 'children' => array( array( 'text' => array( 'html' => $html ) ) ) ) ) ) ) ) ) ) ) ),
			)
		);
	}

	private static function insert( array $layout, string $ref = '1' ): array {
		return array( 'op' => 'insert', 'position' => 'after', 'ref' => $ref, 'layout' => $layout );
	}

	private static function set_text( string $ref, string $html ): array {
		return array( 'op' => 'update', 'ref' => $ref, 'set' => array( self::TEXT_PATH => $html ) );
	}

	// ----- edits -----------------------------------------------------------

	public function test_insert_one_section_in_a_big_page() {
		$id  = $this->page( self::big_page() );
		$raw = self::raw( $id );
		$this->assertGreaterThan( 190000, strlen( $raw ) );
		$out = $this->edit( $this->admin, $id, array( self::insert( self::section_tree( 'New' ), '2' ) ) );
		$new = self::raw( $id );
		$cut = BlockIndex::parse( $raw )->node( '2' )['end'];
		$this->assertSame( substr( $raw, 0, $cut ), substr( $new, 0, $cut ) );
		$this->assertStringEndsWith( substr( $raw, $cut ), $new );
		$this->assertSame( hash( 'sha256', $new ), $out['content_hash'] );
		$this->assertSame( array( array( 'op' => 'insert', 'ref' => '3', 'name' => 'divi/section' ) ), $out['touched'] );
		$this->assertGreaterThan( 0, $out['backup_id'] );
		$this->assertStringContainsString( 'et_fb=1', $out['edit_divi'] );
		$this->assertSame( array(), $out['warnings'] );
		$this->assertLessThan( 3000, strlen( wp_json_encode( $out ) ) );

		// The returned hash is good for the next edit, and the backup restores the original bytes.
		$this->ok( $this->admin, 'divi_edit_layout', array( 'post_id' => $id, 'base_hash' => $out['content_hash'], 'operations' => array( array( 'op' => 'remove', 'ref' => '3' ) ) ) );
		$this->assertSame( $raw, self::raw( $id ) );
		$this->edit( $this->admin, $id, array( self::insert( self::section_tree( 'New' ), '2' ) ) );
		$this->ok( $this->admin, 'divi_restore_backup', array( 'backup_id' => $out['backup_id'] ) );
		$this->assertSame( $raw, self::raw( $id ) );
	}

	public function test_special_characters_are_stored_exactly() {
		$id = $this->page( self::wrap( self::section( self::text( self::TRICKY ) . self::text( 'old' ) . self::text( self::TRICKY ) ) ) );
		$this->edit( $this->admin, $id, array( self::set_text( '1.1.1.2', self::TRICKY . 'x' ) ) );
		$index = BlockIndex::parse( self::raw( $id ) );
		$texts = array();
		foreach ( array( '1.1.1.1', '1.1.1.2', '1.1.1.3' ) as $ref ) {
			$texts[] = AttrPath::get( $index->node( $ref )['attrs'], self::TEXT_PATH );
		}
		$this->assertSame( array( self::TRICKY, self::TRICKY . 'x', self::TRICKY ), $texts );
	}

	public function test_same_content_writes_nothing() {
		$id  = $this->page( self::wrap( self::section( self::text( 'a' ) ) ) );
		$out = $this->edit( $this->admin, $id, array( self::set_text( '1.1.1.1', 'a' ) ) );
		$this->assertNull( $out['backup_id'] );
		$this->assertSame( array(), Backups::list( $id, 'post_content' ) );
	}

	// ----- refusals --------------------------------------------------------

	public function test_stale_hash() {
		$id  = $this->page( self::wrap( self::section( self::text( 'a' ) ) ) );
		$raw = self::raw( $id );
		$e   = $this->refuses( 'content_changed', $this->admin, $id, array( self::set_text( '1.1.1.1', 'b' ) ), array( 'base_hash' => str_repeat( '0', 64 ) ) );
		$this->assertSame( hash( 'sha256', $raw ), $e['data']['content_hash'] );
		$this->assertSame( $raw, self::raw( $id ) );
		$this->assertSame( array(), Backups::list( $id, 'post_content' ) );
	}

	public function test_content_changed_while_images_are_imported() {
		$id     = $this->page( self::wrap( self::section( self::text( 'a' ) ) ) );
		$other  = self::wrap( self::section( self::text( 'someone else' ) ) );
		$filter = static function () use ( $id, $other ) {
			global $wpdb;
			$wpdb->update( $wpdb->posts, array( 'post_content' => $other ), array( 'ID' => $id ) );
			return new WP_Error( 'blocked', 'blocked' );
		};
		$image = array( 'blocks' => array( array( 'image' => array( 'src' => 'https://1.1.1.1/a.png' ) ) ) );
		add_filter( 'pre_http_request', $filter );
		$e = $this->refuses( 'content_changed', $this->admin, $id, array( self::insert( $image, '1.1.1.1' ) ) );
		remove_filter( 'pre_http_request', $filter );
		$this->assertGreaterThan( 0, $e['data']['backup_id'] );
		$this->assertSame( hash( 'sha256', $other ), $e['data']['content_hash'] );
		$this->assertSame( $other, self::raw( $id ) );
	}

	public function test_errors_the_page_already_had_do_not_block() {
		$bad = '<!-- wp:divi/nope /-->';
		$id  = $this->page( self::wrap( self::section( self::text( 'a' ) . $bad ) ) );
		$out = $this->edit( $this->admin, $id, array( self::insert( self::section_tree( 'New' ) ) ) );
		$this->assertSame( 1, $out['existing_errors'] );
		$raw = self::raw( $id );
		$e   = $this->refuses( 'validation_failed', $this->admin, $id, array( array( 'op' => 'insert', 'position' => 'after', 'ref' => '1.1.1.1', 'markup' => $bad ) ) );
		$this->assertCount( 1, $e['data']['errors'] );
		$this->assertSame( $raw, self::raw( $id ) );
	}

	public function test_dry_run_changes_nothing() {
		$id     = $this->page( self::wrap( self::section( self::text( 'a' ) ) ) );
		$raw    = self::raw( $id );
		$media  = array_sum( (array) wp_count_attachments() );
		$layout = self::section_tree( 'x', array( 'global_colors' => array( array( 'gcid-wpdm-dry', array( 'color' => '#123456', 'status' => 'active', 'label' => 'Dry' ) ) ) ) );
		$layout['blocks'][0]['section']['children'][0]['row']['children'][0]['column']['children'][] = array( 'image' => array( 'src' => 'https://1.1.1.1/a.png' ) );
		$out = $this->edit( $this->admin, $id, array( self::insert( $layout ) ), array( 'dry_run' => true ) );
		$this->assertTrue( $out['dry_run'] );
		$this->assertSame( '2', $out['touched'][0]['ref'] );
		$this->assertSame( array( 'gcid-wpdm-dry' ), $out['globals_preview']['colors']['added'] );
		$this->assertSame( 1, $out['images_to_upload'] );
		$this->assertSame( 0, $out['existing_errors'] );
		$this->assertSame( $raw, self::raw( $id ) );
		$this->assertSame( array(), Backups::list( $id, 'post_content' ) );
		$this->assertSame( $media, array_sum( (array) wp_count_attachments() ) );
		$this->assertArrayNotHasKey( 'gcid-wpdm-dry', Globals::read()['colors'] );
	}

	public function test_published_needs_confirmation() {
		$id = $this->page( self::wrap( self::section( self::text( 'a' ) ) ), 'publish' );
		$op = self::set_text( '1.1.1.1', 'b' );
		$this->refuses( 'confirmation_required', $this->admin, $id, array( $op ) );
		$this->edit( $this->admin, $id, array( $op ), array( 'confirm_published' => true ) );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	public function test_users_without_unfiltered_html() {
		$id = $this->page( self::wrap( self::section( self::text( self::TRICKY ) . self::text( 'a' ) ) ), 'draft', $this->author );
		$this->edit( $this->author, $id, array( self::set_text( '1.1.1.2', '<p><strong>b</strong></p>' ) ) );
		$index = BlockIndex::parse( self::raw( $id ) );
		$this->assertSame( '<p><strong>b</strong></p>', AttrPath::get( $index->node( '1.1.1.2' )['attrs'], self::TEXT_PATH ) );
		$this->assertSame( self::TRICKY, AttrPath::get( $index->node( '1.1.1.1' )['attrs'], self::TEXT_PATH ) );

		$count = count( Backups::list( $id, 'post_content' ) );
		$this->refuses( 'forbidden', $this->author, $id, array( self::set_text( '1.1.1.2', '<script>alert(1)</script>' ) ) );
		$this->assertCount( $count, Backups::list( $id, 'post_content' ), 'refused before the backup' );
		$this->refuses( 'forbidden', $this->author, $this->page( self::wrap( self::section( self::text( 'a' ) ) ) ), array( self::set_text( '1.1.1.1', 'b' ) ) );
	}

	public function test_html_the_user_cannot_save_stays_in_other_blocks() {
		$video = '<p>Video</p><iframe src="https://example.com/embed?a=1&b=2"></iframe>';
		$id    = $this->page( self::wrap( self::section( self::text( $video ) . self::text( 'a' ) ) ), 'draft', $this->author );
		$out   = $this->edit( $this->author, $id, array( self::set_text( '1.1.1.2', '<p>b</p>' . $video ), self::insert( self::section_tree( 'New ' . $video ) ), array( 'op' => 'duplicate', 'ref' => '1.1.1.1' ) ) );
		$index = BlockIndex::parse( self::raw( $id ) );
		$text  = static function ( $ref ) use ( $index ) {
			return AttrPath::get( $index->node( $ref )['attrs'], self::TEXT_PATH );
		};
		$this->assertSame( $video, $text( '1.1.1.1' ) );
		$this->assertSame( $video, $text( '1.1.1.2' ), 'the copy' );
		$this->assertSame( '<p>b</p><p>Video</p>', $text( '1.1.1.3' ) );
		$this->assertStringNotContainsString( 'iframe', $text( '2.1.1.1' ) );
		$removed = array_values( preg_grep( '/account cannot save/', $out['warnings'] ) );
		sort( $removed );
		$this->assertCount( 2, $removed );
		$this->assertStringStartsWith( 'operations[0]', $removed[0] );
		$this->assertStringStartsWith( 'operations[1]', $removed[1] );
	}

	public function test_classic_and_empty_pages() {
		foreach ( array( '', '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->', '[et_pb_section][/et_pb_section]' ) as $content ) {
			$e = $this->refuses( 'unsupported_content', $this->admin, $this->page( $content ), array( self::insert( self::section_tree( 'x' ) ) ) );
			$this->assertStringContainsString( 'divi_apply_layout', $e['message'] );
		}
	}

	public function test_errors_name_the_operation() {
		$id = $this->page( self::wrap( self::section( self::text( 'a' ) ) ) );
		$ok = self::set_text( '1.1.1.1', 'b' );
		foreach ( array(
			'invalid_layout'   => self::insert( array( 'blocks' => array( array( 'text' => array( 'html' => 'x' ) ) ) ) ),
			'invalid_input'    => array( 'op' => 'insert', 'position' => 'after', 'ref' => '1' ),
			'invalid_ref'      => self::insert( self::section_tree( 'x' ), '9' ),
			'invalid_argument' => array( 'op' => 'set_loop', 'ref' => '1.1', 'loop' => array( 'per_page' => 500 ) ),
		) as $code => $operation ) {
			$e = $this->refuses( $code, $this->admin, $id, array( $ok, $operation ) );
			$this->assertSame( 1, $e['data']['operation'], $code );
			$this->assertStringContainsString( 'operations[1]', $e['message'], $code );
		}
	}

	// ----- globals, images, lock -------------------------------------------

	public function test_globals_of_an_insert() {
		$color  = array( 'gcid-wpdm-edit', array( 'color' => '#123456', 'status' => 'active', 'label' => 'Edit' ) );
		$layout = self::section_tree( 'x', array( 'global_colors' => array( $color ) ) );
		$id     = $this->page( self::wrap( self::section( self::text( 'a' ) ) ) );
		$this->refuses( 'forbidden', $this->editor, $id, array( self::insert( $layout ) ) );
		$this->edit( $this->editor, $id, array( self::insert( $layout ) ), array( 'sync_globals' => false ) );
		$this->assertArrayNotHasKey( 'gcid-wpdm-edit', Globals::read()['colors'] );
		$out = $this->edit( $this->admin, $id, array( self::insert( $layout ), self::insert( $layout ) ) );
		$this->assertSame( array( 'gcid-wpdm-edit' ), $out['globals']['colors']['added'] );
		$this->assertSame( '#123456', Globals::read()['colors']['gcid-wpdm-edit']['color'] );
	}

	public function test_imported_images_are_rewritten_only_in_the_new_blocks() {
		$url    = 'https://1.1.1.1/a.png';
		$png    = base64_decode( self::PNG ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		$old    = self::section( self::text( '<img src="' . $url . '">' ) );
		$id     = $this->page( self::wrap( $old ) );
		$filter = static function ( $pre, $args ) use ( $png ) {
			if ( ! empty( $args['filename'] ) ) {
				file_put_contents( $args['filename'], $png ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
			return array( 'headers' => array( 'content-type' => 'image/png' ), 'body' => $png, 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => $args['filename'] ?? null );
		};
		add_filter( 'pre_http_request', $filter, 10, 2 );
		$out = $this->edit( $this->admin, $id, array( self::insert( array( 'blocks' => array( array( 'image' => array( 'src' => $url ) ) ) ), '1.1.1.1' ) ) );
		remove_filter( 'pre_http_request', $filter );
		$this->assertCount( 1, $out['images_uploaded'], wp_json_encode( $out ) );
		$index = BlockIndex::parse( self::raw( $id ) );
		$this->assertStringContainsString( $url, AttrPath::get( $index->node( '1.1.1.1' )['attrs'], self::TEXT_PATH ) );
		$this->assertSame( $out['images_uploaded'][0]['to'], AttrPath::get( $index->node( '1.1.1.2' )['attrs'], 'image.innerContent.desktop.value.src' ) );
		wp_delete_attachment( $out['images_uploaded'][0]['id'], true );
	}

	public function test_warns_when_someone_else_is_editing() {
		$id = $this->page( self::wrap( self::section( self::text( 'a' ) ) ) );
		update_post_meta( $id, '_edit_lock', time() . ':' . $this->editor );
		$out = $this->edit( $this->admin, $id, array( self::set_text( '1.1.1.1', 'b' ) ) );
		$this->assertCount( 1, $out['warnings'] );
		$this->assertStringContainsString( 'Ana Editora', $out['warnings'][0] );
	}

	// ----- front end -------------------------------------------------------

	public function test_loop_renders_every_post() {
		$ids = array();
		foreach ( array( 'Uno', 'Dos', 'Tres' ) as $i => $title ) {
			$ids[] = self::factory()->post->create( array( 'post_title' => 'Noticia ' . $title, 'post_status' => 'publish' ) );
			update_post_meta( $ids[ $i ], 'precio', 'precio-' . $title );
		}
		$id     = $this->page( self::wrap( self::section( self::text( 'a' ) ) ), 'publish' );
		$layout = array(
			'blocks' => array(
				array( 'text' => array( 'html' => array( '$loop_field' => 'title', 'before' => '<h3>', 'after' => '</h3>' ) ) ),
				array( 'text' => array( 'html' => array( '$loop_field' => 'custom', 'key' => 'precio' ) ) ),
				array( 'link' => array( 'label' => 'Leer', 'url' => array( '$loop_field' => 'link' ) ) ),
			),
		);
		$this->edit(
			$this->admin,
			$id,
			array(
				array( 'op' => 'insert', 'position' => 'last_child', 'ref' => '1.1.1', 'layout' => $layout ),
				array( 'op' => 'set_loop', 'ref' => '1.1.1', 'loop' => array( 'post_type' => 'post', 'per_page' => 3, 'include_posts' => $ids ) ),
				array( 'op' => 'update', 'ref' => '1.1', 'set' => array( 'module.decoration.layout.desktop.value.flexWrap' => 'wrap' ) ),
			),
			array( 'confirm_published' => true )
		);
		$this->go_to( get_permalink( $id ) );
		$html = apply_filters( 'the_content', self::raw( $id ) );
		foreach ( array( 'Uno', 'Dos', 'Tres' ) as $i => $title ) {
			$this->assertStringContainsString( '<h3>Noticia ' . $title . '</h3>', $html );
			$this->assertStringContainsString( 'precio-' . $title, $html );
			$this->assertStringContainsString( esc_url( get_permalink( $ids[ $i ] ) ), $html );
		}
	}

	private static function card( array $column = array(), string $row = 'grid_row' ): array {
		return array( 'blocks' => array( array( $row => array( 'children' => array( array( 'column' => array_merge( array( 'children' => array( array( 'text' => array( 'html' => array( '$loop_field' => 'title', 'before' => '<h3>', 'after' => '</h3>' ) ) ) ) ), $column ) ) ) ) ) ) );
	}

	private static function in_section( array $layout ): array {
		return array( 'op' => 'insert', 'position' => 'last_child', 'ref' => '1', 'layout' => $layout );
	}

	public function test_insert_a_looped_card_in_one_call() {
		$news = self::factory()->category->create( array( 'slug' => 'wpdm-news' ) );
		foreach ( array( 'Wpdm uno', 'Wpdm dos' ) as $title ) {
			self::factory()->post->create( array( 'post_title' => $title, 'post_category' => array( $news ) ) );
		}
		$id     = $this->page( self::wrap( self::section( self::text( 'x' ) ) ), 'publish' );
		$loop   = array( 'post_type' => 'post', 'per_page' => 6, 'include_terms' => array( 'category' => array( 'wpdm-news' ) ) );
		$result = $this->edit( $this->admin, $id, array( self::in_section( self::card( array( 'loop' => $loop ) ) ) ), array( 'confirm_published' => true ) );
		$this->assertSame( array(), $result['warnings'] );

		$stored = AttrPath::get( BlockIndex::parse( self::raw( $id ) )->node( '1.2.1' )['attrs'], \WPDM\Divi\Loops::PATH );
		$this->assertSame( 'on', $stored->enable );
		$this->assertNotEmpty( $stored->loopId );
		$this->assertSame( 'post_types', $stored->queryType );
		$this->assertSame( 'post', $stored->subTypes[0]->value );
		$this->assertSame( '6', $stored->postPerPage );
		$this->assertSame( (string) $news, $stored->includePostWithSpecificTerms[0]->selectedOptions[0]->value );

		$inspected = $this->ok( $this->admin, 'divi_inspect_page', array( 'post_id' => $id, 'mode' => 'block', 'ref' => '1.2.1' ) );
		$this->assertStringContainsString( 'postPerPage', wp_json_encode( $inspected ) );
	}

	public function test_loop_in_a_new_page() {
		$tree = array( 'blocks' => array( array( 'section' => array( 'children' => self::card( array( 'loop' => new stdClass() ) )['blocks'] ) ) ) );
		$out  = $this->ok( $this->admin, 'divi_build_layout', array( 'layout' => $tree ) );
		$this->assertStringContainsString( '"enable":"on"', $out['markup'] );
		$tree['blocks'][0]['section']['children'] = self::card( array( 'loop' => array() ), 'row' )['blocks'];
		$report = $this->ok( $this->admin, 'divi_validate_layout', array( 'layout' => $tree ) )['report'];
		$this->assertStringContainsString( 'share one line', implode( "\n", $report['warnings'] ) );
	}

	public function test_a_looped_card_in_a_plain_row_warns() {
		$id     = $this->page( self::wrap( self::section( self::text( 'x' ) ) ) );
		$result = $this->edit( $this->admin, $id, array( self::in_section( self::card( array( 'loop' => array( 'per_page' => 3 ) ), 'row' ) ) ), array( 'dry_run' => true ) );
		$this->assertCount( 1, preg_grep( '/^operations\[0\]: .*share one line/', $result['warnings'] ) );
	}

	public function test_wrong_loops_in_a_layout() {
		$id = $this->page( self::wrap( self::section( self::text( 'x' ) ) ) );
		foreach ( array( array( 'per_page' => 0 ), array( 'nope' => 1 ), array( 'post_type' => 'nope' ), 'post', array( 'post' ) ) as $loop ) {
			$data = $this->refuses( 'invalid_layout', $this->admin, $id, array( self::in_section( self::card( array( 'loop' => $loop ) ) ) ) );
			$this->assertStringContainsString( 'column.loop', $data['data']['path'] ?? $data['path'] );
		}
		$nested = self::card( array( 'loop' => array( 'per_page' => 2 ) ) );
		$nested['blocks'][0]['grid_row']['loop'] = array( 'per_page' => 2 );
		$this->refuses( 'invalid_layout', $this->admin, $id, array( self::in_section( $nested ) ) );

		$looped = $this->page( self::wrap( self::section( self::text( 'x' ), ' {"module":{"advanced":{"loop":{"desktop":{"value":{"enable":"on","loopId":"a"}}}}}}' ) ) );
		$this->refuses( 'unsupported_content', $this->admin, $looped, array( self::in_section( self::card( array( 'loop' => array() ) ) ) ) );
	}

	public function test_warns_about_a_new_icon_that_will_not_line_up() {
		$id   = $this->page( self::wrap( self::section( self::text( '<p>x</p>' ) ) ) );
		$icon = array( 'icon_value' => array( '$fa' => '&#xf0e0;' ) );
		$op   = static function ( array $icon ) {
			return array( 'op' => 'insert', 'position' => 'first_child', 'ref' => '1.1.1', 'layout' => array( 'blocks' => array( array( 'icon' => $icon ) ) ) );
		};
		$this->assertCount( 1, preg_grep( '/divi\/icon: .*icon\.advanced\.align/', $this->edit( $this->admin, $id, array( $op( $icon ) ), array( 'dry_run' => true ) )['warnings'] ) );
		$this->assertSame( array(), $this->edit( $this->admin, $id, array( $op( $icon + array( 'align' => 'left' ) ) ) )['warnings'] );
	}

	public function test_static_css_of_the_page_is_dropped() {
		$id  = $this->page( self::wrap( self::section( self::text( 'a' ) ) ) );
		$dir = ET_Core_PageResource::get_cache_directory() . '/' . $id;
		wp_mkdir_p( $dir );
		$file = $dir . '/et-divi-dynamic-' . $id . '.css';
		file_put_contents( $file, 'old' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		touch( $file, time() - MINUTE_IN_SECONDS ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		// Forget that this process already cleared the whole cache: Divi clears once per request.
		if ( property_exists( 'ET_Core_PageResource', '_global_timestamp_updated' ) ) {
			$flag = new ReflectionProperty( 'ET_Core_PageResource', '_global_timestamp_updated' );
			$flag->setAccessible( true );
			$flag->setValue( null, false );
		}
		$cleared = ET_Core_PageResource::get_cache_directory() . '/.cache-cleared-at';
		if ( file_exists( $cleared ) ) {
			unlink( $cleared ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		clearstatcache();
		$this->assertFalse( ET_Core_PageResource::is_file_stale( $file ), 'fresh before the edit' );
		$this->edit( $this->admin, $id, array( self::set_text( '1.1.1.1', 'b' ) ) );
		// Earlier versions delete the file; Divi 5.21 leaves it marked as stale.
		clearstatcache();
		$dropped = ! file_exists( $file ) || ( method_exists( 'ET_Core_PageResource', 'is_file_stale' ) && ET_Core_PageResource::is_file_stale( $file ) );
		array_map( 'unlink', glob( $dir . '/*' ) );
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$this->assertTrue( $dropped );
	}

	public function test_new_errors_ignores_line_numbers_and_counts_repeats() {
		$report = static function ( array $errors ) {
			$r = new \WPDM\Divi\Report();
			array_map( array( $r, 'err' ), $errors );
			return $r;
		};
		$this->assertSame(
			array( 'content line 9 divi/a: x', 'content line 9 divi/b: y' ),
			\WPDM\Tools\Divi\EditLayout::new_errors(
				$report( array( 'content line 1 divi/a: x' ) ),
				$report( array( 'content line 7 divi/a: x', 'content line 9 divi/a: x', 'content line 9 divi/b: y' ) )
			)
		);
	}
}
