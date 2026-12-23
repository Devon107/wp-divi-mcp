<?php
/**
 * Divi loops: a section, row, column or group that repeats once per post.
 *
 * @package WPDM
 */

namespace WPDM\Divi;

/**
 * Reads and writes the loop settings of a block. Only from_input() needs WordPress.
 */
final class Loops {

	/** Where a block keeps its loop. */
	const PATH = 'module.advanced.loop.desktop.value';

	/** Where a pagination block names the loop it controls. */
	const TARGET_PATH = 'module.advanced.targetLoop.desktop.value';

	/** What makes the copies of a looped block go on to a new line. */
	const WRAP_PATH = 'module.decoration.layout.desktop.value.flexWrap';

	const ORDER_BY = array( 'date', 'modified', 'title', 'name', 'ID', 'author', 'menu_order', 'comment_count', 'parent', 'rand', 'none' );

	const ORDER = array(
		'asc'        => 'ascending',
		'ascending'  => 'ascending',
		'desc'       => 'descending',
		'descending' => 'descending',
	);

	const FIELDS = array( 'post_type', 'per_page', 'offset', 'order_by', 'order', 'include_terms', 'exclude_terms', 'include_posts', 'exclude_posts', 'exclude_current' );

	/**
	 * Does this block repeat?
	 *
	 * @param \stdClass $attrs Block attributes.
	 * @return bool
	 */
	public static function is_on( \stdClass $attrs ): bool {
		$loop = AttrPath::get( $attrs, self::PATH );
		return $loop instanceof \stdClass && 'on' === ( $loop->enable ?? null );
	}

	/**
	 * Parent of a looped block whose copies would all share one line: a flex row that does not wrap.
	 *
	 * @param BlockIndex $index Blocks.
	 * @param array      $node  Block.
	 * @return string|null Ref of the parent; null = no loop, or no such problem.
	 */
	public static function crowded_row( BlockIndex $index, array $node ): ?string {
		if ( '' === $node['parent'] || ! self::is_on( $node['attrs'] ) ) {
			return null;
		}
		$parent  = $index->node( $node['parent'] );
		$layout  = AttrPath::get( $parent['attrs'], 'module.decoration.layout.desktop.value' );
		$display = $layout->display ?? ( in_array( $parent['name'], array( 'divi/row', 'divi/row-inner' ), true ) ? 'flex' : 'block' );
		$wraps   = 0 === strpos( (string) ( $layout->flexWrap ?? '' ), 'wrap' ) || 0 === strpos( (string) ( $layout->flexDirection ?? '' ), 'column' );
		return 'flex' !== $display || $wraps ? null : $parent['ref'];
	}

	/**
	 * Turn a loop on, or change some of its settings. Every other setting stays.
	 *
	 * @param \stdClass|null $current  Loop as stored, if any.
	 * @param array          $settings Settings in stored keys, from from_input().
	 * @param callable       $new_id   Returns a new loop id.
	 * @return \stdClass
	 * @throws EditError unsupported_content for a loop that is not over posts.
	 */
	public static function merge( ?\stdClass $current, array $settings, callable $new_id ): \stdClass {
		self::refuse_other_kinds( $current );
		$loop = $current ? clone $current : new \stdClass();
		if ( 'on' !== ( $loop->enable ?? null ) ) {
			$loop->enable    = 'on';
			$loop->loopId    = $loop->loopId ?? $new_id();
			$loop->queryType = $loop->queryType ?? 'post_types';
			$loop->subTypes  = $loop->subTypes ?? array( self::option( 'post', 'Posts' ) );
		} elseif ( ! isset( $loop->loopId ) ) {
			$loop->loopId = $new_id();
		}
		foreach ( $settings as $key => $value ) {
			$loop->{$key} = $value;
		}
		return $loop;
	}

	/**
	 * @param \stdClass|null $loop Loop as stored.
	 * @return void
	 * @throws EditError unsupported_content.
	 */
	public static function refuse_other_kinds( ?\stdClass $loop ): void {
		$kind = $loop->queryType ?? 'post_types';
		if ( 'post_types' !== $kind && 'post_type' !== $kind ) {
			throw new EditError( 'this block has a loop over ' . ( is_string( $kind ) ? $kind : 'something else' ) . ', not over posts. set_loop only handles posts; use update on ' . self::PATH . ' to change it.', 'unsupported_content' );
		}
	}

