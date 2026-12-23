<?php
/**
 * divi_edit_layout.
 *
 * @package WPDM
 */

namespace WPDM\Tools\Divi;

use WPDM\Divi\AttrPath;
use WPDM\Divi\BlockIndex;
use WPDM\Divi\Components;
use WPDM\Divi\D5;
use WPDM\Divi\EditError;
use WPDM\Divi\IconAlign;
use WPDM\Divi\LayoutEditor;
use WPDM\Divi\LayoutInput;
use WPDM\Divi\Loops;
use WPDM\Divi\Presets;
use WPDM\Divi\Report;
use WPDM\Divi\Validator;
use WPDM\Mcp\Context;
use WPDM\Mcp\Tool;
use WPDM\Mcp\ToolError;
use WPDM\Tools\WordPress\PostContentWriter;
use WPDM\Tools\WordPress\PostSupport;

defined( 'ABSPATH' ) || exit;

/**
 * Change part of a page's Divi design; everything else stays byte for byte the same.
 */
final class EditLayout extends Tool {

	/** Errors listed in a validation_failed message. */
	const MAX_ERRORS = 20;

	public function name(): string {
		return 'divi_edit_layout';
	}

	public function description(): string {
		return 'Change part of a Divi 5 page without sending the rest: insert, update, move, duplicate or remove sections, rows and modules, set up loops, assign presets, and change or detach the components it shows. First call divi_inspect_page: it gives the ref of each block and content_hash (pass it as base_hash). All refs in a call mean the inspected content, and the operations apply all or nothing. Read divi://guide/editing (divi_get_reference) before the first use. The current content is backed up first (backup_id, undo with divi_restore_backup). Published, scheduled or private pages need confirm_published=true. Use this, not divi_apply_layout, to change an existing page.';
	}

	public function input_schema(): array {
		$string = array( 'type' => 'string' );
		return DiviSupport::schema(
			array_merge(
				array(
					'post_id'    => array(
						'type'        => 'integer',
						'minimum'     => 1,
						'description' => 'Page or post to change.',
					),
					'base_hash'  => array(
						'type'        => 'string',
						'description' => 'content_hash from divi_inspect_page or from the previous edit.',
					),
					'operations' => array(
						'type'        => 'array',
						'minItems'    => 1,
						'maxItems'    => LayoutEditor::MAX_OPERATIONS,
						'description' => 'insert: position, ref, layout or markup. update: ref, set and/or unset. move: ref, position, to. duplicate: ref, optional position and to. remove: ref. set_loop: ref, loop. set_preset: ref, preset, optional clear_styles. detach: ref of a component, which becomes an independent copy. On a component, update changes this page\'s own values.',
						'items'       => array(
							'type'                 => 'object',
							'properties'           => array(
								'op'       => array(
									'type' => 'string',
									'enum' => array_keys( LayoutEditor::FIELDS ),
								),
								'ref'      => array(
									'type'        => 'string',
									'description' => 'Block, e.g. "2.1.1.3". For insert: the block to insert next to or into.',
								),
								'position' => array(
									'type' => 'string',
									'enum' => LayoutEditor::POSITIONS,
								),
								'to'       => array(
									'type'        => 'string',
									'description' => 'Ref that position refers to.',
								),
								'layout'   => array(
									'type'        => 'object',
									'description' => 'Layout tree (divi://schema/layout) whose blocks are the new sections, rows or modules.',
								),
								'markup'   => $string,
								'set'      => array(
									'type'        => 'object',
									'description' => '{attribute path: value}, e.g. {"content.innerContent.desktop.value": "<p>Hi</p>"}. Replaces everything under the path.',
								),
								'unset'    => array(
									'type'  => 'array',
									'items' => $string,
								),
								'loop'     => array(
									'type'        => array( 'object', 'null' ),
									'description' => implode( ', ', Loops::FIELDS ) . '. null turns the loop off.',
								),
								'preset'   => array(
									'type'        => array( 'string', 'array', 'null' ),
									'items'       => $string,
									'description' => 'Preset id from divi_list_presets, or several. null = no preset.',
								),
								'clear_styles' => array(
									'type'        => 'boolean',
									'description' => 'Remove the module\'s own values that would hide the preset.',
								),
							),
							'required'             => array( 'op', 'ref' ),
							'additionalProperties' => false,
						),
					),
				),
				DiviSupport::apply_properties(),
				array(
					'dry_run'           => array(
						'type'        => 'boolean',
						'description' => 'Validate and report; change nothing. Default false.',
					),
					'confirm_published' => DiviSupport::confirm_property(),
				)
			),
			array( 'post_id', 'base_hash', 'operations' )
		);
	}

