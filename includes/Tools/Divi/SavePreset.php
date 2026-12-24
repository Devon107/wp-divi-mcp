<?php
/**
 * divi_save_preset.
 *
 * @package WPDM
 */

namespace WPDM\Tools\Divi;

use WPDM\Divi\AttrPath;
use WPDM\Divi\BlockIndex;
use WPDM\Divi\EditError;
use WPDM\Divi\Env;
use WPDM\Divi\LayoutError;
use WPDM\Divi\LayoutTree;
use WPDM\Divi\Presets;
use WPDM\Divi\PresetStyle;
use WPDM\Mcp\Context;
use WPDM\Mcp\Tool;
use WPDM\Mcp\ToolError;
use WPDM\Tools\WordPress\PostSupport;

defined( 'ABSPATH' ) || exit;

/**
 * Create a module preset, or change one.
 */
final class SavePreset extends Tool {

	/** Attributes of a block that say nothing about its content, so nobody misses them. */
	const NOT_REPORTED = '/\A(?:builderVersion|modulePreset|groupPreset)(?:\.|\z)/';

	public function name(): string {
		return 'divi_save_preset';
	}

	public function description(): string {
		return 'Create a Divi preset (a style shared by many modules) from an existing module (from) or from scratch (module + set), or change one (id). Only style is stored, never text, links or images. Changing a preset restyles every module that uses it, so one that is the default or is used by published content needs confirm_in_use=true. All presets are backed up first (backup_id, undo with divi_restore_backup). Read divi://guide/presets (divi_get_reference) before the first use. To use a preset, see set_preset in divi_edit_layout.';
	}

	public function input_schema(): array {
		$string = array( 'type' => 'string' );
		return DiviSupport::schema(
			array(
				'id'             => array(
					'type'        => 'string',
					'description' => 'Preset to change. Leave out to create one.',
				),
				'name'           => array(
					'type'        => 'string',
					'description' => 'Required for a new preset; unique per module type.',
				),
				'from'           => array(
					'type'                 => 'object',
					'description'          => 'Take the style of this module (ref and content_hash from divi_inspect_page). With id, it replaces the style of the preset.',
					'properties'           => array(
						'post_id'   => array( 'type' => 'integer' ),
						'ref'       => $string,
						'base_hash' => $string,
					),
					'required'             => array( 'post_id', 'ref', 'base_hash' ),
					'additionalProperties' => false,
				),
				'module'         => array(
					'type'        => 'string',
					'description' => 'Module type of a preset written from scratch, e.g. "divi/text".',
				),
				'set'            => array(
					'type'        => 'object',
					'description' => '{attribute path: value}, as in update of divi_edit_layout; applied after from.',
				),
				'unset'          => array(
					'type'        => 'array',
					'items'       => $string,
					'description' => 'Paths to remove.',
				),
				'presets_hash'   => array(
					'type'        => 'string',
					'description' => 'From divi_list_presets. Required with id.',
				),
				'dry_run'        => array(
					'type'        => 'boolean',
					'description' => 'Report only; change nothing. Default false.',
				),
				'confirm_in_use' => self::confirm_property(),
			)
		);
	}

	/**
	 * @return array
	 */
	public static function confirm_property(): array {
		return array(
			'type'        => 'boolean',
			'description' => 'Required (true) to change a preset that is the default or that published content uses: the change is visible at once. Ask the user first.',
		);
	}

	public function destructive(): bool {
		return true;
	}

	public function capability(): string {
		return 'edit_theme_options';
	}

	public function execute( array $args, Context $ctx ): array {
		PostSupport::bind_user( $ctx );
		$args = PostSupport::validate( $this->input_schema(), $args );
		Presets::check_can_write();
		try {
			return self::run( $args, $ctx );
		} catch ( EditError $e ) {
			throw new ToolError( $e->getMessage(), $e->error_code(), $e->data() );
		} catch ( LayoutError $e ) {
			throw self::argument( $e->getMessage() );
		}
	}

