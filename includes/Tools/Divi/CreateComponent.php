<?php
/**
 * Tool: divi_create_component.
 *
 * @package WPDM
 */

namespace WPDM\Tools\Divi;

use WPDM\Divi\BlockIndex;
use WPDM\Divi\ComponentRef;
use WPDM\Divi\Components;
use WPDM\Divi\EditError;
use WPDM\Divi\Env;
use WPDM\I18n\Languages;
use WPDM\Mcp\Context;
use WPDM\Mcp\Tool;
use WPDM\Mcp\ToolError;
use WPDM\Tools\WordPress\PostContentWriter;
use WPDM\Tools\WordPress\PostSupport;

defined( 'ABSPATH' ) || exit;

/**
 * Turn a section, row or module of a page into a component.
 */
final class CreateComponent extends Tool {

	/** Blocks that hold modules. Anything else holds its own items. */
	const HOLDERS = array( 'divi/section', 'divi/column', 'divi/column-inner', 'divi/group' );

	public function name(): string {
		return 'divi_create_component';
	}

	public function description(): string {
		return 'Turn a section, row or module of a page into a Divi component (a global item of the Divi Library that many pages can show). The page then shows the component in place of that block and looks the same; with replace=false the page does not change. The page is backed up first (backup_id, undo with divi_restore_backup). All pages show the same content: only Divi can choose fields that each page may change. Read divi://guide/components (divi_get_reference) before the first use.';
	}

	public function input_schema(): array {
		return DiviSupport::schema(
			array(
				'name'              => array(
					'type'        => 'string',
					'description' => 'Title in the Divi Library. No other component may have it.',
				),
				'from'              => array(
					'type'                 => 'object',
					'description'          => 'The block, from divi_inspect_page.',
					'properties'           => array(
						'post_id'   => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'ref'       => array( 'type' => 'string' ),
						'base_hash' => array(
							'type'        => 'string',
							'description' => 'content_hash of that page.',
						),
					),
					'required'             => array( 'post_id', 'ref', 'base_hash' ),
					'additionalProperties' => false,
				),
				'replace'           => array(
					'type'        => 'boolean',
					'description' => 'Show the component in place of the block. Default true.',
				),
				'dry_run'           => array(
					'type'        => 'boolean',
					'description' => 'Check and report; change nothing. Default false.',
				),
				'confirm_published' => DiviSupport::confirm_property(),
			),
			array( 'name', 'from' )
		);
	}

	public function capability(): string {
		return 'edit_posts';
	}

	public function execute( array $args, Context $ctx ): array {
		PostSupport::bind_user( $ctx );
		$args = PostSupport::validate( $this->input_schema(), $args );
		Components::check_can_create();
		$from    = self::from( $args['from'] );
		$replace = $args['replace'] ?? true;
		$post    = DiviSupport::editable_post( $from['post_id'] );
		if ( $replace && Components::is_component( $post ) ) {
			throw new ToolError( 'Post ' . $post->ID . ' is itself a component, and this tool does not put one component inside another. Pass replace=false to create the new one and leave this one as it is.', 'unsupported_content' );
		}
		if ( $replace ) {
			DiviSupport::check_published( $post, ! empty( $args['confirm_published'] ) );
		}
		$before = DiviSupport::stored( $post->ID );
		DiviSupport::check_hash( $before, $from['base_hash'], 'Nothing was changed.' );

		try {
			$index = BlockIndex::parse( $before );
			$node  = $index->node( $from['ref'] );
			self::check_block( $index, $node );
		} catch ( EditError $e ) {
			throw new ToolError( $e->getMessage(), $e->error_code(), $e->data() );
		}
		$name  = self::name_for( $args['name'] );
		$bytes = substr( $before, $node['start'], $node['end'] - $node['start'] );
		PostContentWriter::check( $replace ? $before : $bytes );

		$out      = array(
			'ok'        => true,
			'component' => array(
				'id'    => null,
				'title' => $name,
				'type'  => Components::type_of( $node['name'] ),
				'block' => $node['name'],
			),
			'post_id'   => $post->ID,
			'replaced'  => $replace,
		);
		$warnings = array();
		$lock     = $replace ? DiviSupport::lock_warning( $post->ID ) : null;
		if ( null !== $lock ) {
			$warnings[] = $lock;
		}
		if ( ! empty( $args['dry_run'] ) ) {
			return $out + array(
				'dry_run'  => true,
				'warnings' => $warnings,
			);
		}

		$backup_id = $replace ? DiviSupport::backup_post( $post->ID, $ctx, 'before_component' ) : null;
		$id        = Components::create( $name, $bytes, $node['name'], self::width( $node ) );
		$after     = $before;
		try {
			self::set_language( $id, $post->ID );
			if ( $replace ) {
				$content = substr( $before, 0, $node['start'] )
					. ComponentRef::markup( $id, $node['name'], (string) Env::divi_version(), array(), array(), new \stdClass() )
					. substr( $before, $node['end'] );
				DiviSupport::check_hash( DiviSupport::stored( $post->ID ), $from['base_hash'], 'The page keeps that other change, so do not restore the backup.' );
				PostContentWriter::write( $post->ID, $content, false );
				$after = DiviSupport::stored( $post->ID );
				if ( $after !== $content ) {
					$warnings[] = 'WordPress or a plugin changed the content while saving it (HTML filters, for example). Inspect the page.';
				}
			}
		} catch ( \Throwable $e ) {
			throw self::failure( $e, $id, $post->ID, $backup_id );
		}
		if ( DiviSupport::stored( $id ) !== '<!-- wp:divi/placeholder -->' . $bytes . '<!-- /wp:divi/placeholder -->' ) {
			$warnings[] = 'WordPress or a plugin changed the component while saving it (HTML filters, for example). Inspect it with post_id ' . $id . '.';
		}

		$out['component']['id'] = $id;
		return array_merge(
			$out,
			DiviSupport::links( $post->ID ),
			array(
				'content_hash' => hash( 'sha256', $after ),
				'backup_id'    => $backup_id,
				'own_fields'   => 'None: every page shows the same. To let each page change a field, open the component in the Divi Library, and choose the field there.',
				'warnings'     => $warnings,
			)
		);
	}

