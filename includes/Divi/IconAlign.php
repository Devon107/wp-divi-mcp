<?php
/**
 * Lines icons up with what is around them.
 *
 * @package WPDM
 */

namespace WPDM\Divi;

/**
 * Divi centers an Icon module that has no alignment of its own, even over text on the left. In a
 * vertical column or group this picks the side of the container, or of the text next to the icon.
 */
final class IconAlign {

	const ALIGN_PATH = 'icon.advanced.align.desktop.value';

	const SELF_PATH = 'module.decoration.sizing.desktop.value.alignSelf';

	/** Text alignment of a module. */
	const TEXT_PATH = 'module.advanced.text.text';

	const SIDES = array( 'left', 'center', 'right' );

	const CONTAINERS = array( 'divi/column', 'divi/column-inner', 'divi/group' );

	/**
	 * Align the icons that have no alignment, and make the alignment of texts work, in a tree of
	 * new blocks.
	 *
	 * @param Block[] $blocks Blocks; changed in place.
	 * @return void
	 */
	public static function apply( array $blocks ): void {
		foreach ( $blocks as $block ) {
			$children = (array) $block->children;
			self::apply( $children );
			if ( 'divi/text' === $block->name ) {
				self::fix_text( $block );
			}
			if ( ! in_array( $block->name, self::CONTAINERS, true ) ) {
				continue;
			}
			$nodes = array_map( array( self::class, 'node_of' ), $children );
			foreach ( $children as $i => $child ) {
				$side = self::missing_side( $nodes[ $i ], self::node_of( $block ), $nodes );
				if ( null === $side ) {
					continue;
				}
				if ( self::has_width( $nodes[ $i ]['attrs'] ) ) {
					// Aligning the content would push the symbol off the center of its box.
					$own = array( 'module' => array( 'decoration' => array( 'sizing' => D5::rv( array( 'alignSelf' => 'left' === $side ? 'flex-start' : 'flex-end' ) ) ) ) );
				} else {
					$own = array( 'icon' => array( 'advanced' => array( 'align' => D5::rv( $side ) ) ) );
				}
				$child->attrs = D5::merge( $child->attrs, $own );
			}
		}
	}

	/**
	 * Icons in block markup that will be centered while what is around them is not.
	 *
	 * @param string $content Block markup.
	 * @return string[] One warning per icon.
	 */
	public static function warnings( string $content ): array {
		try {
			$index = BlockIndex::parse( $content );
		} catch ( EditError $e ) {
			return array(); // The validator reports damaged markup.
		}
		$tree = array();
		foreach ( $index->nodes() as $node ) {
			if ( in_array( $node['name'], self::CONTAINERS, true ) ) {
				$tree[ $node['ref'] ] = self::indexed( $index, $node );
			}
		}
		$out = array();
		foreach ( $tree as $container ) {
			foreach ( $container['children'] as $child ) {
				$side = self::missing_side( $child, $container, $container['children'] );
				if ( null === $side ) {
					continue;
				}
				$line  = 1 + substr_count( $content, "\n", 0, $child['start'] );
				$fix   = self::has_width( $child['attrs'] )
					? self::SELF_PATH . ' to "' . ( 'left' === $side ? 'flex-start' : 'flex-end' ) . '"'
					: self::ALIGN_PATH . ' to "' . $side . '" (align in a layout tree)';
				$out[] = "content line {$line} divi/icon: Divi centers an icon without alignment, but its container or the text beside it is on the {$side}. Set {$fix}.";
			}
		}
		return $out;
	}

	/**
	 * Side an icon should be on, when nothing sets it and Divi's default is not that.
	 *
	 * @param array   $icon      Block: name, attrs, children.
	 * @param array   $container Block that holds it.
	 * @param array[] $siblings  All the blocks in the container.
	 * @return string|null left or right; null = leave it as it is.
	 */
	private static function missing_side( array $icon, array $container, array $siblings ): ?string {
		if ( 'divi/icon' !== $icon['name'] || self::is_aligned( $icon['attrs'] ) ) {
			return null;
		}
		$layout = AttrPath::get( $container['attrs'], 'module.decoration.layout.desktop.value' );
		$layout = $layout instanceof \stdClass ? $layout : new \stdClass();
		if ( ! in_array( $layout->display ?? 'flex', array( 'flex', 'block' ), true )
			|| 0 !== strpos( (string) ( $layout->flexDirection ?? 'column' ), 'column' ) ) {
			return null; // Beside its siblings: Divi's centering is vertical there.
		}
		$side = self::block_side( $layout ) ?? self::text_side( $siblings );
		return in_array( $side, array( 'left', 'right' ), true ) ? $side : null;
	}