	/**
	 * @param array   $args Validated arguments.
	 * @param Context $ctx  Context.
	 * @return array
	 */
	private static function run( array $args, Context $ctx ): array {
		$found   = self::target( $args );
		$current = $found['item'] ?? null;
		$source  = isset( $args['from'] ) ? self::source( $args['from'] ) : null;
		$module  = $found['owner'] ?? $source['module'] ?? $args['module'] ?? '';
		foreach ( array( $args['module'] ?? null, $source['module'] ?? null ) as $other ) {
			if ( null !== $other && $other !== $module ) {
				throw self::argument( 'the preset is for ' . $module . ', not for ' . $other );
			}
		}
		$map      = Presets::map( $module );
		$current  = $current ? Presets::up_to_date( $current, $module ) : null;
		$name     = self::preset_name( $args['name'] ?? $current['name'] ?? '', $module, $args['id'] ?? null, isset( $args['name'] ) );
		$warnings = array();
		$left_out = array();
		$attrs    = (array) ( $current['attrs'] ?? array() );
		if ( $source ) {
			$split    = PresetStyle::split( $source['attrs'], $map );
			$left_out = array_values( preg_grep( self::NOT_REPORTED, $split['left_out'], PREG_GREP_INVERT ) );
			// What Divi keeps in the preset and is not style stays.
			$attrs = PresetStyle::without( $attrs, PresetStyle::paths( PresetStyle::split( $attrs, $map )['attrs'] ) );
			$attrs = array_replace_recursive( $attrs, $split['attrs'] );
		}
		$attrs = self::change( $attrs, $args['set'] ?? array(), $args['unset'] ?? array(), $map, $warnings );
		if ( ! PresetStyle::paths( $attrs ) ) {
			throw self::argument( $source ? 'that module has no style of its own to save' : 'the preset would have no style' );
		}

		$item    = Presets::build( $current, $module, $name, $attrs );
		$changed = PresetStyle::changes( (array) ( $current['attrs'] ?? array() ), $attrs );
		if ( $current && $changed && empty( $args['confirm_in_use'] ) ) {
			$reason = Presets::needs_confirmation( $item['id'] );
			if ( null !== $reason ) {
				$reason = 'Changing preset "' . $name . '" is visible at once: ' . $reason . '. Ask the user, then pass confirm_in_use=true.';
				if ( empty( $args['dry_run'] ) ) {
					throw new ToolError( $reason, 'preset_in_use', array( 'id' => $item['id'] ) );
				}
				$warnings[] = $reason;
			}
		}
		$overridden = self::overridden( $item );
		if ( $overridden ) {
			$warnings[] = 'the default option group presets of this site win over the preset in: ' . implode( ', ', $overridden );
		}

		$out = array(
			'ok'       => true,
			'id'       => $item['id'],
			'name'     => $name,
			'module'   => $module,
			'created'  => ! $current,
			'changed'  => $changed,
			'left_out' => $left_out,
		);
		if ( ! empty( $args['dry_run'] ) ) {
			if ( ! $current ) {
				unset( $out['id'] ); // A new preset gets its id when it is saved.
			}
			return $out + array(
				'dry_run'  => true,
				'attrs'    => $attrs,
				'warnings' => $warnings,
			);
		}
		if ( $current && ! $changed && $name === $current['name'] ) {
			return $out + array(
				'presets_hash' => Presets::hash(),
				'backup_id'    => null,
				'warnings'     => $warnings,
			);
		}
		$done = Presets::save( $item, $args['presets_hash'] ?? Presets::hash(), (string) ( $ctx->connection['label'] ?? '' ) );
		return $out + array(
			'presets_hash' => $done['presets_hash'],
			'backup_id'    => $done['backup_id'],
			'warnings'     => array_merge( $warnings, $done['warnings'] ),
			'next'         => ( $source && ! $current ? 'The source module did not change. To make it use the preset: divi_edit_layout with {"op": "set_preset", "ref": "' . $args['from']['ref'] . '", "preset": "' . $item['id'] . '", "clear_styles": true}. ' : '' )
				. 'Ask the user to reload any open Visual Builder: saving presets there would undo this change.',
		);
	}

	/**
	 * The preset to change, or null for a new one.
	 *
	 * @param array $args Arguments.
	 * @return array|null Result of Presets::find().
	 * @throws ToolError invalid_argument, presets_changed, unknown_preset, not_supported.
	 */
	private static function target( array $args ): ?array {
		if ( isset( $args['presets_hash'] ) ) {
			Presets::check_hash( Presets::read(), $args['presets_hash'] );
		}
		if ( ! isset( $args['id'] ) ) {
			if ( ! isset( $args['from'] ) && empty( $args['set'] ) ) {
				throw self::argument( 'a new preset needs from (a module to copy the style of) or module and set' );
			}
			if ( ! isset( $args['from'] ) && ! isset( $args['module'] ) ) {
				throw self::argument( 'say which module type the preset is for, e.g. module="divi/text"' );
			}
			return null;
		}
		if ( ! isset( $args['presets_hash'] ) ) {
			throw self::argument( 'changing a preset needs presets_hash from divi_list_presets' );
		}
		if ( ! isset( $args['from'] ) && empty( $args['set'] ) && empty( $args['unset'] ) && ! isset( $args['name'] ) ) {
			throw self::argument( 'nothing to change: give set, unset, from or name' );
		}
		$found = Presets::find( $args['id'] );
		if ( null === $found ) {
			throw ListPresets::unknown( $args['id'] );
		}
		if ( 'module' !== $found['type'] ) {
			throw new ToolError( 'Preset "' . $args['id'] . '" is an option group preset (' . $found['owner'] . '); change those in the Visual Builder.', 'not_supported' );
		}
		return $found;
	}

