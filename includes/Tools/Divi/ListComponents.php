<?php
/**
 * Tool: divi_list_components.
 *
 * @package WPDM
 */

namespace WPDM\Tools\Divi;

use WPDM\Divi\ComponentRef;
use WPDM\Divi\Components;
use WPDM\Mcp\Context;
use WPDM\Mcp\Tool;
use WPDM\Mcp\ToolError;
use WPDM\Tools\WordPress\PostSupport;

defined( 'ABSPATH' ) || exit;

/**
 * The site's components and where they are used.
 */
final class ListComponents extends Tool {

	public function name(): string {
		return 'divi_list_components';
	}

	public function description(): string {
		return 'List the site\'s Divi components (global sections, rows and modules of the Divi Library that many pages show): id, title, type, main block, status and how many posts use each. With id: also the fields a page may change, the posts that use it and the components that contain it. Use the id in {"component": {"id": ...}} of a layout tree. To change the original, use divi_inspect_page and divi_edit_layout with its id as post_id.';
	}

	public function input_schema(): array {
		return DiviSupport::schema(
			array(
				'id'   => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => 'One component, in detail.',
				),
				'type' => array(
					'type' => 'string',
					'enum' => Components::TYPES,
				),
			)
		);
	}

	public function read_only(): bool {
		return true;
	}

	public function capability(): string {
		return 'edit_posts';
	}

	public function execute( array $args, Context $ctx ): array {
		PostSupport::bind_user( $ctx );
		$args = PostSupport::validate( $this->input_schema(), $args );
		Components::check_can_use();
		$out = array();
		if ( isset( $args['id'] ) ) {
			$found = Components::find( $args['id'] );
			if ( ! $found ) {
				throw self::unknown( $args['id'] );
			}
			$usage = Components::usage( array( $found ) );
			$out[] = self::row( $found, $usage ) + self::detail( $found, $usage[ $found['id'] ] ?? array() );
		} else {
			$all   = Components::all();
			$usage = Components::usage( $all );
			foreach ( $all as $found ) {
				if ( ! isset( $args['type'] ) || $found['type'] === $args['type'] ) {
					$out[] = self::row( $found, $usage );
				}
			}
		}
		return array( 'components' => $out );
	}

	private static function row( array $found, array $usage ): array {
		$row = array(
			'id'      => $found['id'],
			'title'   => $found['title'],
			'type'    => $found['type'],
			'block'   => $found['block'],
			'status'  => $found['status'],
			'used_by' => count( $usage[ $found['id'] ] ?? array() ),
		);
		if ( '' === $found['block'] ) {
			$row['note'] = 'Divi 4 format: open and save it in the Visual Builder before using it here.';
		}
		if ( '' !== $found['block'] && ComponentRef::has_page_content( $found['content'] ) ) {
			$row['note'] = 'Each page has content of its own inside it: insert and detach it in the Visual Builder.';
		}
		$language = Components::language( $found['id'] );
		return null === $language ? $row : $row + array( 'language' => $language );
	}

	/**
	 * @param array   $found Component.
	 * @param array[] $posts Posts that use it.
	 * @return array
	 */
	private static function detail( array $found, array $posts ): array {
		$root   = Components::root( $found['content'] );
		$fields = array();
		foreach ( $found['map'] as $entry ) {
			$fields[] = array(
				'path'   => ComponentRef::fields( array( $entry ) )[0],
				// Without a list of own paths, own() reads every value of the field.
				'values' => (object) ComponentRef::own( (object) array( ComponentRef::VALUES => $root['attrs'] ), array( $entry ) ),
			);
		}
		$shown  = array();
		$inside = array();
		foreach ( $posts as $post ) {
			if ( ! current_user_can( 'read_post', $post['id'] ) ) {
				continue;
			}
			if ( count( $shown ) < Components::MAX_POSTS ) {
				$shown[] = array(
					'id'         => $post['id'],
					'title'      => $post['title'],
					'type'       => $post['type'],
					'status'     => $post['status'],
					'own_values' => $post['own'],
				);
			}
			if ( Components::POST_TYPE === $post['type'] && Components::find( $post['id'] ) ) {
				$inside[] = array(
					'id'    => $post['id'],
					'title' => $post['title'],
				);
			}
		}
		return array(
			'own_fields' => $fields,
			'usage'      => array(
				'total' => count( $posts ),
				'posts' => $shown,
			),
			'inside'     => $inside,
		);
	}

	/**
	 * @param int $id Id.
	 * @return ToolError
	 */
	public static function unknown( int $id ): ToolError {
		return new ToolError( 'There is no Divi component with id ' . $id . ' on this site. divi_list_components gives the ids.', 'unknown_component', array( 'id' => $id ) );
	}
}
