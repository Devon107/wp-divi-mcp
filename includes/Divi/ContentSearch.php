<?php
/**
 * Finds the posts whose Divi content refers to something.
 *
 * @package WPDM
 */

namespace WPDM\Divi;

defined( 'ABSPATH' ) || exit;

/**
 * One search for presets and components.
 */
final class ContentSearch {

	/** Post types whose content nobody sees. */
	const HIDDEN_TYPES = array( 'revision', Backups::POST_TYPE );

	/**
	 * Posts of any type with one of the texts in their content, newest first.
	 *
	 * @param string[] $needles Texts that narrow the search.
	 * @param callable $matches fn( string $content, int $id ): bool, the real check.
	 * @return array[] List of {id, title, type, status}.
	 */
	public static function posts( array $needles, callable $matches ): array {
		global $wpdb;
		$likes = array();
		foreach ( $needles as $needle ) {
			$likes[] = '%' . $wpdb->esc_like( $needle ) . '%';
		}
		$where = implode( ' OR ', array_fill( 0, count( $likes ), 'post_content LIKE %s' ) );
		$rows  = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT ID, post_title, post_type, post_status FROM {$wpdb->posts} WHERE ({$where}) AND post_type NOT IN (%s, %s) AND post_status <> 'auto-draft' ORDER BY ID DESC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				array_merge( $likes, self::HIDDEN_TYPES )
			)
		);
		$out   = array();
		foreach ( $rows as $row ) {
			// One at a time: all the contents together may not fit in memory.
			$content = (string) $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $row->ID ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $matches( $content, (int) $row->ID ) ) {
				$out[] = array(
					'id'     => (int) $row->ID,
					'title'  => $row->post_title,
					'type'   => $row->post_type,
					'status' => $row->post_status,
				);
			}
		}
		return $out;
	}

	private function __construct() {}
}
