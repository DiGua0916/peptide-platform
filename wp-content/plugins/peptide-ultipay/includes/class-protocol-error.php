<?php
namespace VialCove\Ultipay;

defined( 'ABSPATH' ) || exit;

/** 带 HTTP 状态码的内部错误。getCode() 就是要返回的状态码。 */
final class Protocol_Error extends \RuntimeException {
	public function __construct( string $message, int $status = 503 ) {
		parent::__construct( $message, $status );
	}
}
