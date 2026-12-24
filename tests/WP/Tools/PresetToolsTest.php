<?php
/**
 * Tests for divi_list_presets, divi_save_preset and restoring presets, through a real Server.
 *
 * @package WPDM
 */

use ET\Builder\Packages\GlobalData\GlobalPreset;
use WPDM\Divi\D5;
use WPDM\Divi\Presets;
use WPDM\Mcp\Context;
use WPDM\Mcp\Registry;
use WPDM\Mcp\Server;
use WPDM\Tools\Divi\Registrar;

/**
 * @group divi
 */
class PresetToolsTest extends WP_UnitTestCase {

	const FONT = 'content.decoration.bodyFont.body.font.desktop.value';

	/** @var int */
	private $admin;
	/** @var int */
	private $editor;

	public function set_up() {
		parent::set_up();
		$this->admin  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $this->admin );
		self::forget();
	}

	public function tear_down() {
		parent::tear_down();
		wp_cache_flush();
		self::forget();
		wp_set_current_user( 0 );
	}

	private static function forget(): void {
		$prop = new ReflectionProperty( GlobalPreset::class, '_data' );
		$prop->setAccessible( true );
		$prop->setValue( null, null );
	}

	// ----- helpers ---------------------------------------------------------

	private function call( int $user_id, string $tool, array $args ): array {
		wp_set_current_user( $user_id );
		$response = ( new Server( Registrar::add( new Registry() ), '' ) )->handle(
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

	private static function font( array $font ): array {
		return array( 'content' => array( 'decoration' => array( 'bodyFont' => array( 'body' => array( 'font' => array( 'desktop' => array( 'value' => $font ) ) ) ) ) ) );
	}

	private static function html( string $html, array $attrs = array() ): string {
		return '<!-- wp:divi/text ' . D5::encode_attrs( D5::merge( array( 'builderVersion' => ET_BUILDER_VERSION, 'content' => array( 'innerContent' => array( 'desktop' => array( 'value' => $html ) ) ) ), $attrs ) ) . ' /-->';
	}

	private static function page( string $modules, string $status = 'draft' ): int {
		return self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => $status,
				'post_content' => wp_slash( '<!-- wp:divi/placeholder --><!-- wp:divi/section --><!-- wp:divi/row --><!-- wp:divi/column -->' . $modules . '<!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->' ),
			)
		);
	}

	private static function raw( int $id ): string {
		clean_post_cache( $id );
		return (string) get_post_field( 'post_content', $id, 'raw' );
	}

	private static function from( int $post, string $ref = '1.1.1.1' ): array {
		return array( 'post_id' => $post, 'ref' => $ref, 'base_hash' => hash( 'sha256', self::raw( $post ) ) );
	}

	private function create( string $name = 'Base', array $set = array( self::FONT . '.size' => '20px' ), string $module = 'divi/text' ): string {
		return $this->ok( 'divi_save_preset', array( 'name' => $name, 'module' => $module, 'set' => $set ) )['id'];
	}

	private static function stored( string $id ): array {
		return Presets::find( $id )['item'];
	}

	/** Styles that Divi collects while it renders a page. */
	private static function css( int $post ): string {
		$GLOBALS['post'] = get_post( $post );
		setup_postdata( $GLOBALS['post'] );
		apply_filters( 'the_content', self::raw( $post ) );
		$prop = new ReflectionProperty( \ET\Builder\FrontEnd\Module\Style::class, '_styles' );
		$prop->setAccessible( true );
		return (string) wp_json_encode( $prop->getValue() );
	}

	// ----- divi_list_presets -----------------------------------------------

	public function test_list() {
		$this->assertSame( array(), $this->ok( 'divi_list_presets', array() )['presets'] );
		$text   = $this->create();
		$button = $this->create( 'Pill', array( 'module.decoration.spacing.desktop.value.margin.top' => '1px' ), 'divi/button' );
		$list   = $this->ok( 'divi_list_presets', array() );
		$this->assertSame( Presets::hash(), $list['presets_hash'] );
		$this->assertSame( array( 'id' => $text, 'name' => 'Base', 'module' => 'divi/text', 'default' => false ), $list['presets'][0] );
		$this->assertSame( array( $button ), array_column( $this->ok( 'divi_list_presets', array( 'module' => 'divi/button' ) )['presets'], 'id' ) );

		$page = self::page( self::html( 'x', array( 'modulePreset' => array( $text ) ) ) );
		$one  = $this->ok( 'divi_list_presets', array( 'id' => $text ) );
		$this->assertSame( self::font( array( 'size' => '20px' ) ), $one['presets'][0]['attrs'] );
		$this->assertSame( 1, $one['usage']['total'] );
		$this->assertSame( $page, $one['usage']['posts'][0]['id'] );
		$this->assertArrayNotHasKey( 'note', $one );

		$data = Presets::read();
		$data['module']['divi/text']['default'] = $text;
		GlobalPreset::save_data( $data );
		$this->assertStringContainsString( 'every divi/text', $this->ok( 'divi_list_presets', array( 'id' => $text ) )['note'] );

		$this->refuses( 'unknown_preset', 'divi_list_presets', array( 'id' => 'nope' ) );
	}

	// ----- divi_save_preset: from a module ---------------------------------

	public function test_from_a_module() {
		$style = D5::merge(
			self::font( array( 'size' => '33px', 'color' => '#aa1100' ) ),
			array( 'module' => array( 'advanced' => array( 'text' => array( 'text' => array( 'desktop' => array( 'value' => array( 'orientation' => 'right' ) ) ) ) ) ) )
		);
		$page   = self::page( self::html( '<p>Hi</p>', $style ) );
		$before = self::raw( $page );
		$out    = $this->ok( 'divi_save_preset', array( 'name' => 'Red', 'from' => self::from( $page ) ) );
		$this->assertTrue( $out['created'] );
		$this->assertSame( 'divi/text', $out['module'] );
		$this->assertSame( array( 'content.innerContent.desktop.value' ), $out['left_out'] );
		$this->assertIsInt( $out['backup_id'] );
		$this->assertSame( Presets::hash(), $out['presets_hash'] );
		$this->assertStringContainsString( 'set_preset', $out['next'] );
		$item = self::stored( $out['id'] );
		$this->assertEquals( $style, $item['attrs'] );
		$this->assertEquals( array( 'module' => $style['module'] ), $item['renderAttrs'] );
		$this->assertSame( $before, self::raw( $page ), 'the source page does not change' );
	}

	public function test_from_includes_the_presets_the_module_uses() {
		$base = $this->create( 'Base', array( self::FONT . '.size' => '20px', self::FONT . '.color' => '#111111' ) );
		$page = self::page( self::html( 'x', array( 'modulePreset' => array( $base ) ) + self::font( array( 'size' => '25px' ) ) ) );
		$out  = $this->ok( 'divi_save_preset', array( 'name' => 'Copy', 'from' => self::from( $page ), 'set' => array( self::FONT . '.lineHeight' => '2em' ) ) );
		$this->assertEquals( self::font( array( 'size' => '25px', 'color' => '#111111', 'lineHeight' => '2em' ) ), self::stored( $out['id'] )['attrs'] );
		$this->assertNotContains( 'modulePreset', $out['left_out'] );
	}

	/** The style of a module is what it shows, also when that comes from the default preset. */
	public function test_from_a_module_with_the_default_preset() {
		$id   = $this->create( 'Base', array( self::FONT => array( 'size' => '20px', 'color' => '#111111' ) ) );
		$data = Presets::read();
		$data['module']['divi/text']['default'] = $id;
		GlobalPreset::save_data( $data );
		$page = self::page( self::html( 'x', self::font( array( 'size' => '25px' ) ) ) );
		$out  = $this->ok( 'divi_save_preset', array( 'name' => 'Copy', 'from' => self::from( $page ) ) );
		$this->assertEquals( self::font( array( 'size' => '25px', 'color' => '#111111' ) ), self::stored( $out['id'] )['attrs'] );
	}

	public function test_from_a_fullwidth_section() {
		$padding = array( 'module' => array( 'decoration' => array( 'spacing' => array( 'desktop' => array( 'value' => array( 'padding' => array( 'top' => '9px' ) ) ) ) ) ) );
		$section = D5::merge( array( 'builderVersion' => ET_BUILDER_VERSION ) + $padding, array( 'module' => array( 'advanced' => array( 'type' => array( 'desktop' => array( 'value' => 'fullwidth' ) ) ) ) ) );
		$page    = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_status'  => 'draft',
				'post_content' => wp_slash( '<!-- wp:divi/section ' . D5::encode_attrs( $section ) . ' --><!-- /wp:divi/section -->' ),
			)
		);
		$out     = $this->ok( 'divi_save_preset', array( 'name' => 'Wide', 'from' => self::from( $page, '1' ) ) );
		$this->assertSame( 'divi/fullwidth-section', $out['module'] );
		$this->assertSame( $padding, self::stored( $out['id'] )['attrs'] );
		$this->assertSame( array( $out['id'] ), array_keys( Presets::read()['module']['divi/fullwidth-section']['items'] ) );
	}

	public function test_from_refusals() {
		$group = array( 'groupPreset' => array( 'designFont' => array( 'groupName' => 'divi/font', 'presetId' => array( 'g1' ) ) ) );
		$page  = self::page( self::html( 'plain' ) . self::html( 'group', $group + self::font( array( 'size' => '1px' ) ) ) );
		$save  = static function ( array $from ) {
			return array( 'name' => 'New', 'from' => $from );
		};
		$this->refuses( 'unsupported_content', 'divi_save_preset', $save( self::from( $page, '1.1.1.2' ) ) );
		$this->refuses( 'invalid_argument', 'divi_save_preset', $save( self::from( $page ) ) ); // No style.
		$this->refuses( 'invalid_ref', 'divi_save_preset', $save( self::from( $page, '9' ) ) );
		$this->refuses( 'content_changed', 'divi_save_preset', $save( array( 'base_hash' => str_repeat( '0', 64 ) ) + self::from( $page ) ) );
		$this->refuses( 'invalid_argument', 'divi_save_preset', $save( array( 'post_id' => $page ) ) );
		$this->refuses( 'invalid_argument', 'divi_save_preset', $save( self::from( $page ) ) + array( 'module' => 'divi/button' ) );
		$this->assertSame( array(), Presets::read()['module'] );
	}

	// ----- divi_save_preset: from scratch ----------------------------------

	public function test_from_scratch() {
		$id = $this->create( 'Brand', array( self::FONT => array( 'size' => '20px', 'color' => array( '$color_var' => 'gcid-primary-color' ) ) ) );
		$this->assertSame( D5::color_var( 'gcid-primary-color' ), self::stored( $id )['attrs']['content']['decoration']['bodyFont']['body']['font']['desktop']['value']['color'] );

		$text = $this->refuses( 'invalid_argument', 'divi_save_preset', array( 'name' => 'X', 'module' => 'divi/text', 'set' => array( 'content.innerContent.desktop.value' => 'Hi' ) ) );
		$this->assertStringContainsString( 'content.innerContent.desktop.value', $text );
		$this->refuses( 'invalid_argument', 'divi_save_preset', array( 'name' => 'X', 'module' => 'divi/text', 'set' => array( 'content' => array( 'innerContent' => array( 'desktop' => array( 'value' => 'Hi' ) ) ) ) ) );
		$this->refuses( 'unknown_module', 'divi_save_preset', array( 'name' => 'X', 'module' => 'divi/nope', 'set' => array( 'a.b' => 1 ) ) );
		$this->refuses( 'invalid_argument', 'divi_save_preset', array( 'name' => 'X', 'module' => 'divi/text' ) );
		$this->refuses( 'invalid_argument', 'divi_save_preset', array( 'module' => 'divi/text', 'set' => array( self::FONT . '.size' => '1px' ) ) );
		$this->refuses( 'invalid_argument', 'divi_save_preset', array( 'name' => ' ', 'module' => 'divi/text', 'set' => array( self::FONT . '.size' => '1px' ) ) );
	}

	public function test_names_are_unique_per_module() {
		$this->create( 'Lead' );
		$args = array( 'name' => ' lead ', 'module' => 'divi/text', 'set' => array( self::FONT . '.size' => '1px' ) );
		$this->refuses( 'duplicate_name', 'divi_save_preset', $args );
		$this->create( 'Lead', array( 'module.decoration.spacing.desktop.value.margin.top' => '1px' ), 'divi/button' );
	}

	public function test_dry_run_writes_nothing() {
		$out = $this->ok( 'divi_save_preset', array( 'name' => 'X', 'module' => 'divi/text', 'set' => array( self::FONT . '.size' => '1px' ), 'dry_run' => true ) );
		$this->assertTrue( $out['dry_run'] );
		$this->assertSame( self::font( array( 'size' => '1px' ) ), $out['attrs'] );
		$this->assertArrayNotHasKey( 'backup_id', $out );
		$this->assertSame( array(), Presets::read()['module'] );
		$this->assertSame( array(), $this->ok( 'divi_list_backups', array( 'kind' => 'presets' ) )['backups'] );
	}

	public function test_permission() {
		$this->refuses( 'forbidden', 'divi_save_preset', array( 'name' => 'X', 'module' => 'divi/text', 'set' => array( self::FONT . '.size' => '1px' ) ), $this->editor );
		$this->refuses( 'forbidden', 'divi_list_presets', array(), $this->editor );
	}

	// ----- divi_save_preset: editing ---------------------------------------

	public function test_edit_changes_only_the_given_paths() {
		$id  = $this->create( 'Base', array( self::FONT . '.size' => '20px', self::FONT . '.color' => '#111111', self::FONT . '.lineHeight' => '2em' ) );
		$out = $this->ok( 'divi_save_preset', array( 'id' => $id, 'presets_hash' => Presets::hash(), 'set' => array( self::FONT . '.size' => '21px' ), 'unset' => array( self::FONT . '.color', self::FONT . '.nope' ) ) );
		$this->assertFalse( $out['created'] );
		$this->assertEqualSets( array( self::FONT . '.size', self::FONT . '.color' ), $out['changed'] );
		$this->assertStringContainsString( 'nope', implode( ' ', $out['warnings'] ) );
		$item = self::stored( $id );
		$this->assertSame( 'Base', $item['name'] );
		$this->assertEquals( self::font( array( 'size' => '21px', 'lineHeight' => '2em' ) ), $item['attrs'] );
		$this->assertEquals( $item['attrs'], $item['styleAttrs'] );

		$again = $this->ok( 'divi_save_preset', array( 'id' => $id, 'presets_hash' => Presets::hash(), 'set' => array( self::FONT . '.size' => '21px' ) ) );
		$this->assertSame( array(), $again['changed'] );
		$this->assertNull( $again['backup_id'] );
	}

	/** Divi can keep other data in a preset, and set and unset on a path above it are about the style. */
	public function test_edit_keeps_what_is_not_style() {
		$id    = $this->create( 'Base', array( self::FONT => array( 'size' => '20px', 'color' => '#111111' ) ) );
		$other = array( 'content' => array( 'innerContent' => array( 'desktop' => array( 'value' => 'Sample' ) ) ) );
		$data  = Presets::read();
		$data['module']['divi/text']['items'][ $id ]['attrs'] = D5::merge( self::font( array( 'size' => '20px', 'color' => '#111111' ) ), $other );
		GlobalPreset::save_data( $data );
		$save = function ( array $change ) use ( $id ) {
			return $this->ok( 'divi_save_preset', array( 'id' => $id, 'presets_hash' => Presets::hash() ) + $change );
		};
		$save( array( 'set' => array( 'content' => self::font( array( 'size' => '21px' ) )['content'] ) ) );
		$this->assertEquals( D5::merge( self::font( array( 'size' => '21px' ) ), $other ), self::stored( $id )['attrs'] );

		$save( array( 'set' => array( 'module.decoration.spacing.desktop.value.margin.top' => '1px' ), 'unset' => array( 'content' ) ) );
		$this->assertEquals( $other['content'], self::stored( $id )['attrs']['content'] );

		$out = $save( array( 'unset' => array( 'content.innerContent' ) ) );
		$this->assertStringContainsString( 'content.innerContent', implode( ' ', $out['warnings'] ) );
		$this->assertSame( array(), $out['changed'] );
	}

	public function test_dry_run_of_a_preset_in_use_says_what_saving_needs() {
		$id = $this->create();
		self::page( self::html( 'x', array( 'modulePreset' => array( $id ) ) ), 'publish' );
		$hash = Presets::hash();
		$out  = $this->ok( 'divi_save_preset', array( 'id' => $id, 'presets_hash' => $hash, 'set' => array( self::FONT . '.size' => '1px' ), 'dry_run' => true ) );
		$this->assertSame( self::font( array( 'size' => '1px' ) ), $out['attrs'] );
		$this->assertStringContainsString( 'confirm_in_use', implode( ' ', $out['warnings'] ) );
		$this->assertSame( $hash, Presets::hash() );
	}

	/** The guide says which of several presets wins; Divi decides. */
	public function test_priority_decides_between_presets() {
		$first  = $this->create( 'First', array( self::FONT . '.size' => '61px' ) );
		$second = $this->create( 'Second', array( self::FONT . '.size' => '62px' ) );
		$merged = static function () use ( $first, $second ) {
			$attrs = GlobalPreset::get_merged_attrs( array( 'moduleName' => 'divi/text', 'moduleAttrs' => array( 'modulePreset' => array( $first, $second ) ), 'allData' => Presets::read(), 'presetOnly' => true ) );
			return $attrs['content']['decoration']['bodyFont']['body']['font']['desktop']['value']['size'];
		};
		$this->assertSame( '62px', $merged() );
		$this->assertArrayNotHasKey( 'priority', $this->ok( 'divi_list_presets', array( 'id' => $first ) )['presets'][0] );
		$data = Presets::read();
		$data['module']['divi/text']['items'][ $first ]['priority'] = 20;
		GlobalPreset::save_data( $data );
		$this->assertSame( '61px', $merged() );
		$this->assertSame( 20, $this->ok( 'divi_list_presets', array( 'id' => $first ) )['presets'][0]['priority'] );
	}

	public function test_edit_from_a_module_replaces_the_style() {
		$id   = $this->create( 'Base', array( self::FONT . '.size' => '20px', self::FONT . '.color' => '#111111' ) );
		$page = self::page( self::html( 'x', self::font( array( 'size' => '50px' ) ) ) );
		$this->ok( 'divi_save_preset', array( 'id' => $id, 'presets_hash' => Presets::hash(), 'from' => self::from( $page ), 'name' => 'Huge' ) );
		$this->assertSame( self::font( array( 'size' => '50px' ) ), self::stored( $id )['attrs'] );
		$this->assertSame( 'Huge', self::stored( $id )['name'] );
	}

	public function test_edit_refusals() {
		$id    = $this->create();
		$other = $this->create( 'Other' );
		$set   = array( self::FONT . '.size' => '1px' );
		$hash  = Presets::hash();
		$this->refuses( 'invalid_argument', 'divi_save_preset', array( 'id' => $id, 'set' => $set ) );
		$this->refuses( 'invalid_argument', 'divi_save_preset', array( 'id' => $id, 'presets_hash' => $hash ) );
		$this->refuses( 'unknown_preset', 'divi_save_preset', array( 'id' => 'nope', 'presets_hash' => $hash, 'set' => $set ) );
		$this->refuses( 'presets_changed', 'divi_save_preset', array( 'id' => $id, 'presets_hash' => str_repeat( '0', 64 ), 'set' => $set ) );
		$this->refuses( 'duplicate_name', 'divi_save_preset', array( 'id' => $other, 'presets_hash' => $hash, 'name' => 'Base' ) );
		$this->refuses( 'invalid_argument', 'divi_save_preset', array( 'id' => $id, 'presets_hash' => $hash, 'module' => 'divi/button', 'set' => $set ) );
		$this->refuses( 'invalid_argument', 'divi_save_preset', array( 'id' => $id, 'presets_hash' => $hash, 'set' => array( self::FONT => array( 'size' => '1px' ), self::FONT . '.size' => '2px' ) ) );
		$this->refuses( 'invalid_argument', 'divi_save_preset', array( 'id' => $id, 'presets_hash' => $hash, 'unset' => array( self::FONT . '.size' ) ) ); // Nothing left.
		$this->assertSame( $hash, Presets::hash() );
	}

	public function test_a_preset_in_use_needs_confirmation() {
		$id = $this->create();
		self::page( self::html( 'x', array( 'modulePreset' => array( $id ) ) ), 'publish' );
		$args = array( 'id' => $id, 'presets_hash' => Presets::hash(), 'set' => array( self::FONT . '.size' => '1px' ) );
		$this->refuses( 'preset_in_use', 'divi_save_preset', $args );
		$this->ok( 'divi_save_preset', array( 'id' => $id, 'presets_hash' => Presets::hash(), 'name' => 'Only the name' ) );
		$args['presets_hash'] = Presets::hash();
		$this->ok( 'divi_save_preset', $args + array( 'confirm_in_use' => true ) );
		$this->assertSame( self::font( array( 'size' => '1px' ) ), self::stored( $id )['attrs'] );
	}

	public function test_option_group_presets_are_listed_but_not_changed() {
		GlobalPreset::save_data( array( 'module' => array(), 'group' => array( 'divi/font' => array( 'default' => '', 'items' => array( 'g1' => array( 'id' => 'g1', 'name' => 'G', 'type' => 'group', 'groupName' => 'divi/font' ) ) ) ) ) );
		$this->assertSame( array( 'id' => 'g1', 'name' => 'G', 'group' => 'divi/font', 'default' => false ), $this->ok( 'divi_list_presets', array() )['presets'][0] );
		$this->refuses( 'not_supported', 'divi_save_preset', array( 'id' => 'g1', 'presets_hash' => Presets::hash(), 'name' => 'H' ) );
	}

	/** In Divi, some default option group presets win over a module's preset. */
	public function test_warns_when_the_site_overrides_the_preset() {
		$group = array(
			'id'        => 'g1',
			'name'      => 'G',
			'type'      => 'group',
			'groupName' => 'divi/font-body',
			'groupId'   => 'designText',
			'attrs'     => self::font( array( 'size' => '99px' ) ),
		);
		$merged = null;
		foreach ( array( 'divi/font-body', 'divi/font' ) as $name ) {
			$group['groupName'] = $name;
			$data               = array( 'module' => array(), 'group' => array( $name => array( 'default' => 'g1', 'items' => array( 'g1' => $group ) ) ) );
			$merged             = GlobalPreset::get_merged_attrs( array( 'moduleName' => 'divi/text', 'moduleAttrs' => array(), 'allData' => $data, 'presetOnly' => true ) );
			if ( $merged ) {
				break;
			}
		}
		if ( ! $merged ) {
			$this->markTestSkipped( 'This Divi does not apply the group preset of this test.' );
		}
		GlobalPreset::save_data( $data );
		$out  = $this->ok( 'divi_save_preset', array( 'name' => 'X', 'module' => 'divi/text', 'set' => array( self::FONT . '.size' => '1px' ), 'dry_run' => true ) );
		$wins = GlobalPreset::get_merged_attrs( array( 'moduleName' => 'divi/text', 'moduleAttrs' => array( 'modulePreset' => array( 'm' ) ), 'allData' => $data + array(), 'presetOnly' => true ) );
		$this->assertStringContainsString( 'option group', implode( ' ', $out['warnings'] ), wp_json_encode( $wins ) );
	}

	// ----- front end and restore -------------------------------------------

	public function test_front_end_and_restore() {
		$page = self::page( self::html( 'x', self::font( array( 'size' => '37px' ) ) ) );
		$id   = $this->ok( 'divi_save_preset', array( 'name' => 'Big', 'from' => self::from( $page ) ) )['id'];
		$uses = self::page( self::html( 'y', array( 'modulePreset' => array( $id ) ) ) );
		$this->assertStringContainsString( '37px', self::css( $uses ) );

		$out = $this->ok( 'divi_save_preset', array( 'id' => $id, 'presets_hash' => Presets::hash(), 'set' => array( self::FONT . '.size' => '41px' ) ) );
		$new = $this->create( 'Later' );
		$done = $this->ok( 'divi_restore_backup', array( 'backup_id' => $out['backup_id'] ) );
		$this->assertSame( 'presets', $done['kind'] );
		$this->assertSame( array( $id ), $done['restored'] );
		$this->assertSame( array( $new ), $done['kept'] );
		$this->assertSame( self::font( array( 'size' => '37px' ) ), self::stored( $id )['attrs'] );

		wp_update_post( array( 'ID' => $uses, 'post_status' => 'publish' ) );
		$this->refuses( 'preset_in_use', 'divi_restore_backup', array( 'backup_id' => $done['backup_id'] ) );
		$this->ok( 'divi_restore_backup', array( 'backup_id' => $done['backup_id'], 'confirm_in_use' => true ) );
		$this->assertSame( self::font( array( 'size' => '41px' ) ), self::stored( $id )['attrs'] );
		$this->refuses( 'forbidden', 'divi_restore_backup', array( 'backup_id' => $done['backup_id'] ), $this->editor );
	}

	// ----- using presets ---------------------------------------------------

	private function edit( int $page, array $operations, array $more = array() ): array {
		return $this->ok( 'divi_edit_layout', $more + array( 'post_id' => $page, 'base_hash' => hash( 'sha256', self::raw( $page ) ), 'operations' => $operations ) );
	}

	public function test_set_preset_and_insert_with_a_preset() {
		$id   = $this->create( 'Big', array( self::FONT . '.size' => '47px' ) );
		$page = self::page( self::html( '<p>x</p>', self::font( array( 'size' => '20px', 'color' => '#111111' ) ) ) );
		$out  = $this->edit(
			$page,
			array(
				array( 'op' => 'set_preset', 'ref' => '1.1.1.1', 'preset' => $id, 'clear_styles' => true ),
				array( 'op' => 'insert', 'ref' => '1.1.1.1', 'position' => 'after', 'layout' => array( 'blocks' => array( array( 'text' => array( 'html' => '<p>y</p>', 'preset' => $id ) ) ) ) ),
			)
		);
		$this->assertSame( array(), $out['warnings'] );
		$this->assertStringNotContainsString( '20px', self::raw( $page ) );
		$this->assertSame( 2, substr_count( self::raw( $page ), '"modulePreset":["' . $id . '"]' ) );
		$this->assertStringContainsString( '47px', self::css( $page ) );
		$this->assertSame( 1, Presets::usage( $id )['total'] );

		$other = $this->create( 'Pill', array( 'module.decoration.spacing.desktop.value.margin.top' => '1px' ), 'divi/button' );
		$args  = array( 'post_id' => $page, 'base_hash' => hash( 'sha256', self::raw( $page ) ), 'operations' => array( array( 'op' => 'set_preset', 'ref' => '1.1.1.1', 'preset' => $other ) ) );
		$this->assertStringContainsString( 'divi/text', $this->refuses( 'unknown_preset', 'divi_edit_layout', $args ) );
		// Editors cannot list presets, so that advice is of no use to them.
		$text = $this->refuses( 'unknown_preset', 'divi_edit_layout', $args, $this->editor );
		$this->assertStringNotContainsString( 'divi_list_presets', $text );
		$this->assertStringContainsString( 'administrator', $text );
	}

	// ----- missing presets -------------------------------------------------

	private static function preset_warnings( array $warnings ): array {
		return array_values( preg_grep( '/preset/', $warnings ) );
	}

	public function test_warns_about_missing_presets() {
		$id     = $this->create();
		$other  = $this->create( 'Pill', array( 'module.decoration.spacing.desktop.value.margin.top' => '1px' ), 'divi/button' );
		$group  = array( 'groupPreset' => array( 'designFont' => array( 'groupName' => 'divi/font', 'presetId' => array( 'gone-group' ) ) ) );
		$markup = self::raw(
			self::page(
				self::html( 'a', array( 'modulePreset' => array( $id ) ) ) . self::html( 'b', array( 'modulePreset' => array( 'default' ) ) ) . self::html( 'c', array( 'modulePreset' => array( '_initial' ) ) )
				. "\n" . self::html( 'd', array( 'modulePreset' => 'gone-string' ) ) . self::html( 'e', $group ) . self::html( 'f', array( 'modulePreset' => array( $other ) ) )
			)
		);
		$expected = array(
			'content line 2 divi/text: preset "gone-string" is not on this site',
			'content line 2 divi/text: preset "gone-group" is not on this site',
			'content line 2 divi/text: preset "' . $other . '" is for divi/button, so it does nothing here',
		);
		$this->assertSame( $expected, self::preset_warnings( $this->ok( 'divi_validate_layout', array( 'markup' => $markup ) )['report']['warnings'] ) );
		$new = $this->ok( 'divi_create_page', array( 'title' => 'P', 'markup' => $markup ) );
		$this->assertSame( $expected, self::preset_warnings( $new['warnings'] ) );
		$this->assertSame( $expected, self::preset_warnings( $this->ok( 'divi_apply_layout', array( 'post_id' => $new['post_id'], 'markup' => $markup, 'dry_run' => true ) )['warnings'] ) );

		$tree = array( 'blocks' => array( array( 'section' => array( 'preset' => 'gone', 'children' => array( array( 'row' => array( 'children' => array( array( 'column' => array( 'children' => array( array( 'text' => array( 'html' => '<p>x</p>' ) ) ) ) ) ) ) ) ) ) ) ) );
		$this->assertCount( 1, self::preset_warnings( $this->ok( 'divi_validate_layout', array( 'layout' => $tree ) )['report']['warnings'] ) );
	}

	public function test_the_theme_builder_and_edits_warn_too() {
		$page = self::page( self::html( 'a', array( 'modulePreset' => array( 'gone-old' ) ) ) );
		$out  = $this->edit( $page, array( array( 'op' => 'insert', 'ref' => '1.1.1.1', 'position' => 'before', 'markup' => self::html( 'b', array( 'modulePreset' => array( 'gone-new' ) ) ) ) ), array( 'dry_run' => true ) );
		$this->assertCount( 1, self::preset_warnings( $out['warnings'] ) );
		$this->assertStringContainsString( 'gone-new', self::preset_warnings( $out['warnings'] )[0] );

		$template = $this->ok( 'divi_create_theme_builder_template', array( 'title' => 'WPDM presets' ) );
		$set      = $this->ok( 'divi_set_theme_builder_layout', array( 'template_id' => $template['template_id'], 'layout_type' => 'header', 'markup' => self::raw( $page ) ) );
		$this->assertCount( 1, self::preset_warnings( $set['warnings'] ) );
	}

	public function test_presets_of_an_export_are_not_imported() {
		$content = self::raw( self::page( self::html( 'a' ) ) );
		$doc     = array( 'context' => 'et_builder', 'data' => array( '1' => $content ), 'presets' => array( 'module' => array( 'divi/text' => array( 'default' => '', 'items' => array( 'x' => array( 'id' => 'x' ) ) ) ), 'group' => array() ) );
		$found   = self::preset_warnings( $this->ok( 'divi_validate_layout', array( 'portability' => $doc ) )['report']['warnings'] );
		$this->assertCount( 1, $found );
		$this->assertStringContainsString( 'not imported', $found[0] );
		foreach ( array( null, array(), array( 'module' => array(), 'group' => array() ) ) as $empty ) {
			$this->assertSame( array(), self::preset_warnings( $this->ok( 'divi_validate_layout', array( 'portability' => array( 'presets' => $empty ) + $doc ) )['report']['warnings'] ) );
		}
	}

	// ----- found in review -------------------------------------------------

	public function test_an_empty_font_style_on_phones_is_kept() {
		$font = 'content.decoration.bodyFont.body.font';
		$out  = $this->ok( 'divi_save_preset', array( 'name' => 'Bold', 'module' => 'divi/text', 'set' => array( $font . '.desktop.value.style' => array( 'bold' ), $font . '.phone.value.style' => array() ) ) );
		$this->assertContains( $font . '.phone.value.style', $out['changed'] );
		$this->assertSame( array(), $out['warnings'] );
		$this->assertSame( array(), self::stored( $out['id'] )['styleAttrs']['content']['decoration']['bodyFont']['body']['font']['phone']['value']['style'] );
	}

	/** Extra and the Divi Builder plugin store the presets under another option name. */
	public function test_uses_the_option_of_the_active_product() {
		global $shortname;
		$before    = $shortname;
		$shortname = 'extra';
		try {
			$first = $this->create( 'First' );
			self::forget();
			$second = $this->create( 'Second' );
			self::forget();
			$this->assertSame( array( $first, $second ), array_keys( GlobalPreset::get_data()['module']['divi/text']['items'] ) );
		} finally {
			$shortname = $before;
			self::forget();
		}
	}

	public function test_modules_of_other_plugins_count_as_usage() {
		$id = $this->create();
		self::page( '<!-- wp:acme/card {"modulePreset":["' . $id . '"]} /-->', 'publish' );
		$this->assertSame( 1, Presets::usage( $id )['total'] );
		$this->assertNotNull( Presets::needs_confirmation( $id ) );
	}

	public function test_component_instances_count_as_usage() {
		$id     = $this->create();
		$markup = '<!-- wp:divi/global-layout {"globalModule":"9","blockName":"divi/text","localAttrs":{"localAttrs":{"modulePreset":["%s"]}}} /-->';
		self::page( sprintf( $markup, $id ), 'publish' );
		$this->assertNotNull( Presets::needs_confirmation( $id ) );
		$this->assertSame( array(), Presets::missing_warnings( sprintf( $markup, $id ) ) );
		$this->assertCount( 1, Presets::missing_warnings( sprintf( $markup, 'gone' ) ) );
	}

	public function test_a_preset_inside_a_used_preset_needs_confirmation() {
		$id   = $this->create();
		$data = Presets::read();
		$data['module']['divi/text']['items'][ $id ]['groupPresets'] = array( 'designText' => array( 'groupName' => 'divi/font', 'presetId' => array( 'g1' ) ) );
		$data['group']['divi/font'] = array( 'default' => '', 'items' => array( 'g1' => array( 'id' => 'g1', 'name' => 'G', 'type' => 'group', 'groupName' => 'divi/font' ) ) );
		GlobalPreset::save_data( $data );
		$this->assertNull( Presets::needs_confirmation( 'g1' ) );
		self::page( self::html( 'x', array( 'modulePreset' => array( $id ) ) ), 'publish' );
		$this->assertStringContainsString( 'published', (string) Presets::needs_confirmation( 'g1' ) );
	}

	/** Old pages keep old values that Divi converts when it shows them. */
	public function test_from_an_old_page_takes_the_style_that_divi_shows() {
		$page  = self::page( self::html( 'x', array( 'builderVersion' => '5.7.0' ) + self::font( array( 'size' => '20px', 'style' => array( 'capitalize' ) ) ) ) );
		$shown = \ET\Builder\Migration\Migration::get_instance()->migrate_content_block( self::raw( $page ) );
		$style = WPDM\Divi\BlockIndex::parse( $shown )->node( '1.1.1.1' )['attrs']->content->decoration->bodyFont->body->font->desktop->value->style;
		$this->assertNotSame( array( 'capitalize' ), $style );
		$id = $this->ok( 'divi_save_preset', array( 'name' => 'Old', 'from' => self::from( $page ) ) )['id'];
		$this->assertSame( $style, self::stored( $id )['attrs']['content']['decoration']['bodyFont']['body']['font']['desktop']['value']['style'] );
	}

	public function test_editing_an_old_preset_brings_it_up_to_date() {
		$id   = $this->create( 'Old', array( self::FONT . '.style' => array( 'capitalize' ) ) );
		$data = Presets::read();
		$data['module']['divi/text']['items'][ $id ]['version'] = '5.7.0';
		GlobalPreset::save_data( $data );
		$this->ok( 'divi_save_preset', array( 'id' => $id, 'presets_hash' => Presets::hash(), 'set' => array( self::FONT . '.size' => '9px' ) ) );
		$item = self::stored( $id );
		$this->assertSame( ET_BUILDER_VERSION, $item['version'] );
		$this->assertNotSame( array( 'capitalize' ), $item['attrs']['content']['decoration']['bodyFont']['body']['font']['desktop']['value']['style'] );
	}

	// ----- guide -----------------------------------------------------------

	/** Every example of the guide is a call that works, one after the other, on this page. */
	public function test_presets_guide_examples_work() {
		$page = self::page( self::html( '<p>a</p>', self::font( array( 'size' => '20px' ) ) ) . self::html( '<p>b</p>', self::font( array( 'size' => '20px' ) ) ) );
		$text = (string) file_get_contents( WPDM_DIR . 'knowledge/presets.md' );
		preg_match_all( '/^`(divi_\w+)`:\n\n```json\n(.*?)\n```$/ms', $text, $m, PREG_SET_ORDER );
		$this->assertSame( substr_count( $text, '```json' ), count( $m ), 'each example names its tool' );
		$this->assertGreaterThanOrEqual( 5, count( $m ) );
		$id   = '';
		$seen = array();
		foreach ( $m as $example ) {
			$json = strtr( $example[2], array( '<content_hash>' => hash( 'sha256', self::raw( $page ) ), '<presets_hash>' => Presets::hash(), '<preset_id>' => $id ) );
			$args = json_decode( str_replace( '"post_id": 12', '"post_id": ' . $page, $json ), true );
			$this->assertIsArray( $args, $json );
			$out = $this->ok( $example[1], $args );
			$this->assertSame( array(), $out['warnings'] ?? array(), $json );
			$id     = $out['id'] ?? $id;
			$seen[] = $example[1];
		}
		$this->assertContains( 'divi_save_preset', $seen );
		$this->assertContains( 'divi_edit_layout', $seen );
		foreach ( array( 'unknown_preset', 'presets_changed', 'preset_in_use', 'duplicate_name', 'not_supported', 'unsupported_content', 'forbidden' ) as $code ) {
			$this->assertStringContainsString( '`' . $code . '`', $text );
		}
	}
}
