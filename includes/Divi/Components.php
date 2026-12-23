<?php
/**
 * Divi components: global items of the Divi Library.
 *
 * @package WPDM
 */

namespace WPDM\Divi;

use WPDM\I18n\Languages;
use WPDM\Mcp\ToolError;
use WPDM\Tools\WordPress\PostContentWriter;

defined( 'ABSPATH' ) || exit;

/**
 * The originals and the posts that show them.
 *
 * An original is an `et_pb_layout` post with the term `global` in `scope`. Its content is one
 * block, or shortcodes when Divi 4 made it.
 */
final class Components {

	const POST_TYPE = 'et_pb_layout';

	const TYPES = array( 'section', 'row', 'module' );

	/** Statuses whose content visitors see, now or soon. */
	const VISIBLE = array( 'publish', 'future', 'private' );

	/** Posts listed for one component; the total counts all of them. */
	const MAX_POSTS = 50;

	/** How Divi 4 names a component, also inside the attributes of a Divi 5 block. */
	const SHORTCODE = '/\bglobal_module=(?:"|\\\\"|\\\\u0022|&quot;)(\d+)(?:"|\\\\"|\\\\u0022|&quot;)/';

	/**
	 * @param int $id Post id.
	 * @return array{id: int, title: string, type: string, block: string, status: string, content: string, map: array}|null
	 *         block is '' for a component in Divi 4 format. Null when it is not a component, or is
	 *         in the trash.
	 */
	public static function find( int $id ): ?array {
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ! $post instanceof \WP_Post || ! self::is_component( $post ) || 'trash' === $post->post_status ) {
			return null;
		}
		$root = self::root( $post->post_content );
		$type = get_the_terms( $post, 'layout_type' );
		$type = is_array( $type ) && in_array( $type[0]->slug, self::TYPES, true ) ? $type[0]->slug : self::type_of( $root['name'] ?? '' );
		return array(
			'id'      => $post->ID,
			'title'   => $post->post_title,
			'type'    => $type,
			'block'   => $root['name'] ?? '',
			'status'  => $post->post_status,
			'content' => $post->post_content,
			'map'     => self::map( $root ),
		);
	}

	public static function is_component( \WP_Post $post ): bool {
		return self::POST_TYPE === $post->post_type && taxonomy_exists( 'scope' ) && has_term( 'global', 'scope', $post );
	}

	/**
	 * Section, row or module.
	 *
	 * @param string $block Name of the main block.
	 * @return string
	 */
	public static function type_of( string $block ): string {
		return 'divi/section' === $block ? 'section' : ( 'divi/row' === $block ? 'row' : 'module' );
	}

	/**
	 * Every component that is not in the trash, by title.
	 *
	 * @return array[] As find() returns them.
	 */
	public static function all(): array {
		$ids = get_posts(
			array(
				'post_type'        => self::POST_TYPE,
				'post_status'      => array( 'publish', 'future', 'draft', 'pending', 'private' ),
				'numberposts'      => -1,
				'fields'           => 'ids',
				'orderby'          => array(
					'title' => 'ASC',
					'ID'    => 'ASC',
				),
				'suppress_filters' => true,
				'lang'             => '', // Polylang: every language.
				'tax_query'        => array( // phpcs:ignore WordPress.DB.SlowDBQuery
					array(
						'taxonomy' => 'scope',
						'field'    => 'slug',
						'terms'    => 'global',
					),
				),
			)
		);
		return array_values( array_filter( array_map( array( self::class, 'find' ), $ids ) ) );
	}

	/**
	 * Components that a page can show: published, in Divi 5 format.
	 *
	 * @return callable|null fn( int $id ): ?array as find(). Null without Divi.
	 */
	public static function lookup(): ?callable {
		if ( ! Env::divi_active() || ! post_type_exists( self::POST_TYPE ) ) {
			return null;
		}
		$cache = array();
		return static function ( int $id ) use ( &$cache ) {
			if ( ! array_key_exists( $id, $cache ) ) {
				$found        = self::find( $id );
				$cache[ $id ] = $found && 'publish' === $found['status'] && '' !== $found['block'] ? $found : null;
			}
			return $cache[ $id ];
		};
	}

	/**
	 * Posts that use each component.
	 *
	 * @return array<int, array[]> Component id => list of {id, title, type, status, own}; own: the
	 *         post has values of its own for it.
	 */
	public static function usage(): array {
		$refs  = array(); // Post id => { component id => own }.
		$maps  = array();
		$posts = ContentSearch::posts(
			array( '"globalModule"', 'global_module=' ),
			static function ( string $content, int $post_id ) use ( &$refs, &$maps ) {
				foreach ( self::references( $content ) as $ref ) {
					$id = $ref['id'];
					if ( ! isset( $maps[ $id ] ) ) {
						$maps[ $id ] = self::find( $id )['map'] ?? array();
					}
					$own                     = $ref['attrs'] && ComponentRef::own( $ref['attrs'], $maps[ $id ] );
					$refs[ $post_id ][ $id ] = $own || ! empty( $refs[ $post_id ][ $id ] );
				}
				return isset( $refs[ $post_id ] );
			}
		);
		$out   = array();
		foreach ( $posts as $post ) {
			foreach ( $refs[ $post['id'] ] as $id => $own ) {
				$out[ $id ][] = $post + array( 'own' => $own );
			}
		}
		return $out;
	}

	/**
	 * Published, scheduled and private posts that show a component, directly or through others.
	 *
	 * @param int $id Component id.
	 * @return array[] List of {id, title, type, status, own}.
	 */
	public static function shown_on( int $id ): array {
		$usage = self::usage();
		$queue = array( $id );
		$seen  = array( $id => true );
		$out   = array();
		while ( $queue ) {
			foreach ( $usage[ array_shift( $queue ) ] ?? array() as $post ) {
				if ( self::POST_TYPE === $post['type'] ) {
					if ( ! isset( $seen[ $post['id'] ] ) ) {
						$seen[ $post['id'] ] = true;
						$queue[]             = $post['id'];
					}
				} elseif ( in_array( $post['status'], self::VISIBLE, true ) && ! isset( $out[ $post['id'] ] ) ) {
					$out[ $post['id'] ] = $post;
				}
			}
		}
		return array_values( $out );
	}

	/**
	 * Does this content show a component, directly or through others?
	 *
	 * @param string $content Content.
	 * @param int    $id      Component id.
	 * @return bool
	 */
	public static function contains( string $content, int $id ): bool {
		$queue = array_column( self::references( $content ), 'id' );
		$seen  = array();
		while ( $queue ) {
			$next = array_shift( $queue );
			if ( $next === $id ) {
				return true;
			}
			if ( ! isset( $seen[ $next ] ) ) {
				$seen[ $next ] = true;
				$found         = self::find( $next );
				$queue         = array_merge( $queue, $found ? array_column( self::references( $found['content'] ), 'id' ) : array() );
			}
		}
		return false;
	}

	/**
	 * Components named in some content.
	 *
	 * @param string $content Content.
	 * @return array[] List of {id, attrs: \stdClass|null}; attrs is null for a Divi 4 shortcode.
	 */
	public static function references( string $content ): array {
		$out = array();
		if ( false !== strpos( $content, '"globalModule"' ) ) {
			foreach ( BlockScanner::scan( $content ) as $block ) {
				$attrs = null === $block['raw'] || false === strpos( $block['raw'], '"globalModule"' ) ? null : json_decode( $block['raw'] );
				$id    = $attrs instanceof \stdClass ? ( $attrs->globalModule ?? null ) : null;
				if ( is_scalar( $id ) && (int) $id > 0 ) {
					$out[] = array(
						'id'    => (int) $id,
						'attrs' => $attrs,
					);
				}
			}
		}
		if ( false !== strpos( $content, 'global_module=' ) && preg_match_all( self::SHORTCODE, $content, $m ) ) {
			foreach ( $m[1] as $id ) {
				$out[] = array(
					'id'    => (int) $id,
					'attrs' => null,
				);
			}
		}
		return $out;
	}

	/**
	 * The main block of a component.
	 *
	 * @param string $content Content.
	 * @return array|null BlockIndex node; null when there is none.
	 */
	public static function root( string $content ): ?array {
		try {
			$index = BlockIndex::parse( $content );
		} catch ( EditError $e ) {
			return null;
		}
		return $index->children_of( '' ) ? $index->node( '1' ) : null;
	}

	/**
	 * Own fields listed by a main block.
	 *
	 * @param array|null $root BlockIndex node.
	 * @return array List of {attrName, subName?}.
	 */
	private static function map( ?array $root ): array {
		$out = array();
		foreach ( $root ? (array) ( $root['attrs']->{ComponentRef::MAP} ?? array() ) : array() as $entry ) {
			$entry = (array) $entry;
			if ( is_string( $entry['attrName'] ?? null ) && ! in_array( '', explode( '.', $entry['attrName'] ), true ) ) {
				$out[] = $entry;
			}
		}
		return $out;
	}

	/**
	 * Language of a post, on a site with a language plugin.
	 *
	 * @param int $id Post id.
	 * @return string|null
	 */
	public static function language( int $id ): ?string {
		$languages = Languages::current();
		return $languages ? $languages->post_language( $id ) : null;
	}

	/**
	 * Components in another language than the page that will show them.
	 *
	 * @param int    $post_id Page.
	 * @param string $content New content.
	 * @param string $before  Old content: what was there already gives no warning.
	 * @return string[]
	 */
	public static function language_warnings( int $post_id, string $content, string $before = '' ): array {
		$out = array();
		$ids = array_diff( array_unique( array_column( self::references( $content ), 'id' ) ), array_column( self::references( $before ), 'id' ) );
		$own = $ids ? self::language( $post_id ) : null;
		foreach ( null === $own ? array() : $ids as $id ) {
			$language = self::language( $id );
			if ( null !== $language && $language !== $own ) {
				$out[] = 'component ' . $id . ' is in ' . $language . ' and the page is in ' . $own;
			}
		}
		return $out;
	}

	/**
	 * Refuse users who may not use the Divi Library.
	 *
	 * @return void
	 * @throws ToolError divi_not_active, forbidden.
	 */
	public static function check_can_use(): void {
		if ( null === self::lookup() ) {
			throw new ToolError( 'Divi 5 is not active on this site.', 'divi_not_active' );
		}
		self::check_role( 'divi_library', 'use the Divi Library' );
	}

	/**
	 * Refuse users who may not change the original of a component.
	 *
	 * @return void
	 * @throws ToolError divi_not_active, forbidden.
	 */
	public static function check_can_edit(): void {
		self::check_can_use();
		self::check_role( 'edit_global_library', 'edit global items' );
	}

	/**
	 * Refuse users who may not add a component.
	 *
	 * @return void
	 * @throws ToolError divi_not_active, forbidden.
	 */
	public static function check_can_create(): void {
		self::check_can_edit();
		$type = get_post_type_object( self::POST_TYPE );
		if ( ! current_user_can( $type->cap->create_posts ) || ! current_user_can( $type->cap->publish_posts ) ) {
			throw new ToolError( 'You are not allowed to publish items in the Divi Library.', 'forbidden' );
		}
	}

	/**
	 * Add a published component to the Divi Library. The caller checked the permissions, the
	 * markup and the name.
	 *
	 * @param string $name   Title.
	 * @param string $markup Its main block.
	 * @param string $block  Name of that block.
	 * @param string $width  regular or fullwidth.
	 * @return int Id.
	 * @throws ToolError create_failed. Nothing is left behind.
	 */
	public static function create( string $name, string $markup, string $block, string $width ): int {
		$type = self::type_of( $block );
		$meta = array(
			'_et_pb_use_builder'         => 'on',
			'_et_pb_use_divi_5'          => 'on',
			'_et_pb_built_for_post_type' => 'page',
		);
		if ( 'module' === $type ) {
			$meta['_et_pb_module_type'] = $block;
		}
		$post = array(
			'post_type'    => self::POST_TYPE,
			'post_status'  => 'publish',
			'post_title'   => $name,
			'post_content' => '<!-- wp:divi/placeholder -->' . $markup . '<!-- /wp:divi/placeholder -->',
			'meta_input'   => $meta,
		);
		$id   = PostContentWriter::without_kses(
			static function () use ( $post ) {
				return wp_insert_post( wp_slash( $post ), true );
			}
		);
		if ( is_wp_error( $id ) || ! $id ) {
			throw new ToolError( 'Could not create the component: ' . ( is_wp_error( $id ) ? $id->get_error_message() : 'unknown error' ), 'create_failed' );
		}
		foreach ( array(
			'scope'        => 'global',
			'layout_type'  => $type,
			'module_width' => $width,
		) as $taxonomy => $term ) {
			$set = wp_set_object_terms( $id, $term, $taxonomy );
			if ( is_wp_error( $set ) ) {
				wp_delete_post( $id, true );
				throw new ToolError( 'Could not create the component: ' . $set->get_error_message(), 'create_failed' );
			}
		}
		return (int) $id;
	}

	private static function check_role( string $permission, string $what ): void {
		if ( function_exists( 'et_pb_is_allowed' ) && ! et_pb_is_allowed( $permission ) ) {
			throw new ToolError( 'The Divi role editor does not allow this user to ' . $what . '.', 'forbidden' );
		}
	}

	private function __construct() {}
}