	public static function new_id(): string {
		$id = 'loop-';
		for ( $i = 0; $i < 10; $i++ ) {
			$id .= 'abcdefghijklmnopqrstuvwxyz0123456789'[ random_int( 0, 35 ) ];
		}
		return $id;
	}

	/**
	 * Give the loops defined in a copied piece their own ids. References to them inside the
	 * piece follow; references to other loops stay.
	 *
	 * @param string   $markup Balanced markup.
	 * @param callable $new_id Returns a new loop id.
	 * @return string
	 * @throws EditError unsupported_content.
	 */
	public static function remap_ids( string $markup, callable $new_id ): string {
		$ids = array();
		foreach ( BlockIndex::parse( $markup )->nodes() as $node ) {
			$id = AttrPath::get( $node['attrs'], self::PATH . '.loopId' );
			if ( is_string( $id ) && '' !== $id && ! isset( $ids[ $id ] ) ) {
				$ids[ $id ] = $new_id();
			}
		}
		if ( ! $ids ) {
			return $markup;
		}
		// Keys inside a text value have escaped quotes, so they do not match.
		return preg_replace_callback(
			'/(?<!\\\\)"(?:loopId"\s*:|targetLoop"\s*:\s*\{\s*"desktop"\s*:\s*\{\s*"value"\s*:)\s*"\K[^"\\\\]*(?=")/',
			static function ( $m ) use ( $ids ) {
				return $ids[ $m[0] ] ?? $m[0];
			},
			$markup
		);
	}

	/**
	 * Convert the fields of set_loop to stored keys, checked against this site.
	 *
	 * @param array    $loop          Fields.
	 * @param string[] $current_types Post types the loop has now, for when post_type is not given.
	 * @return array Stored key => value; only the given fields.
	 * @throws EditError invalid_argument naming the field.
	 */
	public static function from_input( array $loop, array $current_types ): array {
		foreach ( array_keys( $loop ) as $field ) {
			if ( ! in_array( $field, self::FIELDS, true ) ) {
				throw self::error( (string) $field, 'unknown field. Allowed: ' . implode( ', ', self::FIELDS ) );
			}
		}
		$out   = array();
		$types = $current_types;
		if ( isset( $loop['post_type'] ) ) {
			$out['subTypes'] = self::post_types( $loop['post_type'] );
			$types           = array_column( $out['subTypes'], 'value' );
		}
		if ( isset( $loop['per_page'] ) ) {
			$out['postPerPage'] = self::number( 'per_page', $loop['per_page'], 1, 100 );
		}
		if ( isset( $loop['offset'] ) ) {
			$out['postOffset'] = self::number( 'offset', $loop['offset'], 0, 10000 );
		}
		if ( isset( $loop['order_by'] ) ) {
			if ( ! in_array( $loop['order_by'], self::ORDER_BY, true ) ) {
				throw self::error( 'order_by', 'expected one of ' . implode( ', ', self::ORDER_BY ) );
			}
			$out['orderBy'] = $loop['order_by'];
		}
		if ( isset( $loop['order'] ) ) {
			if ( ! is_string( $loop['order'] ) || ! isset( self::ORDER[ $loop['order'] ] ) ) {
				throw self::error( 'order', 'expected asc or desc' );
			}
			$out['order'] = self::ORDER[ $loop['order'] ];
		}
		foreach ( array(
			'include_terms' => 'includePostWithSpecificTerms',
			'exclude_terms' => 'excludePostWithSpecificTerms',
		) as $field => $key ) {
			if ( isset( $loop[ $field ] ) ) {
				$out[ $key ] = self::terms( $field, $loop[ $field ], $types );
			}
		}
		foreach ( array(
			'include_posts' => 'includeSpecificPosts',
			'exclude_posts' => 'excludeSpecificPosts',
		) as $field => $key ) {
			if ( isset( $loop[ $field ] ) ) {
				$out[ $key ] = self::posts( $field, $loop[ $field ] );
			}
		}
		if ( isset( $loop['exclude_current'] ) ) {
			if ( ! is_bool( $loop['exclude_current'] ) ) {
				throw self::error( 'exclude_current', 'expected true or false' );
			}
			$out['excludeCurrentPost'] = $loop['exclude_current'] ? 'on' : 'off';
		}
		return $out;
	}