	public function destructive(): bool {
		return true;
	}

	public function execute( array $args, Context $ctx ): array {
		PostSupport::bind_user( $ctx );
		$args    = PostSupport::validate( $this->input_schema(), $args );
		$dry_run = ! empty( $args['dry_run'] );
		$post    = DiviSupport::editable_post( $args['post_id'] );
		DiviSupport::check_published( $post, ! empty( $args['confirm_published'] ) );

		$before = self::stored( $post->ID );
		self::check_hash( $before, $args['base_hash'], 'Nothing was changed.' );

		try {
			$originals = array(); // Components whose content went into the edit.
			$lookup    = Components::lookup();
			$editor    = new LayoutEditor(
				$before,
				array( self::class, 'clean_value' ),
				Presets::lookup(),
				static function ( int $id ) use ( $lookup, &$originals ) {
					$found = $lookup ? $lookup( $id ) : null;
					if ( $found ) {
						$originals[ $id ] = $found['content'];
					}
					return $found;
				}
			);
			$envelope = array(
				'global_colors'    => array(),
				'global_variables' => array(),
			);
			$images     = array();
			$notes      = array();
			$operations = self::resolve( $editor, BlockIndex::parse( $before ), $args['operations'], $envelope, $images, $notes );
			$edit       = $editor->apply( $operations );
		} catch ( EditError $e ) {
			throw new ToolError( $e->getMessage(), $e->error_code(), $e->data() );
		}
		LayoutInput::check_size( $edit['content'] );

		$checked  = self::validate( $before, $edit['content'], $envelope );
		$warnings = array_merge( $notes, $edit['warnings'], $checked['warnings'], Components::language_warnings( $post->ID, $edit['content'], $before ) );
		$plan     = DiviSupport::plan_assets( $envelope, $images, $args, $ctx );
		$lock     = self::lock_warning( $post->ID );
		if ( null !== $lock ) {
			$warnings[] = $lock;
		}
		$out = array(
			'ok'              => true,
			'post_id'         => $post->ID,
			'touched'         => $edit['touched'],
			'existing_errors' => $checked['existing_errors'],
		);

		if ( $dry_run ) {
			try {
				PostContentWriter::check( $edit['content'] );
			} catch ( ToolError $e ) {
				$warnings[] = 'applying will be refused: ' . $e->getMessage();
			}
			return array_merge(
				$out,
				array(
					'dry_run'          => true,
					'globals_preview'  => $plan['preview'],
					'images_to_upload' => count( $plan['embedded'] ) + count( $plan['external'] ),
					'images_skipped'   => $plan['skipped'],
					'content_bytes'    => strlen( $edit['content'] ),
					'warnings'         => array_merge( $warnings, $plan['warnings'] ),
				)
			);
		}

		PostContentWriter::check( $edit['content'] );
		$done      = DiviSupport::nothing_imported();
		$backup_id = null;
		$after     = $before;
		if ( $edit['content'] !== $before ) {
			$backup_id = DiviSupport::backup_post( $post->ID, $ctx, 'before_edit' );
			$step      = 'images';
			try {
				DiviSupport::import_assets( $plan, $done );
				$step    = 'write';
				$content = $edit['content'];
				if ( $done['uploaded'] ) {
					// Only the new blocks point to the imported copies; the rest of the page keeps its URLs.
					foreach ( $operations as $i => $op ) {
						if ( isset( $op['markup'] ) ) {
							$operations[ $i ]['markup'] = DiviSupport::rewrite_urls( $op['markup'], $done['uploaded'] );
						}
					}
					$content = $editor->apply( $operations )['content'];
				}
				foreach ( $originals as $id => $original ) {
					if ( self::stored( $id ) !== $original ) {
						throw new ToolError( 'Component ' . $id . ' changed during this edit, so the edit was not written. Try again.', 'content_changed' );
					}
				}
				self::check_hash( self::stored( $post->ID ), $args['base_hash'], 'This edit was not written; the page keeps that other change, so do not restore the backup.' );
				PostContentWriter::write( $post->ID, $content, false ); // Only the new parts were cleaned: the rest must not change.
			} catch ( \Throwable $e ) {
				throw DiviSupport::apply_failure( $e, $post->ID, $done['step'] ?? $step, $backup_id, $done['globals'], $done['uploaded'], false, '' );
			}
			$after = self::stored( $post->ID );
			if ( $after !== $content ) {
				$warnings[] = 'WordPress or a plugin changed the content while saving it (HTML filters, for example). Inspect the edited blocks.';
			}
		}

		return array_merge(
			$out,
			DiviSupport::links( $post->ID ),
			array(
				'content_hash'    => hash( 'sha256', $after ),
				'backup_id'       => $backup_id,
				'images_uploaded' => $done['uploaded'],
				'images_failed'   => $done['failed'],
				'images_skipped'  => $plan['skipped'],
				'globals'         => $done['globals'],
				'warnings'        => array_merge( $warnings, DiviSupport::asset_warnings( $plan, $done ) ),
			)
		);
	}

