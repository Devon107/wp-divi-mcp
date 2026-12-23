<?php
/**
 * Tests for Presets, against the real Divi theme.
 *
 * @package WPDM
 */

use ET\Builder\Packages\GlobalData\GlobalPreset;
use WPDM\Divi\Backups;
use WPDM\Divi\Presets;
use WPDM\Mcp\ToolError;

/**
 * @group divi
 */
class PresetsTest extends WP_UnitTestCase {

	const SIZE = 'content.decoration.bodyFont.body.font.desktop.value.size';

	/** @var int */
	private $admin;

	public function set_up() {
		parent::set_up();
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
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

	private static function size( string $size ): array {
		return array( 'content' => array( 'decoration' => array( 'bodyFont' => array( 'body' => array( 'font' => array( 'desktop' => array( 'value' => array( 'size' => $size ) ) ) ) ) ) ) );
	}

	private static function item( string $id, string $module, array $attrs, array $more = array() ): array {
		return array_merge( array( 'id' => $id, 'name' => 'Preset ' . $id, 'type' => 'module', 'moduleName' => $module, 'version' => '5.14.0', 'created' => 1, 'updated' => 1, 'attrs' => $attrs, 'styleAttrs' => $attrs ), $more );
	}

	/** Two text presets (one is the default), a button one and a group one. */
	private static function seed(): array {
		$data = array(
			'module' => array(
				'divi/text'   => array(
					'default' => 'text-def',
					'items'   => array(
						'text-def' => self::item( 'text-def', 'divi/text', self::size( '11px' ) ),
						'text-a'   => self::item( 'text-a', 'divi/text', self::size( '12px' ), array( 'groupPresets' => array( 'designFont' => array( 'groupName' => 'divi/font', 'presetId' => array( 'font-a' ) ) ) ) ),
					),
				),
				'divi/button' => array( 'default' => '', 'items' => array( 'btn-a' => self::item( 'btn-a', 'divi/button', array() ) ) ),
			),
			'group'  => array(
				'divi/font' => array(
					'default' => '',
					'items'   => array( 'font-a' => array( 'id' => 'font-a', 'name' => 'Font A', 'type' => 'group', 'groupName' => 'divi/font', 'attrs' => array( 'x' => 'C:\\temp "q" ñ 🙂' ) ) ),
				),
			),
		);
		GlobalPreset::save_data( $data );
		return $data;
	}

	private static function text( string $attrs ): string {
		return '<!-- wp:divi/placeholder --><!-- wp:divi/section {} --><!-- wp:divi/row {} --><!-- wp:divi/column {} --><!-- wp:divi/text ' . $attrs . ' /--><!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->';
	}

	private static function post( string $attrs, array $args = array() ): int {
		return self::factory()->post->create( array_merge( array( 'post_type' => 'page', 'post_status' => 'draft', 'post_content' => wp_slash( self::text( $attrs ) ) ), $args ) );
	}

	private function refused( callable $call, string $code ): ToolError {
		try {
			$call();
		} catch ( ToolError $e ) {
			$this->assertSame( $code, $e->error_code(), $e->getMessage() );
			return $e;
		}
		$this->fail( 'accepted' );
	}

	// ----- reading ---------------------------------------------------------

	public function test_an_empty_site() {
		$this->assertSame( array( 'module' => array(), 'group' => array() ), Presets::read() );
		$this->assertNull( Presets::find( 'nope' ) );
	}

	public function test_find() {
		$data  = self::seed();
		$found = Presets::find( 'text-def' );
		$this->assertSame( array( 'module', 'divi/text', true ), array( $found['type'], $found['owner'], $found['default'] ) );
		$this->assertSame( $data['module']['divi/text']['items']['text-def'], $found['item'] );
		$this->assertFalse( Presets::find( 'text-a' )['default'] );
		$this->assertSame( array( 'group', 'divi/font' ), array_slice( array_values( Presets::find( 'font-a' ) ), 0, 2 ) );
		$this->assertNull( Presets::find( 'Text-a' ) );
	}

	public function test_ids() {
		$this->assertSame( array( 'a' ), Presets::ids( 'a' ) );
		$this->assertSame( array( 'a', 'b' ), Presets::ids( array( 'a', 'default', '', '_initial', 'b' ) ) );
		foreach ( array( null, '', 'default', '_initial', array() ) as $none ) {
			$this->assertSame( array(), Presets::ids( $none ) );
		}
	}

	public function test_hash_follows_the_database() {
		self::seed();
		$hash = Presets::hash();
		$this->assertSame( $hash, Presets::hash() );
		global $wpdb;
		$data = Presets::read();
		$data['module']['divi/text']['items']['text-a']['name'] = 'Other';
		$wpdb->update( $wpdb->options, array( 'option_value' => serialize( $data ) ), array( 'option_name' => 'et_divi_builder_global_presets_d5' ) );
		$this->assertNotSame( $hash, Presets::hash(), 'another request saved presets' );
	}

	public function test_map_knows_the_modules() {
		$this->assertNotEmpty( Presets::map( 'divi/text' ) );
		$this->assertSame( Presets::map( 'divi/section' ), Presets::map( 'divi/fullwidth-section' ) );
		foreach ( array( 'divi/nope', 'core/paragraph', '' ) as $name ) {
			$this->refused( static function () use ( $name ) {
				Presets::map( $name );
			}, 'unknown_module' );
		}
	}

	public function test_usage() {
		self::seed();
		$page    = self::post( '{"modulePreset":["text-def","text-a"]}', array( 'post_status' => 'publish', 'post_title' => 'Uses it' ) );
		$string  = self::post( '{"modulePreset":"text-a"}' );
		$library = self::post( '{"modulePreset":["text-a"]}', array( 'post_type' => 'et_pb_layout' ) );
		$header  = self::post( '{"modulePreset":["text-a"]}', array( 'post_type' => 'et_header_layout', 'post_status' => 'publish' ) );
		self::post( '{"modulePreset":["text-a-long"]}' );
		self::post( '{"content":{"innerContent":{"desktop":{"value":"text-a"}}}}' );
		self::factory()->post->create( array( 'post_content' => 'The "text-a" preset' ) );
		self::post( '{"modulePreset":["text-a"]}', array( 'post_type' => 'revision', 'post_status' => 'inherit', 'post_parent' => $page ) );
		self::post( '{"modulePreset":["text-a"]}', array( 'post_status' => 'auto-draft' ) );
		Backups::save( 'post_content', $page, self::text( '{"modulePreset":["text-a"]}' ) );

		$usage = Presets::usage( 'text-a' );
		$this->assertSame( 4, $usage['total'] );
		$this->assertEqualSets( array( $page, $string, $library, $header ), array_column( $usage['posts'], 'id' ) );
		$this->assertContains( array( 'id' => $page, 'title' => 'Uses it', 'type' => 'page', 'status' => 'publish' ), $usage['posts'] );
		$this->assertSame( array(), $usage['presets'] );

		$group = self::post( '{"groupPreset":{"designFont":{"groupName":"divi/font","presetId":["font-a"]}}}' );
		$usage = Presets::usage( 'font-a' );
		$this->assertSame( array( $group ), array_column( $usage['posts'], 'id' ) );
		$this->assertSame( array( 'text-a' ), $usage['presets'] );
	}

	public function test_usage_lists_fifty_posts_and_counts_all() {
		self::seed();
		for ( $i = 0; $i < 52; $i++ ) {
			self::post( '{"modulePreset":["text-a"]}' );
		}
		$usage = Presets::usage( 'text-a' );
		$this->assertSame( 52, $usage['total'] );
		$this->assertCount( 50, $usage['posts'] );
	}

	// ----- writing ---------------------------------------------------------

	public function test_the_first_preset_of_a_type_is_not_its_default() {
		$item = Presets::build( null, 'divi/text', 'Big', self::size( '30px' ) );
		$done = Presets::save( $item, Presets::hash(), 'laptop' );
		$data = Presets::read();
		$this->assertSame( '', $data['module']['divi/text']['default'] );
		$stored = $data['module']['divi/text']['items'][ $item['id'] ];
		$this->assertSame( array( 'Big', 'module', 'divi/text' ), array( $stored['name'], $stored['type'], $stored['moduleName'] ) );
		$this->assertSame( self::size( '30px' ), $stored['attrs'] );
		$this->assertSame( self::size( '30px' ), $stored['styleAttrs'] );
		$this->assertArrayNotHasKey( 'renderAttrs', $stored );
		$this->assertSame( array(), $done['warnings'] );
		$this->assertSame( Presets::hash(), $done['presets_hash'] );
		$this->assertSame( array( 'presets', 'laptop' ), array( Backups::get( $done['backup_id'] )['kind'], Backups::get( $done['backup_id'] )['connection'] ) );
	}

	public function test_an_edit_keeps_everything_else() {
		$data = self::seed();
		$item = Presets::build( Presets::find( 'text-a' )['item'], 'divi/text', 'Preset text-a', self::size( '40px' ) );
		$this->assertSame( 'text-a', $item['id'] );
		$this->assertSame( 1, $item['created'] );
		$this->assertGreaterThan( 1, $item['updated'] );
		Presets::save( $item, Presets::hash(), '' );
		$after = Presets::read();
		$this->assertSame( self::size( '40px' ), $after['module']['divi/text']['items']['text-a']['styleAttrs'] );
		$this->assertSame( $data['module']['divi/text']['items']['text-a']['groupPresets'], $after['module']['divi/text']['items']['text-a']['groupPresets'] );
		unset( $data['module']['divi/text']['items']['text-a'], $after['module']['divi/text']['items']['text-a'] );
		$this->assertSame( $data, $after );
	}

	public function test_presets_saved_meanwhile_are_not_lost() {
		self::seed();
		$hash = Presets::hash();
		$item = Presets::build( null, 'divi/text', 'New', self::size( '1px' ) );
		$data = Presets::read();
		$data['module']['divi/button']['items']['btn-b'] = self::item( 'btn-b', 'divi/button', array() );
		GlobalPreset::save_data( $data );
		$e = $this->refused( static function () use ( $item, $hash ) {
			Presets::save( $item, $hash, '' );
		}, 'presets_changed' );
		$this->assertSame( Presets::hash(), $e->data()['presets_hash'] );
		$this->assertSame( $data, Presets::read() );
	}

	public function test_special_characters_survive() {
		$css   = 'content:"\\201C"; /* ñ 🙂 <b> & */';
		$color = '$variable({"type":"color","value":{"name":"gcid-x","settings":{}}})$';
		$attrs = self::size( '10px' );
		$attrs['content']['decoration']['bodyFont']['body']['font']['desktop']['value']['color'] = $color;
		$attrs['css'] = array( 'desktop' => array( 'value' => array( 'mainElement' => $css ) ) );
		$item  = Presets::build( null, 'divi/text', 'Ñ "x" \\ 🙂', $attrs );
		$done  = Presets::save( $item, Presets::hash(), '' );
		$this->assertSame( array(), $done['warnings'] );
		$found = Presets::find( $item['id'] )['item'];
		$this->assertSame( 'Ñ "x" \\ 🙂', $found['name'] );
		$this->assertSame( $attrs, $found['attrs'] );
	}

	public function test_writing_needs_the_permission_divi_asks_for() {
		$item = Presets::build( null, 'divi/text', 'New', self::size( '1px' ) );
		$save = static function () use ( $item ) {
			Presets::save( $item, Presets::hash(), '' );
		};
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->refused( $save, 'forbidden' );
		wp_set_current_user( $this->admin );
		add_filter( 'divi_framework_user_role_can_current_user_use_visual_builder', '__return_false' );
		$this->refused( $save, 'forbidden' );
		$this->assertSame( array(), Presets::read()['module'] );
	}

	public function test_needs_confirmation() {
		self::seed();
		$this->assertStringContainsString( 'default', Presets::needs_confirmation( 'text-def' ) );
		self::post( '{"modulePreset":["text-a"]}' );
		$this->assertNull( Presets::needs_confirmation( 'text-a' ) );
		self::post( '{"modulePreset":["text-a"]}', array( 'post_status' => 'publish' ) );
		$this->assertStringContainsString( '1 ', Presets::needs_confirmation( 'text-a' ) );
	}

	public function test_restore_brings_back_the_old_style_and_keeps_later_presets() {
		$old = self::seed();
		$new = $old;
		$new['module']['divi/text']['items']['text-a']                 = self::item( 'text-a', 'divi/text', self::size( '99px' ) );
		$new['module']['divi/text']['items']['text-b']                 = self::item( 'text-b', 'divi/text', self::size( '1px' ) );
		$new['module']['divi/icon']                                    = array( 'default' => '', 'items' => array( 'icon-a' => self::item( 'icon-a', 'divi/icon', array() ) ) );
		GlobalPreset::save_data( $new );
		self::post( '{"modulePreset":["text-a"]}', array( 'post_status' => 'publish' ) );

		$this->refused( static function () use ( $old ) {
			Presets::restore( $old, false, '' );
		}, 'preset_in_use' );
		$this->assertSame( $new, Presets::read() );

		$done = Presets::restore( $old, true, '' );
		$this->assertSame( array( 'text-a' ), $done['restored'] );
		$this->assertEqualSets( array( 'text-b', 'icon-a' ), $done['kept'] );
		$want                                          = $new;
		$want['module']['divi/text']['items']['text-a'] = $old['module']['divi/text']['items']['text-a'];
		$this->assertSame( $want, Presets::read() );
		$this->assertSame( $new, json_decode( Backups::get( $done['backup_id'] )['content'], true ) );
	}

	public function test_restore_from_before_the_first_preset_and_of_a_default() {
		$data = self::seed();
		$done = Presets::restore( array( 'module' => array(), 'group' => array() ), false, '' );
		$this->assertSame( array(), $done['restored'] );
		$this->assertNull( $done['backup_id'] );
		$this->assertSame( $data, Presets::read() );

		$old = $data;
		$old['module']['divi/text']['default'] = 'text-a';
		$this->refused( static function () use ( $old ) {
			Presets::restore( $old, false, '' );
		}, 'preset_in_use' );
		Presets::restore( $old, true, '' );
		$this->assertSame( 'text-a', Presets::read()['module']['divi/text']['default'] );
		$this->refused( static function () {
			Presets::restore( array( 'colors' => array() ), true, '' );
		}, 'invalid_backup' );
	}
}
