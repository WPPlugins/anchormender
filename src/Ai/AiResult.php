<?php
/**
 * AI result.
 *
 * @package Anchormender
 */

namespace Anchormender\Ai;

defined( 'ABSPATH' ) || exit;

/**
 * Value object.
 */
final class AiResult {

	/**
	 * Text.
	 *
	 * @var string
	 */
	public $text;

	/**
	 * Input tokens.
	 *
	 * @var int
	 */
	public $tokens_in;

	/**
	 * Output tokens.
	 *
	 * @var int
	 */
	public $tokens_out;

	/**
	 * Constructor.
	 *
	 * @param string $text Text.
	 * @param int    $tokens_in In.
	 * @param int    $tokens_out Out.
	 */
	public function __construct( string $text, int $tokens_in = 0, int $tokens_out = 0 ) {
		$this->text       = $text;
		$this->tokens_in  = $tokens_in;
		$this->tokens_out = $tokens_out;
	}
}