	/**
	 * Turn the operations into what LayoutEditor takes: layout trees become markup and loop
	 * fields become stored keys.
	 *
	 * @param LayoutEditor $editor     Editor of the current content.
	 * @param BlockIndex   $index      Blocks of the current content.
	 * @param array        $operations Operations as given.
	 * @param array        $envelope   Collects the globals of the new content.
	 * @param string[]     $images     Collects its image URLs.
	 * @param string[]     $notes      Collects warnings.
	 * @return array
	 * @throws ToolError With the operation index in data.operation.
	 */
	private static function resolve( LayoutEditor $editor, BlockIndex $index, array $operations, array &$envelope, array &$images, array &$notes ): array {
		if ( count( $operations ) > LayoutEditor::MAX_OPERATIONS ) {
			return $operations; // apply() refuses them.
		}
		foreach ( $operations as $i => $op ) {
			try {
				if ( ! is_array( $op ) || ! is_string( $op['ref'] ?? null ) ) {
					continue; // apply() names what is wrong.
				}
				if ( 'insert' === ( $op['op'] ?? null ) ) {
					$new = LayoutInput::fragment( $op, $editor->parent_for( $op ) );
					unset( $op['layout'] );
					$op['markup'] = PostContentWriter::clean( $new['markup'] );
					if ( $op['markup'] !== $new['markup'] ) {
						$notes[] = "operations[{$i}]: HTML that your account cannot save was changed or removed in the new blocks";
					}
					$images       = array_merge( $images, $new['images'] );
					foreach ( array_keys( $envelope ) as $key ) {
						foreach ( (array) ( $new['envelope'][ $key ] ?? array() ) as $global ) {
							if ( ! in_array( $global, $envelope[ $key ], true ) ) {
								$envelope[ $key ][] = $global;
							}
						}
					}
				} elseif ( 'set_loop' === ( $op['op'] ?? null ) && is_array( $op['loop'] ?? null ) ) {
					$types = array();
					foreach ( (array) AttrPath::get( $index->node( $op['ref'] )['attrs'], Loops::PATH . '.subTypes' ) as $type ) {
						if ( is_string( $type->value ?? null ) ) {
							$types[] = $type->value;
						}
					}
					$op['loop'] = Loops::from_input( $op['loop'], $types ? $types : array( 'post' ) );
				}
			} catch ( \Throwable $e ) {
				if ( ! $e instanceof ToolError && ! $e instanceof EditError ) {
					throw $e;
				}
				throw new ToolError( "operations[{$i}]: " . $e->getMessage(), $e->error_code(), array_merge( $e->data(), array( 'operation' => $i ) ) );
			}
			$operations[ $i ] = $op;
		}
		return $operations;
	}

