<?php
/**
 * Unit tests for WPDM\I18n\Protect (protected parts of html segments).
 *
 * @package WPDM
 */

use WPDM\I18n\Protect;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

class ProtectTest extends TestCase {

	const HTML = '<style>.a{}</style><div><p>Hi [btn x="1"]</p></div><script>x()</script><!-- c -->';

	public function test_mask_unmask_roundtrip() {
		$m = Protect::mask( self::HTML );
		$this->assertSame( array( '<style>.a{}</style>', '[btn x="1"]', '<script>x()</script>', '<!-- c -->' ), $m['parts'] );
		$this->assertSame( '⟦1⟧<div><p>Hi ⟦2⟧</p></div>⟦3⟧⟦4⟧', $m['text'] );
		$this->assertSame( self::HTML, Protect::unmask( $m['text'], $m['parts'] ) );
	}

	public function test_unmask_missing_marker_null() {
		$m = Protect::mask( self::HTML );
		$this->assertNull( Protect::unmask( '⟦1⟧<div><p>Salut</p></div>⟦3⟧⟦4⟧', $m['parts'] ) );
	}

	public function test_unmask_duplicated_or_unknown_marker_null() {
		$m = Protect::mask( self::HTML );
		$this->assertNull( Protect::unmask( '⟦1⟧<div><p>Salut ⟦2⟧ ⟦2⟧</p></div>⟦3⟧⟦4⟧', $m['parts'] ) );
		$this->assertNull( Protect::unmask( '⟦1⟧<div><p>Salut ⟦2⟧ ⟦5⟧</p></div>⟦3⟧⟦4⟧', $m['parts'] ) );
		$this->assertNull( Protect::unmask( '⟦01⟧<div><p>Salut ⟦2⟧</p></div>⟦3⟧⟦4⟧', $m['parts'] ) );
	}

	public function test_unmask_allows_reordered_markers() {
		$m = Protect::mask( '<p>[a] and [b]</p>' );
		$this->assertSame( '<p>⟦1⟧ and ⟦2⟧</p>', $m['text'] );
		$this->assertSame( '<p>[b] et [a]</p>', Protect::unmask( '<p>⟦2⟧ et ⟦1⟧</p>', $m['parts'] ) );
	}

	public function test_tags_sequence() {
		$m = Protect::mask( self::HTML );
		$this->assertSame( array( 'div', 'p', '/p', '/div' ), Protect::tags( $m['text'] ) );
		$this->assertSame( array( 'p', 'br', 'a', '/a', '/p' ), Protect::tags( '<P class="x">a<br />b <a href="/x">c</a> 1 < 2</p>' ) );
	}

	public function test_other_protected_parts() {
		$html = "<?php echo 1; ?><SCRIPT type=\"a\">if(a<b){}</SCRIPT >[/btn] ⟦7⟧ [1] <style>unclosed";
		$m    = Protect::mask( $html );
		$this->assertSame( array( '<?php echo 1; ?>', "<SCRIPT type=\"a\">if(a<b){}</SCRIPT >", '[/btn]', '⟦7⟧', '<style>unclosed' ), $m['parts'] );
		$this->assertSame( '⟦1⟧⟦2⟧⟦3⟧ ⟦4⟧ [1] ⟦5⟧', $m['text'] );
		$this->assertSame( $html, Protect::unmask( $m['text'], $m['parts'] ) );
	}

	public function test_no_parts() {
		$m = Protect::mask( '<p>Plain</p>' );
		$this->assertSame( array(), $m['parts'] );
		$this->assertSame( '<p>Plain</p>', Protect::unmask( '<p>Plain</p>', array() ) );
		$this->assertNull( Protect::unmask( '<p>⟦1⟧</p>', array() ) );
	}

	public function test_divi_variables_are_protected() {
		$var  = '$variable({"type":"content","value":{"name":"post_title","settings":{"before":"a (b)"}}})$';
		$html = '<p>Call ' . $var . ' for $5 or ' . $var . '</p>';
		$m    = Protect::mask( $html );
		$this->assertSame( '<p>Call ⟦1⟧ for $5 or ⟦2⟧</p>', $m['text'] );
		$this->assertSame( $html, Protect::unmask( $m['text'], $m['parts'] ) );
		$this->assertSame( array(), Protect::mask( 'Costs $variable( and more' )['parts'], 'An unclosed one is text.' );
	}

	public function test_same_markup() {
		$source = '<p class="lead"><a href="/a/" title="Hi">One</a> and <a href="/b/">two</a><br /><img src="x.jpg" alt="Dog"></p>';
		$same   = array(
			'order, prose attributes, quotes' => '<p class=\'lead\'><a href="/b/">Deux</a> et <a title="Salut" href="/a/">un</a><br><img src="x.jpg" alt="Chien"></p>',
			'link to another language'        => '<p class="lead"><a href="/fr/a/" hreflang="fr">Un</a> et <a href="/b/">deux</a><br /><img src="x.jpg" alt="Chien"></p>',
		);
		foreach ( $same as $label => $html ) {
			$this->assertTrue( Protect::same_markup( $html, $source ), $label );
		}
		$other = array(
			'class'  => str_replace( 'lead', 'plomb', $source ),
			'src'    => str_replace( 'x.jpg', 'y.jpg', $source ),
			'added'  => str_replace( '<img ', '<img onerror="x()" ', $source ),
			'tag'    => str_replace( '<br />', '', $source ),
		);
		foreach ( $other as $label => $html ) {
			$this->assertFalse( Protect::same_markup( $html, $source ), $label );
		}
	}
}
