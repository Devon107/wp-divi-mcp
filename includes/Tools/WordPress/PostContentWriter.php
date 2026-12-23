<?php
/**
 * Saves edited post content.
 *
 * @package WPDM
 */

namespace WPDM\Tools\WordPress;

use WPDM\I18n\Segments;
use WPDM\Mcp\ToolError;

defined( 'ABSPATH' ) || exit;

/**
 * Not a tool: the write shared by edit_post_content and divi_edit_layout.
 */
final class PostContentWriter {

	/**
	 * Refuse content the current user may not save.
	 *
	 * @param string $content New content.
	 * @return void
	 * @throws ToolError forbidden.
	 */
	public static function check( string $content ): void {
		if ( ! current_user_can( 'unfiltered_html' ) && Segments::has_unsafe_markup( $content, 'wp_kses_post' ) ) {
			throw new ToolError( 'This content contains scripts, styles or SVG that your account cannot save (unfiltered_html). Ask an administrator to make this edit.', 'forbidden' );
		}
	}

	/**
	 * Markup as the current user may save it. Scripts, styles and SVG are left for check() to
	 * refuse, so nobody loses them silently.
	 *
	 * @param string $markup Markup.
	 * @return string
	 */
	public static function clean( string $markup ): string {
		if ( current_user_can( 'unfiltered_html' ) || Segments::has_unsafe_markup( $markup, 'wp_kses_post' ) ) {
			return $markup;
		}
		return Segments::sanitize( $markup, 'wp_kses_post' );
	}

	/**
	 * Save the content. For users without unfiltered_html, core kses is replaced by the same
	 * per-string kses the translation tools use (core kses escapes whole Divi block comments
	 * whose attributes hold HTML), and content with scripts, styles or SVG is refused rather
	 * than silently stripped.
	 *
	 * @param int    $post_id  Post id.
	 * @param string $content  New content.
	 * @param bool   $sanitize False when the caller already ran clean() on everything new.
	 * @return void
	 * @throws ToolError forbidden or update_failed.
	 */
	public static function write( int $post_id, string $content, bool $sanitize = true ): void {
		self::check( $content );
		if ( $sanitize ) {
			$content = self::clean( $content );
		}
		$result = self::without_kses(
			static function () use ( $post_id, $content ) {
				return wp_update_post(
					wp_slash(
						array(
							'ID'           => $post_id,
							'post_content' => $content,
						)
					),
					true
				);
			}
		);
		if ( is_wp_error( $result ) ) {
			throw new ToolError( 'Could not update the post: ' . $result->get_error_message(), 'update_failed' );
		}
	}

	/**
	 * Save without core's content kses, which would escape whole Divi blocks. Only for content
	 * that went through check() and clean(), or that was already stored.
	 *
	 * @param callable $save Saves the post.
	 * @return mixed What $save returns.
	 */
	public static function without_kses( callable $save ) {
		$kses = false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		if ( $kses ) {
			remove_filter( 'content_save_pre', 'wp_filter_post_kses' );
		}
		try {
			return $save();
		} finally {
			if ( $kses ) {
				add_filter( 'content_save_pre', 'wp_filter_post_kses' );
			}
		}
	}

	private function __construct() {}
}