	/**
	 * A new attribute value as the current user may save it.
	 *
	 * @param string $name  Block name.
	 * @param mixed  $value Value.
	 * @return mixed
	 */
	public static function clean_value( string $name, $value ) {
		if ( current_user_can( 'unfiltered_html' ) ) {
			return $value;
		}
		$markup = '<!-- wp:' . $name . ' ' . D5::encode_attrs( (object) array( 'v' => $value ) ) . ' /-->';
		return BlockIndex::parse( PostContentWriter::clean( $markup ) )->node( '1' )['attrs']->v;
	}

	/**
	 * Refuse errors the edit adds; count the ones the page already had.
	 *
	 * @param string $before   Content now.
	 * @param string $after    Content after the edit.
	 * @param array  $envelope Globals that come with the edit.
	 * @return array{existing_errors: int, warnings: string[]} warnings: only new ones.
	 * @throws ToolError validation_failed.
	 */
	private static function validate( string $before, string $after, array $envelope ): array {
		$site = LayoutInput::site_globals();
		$old  = Validator::validate_content( $before, null, false, $site );
		foreach ( $envelope['global_colors'] as $color ) {
			$site['colors'][] = (string) ( $color[0] ?? '' );
		}
		foreach ( $envelope['global_variables'] as $variable ) {
			$site['variables'][] = (string) ( $variable['id'] ?? '' );
		}
		$new    = Validator::validate_content( $after, null, false, $site );
		$errors = self::new_errors( $old, $new );
		if ( $errors ) {
			throw new ToolError(
				'This edit would add ' . count( $errors ) . ' validation error(s); nothing was changed. First: ' . $errors[0],
				'validation_failed',
				array( 'errors' => array_slice( $errors, 0, self::MAX_ERRORS ) )
			);
		}
		return array(
			'existing_errors' => count( $new->errors ),
			'warnings'        => array_merge(
				self::added( $old->warnings, $new->warnings ),
				self::added( IconAlign::warnings( $before ), IconAlign::warnings( $after ) ),
				self::added( Presets::missing_warnings( $before ), Presets::missing_warnings( $after ) )
			),
		);
	}

	/**
	 * Errors that are new, or that occur more often than before.
	 *
	 * @param Report $before Report of the content before the edit.
	 * @param Report $after  Report of the content after it.
	 * @return string[]
	 */
	public static function new_errors( Report $before, Report $after ): array {
		return self::added( $before->errors, $after->errors );
	}

	/**
	 * Messages in $after beyond those in $before. Line numbers do not count: they shift.
	 *
	 * @param string[] $before Messages.
	 * @param string[] $after  Messages.
	 * @return string[]
	 */
	private static function added( array $before, array $after ): array {
		$key  = static function ( $message ) {
			return preg_replace( '/\bline \d+/', 'line', $message );
		};
		$left = array_count_values( array_map( $key, $before ) );
		$out  = array();
		foreach ( $after as $message ) {
			$k = $key( $message );
			if ( empty( $left[ $k ] ) ) {
				$out[] = $message;
			} else {
				--$left[ $k ];
			}
		}
		return $out;
	}

	/**
	 * @param string $content Stored content.
	 * @param string $base    Hash the caller worked from.
	 * @param string $outcome What this means for the page.
	 * @return void
	 * @throws ToolError content_changed.
	 */
	private static function check_hash( string $content, string $base, string $outcome ): void {
		$hash = hash( 'sha256', $content );
		if ( ! hash_equals( $hash, strtolower( $base ) ) ) {
			throw new ToolError( 'The page changed since it was inspected (base_hash does not match). ' . $outcome . ' Call divi_inspect_page again: the refs may have changed too.', 'content_changed', array( 'content_hash' => $hash ) );
		}
	}

	private static function stored( int $post_id ): string {
		clean_post_cache( $post_id );
		return (string) get_post_field( 'post_content', $post_id, 'raw' );
	}

	/**
	 * @param int $post_id Post id.
	 * @return string|null Warning when another user has the post open.
	 */
	private static function lock_warning( int $post_id ): ?string {
		require_once ABSPATH . 'wp-admin/includes/post.php';
		$user = get_userdata( (int) wp_check_post_lock( $post_id ) );
		return $user ? $user->display_name . ' has this page open in the editor; saving there would overwrite this change. Ask them to close or reload it.' : null;
	}
}
