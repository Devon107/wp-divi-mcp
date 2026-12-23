<?php
/**
 * Unit tests for the Divi 5 builder library (WPDM\Divi\D5, WPDM\Divi\Block).
 *
 * @package WPDM
 */

use WPDM\Divi\Block;
use WPDM\Divi\D5;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

class D5Test extends TestCase {

	const SPECIAL = 'Ñandú — «citas» & <b>x</b> -- 😀 \\ "q"';

	public function set_up() {
		parent::set_up();
		D5::set_builder_version( '5.19.1' );
	}

	public function test_default_builder_version_constant() {
		$this->assertSame( '5.19.1', D5::BUILDER_VERSION );
		$this->assertSame( '5.19.1', D5::builder_version() );
	}

	public function test_encode_matches_wordpress_serializer() {
		$a = array(
			'title'  => self::SPECIAL,
			'nested' => array( 'list' => array( 1, -2, 'x' ), 'flag' => true, 'none' => null ),
		);
		// WordPress 7.x escapes a backslash as \ where 6.x (and Divi/the Python
		// library, see tests/golden) write \\; both decode to the same value. Compare
		// the decoded value always, and the exact bytes once the backslash is out.
		$this->assertSame( json_decode( serialize_block_attributes( $a ), true ), json_decode( D5::encode_attrs( $a ), true ) );
		$no_backslash          = $a;
		$no_backslash['title'] = str_replace( '\\', '', self::SPECIAL );
		$this->assertSame( serialize_block_attributes( $no_backslash ), D5::encode_attrs( $no_backslash ) );

		$b      = D5::block( 'divi/text', $a, null, false );
		$parsed = parse_blocks( D5::serialize( $b ) );
		$this->assertSame( 'divi/text', $parsed[0]['blockName'] );
		$this->assertEquals( $a, $parsed[0]['attrs'] );
	}

	public function test_block_name_must_start_with_divi() {
		$this->expectException( InvalidArgumentException::class );
		new Block( 'core/paragraph', array() );
	}

	public function test_block_filters_null_children() {
		$child = D5::text( 'x' );
		$block = new Block( 'divi/group', array(), array( null, $child, null ) );
		$this->assertSame( array( $child ), $block->children );
		$this->assertNull( ( new Block( 'divi/text' ) )->children );
	}

	public function test_empty_object_stays_object() {
		$this->assertSame( '{"a":{},"b":[],"c":[{}]}', D5::encode_attrs( array( 'a' => new stdClass(), 'b' => array(), 'c' => array( new stdClass() ) ) ) );
		$this->assertSame(
			'{"module":{"advanced":{"htmlAttributes":{"desktop":{"value":{}}}}}}',
			D5::encode_attrs( D5::html_attrs() )
		);
		$this->assertSame( '{"module":{"decoration":{}}}', D5::encode_attrs( D5::module_deco( array() ) ) );
	}

	public function test_float_encoding_matches_python() {
		$cases = array(
			'1.5'                 => 1.5,
			'2.0'                 => 2.0,
			'1e-07'               => 1e-7,
			'0.0001'              => 0.0001,
			'1e+16'               => 1e16,
			'1234567890123456.0'  => 1234567890123456.0,
			'-0.0'                => -0.0,
			'0.1'                 => 0.1,
			'1.5e+300'            => 1.5e300,
			'123456789012345.67'  => 123456789012345.67,
			'5.960464477539063e-08' => 5.960464477539063e-08, // 2**-24: asymmetric rounding interval.
			'6.070840288205403e+82'  => 6.070840288205403e+82, // 0x5120000000000000.
		);
		foreach ( $cases as $expected => $float ) {
			$this->assertSame( (string) $expected, D5::encode_attrs( $float ), (string) $expected );
		}
	}

	public function test_unknown_option_is_rejected() {
		$this->expectException( InvalidArgumentException::class );
		D5::heading( 'x', array( 'levle' => 'h1' ) );
	}

