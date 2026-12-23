<?php
/**
 * Tests for Loops::from_input() (set_loop fields checked against the site).
 *
 * @package WPDM
 */

use WPDM\Divi\EditError;
use WPDM\Divi\Loops;

class LoopsSiteTest extends WP_UnitTestCase {

	/** @var int */
	private $news;

	/** @var int */
	private $post;

	/** @var int */
	private $draft;

	public function set_up() {
		parent::set_up();
		$this->news  = self::factory()->category->create( array( 'name' => 'News & more', 'slug' => 'news' ) );
		$this->post  = self::factory()->post->create( array( 'post_title' => 'Hello' ) );
		$this->draft = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		register_post_type( 'wpdm_event', array( 'public' => true, 'label' => 'Events' ) );
		register_post_type( 'wpdm_hidden', array( 'public' => false ) );
	}

	public function tear_down() {
		unregister_post_type( 'wpdm_event' );
		unregister_post_type( 'wpdm_hidden' );
		parent::tear_down();
	}

	public function test_all_fields() {
		$terms = array(
			array(
				'categoryId'      => 'category',
				'categoryName'    => 'Categories',
				'selectedOptions' => array( array( 'value' => (string) $this->news, 'label' => 'News & more' ) ),
			),
		);
		$this->assertSame(
			array(
				'subTypes'                     => array( array( 'value' => 'post', 'label' => 'Posts' ), array( 'value' => 'wpdm_event', 'label' => 'Events' ) ),
				'postPerPage'                  => '8',
				'postOffset'                   => '0',
				'orderBy'                      => 'title',
				'order'                        => 'ascending',
				'includePostWithSpecificTerms' => $terms,
				'excludePostWithSpecificTerms' => $terms,
				'includeSpecificPosts'         => array( array( 'value' => (string) $this->post, 'label' => 'Hello' ) ),
				'excludeSpecificPosts'         => array(),
				'excludeCurrentPost'           => 'on',
			),
			Loops::from_input(
				array(
					'post_type'       => array( 'post', 'wpdm_event' ),
					'per_page'        => 8,
					'offset'          => 0,
					'order_by'        => 'title',
					'order'           => 'asc',
					'include_terms'   => array( 'category' => array( 'news' ) ),
					'exclude_terms'   => array( 'category' => array( $this->news ) ),
					'include_posts'   => array( $this->post ),
					'exclude_posts'   => array(),
					'exclude_current' => true,
				),
				array()
			)
		);
		$this->assertSame( array(), Loops::from_input( array(), array( 'post' ) ) );
		$this->assertSame( array( 'order' => 'descending' ), Loops::from_input( array( 'order' => 'descending' ), array( 'post' ) ) );
		$this->assertSame( array( 'includePostWithSpecificTerms' => array() ), Loops::from_input( array( 'include_terms' => array() ), array( 'post' ) ) );
	}

	/** @dataProvider bad */
	public function test_refusals( array $loop, string $field, array $types = array( 'post' ) ) {
		array_walk_recursive(
			$loop,
			function ( &$v ) {
				$v = 'DRAFT' === $v ? $this->draft : $v;
			}
		);
		try {
			Loops::from_input( $loop, $types );
		} catch ( EditError $e ) {
			$this->assertSame( 'invalid_argument', $e->error_code() );
			$this->assertStringContainsString( 'loop.' . $field, $e->getMessage() );
			return;
		}
		$this->fail( 'accepted' );
	}

	public static function bad(): array {
		return array(
			'per_page 0'       => array( array( 'per_page' => 0 ), 'per_page' ),
			'per_page 101'     => array( array( 'per_page' => 101 ), 'per_page' ),
			'per_page text'    => array( array( 'per_page' => 'many' ), 'per_page' ),
			'offset'           => array( array( 'offset' => 10001 ), 'offset' ),
			'unknown type'     => array( array( 'post_type' => 'nope' ), 'post_type' ),
			'hidden type'      => array( array( 'post_type' => 'wpdm_hidden' ), 'post_type' ),
			'attachment'       => array( array( 'post_type' => 'attachment' ), 'post_type' ),
			'no type'          => array( array( 'post_type' => array() ), 'post_type' ),
			'unknown term'     => array( array( 'include_terms' => array( 'category' => array( 'nope' ) ) ), 'include_terms.category' ),
			'unknown term id'  => array( array( 'include_terms' => array( 'category' => array( 999999 ) ) ), 'include_terms.category' ),
			'unknown taxonomy' => array( array( 'exclude_terms' => array( 'nope' => array( 1 ) ) ), 'exclude_terms.nope' ),
			'foreign taxonomy' => array( array( 'include_terms' => array( 'category' => array( 'news' ) ) ), 'include_terms.category', array( 'wpdm_event' ) ),
			'foreign, new type' => array( array( 'post_type' => 'wpdm_event', 'include_terms' => array( 'category' => array( 'news' ) ) ), 'include_terms.category' ),
			'terms as a list'  => array( array( 'include_terms' => array( 'news' ) ), 'include_terms' ),
			'draft'            => array( array( 'include_posts' => array( 'DRAFT' ) ), 'include_posts' ),
			'missing post'     => array( array( 'exclude_posts' => array( 999999 ) ), 'exclude_posts' ),
			'order_by'         => array( array( 'order_by' => 'price' ), 'order_by' ),
			'order'            => array( array( 'order' => 'up' ), 'order' ),
			'exclude_current'  => array( array( 'exclude_current' => 'maybe' ), 'exclude_current' ),
			'unknown field'    => array( array( 'limit' => 3 ), 'limit' ),
		);
	}
}