	/**
	 * Module type and attributes of a module, with the style of the presets it uses.
	 *
	 * @param array $from {post_id, ref, base_hash}.
	 * @return array{module: string, attrs: array}
	 * @throws ToolError invalid_argument, content_changed, component_instance, unsupported_content.
	 */
	private static function source( array $from ): array {
		$unknown = array_diff( array_keys( $from ), array( 'post_id', 'ref', 'base_hash' ) );
		if ( $unknown || ! is_int( $from['post_id'] ?? null ) || ! is_string( $from['ref'] ?? null ) || ! is_string( $from['base_hash'] ?? null ) ) {
			throw self::argument( 'from needs post_id (a number), ref and base_hash, and nothing else' );
		}
		$post = DiviSupport::editable_post( $from['post_id'] );
		clean_post_cache( $post->ID );
		$content = (string) get_post_field( 'post_content', $post->ID, 'raw' );
		$hash    = hash( 'sha256', $content );
		if ( ! hash_equals( $hash, strtolower( $from['base_hash'] ) ) ) {
			throw new ToolError( 'The page changed since it was inspected (from.base_hash does not match). Nothing was changed. Call divi_inspect_page again: the refs may have changed too.', 'content_changed', array( 'content_hash' => $hash ) );
		}
		$node = BlockIndex::parse( $content )->node( $from['ref'] );
		if ( $node['component'] ) {
			throw new ToolError( 'Block ' . $node['ref'] . ' is an instance of a Divi component (global item); its style belongs to the component.', 'component_instance' );
		}
		$attrs  = self::shown_attrs( $content, $node );
		$module = Presets::owner( $node['name'], $attrs );
		$data   = Presets::read();
		$items  = $data['module'][ $module ]['items'] ?? array();
		$used   = Presets::ids( $attrs['modulePreset'] ?? null );
		$used   = $used ? $used : Presets::ids( $data['module'][ $module ]['default'] ?? null );
		$groups = array( $attrs['groupPreset'] ?? array() );
		foreach ( $used as $id ) {
			$groups[] = $items[ $id ]['groupPresets'] ?? array();
			if ( isset( $items[ $id ] ) ) {
				$data['module'][ $module ]['items'][ $id ] = Presets::up_to_date( $items[ $id ], $module );
			}
		}
		foreach ( $groups as $group ) {
			foreach ( (array) $group as $entry ) {
				if ( Presets::ids( is_array( $entry ) ? ( $entry['presetId'] ?? null ) : null ) ) {
					throw new ToolError( 'Block ' . $node['ref'] . ' uses option group presets (typography, border and so on), and their style cannot be copied into a module preset. Create this preset in the Visual Builder, or choose a module without them.', 'unsupported_content' );
				}
			}
		}
		if ( $used ) {
			$attrs = call_user_func(
				array( Env::GLOBAL_PRESET, 'get_merged_attrs' ),
				array(
					'moduleName'  => $node['name'],
					'moduleAttrs' => $attrs,
					'allData'     => array( 'group' => array() ) + $data,
				)
			);
		}
		return array(
			'module' => $module,
			'attrs'  => $attrs,
		);
	}

	/**
	 * Attributes of a module as Divi shows them: it converts the values of pages saved by an older
	 * version each time, and a preset with those values would not be converted.
	 *
	 * @param string $content Content of the page.
	 * @param array  $node    The module, from BlockIndex.
	 * @return array
	 * @throws ToolError unsupported_content.
	 */
	private static function shown_attrs( string $content, array $node ): array {
		if ( class_exists( Env::MIGRATION ) ) {
			$index = BlockIndex::parse( $content );
			$shown = BlockIndex::parse( call_user_func( array( Env::MIGRATION, 'get_instance' ) )->migrate_content_block( $content ) );
			if ( array_column( $index->nodes(), 'name', 'ref' ) !== array_column( $shown->nodes(), 'name', 'ref' ) ) {
				throw new ToolError( 'This page was saved by an older Divi, which now shows it with another structure. Open and save it in the Visual Builder, then try again.', 'unsupported_content' );
			}
			$node = $shown->node( $node['ref'] );
		}
		return (array) json_decode( (string) $node['raw'], true );
	}

