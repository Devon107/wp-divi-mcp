<?php
/**
 * divi_list_presets.
 *
 * @package WPDM
 */

namespace WPDM\Tools\Divi;

use WPDM\Divi\Presets;
use WPDM\Mcp\Context;
use WPDM\Mcp\Tool;
use WPDM\Mcp\ToolError;
use WPDM\Tools\WordPress\PostSupport;

defined( 'ABSPATH' ) || exit;

/**
 * The site's Divi presets, and where one of them is used.
 */
final class ListPresets extends Tool {

	public function name(): string {
		return 'divi_list_presets';
	}

	public function description(): string {
		return 'List the site\'s Divi presets (styles shared by many modules): id, name, module (or group, for option group presets), default, and presets_hash for divi_save_preset. With id: also its attributes and the pages, library items and Theme Builder layouts that use it. Use the ids as "preset" in a layout tree or in set_preset of divi_edit_layout.';
	}

	public function input_schema(): array {
		return DiviSupport::schema(
			array(
				'module' => array(
					'type'        => 'string',
					'description' => 'Only this module type, e.g. "divi/text".',
				),
				'id'     => array(
					'type'        => 'string',
					'description' => 'One preset, with its attributes and usage.',
				),
			)
		);
	}

	public function read_only(): bool {
		return true;
	}

	public function capability(): string {
		return 'edit_theme_options';
	}

	public function execute( array $args, Context $ctx ): array {
		PostSupport::bind_user( $ctx );
		$args = PostSupport::validate( $this->input_schema(), $args );
		$id   = $args['id'] ?? null;
		$out  = array(
			'presets_hash' => Presets::hash(),
			'presets'      => array(),
		);
		foreach ( Presets::all( Presets::read() ) as $found ) {
			if ( ( null !== $id && $found['id'] !== $id ) || ( isset( $args['module'] ) && ( 'module' !== $found['type'] || $found['owner'] !== $args['module'] ) ) ) {
				continue;
			}
			$row = array(
				'id'           => $found['id'],
				'name'         => (string) ( $found['item']['name'] ?? '' ),
				$found['type'] => $found['owner'],
				'default'      => $found['default'],
			);
			if ( 10 !== (int) ( $found['item']['priority'] ?? 10 ) ) {
				$row['priority'] = (int) $found['item']['priority']; // 10 when Divi has none.
			}
			if ( null !== $id ) {
				$row['attrs'] = (object) ( $found['item']['attrs'] ?? array() );
				$out['usage'] = Presets::usage( $id );
				if ( $found['default'] ) {
					$out['note'] = 'This is the default: it also styles every ' . $found['owner'] . ' that names no preset. Those are not counted in usage.';
				}
			}
			$out['presets'][] = $row;
		}
		if ( null !== $id && ! $out['presets'] ) {
			throw self::unknown( $id );
		}
		return $out;
	}

	/**
	 * @param string $id Preset id.
	 * @return ToolError
	 */
	public static function unknown( string $id ): ToolError {
		return new ToolError( 'There is no preset with id "' . $id . '" on this site. divi_list_presets gives the ids.', 'unknown_preset' );
	}
}
