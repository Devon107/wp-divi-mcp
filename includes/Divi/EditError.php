<?php
/**
 * Error in a partial edit of a page (see LayoutEditor).
 *
 * Pure PHP, no WordPress dependency.
 *
 * @package WPDM
 */

namespace WPDM\Divi;

/**
 * An edit that cannot be done, with the tool error code to report.
 */
class EditError extends \RuntimeException {

	/** @var string Tool error code. */
	private $error_code;

	/** @var array Extra data for the tool error. */
	private $data;

	/**
	 * @param string $message    What is wrong and what to do.
	 * @param string $error_code Tool error code.
	 * @param array  $data       Extra data.
	 */
	public function __construct( string $message, string $error_code, array $data = array() ) {
		parent::__construct( $message );
		$this->error_code = $error_code;
		$this->data       = $data;
	}

	public function error_code(): string {
		return $this->error_code;
	}

	public function data(): array {
		return $this->data;
	}
}
