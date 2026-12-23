<?php
/**
 * Ids that connect Divi interactions with the blocks they act on.
 *
 * Pure PHP, no WordPress dependency.
 *
 * @package WPDM
 */

namespace WPDM\Divi;

/**
 * A block that others act on has module.decoration.interactionTarget; one that acts has
 * interactionTrigger. The interactions name both as "et-interaction-target-{id}" and
 * "et-interaction-trigger-{id}".
 */
final class Interactions {

	/**
	 * Give a copied piece its own ids, as the Visual Builder does when it duplicates. Actions on
	 * blocks inside the piece follow; actions on blocks outside it stay.
	 *
	 * @param string $markup Balanced markup.
	 * @return string
	 * @throws EditError unsupported_content.
	 */
	public static function remap_ids( string $markup ): string {
		$nodes = BlockIndex::parse( $markup )->nodes();
		$ids   = array();
		foreach ( $nodes as $node ) {
			foreach ( array( 'target' => 'interactionTarget', 'trigger' => 'interactionTrigger' ) as $kind => $key ) {
				$id = AttrPath::get( $node['attrs'], 'module.decoration.' . $key );
				if ( is_string( $id ) && '' !== $id && ! isset( $ids[ $kind ][ $id ] ) ) {
					$ids[ $kind ][ $id ] = self::new_id();
				}
			}
			foreach ( self::actions( $node['attrs'] ) as $action ) {
				if ( preg_match( '/^et-interaction-trigger-([A-Za-z0-9-]+)$/', self::text( $action->triggerClass ?? null ), $m ) && ! isset( $ids['trigger'][ $m[1] ] ) ) {
					$ids['trigger'][ $m[1] ] = self::new_id();
				}
			}
		}
		if ( ! $ids ) {
			return $markup;
		}
		usort(
			$nodes,
			static function ( $a, $b ) {
				return $b['start'] <=> $a['start'];
			}
		);
		foreach ( $nodes as $node ) {
			$deco = AttrPath::get( $node['attrs'], 'module.decoration' );
			if ( ! $deco instanceof \stdClass ) {
				continue;
			}
			$old = D5::encode_attrs( $node['attrs'] );
			foreach ( array( 'target' => 'interactionTarget', 'trigger' => 'interactionTrigger' ) as $kind => $key ) {
				$id = self::text( $deco->{$key} ?? null );
				if ( isset( $ids[ $kind ][ $id ] ) ) {
					$deco->{$key} = $ids[ $kind ][ $id ];
				}
			}
			foreach ( self::actions( $node['attrs'] ) as $action ) {
				if ( isset( $action->id ) ) {
					$action->id = self::new_id();
				}
			}
			foreach ( array( 'interactions', 'inheritedInteractionTargets' ) as $key ) {
				if ( isset( $deco->{$key} ) ) {
					$deco->{$key} = self::replace( $deco->{$key}, $ids );
				}
			}
			$new = D5::encode_attrs( $node['attrs'] );
			if ( $new !== $old ) {
				$raw    = trim( (string) $node['raw'] );
				$markup = substr_replace( $markup, $new, strpos( $markup, $raw, $node['start'] ), strlen( $raw ) );
			}
		}
		return $markup;
	}

	/**
	 * @param \stdClass $attrs Attributes.
	 * @return \stdClass[] The interactions of a block.
	 */
	private static function actions( \stdClass $attrs ): array {
		$list = AttrPath::get( $attrs, 'module.decoration.interactions.desktop.value.interactions' );
		return array_filter(
			is_array( $list ) ? $list : array(),
			static function ( $action ) {
				return $action instanceof \stdClass;
			}
		);
	}

	/**
	 * Replace the class names of renewed ids in every string of a value.
	 *
	 * @param mixed $value Value.
	 * @param array $ids   Kind => old id => new id.
	 * @return mixed
	 */
	private static function replace( $value, array $ids ) {
		if ( is_string( $value ) ) {
			return preg_replace_callback(
				'/et-interaction-(target|trigger)-([A-Za-z0-9-]+)/',
				static function ( $m ) use ( $ids ) {
					return 'et-interaction-' . $m[1] . '-' . ( $ids[ $m[1] ][ $m[2] ] ?? $m[2] );
				},
				$value
			);
		}
		if ( $value instanceof \stdClass ) {
			foreach ( get_object_vars( $value ) as $key => $child ) {
				$value->{$key} = self::replace( $child, $ids );
			}
		} elseif ( is_array( $value ) ) {
			foreach ( $value as $key => $child ) {
				$value[ $key ] = self::replace( $child, $ids );
			}
		}
		return $value;
	}

	private static function text( $value ): string {
		return is_string( $value ) ? $value : '';
	}

	private static function new_id(): string {
		return substr( Loops::new_id(), strlen( 'loop-' ) );
	}

	private function __construct() {}
}