	/**
	 * @param array $from {post_id, ref, base_hash}.
	 * @return array
	 * @throws ToolError invalid_argument.
	 */
	private static function from( array $from ): array {
		$unknown = array_diff( array_keys( $from ), array( 'post_id', 'ref', 'base_hash' ) );
		if ( $unknown || ! is_int( $from['post_id'] ?? null ) || ! is_string( $from['ref'] ?? null ) || ! is_string( $from['base_hash'] ?? null ) ) {
			throw new ToolError( 'from needs post_id (a number), ref and base_hash, and nothing else.', 'invalid_argument' );
		}
		return $from;
	}

	/**
	 * @param string $name Name as given.
	 * @return string
	 * @throws ToolError invalid_argument, duplicate_name.
	 */
	private static function name_for( string $name ): string {
		$name = sanitize_text_field( $name );
		if ( '' === $name ) {
			throw new ToolError( 'name is empty.', 'invalid_argument' );
		}
		foreach ( Components::all() as $other ) {
			if ( mb_strtolower( trim( $other['title'] ) ) === mb_strtolower( $name ) ) {
				throw new ToolError( 'Component ' . $other['id'] . ' already has the name "' . $other['title'] . '". Use that one, or choose another name.', 'duplicate_name', array( 'id' => $other['id'] ) );
			}
		}
		return $name;
	}

	/**
	 * Refuse blocks that cannot be a component.
	 *
	 * @param BlockIndex $index Blocks of the page.
	 * @param array      $node  Block.
	 * @return void
	 * @throws ToolError unsupported_content.
	 */
	private static function check_block( BlockIndex $index, array $node ): void {
		$parent = '' === $node['parent'] ? '' : $index->node( $node['parent'] )['name'];
		$around = $node;
		while ( ! $around['component'] && '' !== $around['parent'] ) {
			$around = $index->node( $around['parent'] );
		}
		$why = null;
		if ( $around['component'] ) {
			$why = 'is part of a component already';
		} elseif ( in_array( $node['name'], array( 'divi/column', 'divi/column-inner', 'divi/row-inner' ), true ) || ( 'divi/row' === $node['name'] && 'divi/section' !== $parent ) ) {
			$why = 'is a column or an inner row, which Divi cannot keep as a component. Use the row, the section or a module';
		} elseif ( ! in_array( $node['name'], array( 'divi/section', 'divi/row' ), true ) && ! in_array( $parent, self::HOLDERS, true ) ) {
			$why = 'is an item of another module. Use the whole module';
		} elseif ( array_intersect( ComponentRef::MARKS, array_keys( get_object_vars( $node['attrs'] ) ) ) ) {
			$why = 'has leftovers of another component. Open and save the page in the Visual Builder';
		}
		foreach ( null === $why ? $index->nodes() : array() as $inner ) {
			if ( $inner['component'] && 0 === strpos( $inner['ref'], $node['ref'] . '.' ) ) {
				$why = 'contains a component (' . $inner['ref'] . '), and this tool does not put one inside another. Detach it first with divi_edit_layout, or use a smaller block';
				break;
			}
		}
		if ( null !== $why ) {
			throw new ToolError( 'Block ' . $node['ref'] . ' (' . $node['name'] . ') ' . $why . '.', 'unsupported_content', array( 'ref' => $node['ref'] ) );
		}
	}

	private static function width( array $node ): string {
		$type = $node['attrs']->module->advanced->type->desktop->value ?? null;
		return 0 === strpos( $node['name'], 'divi/fullwidth-' ) || ( 'divi/section' === $node['name'] && 'fullwidth' === $type ) ? 'fullwidth' : 'regular';
	}

	/**
	 * Give the component the language of its page, when the site translates the Divi Library.
	 *
	 * @param int $id      Component.
	 * @param int $post_id Page.
	 * @return void
	 */
	private static function set_language( int $id, int $post_id ): void {
		$languages = Languages::current();
		$own       = $languages ? $languages->post_language( $id ) : null;
		$page      = $languages ? $languages->post_language( $post_id ) : null;
		if ( null !== $own && null !== $page && $own !== $page ) {
			$languages->set_language( $id, $page );
		}
	}

	/**
	 * Remove the component just created, unless the page was saved with it before the failure.
	 *
	 * @param \Throwable $e         What failed.
	 * @param int        $id        Component.
	 * @param int        $post_id   Page.
	 * @param int|null   $backup_id Backup of the page.
	 * @return ToolError
	 */
	private static function failure( \Throwable $e, int $id, int $post_id, ?int $backup_id ): ToolError {
		$shown = in_array( $id, array_column( Components::references( DiviSupport::stored( $post_id ) ), 'id' ), true );
		if ( ! $shown ) {
			wp_delete_post( $id, true );
		}
		$message = $e->getMessage() . ( $shown
			? ' Component ' . $id . ' was created and the page already shows it, so both were kept. The page as it was is in backup ' . $backup_id . '.'
			: ' The component was not created and the page was not changed by this call.' );
		return new ToolError(
			$message,
			$e instanceof ToolError ? $e->error_code() : 'internal_error',
			array_merge( $e instanceof ToolError ? $e->data() : array(), array( 'backup_id' => $backup_id ), $shown ? array( 'component_id' => $id ) : array() )
		);
	}
}
