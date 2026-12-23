<?php
/**
 * Divi 5 presets: read, find where they are used, save, restore.
 *
 * @package WPDM
 */

namespace WPDM\Divi;

use WPDM\Mcp\ToolError;

defined( 'ABSPATH' ) || exit;

/**
 * Wraps ET\Builder\Packages\GlobalData\GlobalPreset (checked with Divi 5.9.0 and 5.21.0).
 *
 * All presets are one option:
 *
 *     module > divi/text > default: "<id>", items > "<id>" > { id, name, attrs, styleAttrs, ... }
 *     group  > divi/font > default, items (option group presets: listed and kept, never written)
 *
 * Rules: one preset per write, on top of what is stored at that moment; the default of a module
 * type never changes; a backup before every write.
 */
final class Presets {

	/** Posts listed by usage(); the total counts all of them. */
	const MAX_POSTS = 50;

	/** Post types whose content nobody sees. */
	const HIDDEN_TYPES = array( 'revision', Backups::POST_TYPE );

	/** Section variants with their own presets but the settings of a section. */
	const SECTIONS = array( 'divi/fullwidth-section', 'divi/specialty-section' );

	/**
	 * All presets, as stored now: Divi's and WordPress' caches could hide another request's save.
	 *
	 * @return array{module: array, group: array}
	 * @throws ToolError divi_not_active.
	 */
	public static function read(): array {
		self::api();
		$option = self::option();
		wp_cache_delete( $option, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		$data = maybe_unserialize( get_option( $option, array() ) );
		$data = is_array( $data ) ? $data : array();
		$out  = array(
			'module' => is_array( $data['module'] ?? null ) ? $data['module'] : array(),
			'group'  => is_array( $data['group'] ?? null ) ? $data['group'] : array(),
		);
		return $out + $data;
	}

	/**
	 * Option that holds the presets: Divi names it after the active product (the Divi theme, Extra
	 * or the Divi Builder plugin).
	 */
	private static function option(): string {
		global $shortname;
		$product = function_exists( 'et_is_builder_plugin_active' ) && et_is_builder_plugin_active() ? 'divi_builder_plugin' : $shortname;
		return 'et_' . $product . '_builder_global_presets_d5';
	}

	/**
	 * A preset with its values in the format of this version of Divi, as Divi converts them when it
	 * uses the preset.
	 *
	 * @param array  $item   Preset.
	 * @param string $module Module type.
	 * @return array
	 */
	public static function up_to_date( array $item, string $module ): array {
		if ( ! class_exists( Env::MIGRATION ) ) {
			return $item;
		}
		$migration = call_user_func( array( Env::MIGRATION, 'get_instance' ) );
		if ( $migration->preset_item_needs_migration( $item ) ) {
			$item            = $migration->migrate_preset_item( $item, $module );
			$item['version'] = self::version();
		}
		return $item;
	}

	private static function version(): string {
		return defined( 'ET_BUILDER_VERSION' ) ? ET_BUILDER_VERSION : (string) Env::divi_version();
	}

	/**
	 * @return string Changes whenever any preset does.
	 */
	public static function hash(): string {
		return self::hash_of( self::read() );
	}

	/**
	 * @param string $id Preset id.
	 * @return array{type: string, owner: string, default: bool, item: array}|null
	 */
	public static function find( string $id ): ?array {
		foreach ( self::all( self::read() ) as $found ) {
			if ( $found['id'] === $id ) {
				unset( $found['id'] );
				return $found;
			}
		}
		return null;
	}

	/**
	 * Every preset of a catalog.
	 *
	 * @param array $data Result of read().
	 * @return array[] List of {id, type: module|group, owner, default, item}.
	 */
	public static function all( array $data ): array {
		$out = array();
		foreach ( array( 'module', 'group' ) as $type ) {
			foreach ( $data[ $type ] ?? array() as $owner => $set ) {
				foreach ( (array) ( $set['items'] ?? array() ) as $id => $item ) {
					$out[] = array(
						'id'      => (string) $id,
						'type'    => $type,
						'owner'   => (string) $owner,
						'default' => (string) ( $set['default'] ?? '' ) === (string) $id,
						'item'    => (array) $item,
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Divi's map of a module's settings (see PresetStyle).
	 *
	 * @param string $module Module name, e.g. "divi/text".
	 * @return array
	 * @throws ToolError unknown_module.
	 */
	public static function map( string $module ): array {
		self::api();
		$name = in_array( $module, self::SECTIONS, true ) ? 'divi/section' : $module;
		// Divi would give any registered block, such as core/paragraph, the settings for custom CSS.
		$map = 0 === strpos( $name, 'core/' ) ? array() : call_user_func( array( Env::CONVERSION, 'get_preset_attrs_mapping' ), $name );
		if ( ! $map ) {
			throw new ToolError( 'Divi has no module "' . $module . '", or it cannot have presets. Use a block name such as divi/text (divi_get_reference divi://modules/index).', 'unknown_module' );
		}
		return $map;
	}

	/**
	 * Module type whose presets a block uses. Divi keeps those of full width and specialty
	 * sections apart.
	 *
	 * @param string $name  Block name.
	 * @param array  $attrs Block attributes.
	 * @return string
	 */
	public static function owner( string $name, array $attrs ): string {
		$type = 'divi/section' === $name ? ( $attrs['module']['advanced']['type']['desktop']['value'] ?? '' ) : '';
		$name = is_string( $type ) && in_array( 'divi/' . $type . '-section', self::SECTIONS, true ) ? 'divi/' . $type . '-section' : $name;
		return $name;
	}

	/**
	 * Ids in a modulePreset or presetId value: a list, or one id in older content.
	 *
	 * @param mixed $value Value.
	 * @return string[]
	 */
	public static function ids( $value ): array {
		$out = array();
		foreach ( (array) $value as $id ) {
			if ( is_scalar( $id ) && ! in_array( (string) $id, array( '', 'default', '_initial' ), true ) ) {
				$out[] = (string) $id;
			}
		}
		return $out;
	}

	/**
	 * Preset ids given by a caller: one id or a list.
	 *
	 * @param mixed $value Value.
	 * @return string[] Empty when it is not that.
	 */
	public static function input( $value ): array {
		$list = is_string( $value ) ? array( $value ) : $value;
		if ( ! is_array( $list ) || array_values( $list ) !== $list ) {
			return array();
		}
		foreach ( $list as $id ) {
			if ( ! is_string( $id ) || '' === trim( $id ) ) {
				return array();
			}
		}
		return array_values( array_unique( $list ) );
	}

	/**
	 * Finds the attributes of module presets for LayoutTree and LayoutEditor.
	 *
	 * @return callable|null fn( string $module, string $id ): ?array. Null without Divi.
	 */
	public static function lookup(): ?callable {
		if ( ! Env::divi_active() || ! class_exists( Env::GLOBAL_PRESET ) ) {
			return null;
		}
		$data = null;
		return static function ( string $module, string $id ) use ( &$data ) {
			$data = $data ?? self::read();
			$item = $data['module'][ $module ]['items'][ $id ] ?? null;
			return is_array( $item ) ? (array) ( $item['attrs'] ?? array() ) : null;
		};
	}

	/**
	 * Presets that some content names and the site does not have, or has for another module type.
	 *
	 * @param string $content Block markup.
	 * @return string[] One warning per module and id. Empty without Divi.
	 */
	public static function missing_warnings( string $content ): array {
		if ( null === self::lookup() ) {
			return array();
		}
		$refs = self::references( $content );
		$site = array();
		foreach ( $refs ? self::all( self::read() ) : array() as $found ) {
			$site[ $found['type'] ][ $found['id'] ][] = $found['owner'];
		}
		$out = array();
		foreach ( $refs as $ref ) {
			$owners = $site[ $ref['type'] ][ $ref['id'] ] ?? array();
			$at     = 'content line ' . ( 1 + substr_count( $content, "\n", 0, $ref['start'] ) ) . ' ' . $ref['name'] . ': preset "' . $ref['id'] . '" ';
			if ( ! $owners ) {
				$out[] = $at . 'is not on this site';
			} elseif ( 'module' === $ref['type'] && '' !== $ref['owner'] && ! in_array( $ref['owner'], $owners, true ) ) {
				$out[] = $at . 'is for ' . $owners[0] . ', so it does nothing here';
			}
		}
		return $out;
	}

	/**
	 * Where a preset is named. A default preset also applies to modules that name none; those are
	 * not counted.
	 *
	 * @param string $id Preset id.
	 * @return array{total: int, posts: array[], presets: string[]} At most MAX_POSTS posts.
	 */
	public static function usage( string $id ): array {
		$posts = self::posts_with( $id );
		return array(
			'total'   => count( $posts ),
			'posts'   => array_slice( $posts, 0, self::MAX_POSTS ),
			'presets' => self::presets_with( $id ),
		);
	}

	/**
	 * @param string $id Preset id.
	 * @return string[] Ids of the presets that use it.
	 */
	private static function presets_with( string $id ): array {
		$presets = array();
		foreach ( self::all( self::read() ) as $found ) {
			$refs = array();
			array_walk_recursive(
				$found['item'],
				static function ( $value ) use ( &$refs ) {
					$refs[] = $value;
				}
			);
			if ( $found['id'] !== $id && in_array( $id, $refs, true ) ) {
				$presets[] = $found['id'];
			}
		}
		return $presets;
	}

	/**
	 * Why changing a preset needs the user's consent.
	 *
	 * @param string   $id   Preset id.
	 * @param string[] $seen Presets already looked at.
	 * @return string|null Null when nobody would see the change now.
	 */
	public static function needs_confirmation( string $id, array $seen = array() ): ?string {
		$found = self::find( $id );
		if ( $found && $found['default'] ) {
			return 'it is the default preset of ' . $found['owner'] . ', so it also styles every ' . $found['owner'] . ' without a preset';
		}
		$visible = array();
		foreach ( self::posts_with( $id ) as $post ) {
			if ( in_array( $post['status'], array( 'publish', 'future', 'private' ), true ) ) {
				$visible[] = '"' . $post['title'] . '" (' . $post['id'] . ')';
			}
		}
		if ( ! $visible ) {
			// Also visible through the presets that use this one.
			$seen[] = $id;
			foreach ( array_diff( self::presets_with( $id ), $seen ) as $parent ) {
				$reason = self::needs_confirmation( $parent, $seen );
				if ( null !== $reason ) {
					return 'preset ' . $parent . ' uses it, and ' . $reason;
				}
			}
			return null;
		}
		return count( $visible ) . ' published item(s) use it: ' . implode( ', ', array_slice( $visible, 0, 5 ) ) . ( count( $visible ) > 5 ? '...' : '' );
	}

	/**
	 * Preset as Divi stores it.
	 *
	 * @param array|null $current Preset to change, or null for a new one.
	 * @param string     $module  Module type.
	 * @param string     $name    Name.
	 * @param array      $attrs   All of its attributes.
	 * @return array
	 * @throws ToolError unknown_module.
	 */
	public static function build( ?array $current, string $module, string $name, array $attrs ): array {
		$now   = time();
		$parts = PresetStyle::update( $current ?? array(), $attrs, self::map( $module ) );
		$item  = array_merge(
			array(
				'id'         => wp_generate_uuid4(),
				'name'       => $name,
				'type'       => 'module',
				'moduleName' => $module,
				'version'    => self::version(),
				'created'    => $now,
				'updated'    => $now,
			),
			$current ?? array(),
			array(
				'name'    => $name,
				'updated' => $now,
			),
			$parts
		);
		foreach ( array_keys( $parts ) as $part ) {
			if ( ! $item[ $part ] ) {
				unset( $item[ $part ] );
			}
		}
		return $item;
	}

	/**
	 * Add or replace one module preset.
	 *
	 * @param array  $item      Result of build().
	 * @param string $base_hash hash() the change is based on.
	 * @param string $label     Connection label for the backup.
	 * @return array{backup_id: int, presets_hash: string, stored: array, warnings: string[]}
	 * @throws ToolError forbidden, presets_changed, backup_failed, presets_write_failed.
	 */
	public static function save( array $item, string $base_hash, string $label ): array {
		self::check_can_write();
		$data = self::read();
		self::check_hash( $data, $base_hash );
		$module = $item['moduleName'];
		$id     = $item['id'];
		$ready  = call_user_func(
			array( self::api(), 'prepare_data' ),
			array(
				'module' => array(
					array(
						'default' => '',
						'items'   => array( $item ),
					),
				),
			)
		)['module'][ $module ]['items'][ $id ] ?? null;
		if ( ! is_array( $ready ) ) {
			throw new ToolError( 'Divi did not accept the preset. Nothing was changed.', 'presets_write_failed' );
		}
		if ( ! isset( $data['module'][ $module ] ) ) {
			$data['module'][ $module ] = array(
				'default' => '',
				'items'   => array(),
			);
		}
		$data['module'][ $module ]['items'][ $id ] = $ready;

		$backup_id = self::write( $data, $base_hash, array(), $label );
		$stored    = self::find( $id )['item'];
		$warnings  = array();
		$paths     = array();
		foreach ( array( 'attrs', 'styleAttrs', 'renderAttrs' ) as $part ) {
			$paths = array_merge( $paths, PresetStyle::changes( $item[ $part ] ?? array(), $stored[ $part ] ?? array() ) );
		}
		if ( $paths ) {
			$warnings[] = 'Divi or a plugin changed these values while saving: ' . implode( ', ', array_unique( $paths ) );
		}
		if ( $stored['name'] !== $item['name'] ) {
			$warnings[] = 'the name was saved as "' . $stored['name'] . '"';
		}
		return array(
			'backup_id'    => $backup_id,
			'presets_hash' => self::hash(),
			'stored'       => $stored,
			'warnings'     => $warnings,
		);
	}

	/**
	 * Put back the presets and defaults of a backup. Presets created since then stay.
	 *
	 * @param array  $snapshot Result of read() at the time.
	 * @param bool   $confirm  The user agreed to change presets in use.
	 * @param string $label    Connection label for the backup.
	 * @return array{backup_id: int|null, restored: string[], kept: string[]}
	 * @throws ToolError invalid_backup, forbidden, preset_in_use, backup_failed, presets_write_failed.
	 */
	public static function restore( array $snapshot, bool $confirm, string $label ): array {
		if ( ! is_array( $snapshot['module'] ?? null ) || ! is_array( $snapshot['group'] ?? null ) ) {
			throw new ToolError( 'The backup does not hold presets.', 'invalid_backup' );
		}
		self::check_can_write();
		$now      = self::read();
		$data     = $now;
		$restored = array();
		$reasons  = array();
		$known    = array();
		foreach ( self::all( $snapshot ) as $old ) {
			$known[ $old['type'] . ' ' . $old['id'] ] = true;
			$current                                  = $now[ $old['type'] ][ $old['owner'] ]['items'][ $old['id'] ] ?? null;
			if ( $current === $old['item'] ) {
				continue;
			}
			$data[ $old['type'] ][ $old['owner'] ]['items'][ $old['id'] ] = $old['item'];
			$restored[] = $old['id'];
			$reason     = self::needs_confirmation( $old['id'] );
			if ( null !== $reason ) {
				$reasons[] = $old['id'] . ': ' . $reason;
			}
		}
		foreach ( array( 'module', 'group' ) as $type ) {
			foreach ( $snapshot[ $type ] as $owner => $set ) {
				$default = $set['default'] ?? '';
				if ( ( $now[ $type ][ $owner ]['default'] ?? '' ) !== $default ) {
					$reasons[] = 'the default preset of ' . $owner . ' would change';
				}
				$data[ $type ][ $owner ]['default'] = $default;
				if ( ! isset( $data[ $type ][ $owner ]['items'] ) ) {
					$data[ $type ][ $owner ]['items'] = array();
				}
			}
		}
		$kept = array();
		foreach ( self::all( $now ) as $current ) {
			if ( ! isset( $known[ $current['type'] . ' ' . $current['id'] ] ) ) {
				$kept[] = $current['id'];
			}
		}
		if ( $reasons && ! $confirm ) {
			throw new ToolError( 'Restoring these presets changes how the site looks at once (' . implode( '; ', $reasons ) . '). Ask the user, then pass confirm_in_use=true.', 'preset_in_use' );
		}
		return array(
			'backup_id' => $data === $now ? null : self::write( $data, self::hash_of( $now ), array( 'reason' => 'before_restore' ), $label ),
			'restored'  => $restored,
			'kept'      => $kept,
		);
	}

	/**
	 * Refuse users who may not change presets in Divi either.
	 *
	 * @return void
	 * @throws ToolError forbidden.
	 */
	public static function check_can_write(): void {
		self::api();
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			throw new ToolError( 'Changing Divi presets needs the edit_theme_options capability.', 'forbidden' );
		}
		if ( is_callable( array( Env::USER_ROLE, 'can_current_user_use_visual_builder' ) ) && ! call_user_func( array( Env::USER_ROLE, 'can_current_user_use_visual_builder' ) ) ) {
			throw new ToolError( 'The Divi role editor does not allow this user to use the Visual Builder, which changing presets needs.', 'forbidden' );
		}
	}

	/**
	 * @param array  $data Result of read().
	 * @param string $base Hash the caller worked from.
	 * @return void
	 * @throws ToolError presets_changed.
	 */
	public static function check_hash( array $data, string $base ): void {
		$hash = self::hash_of( $data );
		if ( ! hash_equals( $hash, strtolower( $base ) ) ) {
			throw new ToolError( 'The presets changed since they were read (presets_hash does not match). Nothing was changed. Call divi_list_presets again.', 'presets_changed', array( 'presets_hash' => $hash ) );
		}
	}

	// ----- internals ---------------------------------------------------------

	/**
	 * Back up what is stored and replace it, unless it changed since it was read.
	 *
	 * @param array  $data  New catalog.
	 * @param string $base  Hash of the catalog it was made from.
	 * @param array  $meta  Backup meta.
	 * @param string $label Connection label.
	 * @return int Backup id.
	 * @throws ToolError presets_changed, backup_failed, presets_write_failed.
	 */
	private static function write( array $data, string $base, array $meta, string $label ): int {
		$json = wp_json_encode( self::read() );
		if ( ! is_string( $json ) ) {
			throw new ToolError( 'The current presets cannot be backed up (they hold text that is not valid UTF-8). Nothing was changed.', 'backup_failed' );
		}
		$backup_id = Backups::save( 'presets', 0, $json, $meta, $label );
		self::check_hash( self::read(), $base );
		call_user_func( array( self::api(), 'save_data' ), $data );
		if ( self::read() !== $data ) {
			throw new ToolError( 'The presets were not stored as sent (the database or another plugin changed them). The presets from before are in backup ' . $backup_id . '; undo with divi_restore_backup.', 'presets_write_failed', array( 'backup_id' => $backup_id ) );
		}
		return $backup_id;
	}

	private static function hash_of( array $data ): string {
		return hash( 'sha256', serialize( $data ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Only hashed.
	}

	/**
	 * Posts whose modules name a preset, newest first.
	 *
	 * @param string $id Preset id.
	 * @return array[] List of {id, title, type, status}.
	 */
	private static function posts_with( string $id ): array {
		global $wpdb;
		// As the id is written inside the block attributes.
		$like = '%' . $wpdb->esc_like( substr( D5::encode_attrs( (object) array( 'v' => $id ) ), 5, -1 ) ) . '%';
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT ID, post_title, post_type, post_status FROM {$wpdb->posts} WHERE post_content LIKE %s AND post_type NOT IN (%s, %s) AND post_status <> 'auto-draft' ORDER BY ID DESC",
				array_merge( array( $like ), self::HIDDEN_TYPES )
			)
		);
		$out  = array();
		foreach ( $rows as $row ) {
			$content = (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $row->ID ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			foreach ( self::references( $content ) as $ref ) {
				if ( $ref['id'] === $id ) {
					$out[] = array(
						'id'     => (int) $row->ID,
						'title'  => $row->post_title,
						'type'   => $row->post_type,
						'status' => $row->post_status,
					);
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * Presets named by the blocks of some content.
	 *
	 * @param string $content Block markup.
	 * @return array[] List of {id, type: module|group, owner, name, start}; owner = module type.
	 */
	private static function references( string $content ): array {
		$out = array();
		if ( false === strpos( $content, 'Preset"' ) ) {
			return $out;
		}
		foreach ( BlockScanner::scan( $content ) as $block ) {
			$attrs = null === $block['raw'] ? null : json_decode( $block['raw'], true );
			if ( ! is_array( $attrs ) ) {
				continue;
			}
			$name = $block['name'];
			if ( 'divi/global-layout' === $name ) {
				// An instance of a component: the module and its own attributes are inside.
				$name = is_string( $attrs['blockName'] ?? null ) ? $attrs['blockName'] : '';
				while ( is_array( $attrs['localAttrs'] ?? null ) ) {
					$attrs = $attrs['localAttrs'];
				}
			}
			$found = array( 'module' => self::ids( $attrs['modulePreset'] ?? null ), 'group' => array() );
			foreach ( (array) ( $attrs['groupPreset'] ?? array() ) as $group ) {
				$found['group'] = array_merge( $found['group'], self::ids( is_array( $group ) ? ( $group['presetId'] ?? null ) : null ) );
			}
			foreach ( $found as $type => $ids ) {
				foreach ( $ids as $id ) {
					$out[] = array(
						'id'    => $id,
						'type'  => $type,
						'owner' => self::owner( $name, $attrs ),
						'name'  => $block['name'],
						'start' => $block['start'],
					);
				}
			}
		}
		return $out;
	}

	/**
	 * @return string GlobalPreset class name.
	 * @throws ToolError divi_not_active.
	 */
	private static function api(): string {
		if ( ! Env::divi_active() || ! class_exists( Env::GLOBAL_PRESET ) ) {
			throw new ToolError( 'Divi 5 is not active on this site.', 'divi_not_active' );
		}
		return Env::GLOBAL_PRESET;
	}

	private function __construct() {}
}