	/**
	 * @param mixed $value String or list.
	 * @return array[]
	 * @throws EditError invalid_argument.
	 */
	private static function post_types( $value ): array {
		$allowed = get_post_types( array( 'public' => true ), 'objects' );
		unset( $allowed['attachment'] );
		$out = array();
		foreach ( is_array( $value ) ? $value : array( $value ) as $name ) {
			if ( ! is_string( $name ) || ! isset( $allowed[ $name ] ) ) {
				throw self::error( 'post_type', '"' . ( is_scalar( $name ) ? $name : gettype( $name ) ) . '" is not a public post type of this site. Available: ' . implode( ', ', array_keys( $allowed ) ) );
			}
			$out[] = self::option( $name, $allowed[ $name ]->labels->name );
		}
		if ( ! $out ) {
			throw self::error( 'post_type', 'give at least one post type' );
		}
		return $out;
	}

	private static function number( string $field, $value, int $min, int $max ): string {
		$number = filter_var( $value, FILTER_VALIDATE_INT );
		if ( is_bool( $value ) || false === $number || $number < $min || $number > $max ) {
			throw self::error( $field, "expected a whole number from {$min} to {$max}" );
		}
		return (string) $number;
	}

	/**
	 * @param string   $field Field.
	 * @param mixed    $value {taxonomy: [ids or slugs]}; empty clears the filter.
	 * @param string[] $types Post types of the loop.
	 * @return array[]
	 * @throws EditError invalid_argument.
	 */
	private static function terms( string $field, $value, array $types ): array {
		if ( ! is_array( $value ) || ( $value && D5::is_list( $value ) ) ) {
			throw self::error( $field, 'expected an object {taxonomy: [term ids or slugs]}' );
		}
		$out = array();
		foreach ( $value as $taxonomy => $terms ) {
			$at     = $field . '.' . $taxonomy;
			$object = get_taxonomy( (string) $taxonomy );
			if ( ! $object || ! array_intersect( $types, $object->object_type ) ) {
				throw self::error( $at, 'not a taxonomy of ' . implode( ', ', $types ) );
			}
			$options = array();
			foreach ( is_array( $terms ) ? $terms : array( $terms ) as $ref ) {
				$term = is_int( $ref ) ? get_term( $ref, $object->name ) : ( is_string( $ref ) ? get_term_by( 'slug', $ref, $object->name ) : null );
				if ( ! $term instanceof \WP_Term && is_string( $ref ) && ctype_digit( $ref ) ) {
					$term = get_term( (int) $ref, $object->name );
				}
				if ( ! $term instanceof \WP_Term ) {
					throw self::error( $at, 'there is no term "' . ( is_scalar( $ref ) ? $ref : gettype( $ref ) ) . '"' );
				}
				$options[] = self::option( (string) $term->term_id, self::plain( $term->name ) );
			}
			if ( $options ) {
				$out[] = array(
					'categoryId'      => $object->name,
					'categoryName'    => $object->labels->name,
					'selectedOptions' => $options,
				);
			}
		}
		return $out;
	}

	/**
	 * @param string $field Field.
	 * @param mixed  $value List of post ids; empty clears the filter.
	 * @return array[]
	 * @throws EditError invalid_argument.
	 */
	private static function posts( string $field, $value ): array {
		if ( ! is_array( $value ) ) {
			throw self::error( $field, 'expected a list of post ids' );
		}
		$out = array();
		foreach ( $value as $id ) {
			$post = is_int( $id ) || ( is_string( $id ) && ctype_digit( $id ) ) ? get_post( (int) $id ) : null;
			if ( ! $post || (int) $id < 1 || 'publish' !== $post->post_status ) {
				throw self::error( $field, 'there is no published post with id ' . ( is_scalar( $id ) ? $id : gettype( $id ) ) );
			}
			$out[] = self::option( (string) $post->ID, self::plain( $post->post_title ) );
		}
		return $out;
	}

	private static function plain( string $text ): string {
		return html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
	}

	private static function option( string $value, string $label ): array {
		return array(
			'value' => $value,
			'label' => $label,
		);
	}

	private static function error( string $field, string $why ): EditError {
		return new EditError( 'loop.' . $field . ': ' . $why . '.', 'invalid_argument' );
	}

	private function __construct() {}
}