	public function test_contact_form_generates_random_uuid_without_key() {
		$form = D5::contact_form();
		$id   = $form->attrs['module']['advanced']['uniqueId']['desktop']['value'];
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id );
		$this->assertNotSame( $id, D5::contact_form()->attrs['module']['advanced']['uniqueId']['desktop']['value'] );
	}

	public function test_contact_form_uuid5_is_stable() {
		// uuid.uuid5(uuid.NAMESPACE_URL, "https://example.com/contact") in Python.
		$form = D5::contact_form( array( 'unique_key' => 'https://example.com/contact' ) );
		$this->assertSame(
			'e215d50a-fd85-5564-947a-0632f4dea75c',
			$form->attrs['module']['advanced']['uniqueId']['desktop']['value']
		);
	}

	public function test_row_rejects_widths_that_do_not_fill() {
		$this->expectException( InvalidArgumentException::class );
		D5::row( D5::column( array( 'width' => '1_2' ) ), D5::column( array( 'width' => '1_3' ) ) );
	}

	public function test_row_requires_columns() {
		$this->expectException( InvalidArgumentException::class );
		D5::row( D5::text( 'x' ) );
	}

	public function test_global_ids_are_checked() {
		$this->expectException( InvalidArgumentException::class );
		D5::global_color( 'primary', '#000', 'Primary' );
	}

	public function test_unknown_breakpoint_is_rejected() {
		$this->expectException( InvalidArgumentException::class );
		D5::rv( 'a', null, null, array( 'watch' => 'b' ) );
	}

	public function test_d5_has_no_wordpress_dependency() {
		foreach ( array( 'D5.php', 'Block.php' ) as $file ) {
			$src = file_get_contents( dirname( __DIR__, 3 ) . '/includes/Divi/' . $file );
			$this->assertDoesNotMatchRegularExpression( '/\b(wp_[a-z_]+|esc_[a-z_]+|apply_filters|add_action|ABSPATH)\b/', $src, $file );
		}
	}

	/** @dataProvider loop_fields */
	public function test_loop_field( string $field, array $opts, string $name, array $settings ) {
		$token = D5::loop_field( $field, $opts );
		$this->assertStringStartsWith( '$variable(', $token );
		$this->assertStringEndsWith( ')$', $token );
		$this->assertSame(
			array(
				'type'  => 'content',
				'value' => array(
					'name'     => $name,
					'settings' => $settings,
				),
			),
			json_decode( substr( $token, 10, -2 ), true )
		);
	}

	public static function loop_fields(): array {
		$base = array( 'before' => '', 'after' => '', 'loop_position' => '' );
		return array(
			'title'         => array( 'title', array( 'before' => '<h3>', 'after' => '</h3>' ), 'loop_post_title', array( 'before' => '<h3>', 'after' => '</h3>', 'loop_position' => '' ) ),
			'excerpt'       => array( 'excerpt', array( 'words' => 20, 'read_more' => 'More' ), 'loop_post_excerpt', $base + array( 'words' => '20', 'read_more_label' => 'More' ) ),
			'excerpt bare'  => array( 'excerpt', array(), 'loop_post_excerpt', $base + array( 'words' => '', 'read_more_label' => '' ) ),
			'image'         => array( 'image', array(), 'loop_post_featured_image', array( 'loop_position' => '', 'thumbnail_size' => 'large' ) ),
			'image size'    => array( 'image', array( 'size' => 'full' ), 'loop_post_featured_image', array( 'loop_position' => '', 'thumbnail_size' => 'full' ) ),
			'link'          => array( 'link', array(), 'loop_post_link', $base ),
			'date'          => array( 'date', array(), 'loop_post_date', $base + array( 'date_format' => 'default', 'custom_date_format' => '' ) ),
			'date format'   => array( 'date', array( 'format' => 'd M Y' ), 'loop_post_date', $base + array( 'date_format' => 'custom', 'custom_date_format' => 'd M Y' ) ),
			'author'        => array( 'author', array(), 'loop_post_author', $base ),
			'terms'         => array( 'terms', array(), 'loop_post_terms', $base + array( 'taxonomy_type' => 'category', 'separator' => ', ', 'links' => 'off' ) ),
			'terms options' => array( 'terms', array( 'taxonomy' => 'post_tag', 'separator' => ' | ', 'links' => true ), 'loop_post_terms', $base + array( 'taxonomy_type' => 'post_tag', 'separator' => ' | ', 'links' => 'on' ) ),
			'custom'        => array( 'custom', array( 'key' => 'price' ), 'loop_post_meta_key_manual_custom_field', $base + array( 'select_loop_meta_key' => 'loop_post_meta_key_manual_custom_field_value', 'loop_meta_key' => 'price' ) ),
		);
	}

	/** @dataProvider bad_loop_fields */
	public function test_loop_field_refuses( string $field, array $opts, string $needle ) {
		$this->expectException( InvalidArgumentException::class );
		$this->expectExceptionMessage( $needle );
		D5::loop_field( $field, $opts );
	}

	public static function bad_loop_fields(): array {
		return array(
			'unknown field'  => array( 'price', array(), 'title, excerpt, image' ),
			'foreign option' => array( 'title', array( 'words' => 5 ), 'before, after' ),
			'image before'   => array( 'image', array( 'before' => 'x' ), 'size' ),
			'custom no key'  => array( 'custom', array(), 'key' ),
			'not a scalar'   => array( 'title', array( 'before' => array( 'x' ) ), 'before' ),
		);
	}
}