	/**
	 * @param mixed       $name   Name.
	 * @param string      $module Module type.
	 * @param string|null $id     The preset itself.
	 * @param bool        $given  Whether the name was given now.
	 * @return string
	 * @throws ToolError invalid_argument, duplicate_name.
	 */
	private static function preset_name( $name, string $module, ?string $id, bool $given ): string {
		$name = $given ? trim( sanitize_text_field( (string) $name ) ) : (string) $name;
		if ( ! $given && null !== $id ) {
			return $name;
		}
		if ( '' === $name ) {
			throw self::argument( 'a preset needs a name' );
		}
		foreach ( Presets::all( Presets::read() ) as $other ) {
			if ( 'module' === $other['type'] && $other['owner'] === $module && $other['id'] !== $id && mb_strtolower( trim( (string) ( $other['item']['name'] ?? '' ) ) ) === mb_strtolower( $name ) ) {
				throw new ToolError( 'There is already a ' . $module . ' preset named "' . $name . '" (id ' . $other['id'] . '). Change that one, or choose another name.', 'duplicate_name', array( 'id' => $other['id'] ) );
			}
		}
		return $name;
	}

	/**
	 * Apply set and unset. What Divi keeps in the preset and is not style stays, also below the
	 * paths given.
	 *
	 * @param array    $attrs    Attributes.
	 * @param array    $set      {path: value}.
	 * @param array    $unset    Paths.
	 * @param array    $map      Divi's map of the module.
	 * @param string[] $warnings Collects warnings.
	 * @return array
	 * @throws ToolError invalid_argument.
	 * @throws EditError invalid_argument.
	 */
	private static function change( array $attrs, array $set, array $unset, array $map, array &$warnings ): array {
		AttrPath::check_list( $set, $unset );
		$node = json_decode( (string) wp_json_encode( (object) $attrs ) );
		$kept = array();
		foreach ( PresetStyle::split( $attrs, $map )['left_out'] as $path ) {
			$kept[ $path ] = AttrPath::get( $node, $path );
		}
		foreach ( $set as $path => $value ) {
			$path  = (string) $path;
			$value = LayoutTree::resolve_value( $value, 'set.' . $path );
			$new   = new \stdClass();
			AttrPath::set( $new, $path, $value );
			$bad = PresetStyle::split( self::arrays( $new ), $map )['left_out'];
			if ( $bad ) {
				throw self::argument( 'a preset holds only style, and Divi does not list this as style of the module: ' . implode( ', ', $bad ) );
			}
			AttrPath::set( $node, $path, $value );
		}
		foreach ( AttrPath::last_first( $unset ) as $path ) {
			if ( ! AttrPath::unset( $node, $path ) ) {
				$warnings[] = 'the preset has no ' . $path . ' to unset';
			}
		}
		$node = json_decode( (string) wp_json_encode( $node ) ); // The new values can be PHP arrays.
		foreach ( $kept as $path => $value ) {
			if ( null === AttrPath::get( $node, $path ) ) {
				AttrPath::set( $node, $path, $value );
				$warnings[] = $path . ' is not style, so the preset keeps it';
			}
		}
		return self::arrays( $node );
	}

	/**
	 * Values of the preset that a module using it would not show, by Divi's own rules.
	 *
	 * @param array $item Preset.
	 * @return string[] Paths.
	 */
	private static function overridden( array $item ): array {
		$data = Presets::read();
		if ( ! array_filter( array_column( $data['group'], 'default' ) ) ) {
			return array();
		}
		$module                                   = $item['moduleName'];
		$data['module'][ $module ]['items'][ $item['id'] ] = $item;
		$merged = call_user_func(
			array( Env::GLOBAL_PRESET, 'get_merged_attrs' ),
			array(
				'moduleName'  => $module,
				'moduleAttrs' => array( 'modulePreset' => array( $item['id'] ) ),
				'allData'     => $data,
				'presetOnly'  => true,
			)
		);
		return array_values( array_intersect( PresetStyle::changes( $item['attrs'], $merged ), PresetStyle::paths( $item['attrs'] ) ) );
	}

	private static function arrays( \stdClass $attrs ): array {
		return (array) json_decode( (string) wp_json_encode( $attrs ), true );
	}

	private static function argument( string $message ): ToolError {
		return new ToolError( ucfirst( $message ) . '.', 'invalid_argument' );
	}
}
