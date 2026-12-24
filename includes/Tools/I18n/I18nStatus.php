<?php
/**
 * Tool: i18n_status.
 *
 * @package WPDM
 */

namespace WPDM\Tools\I18n;

use WPDM\I18n\Languages;
use WPDM\I18n\ThemeBuilderFooter;
use WPDM\Mcp\Context;
use WPDM\Mcp\Tool;
use WPDM\Mcp\ToolError;
use WPDM\Tools\WordPress\PostSupport;

defined( 'ABSPATH' ) || exit;

/**
 * Reports the language plugin, the configured languages and the Theme Builder footer translations.
 */
final class I18nStatus extends Tool {

	public function name(): string {
		return 'i18n_status';
	}

	public function description(): string {
		return "Multilingual status of the site: which language plugin is active (polylang or wpml), the default language, and the configured languages (code, name, locale, default). Language codes are the plugin's own (en, fr, pt-br...): use these codes in every other i18n_* tool. With Divi, also theme_builder_footer: the layout id of the Default Website Template's footer and its translations by language code, which shows on every page; null when there is none, or when it cannot be read (then warnings says why).";
	}

	public function input_schema(): array {
		return array(
			'type'                 => 'object',
			'properties'           => new \stdClass(),
			'additionalProperties' => false,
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
		PostSupport::validate( array( 'properties' => array() ), $args );
		$languages = I18nSupport::adapter();

		$warnings = array();
		if ( Languages::both_active() ) {
			$warnings[] = 'Polylang and WPML are both active. These tools use Polylang; deactivate the plugin that the site does not use.';
		}
		$footer = null;
		try {
			$footer = ThemeBuilderFooter::info( $languages );
		} catch ( ToolError $e ) {
			// The Theme Builder is only readable with Divi's own permissions; the rest of the status is still valid.
			$warnings[] = 'The Theme Builder footer could not be read, so it is unknown whether there is one: ' . $e->getMessage();
		}

		$out = array(
			'plugin'               => $languages->name(),
			'default_language'     => $languages->default_language(),
			'languages'            => $languages->languages(),
			'theme_builder_footer' => null === $footer ? null : array(
				'layout_id'    => $footer['layout_id'],
				'translations' => array() === $footer['translations'] ? new \stdClass() : $footer['translations'],
			),
		);
		if ( $warnings ) {
			$out['warnings'] = $warnings;
		}
		return $out;
	}
}
