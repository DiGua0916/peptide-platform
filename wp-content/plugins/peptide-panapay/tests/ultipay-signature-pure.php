<?php
/**
 * Ultipay_Signature：公钥解析、签名解码、data 原始子串切取、Ed25519 验签。
 * Run: php ultipay-signature-pure.php   （需要 sodium）
 * 不加载 WordPress、数据库、商户凭据，也不发任何 HTTP。密钥对在测试内临时生成。
 */
namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	require dirname( __DIR__ ) . '/includes/class-ultipay-signature.php';
	use VialCove\Panapay\Ultipay_Signature;

	$checks = 0;
	function check( string $name, bool $condition ): void {
		++$GLOBALS['checks'];
		if ( ! $condition ) { throw new \RuntimeException( 'Failed: ' . $name ); }
	}

	// ---- 公钥解析 ----
	$pair = sodium_crypto_sign_keypair();
	$public = sodium_crypto_sign_publickey( $pair );
	$secret = sodium_crypto_sign_secretkey( $pair );
	$openssh = 'ssh-ed25519 ' . base64_encode( pack( 'N', 11 ) . 'ssh-ed25519' . pack( 'N', 32 ) . $public );
	check( 'openssh 单行', $public === Ultipay_Signature::public_key( $openssh ) );
	check( 'openssh 带注释', $public === Ultipay_Signature::public_key( $openssh . ' merchant@example' ) );
	$pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split( base64_encode( "\x30\x2a\x30\x05\x06\x03\x2b\x65\x70\x03\x21\x00" . $public ), 64, "\n" ) . "-----END PUBLIC KEY-----\n";
	check( 'PEM', $public === Ultipay_Signature::public_key( $pem ) );
	check( '空串', '' === Ultipay_Signature::public_key( '' ) );
	check( '错类型', '' === Ultipay_Signature::public_key( 'ssh-rsa AAAAB3NzaC1yc2E' ) );
	check( '截断的 blob', '' === Ultipay_Signature::public_key( 'ssh-ed25519 ' . base64_encode( pack( 'N', 11 ) . 'ssh-ed25519' . pack( 'N', 32 ) . substr( $public, 0, 10 ) ) ) );
	check( 'blob 有多余尾巴', '' === Ultipay_Signature::public_key( 'ssh-ed25519 ' . base64_encode( pack( 'N', 11 ) . 'ssh-ed25519' . pack( 'N', 32 ) . $public . 'x' ) ) );
	check( '不是 base64', '' === Ultipay_Signature::public_key( 'ssh-ed25519 ####' ) );

	// ---- 签名解码 ----
	$message = '{"event":"charge.buyer.succeeded"}';
	$signature = sodium_crypto_sign_detached( $message, $secret );
	check( 'base64 签名', $signature === Ultipay_Signature::signature( base64_encode( $signature ) ) );
	check( 'base64url 无填充', $signature === Ultipay_Signature::signature( rtrim( strtr( base64_encode( $signature ), '+/', '-_' ), '=' ) ) );
	check( '十六进制签名', $signature === Ultipay_Signature::signature( bin2hex( $signature ) ) );
	check( '长度不对', '' === Ultipay_Signature::signature( base64_encode( substr( $signature, 0, 32 ) ) ) );
	check( '空签名', '' === Ultipay_Signature::signature( '' ) );

	// ---- 验签 ----
	check( '正常验签', Ultipay_Signature::verify( $message, $signature, $public ) );
	check( '报文改一个字节就不过', ! Ultipay_Signature::verify( $message . ' ', $signature, $public ) );
	check( '换一把公钥不过', ! Ultipay_Signature::verify( $message, $signature, sodium_crypto_sign_publickey( sodium_crypto_sign_keypair() ) ) );
	check( '公钥长度不对不过', ! Ultipay_Signature::verify( $message, $signature, substr( $public, 0, 31 ) ) );
	check( '签名长度不对不过', ! Ultipay_Signature::verify( $message, substr( $signature, 0, 63 ), $public ) );
	check( '空报文不过', ! Ultipay_Signature::verify( '', $signature, $public ) );

	// ---- data 原始子串 ----
	$data = '{"event":"charge.buyer.succeeded","merchant_order_id":"hang-021234501","amount":"99.90"}';
	$body = '{"data":' . $data . ',"sign":"' . base64_encode( sodium_crypto_sign_detached( $data, $secret ) ) . '"}';
	check( 'data 原样切出', $data === Ultipay_Signature::raw_member( $body, 'data' ) );
	check( '切出来的就能验签', Ultipay_Signature::verify( (string) Ultipay_Signature::raw_member( $body, 'data' ), Ultipay_Signature::signature( json_decode( $body, true )['sign'] ), $public ) );
	// 重新编码会改掉字节：这正是不能用解码后再编码的原因。
	check( '重新编码后验不过', ! Ultipay_Signature::verify( json_encode( json_decode( $data, true ) ) . ' ', Ultipay_Signature::signature( json_decode( $body, true )['sign'] ), $public ) );

	check( 'sign 在前也能切', $data === Ultipay_Signature::raw_member( '{"sign":"abc","data":' . $data . '}', 'data' ) );
	check( '带空格也能切', $data === Ultipay_Signature::raw_member( "{\n  \"data\" : " . $data . " ,\n  \"sign\":\"abc\"\n}", 'data' ) );
	check( '嵌套对象里的 data 不算顶层', '{"x":1}' === Ultipay_Signature::raw_member( '{"outer":{"data":{"y":2}},"data":{"x":1}}', 'data' ) );
	check( '字符串里的 "data": 不算键', '1' === Ultipay_Signature::raw_member( '{"note":"\"data\": 9","data":1}', 'data' ) );
	check( '数组值也能切', '[1,2]' === Ultipay_Signature::raw_member( '{"data":[1,2],"sign":"x"}', 'data' ) );
	check( '没有这个键返回 null', null === Ultipay_Signature::raw_member( '{"sign":"x"}', 'data' ) );
	check( '不是对象返回 null', null === Ultipay_Signature::raw_member( '[{"data":1}]', 'data' ) );
	check( '空对象返回 null', null === Ultipay_Signature::raw_member( '{}', 'data' ) );
	check( '截断的报文返回 null', null === Ultipay_Signature::raw_member( '{"data":{"a":1', 'data' ) );
	check( '不配对的括号返回 null', null === Ultipay_Signature::raw_member( '{"data":[1,2}}', 'data' ) );

	echo 'ultipay-signature-pure: ' . $checks . " 项通过\n";
}