	/**
	 * Where a vertical container puts its blocks.
	 *
	 * @param mixed $layout Its layout value.
	 * @return string|null null = it stretches them, so the alignment of the text decides.
	 */
	private static function block_side( $layout ): ?string {
		$sides = array(
			'flex-start' => 'left',
			'start'      => 'left',
			'center'     => 'center',
			'flex-end'   => 'right',
			'end'        => 'right',
		);
		$align = $layout instanceof \stdClass ? ( $layout->alignItems ?? null ) : null;
		return is_string( $align ) ? ( $sides[ $align ] ?? null ) : null;
	}

	/**
	 * Side of the first text among some blocks.
	 *
	 * @param array[] $nodes Blocks.
	 * @return string|null null when there is no text.
	 */
	private static function text_side( array $nodes ): ?string {
		foreach ( $nodes as $node ) {
			$attrs = $node['attrs'];
			if ( 'divi/heading' === $node['name'] || 'divi/text' === $node['name'] ) {
				$font = 'title.decoration.font.font';
				if ( 'divi/text' === $node['name'] ) {
					// A heading in the text has its own alignment. The one of the body font is not printed.
					$html = AttrPath::get( $attrs, 'content.innerContent.desktop.value' );
					$font = is_string( $html ) && preg_match( '/(?:<|\\\\u003c)(h[1-6]|p)\b/i', $html, $m ) && 'p' !== strtolower( $m[1] )
						? 'content.decoration.headingFont.' . strtolower( $m[1] ) . '.font'
						: null;
				}
				$side = null === $font ? null : AttrPath::get( $attrs, $font . '.desktop.value.textAlign' );
				$side = $side ?? AttrPath::get( $attrs, self::TEXT_PATH . '.desktop.value.orientation' );
				return is_string( $side ) && '' !== $side ? $side : 'left';
			}
			$side = self::text_side( $node['children'] );
			if ( null !== $side ) {
				return self::block_side( AttrPath::get( $attrs, 'module.decoration.layout.desktop.value' ) ) ?? $side;
			}
		}
		return null;
	}

	/**
	 * Divi does not print textAlign of the body font of a Text module: move it to the module's own
	 * text alignment, unless that is set.
	 *
	 * @param Block $block Text module, changed in place.
	 * @return void
	 */
	private static function fix_text( Block $block ): void {
		$fonts = $block->attrs['content']['decoration']['bodyFont']['body']['font'] ?? null;
		foreach ( is_array( $fonts ) ? $fonts : array() as $breakpoint => $states ) {
			$side = is_array( $states ) ? ( $states['value']['textAlign'] ?? null ) : null;
			if ( null === $side ) {
				continue;
			}
			unset( $block->attrs['content']['decoration']['bodyFont']['body']['font'][ $breakpoint ]['value']['textAlign'] );
			if ( ! isset( $block->attrs['module']['advanced']['text']['text'][ $breakpoint ]['value']['orientation'] ) ) {
				$block->attrs = D5::merge( $block->attrs, array( 'module' => array( 'advanced' => array( 'text' => array( 'text' => array( $breakpoint => array( 'value' => array( 'orientation' => $side ) ) ) ) ) ) ) );
			}
		}
	}

	private static function is_aligned( \stdClass $attrs ): bool {
		return isset( $attrs->modulePreset )
			|| null !== AttrPath::get( $attrs, 'icon.advanced.align' )
			|| null !== AttrPath::get( $attrs, self::SELF_PATH )
			|| null !== AttrPath::get( $attrs, 'module.decoration.sizing.desktop.value.alignment' );
	}

	private static function has_width( \stdClass $attrs ): bool {
		return null !== AttrPath::get( $attrs, 'module.decoration.sizing.desktop.value.width' );
	}

	private static function node_of( Block $block ): array {
		return array(
			'name'     => $block->name,
			'attrs'    => (object) json_decode( (string) json_encode( (object) $block->attrs ) ), // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
			'children' => array_map( array( self::class, 'node_of' ), (array) $block->children ),
		);
	}

	private static function indexed( BlockIndex $index, array $node ): array {
		$node['children'] = array();
		foreach ( $index->children_of( $node['ref'] ) as $ref ) {
			$node['children'][] = self::indexed( $index, $index->node( $ref ) );
		}
		return $node;
	}

	private function __construct() {}
}
