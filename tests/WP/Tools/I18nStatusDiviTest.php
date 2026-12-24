<?php
/**
 * i18n_status against Divi's real Theme Builder, with WPML's test double as language plugin.
 *
 * @package WPDM
 */

use WPDM\Mcp\Context;
use WPDM\Tests\Support\WpmlDouble;
use WPDM\Tools\I18n\I18nStatus;

require_once dirname( __DIR__ ) . '/Support/WpmlDouble.php';

/**
 * @group divi
 */
class I18nStatusDiviTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		WpmlDouble::install();
	}

	public function tear_down() {
		WpmlDouble::uninstall();
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	private function status( string $role ): array {
		$user = self::factory()->user->create( array( 'role' => $role ) );
		if ( is_multisite() && 'administrator' === $role ) {
			grant_super_admin( $user );
		}
		wp_set_current_user( $user );
		return ( new I18nStatus() )->execute( array(), new Context( $user, array( 'id' => 'c1', 'label' => 'T', 'mode' => 'full' ), false ) );
	}

	public function test_tells_no_footer_from_a_footer_it_cannot_read() {
		$admin = $this->status( 'administrator' );
		$this->assertNull( $admin['theme_builder_footer'] );
		$this->assertArrayNotHasKey( 'warnings', $admin );

		$author = $this->status( 'author' );
		$this->assertNull( $author['theme_builder_footer'] );
		$this->assertStringContainsString( 'Theme Builder', $author['warnings'][0] );
	}
}
