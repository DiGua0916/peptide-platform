<?php
/**
 * Client 建单请求体与返回判定，只对合成传输。
 * Run: php client-response-pure.php   （需要 mbstring）
 * 不加载 WordPress、数据库、商户凭据，也不发真实 HTTP。
 */
namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	class WP_Error {
		public function get_error_message(): string { return 'Synthetic transport failure.'; }
	}
	function _wp_http_get_object() {
		return new class {
			public function block_request( string $url ): bool { return $GLOBALS['policy_blocked']; }
		};
	}
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	function wp_json_encode( $value ): string { return json_encode( $value, JSON_THROW_ON_ERROR ); }
	function wp_safe_remote_post( string $url, array $args ) {
		++$GLOBALS['transport_calls'];
		$GLOBALS['transport_url'] = $url;
		$GLOBALS['transport_args'] = $args;
		return $GLOBALS['transport_response'];
	}
	function wp_remote_retrieve_response_code( array $response ): int { return $response['code']; }
	function wp_remote_retrieve_body( array $response ) { return $response['body']; }
	function wp_parse_url( string $url, int $component = -1 ) { return parse_url( $url, $component ); }
}
namespace VialCove\Ultipay {
	final class Settings {
		public static function origin( string $value ): string { return 'https://ckt.example.invalid' === $value ? $value : ''; }
	}
}
namespace {
	use VialCove\Ultipay\Client;
	require dirname( __DIR__ ) . '/includes/class-client.php';

	$checks = 0;
	function check( string $name, bool $condition ): void {
		++$GLOBALS['checks'];
		if ( ! $condition ) { throw new \RuntimeException( 'Failed: ' . $name ); }
	}

	// 键名必须和 Settings::load() 给的一致（merchant_id，不是另一套协议的 mchid）。
	$config = array( 'gateway' => 'https://ckt.example.invalid', 'merchant_id' => 'MCH-TEST0000001' );
	function order(): array {
		// 字段名必须和 Hub::payload() 产出的完全一致（不带 billing_ 前缀）。
		return array( 'order_id' => 'u-2-12345-1', 'customer_id' => 'VC-abcdef0123456789abcdef01', 'amount' => '99.90', 'currency' => 'USD',
			'email' => 'buyer@example.invalid', 'firstname' => 'Example', 'lastname' => 'Buyer',
			'address_1' => '123 Main St', 'address_2' => 'Apt 4', 'city' => 'Springfield',
			'state' => 'IL', 'country' => 'US', 'postcode' => '62701' );
	}
	function run( $response, array $overrides = array() ) {
		global $config;
		$GLOBALS['policy_blocked'] = false;
		$GLOBALS['transport_response'] = $response;
		$GLOBALS['transport_calls'] = 0;
		return Client::create( array_merge( order(), $overrides ), $config );
	}
	function json( array $data, int $code = 200 ): array {
		return array( 'code' => $code, 'body' => json_encode( $data, JSON_THROW_ON_ERROR ) );
	}
	$ok = array( 'order_id' => 123, 'status' => 'AWAITING_PAYMENT', 'need_registration' => false, 'redirect_url' => 'https://ckt.example.invalid/pay/abc', 'message' => null );

	// ---- 请求体 ----
	$result = run( json( $ok ) );
	$sent = json_decode( $GLOBALS['transport_args']['body'], true );
	check( '端点按文档', 'https://ckt.example.invalid/api/public/checkouts' === $GLOBALS['transport_url'] );
	check( 'JSON 请求头', 'application/json' === $GLOBALS['transport_args']['headers']['Content-Type'] );
	check( '不跟跳转', 0 === $GLOBALS['transport_args']['redirection'] );
	check( '只发一次，不自动重试', 1 === $GLOBALS['transport_calls'] );
	check( '商户号从 merchant_id 读', 'MCH-TEST0000001' === $sent['merchant_id'] );
	// 回归：只认 merchant_id。哪天又去读 mchid，这条就会红。
	$GLOBALS['transport_calls'] = 0;
	$GLOBALS['transport_response'] = json( $ok );
	$stale = Client::create( order(), array( 'gateway' => 'https://ckt.example.invalid', 'mchid' => 'MCH-TEST0000001' ) );
	check( '只给旧键 mchid → 不发请求且诊断写明缺 merchant_id', 'failed' === $stale['state'] && 0 === $GLOBALS['transport_calls']
		&& false !== strpos( (string) ( Client::$last['缺字段'] ?? '' ), 'merchant_id' ) );
	check( '商户订单号就是支付引用', 'u-2-12345-1' === $sent['merchant_order_id'] );
	check( '顾客编号', 'VC-abcdef0123456789abcdef01' === $sent['customer_id'] );
	check( '金额币种原样', '99.90' === $sent['amount'] && 'USD' === $sent['currency'] );
	check( '姓名合并', 'Example Buyer' === $sent['legal_name'] );
	check( '地址两行', '123 Main St' === $sent['address_line1'] && 'Apt 4' === $sent['address_line2'] );
	check( '邮编用 zip_code', '62701' === $sent['zip_code'] );
	check( '不发返回地址（协议没有这个字段）', ! array_key_exists( 'return_url', $sent ) && ! array_key_exists( 'notify_url', $sent ) );
	check( '不发签名（建单不验签）', ! array_key_exists( 'sign', $sent ) );
	run( json( $ok ), array( 'address_2' => '  ' ) );
	check( '地址二留空就不发', ! array_key_exists( 'address_line2', json_decode( $GLOBALS['transport_args']['body'], true ) ) );

	// ---- 正常返回 ----
	$result = run( json( $ok ) );
	check( '建单成功', 'created' === $result['state'] && 'redirect' === $result['type'] );
	check( '收银台地址原样带回', 'https://ckt.example.invalid/pay/abc' === $result['url'] );
	check( '记下收单方订单号', '123' === $result['provider_order_id'] );
	check( '诊断不回显收银台路径', '（ckt.example.invalid）' === Client::$last['redirect_url'] );

	// ---- 补登记 ----
	// 补登记页在门户主机上，不在接口主机上：没给地址就只能待核对，不能凭空拼一个。
	$result = run( json( array_merge( $ok, array( 'need_registration' => true, 'redirect_url' => '' ) ) ) );
	check( '需补登记但没给地址 → 待核对', 'unknown' === $result['state'] && ! isset( $result['url'] ) );
	check( '待核对时记下原因', isset( Client::$last['补登记'] ) );
	$result = run( json( array_merge( $ok, array( 'need_registration' => true ) ) ) );
	check( '给了地址就用它', 'created' === $result['state'] && 'https://ckt.example.invalid/pay/abc' === $result['url'] );
	check( '标记需要补登记', true === $result['need_registration'] );

	// ---- 不能当成功的各种返回 ----
	foreach ( array(
		'缺 redirect_url 且不需补登记' => array_merge( $ok, array( 'redirect_url' => '' ) ),
		'状态不是 AWAITING_PAYMENT'    => array_merge( $ok, array( 'status' => 'SUCCESS' ) ),
		'状态缺失'                     => array( 'order_id' => 1, 'redirect_url' => 'https://ckt.example.invalid/x' ),
		'订单号缺失'                   => array( 'status' => 'AWAITING_PAYMENT', 'need_registration' => false, 'redirect_url' => 'https://ckt.example.invalid/x' ),
		'订单号类型不对'               => array_merge( $ok, array( 'order_id' => array( 1 ) ) ),
		'need_registration 不是布尔'   => array_merge( $ok, array( 'need_registration' => 'no' ) ),
		'地址里有控制字符'             => array_merge( $ok, array( 'redirect_url' => "https://ckt.example.invalid/\n" ) ),
	) as $name => $body ) {
		$result = run( json( $body ) );
		check( $name . ' → 待核对', 'unknown' === $result['state'] && ! isset( $result['url'] ) );
	}

	// ---- 传输与状态码 ----
	check( '连接失败 → 待核对（请款可能已建好）', 'unknown' === run( new WP_Error() )['state'] );
	check( '500 → 待核对', 'unknown' === run( json( $ok, 500 ) )['state'] );
	// 实测：重复订单号返回 400 而不是 409，而且那种情况请款是存在的，所以 400 一律 unknown。
	check( '400 重复订单 → 待核对（请款已存在，不能放掉占用）', 'unknown' === run( json( array( 'detail' => '重复订单：该商户订单号已存在' ), 400 ) )['state'] );
	check( '409 → 待核对', 'unknown' === run( json( array( 'detail' => 'conflict' ), 409 ) )['state'] );
	check( '403 → 待核对', 'unknown' === run( json( array( 'detail' => 'forbidden' ), 403 ) )['state'] );
	// 实测：入参校验失败是 422 + detail 列表，这种才敢判定没建单。
	$invalid = array( 'detail' => array( array( 'type' => 'greater_than', 'loc' => array( 'body', 'amount' ), 'msg' => 'Input should be greater than 0' ) ) );
	check( '422 入参校验 → 创建失败', 'failed' === run( json( $invalid, 422 ) )['state'] );
	check( '422 的 detail 进诊断', str_contains( (string) Client::$last['detail'], 'greater_than' ) );
	check( '422 但带了 order_id → 待核对', 'unknown' === run( json( array_merge( $invalid, array( 'order_id' => 7 ) ), 422 ) )['state'] );
	check( '422 但 detail 不是列表 → 待核对', 'unknown' === run( json( array( 'detail' => 'x' ), 422 ) )['state'] );
	check( '返回不是 JSON → 待核对', 'unknown' === run( array( 'code' => 200, 'body' => '<html>502</html>' ) )['state'] );

	// ---- 发出去之前就拦住的情况 ----
	$GLOBALS['policy_blocked'] = true;
	$GLOBALS['transport_calls'] = 0;
	check( '本地策略拦住 → 创建失败且没发请求', 'failed' === Client::create( order(), $config )['state'] && 0 === $GLOBALS['transport_calls'] );
	$GLOBALS['policy_blocked'] = false;
	$GLOBALS['transport_calls'] = 0;
	check( '网关地址不合法 → 创建失败且没发请求', 'failed' === Client::create( order(), array( 'gateway' => 'http://x.invalid', 'merchant_id' => 'M' ) )['state'] && 0 === $GLOBALS['transport_calls'] );
	foreach ( array( 'customer_id', 'email', 'amount', 'currency', 'country' ) as $key ) {
		$GLOBALS['transport_calls'] = 0;
		$GLOBALS['transport_response'] = json( $ok );
		$result = Client::create( array_merge( order(), array( $key => '' ) ), $config );
		check( '缺 ' . $key . ' 就不发请求', 'failed' === $result['state'] && 0 === $GLOBALS['transport_calls'] );
		check( '缺 ' . $key . ' 诊断里写明缺哪个字段', isset( Client::$last['缺字段'] ) && '' !== (string) Client::$last['缺字段'] );
	}
	$GLOBALS['transport_calls'] = 0;
	check( '姓名全空就不发请求', 'failed' === Client::create( array_merge( order(), array( 'firstname' => ' ', 'lastname' => '' ) ), $config )['state'] && 0 === $GLOBALS['transport_calls'] );
	check( '姓名全空时诊断写明 legal_name', false !== strpos( (string) ( Client::$last['缺字段'] ?? '' ), 'legal_name' ) );
	// 回归：Hub::payload() 的字段名和这里读的必须是同一套。换了名字这条就会红。
	$GLOBALS['transport_calls'] = 0;
	$GLOBALS['transport_response'] = json( $ok );
	Client::create( order(), $config );
	$sent_all = json_decode( $GLOBALS['transport_args']['body'], true );
	check( '地址五项都真的发出去了', '123 Main St' === $sent_all['address_line1'] && 'Springfield' === $sent_all['city']
		&& 'IL' === $sent_all['state'] && 'US' === $sent_all['country'] && '62701' === $sent_all['zip_code'] );

	// ---- 顾客编号 ----
	$one = Client::customer_id( 'site-uuid-aaa', 'Buyer@Example.Invalid' );
	check( '顾客编号稳定', $one === Client::customer_id( 'site-uuid-aaa', 'buyer@example.invalid ' ) );
	check( '不同买家不同编号', $one !== Client::customer_id( 'site-uuid-aaa', 'other@example.invalid' ) );
	check( '不同店铺不同编号', $one !== Client::customer_id( 'site-uuid-bbb', 'buyer@example.invalid' ) );
	check( '编号不含邮箱', ! str_contains( $one, 'buyer' ) && ! str_contains( $one, '@' ) );
	check( '编号格式', 1 === preg_match( '/\A VC-[a-f0-9]{24}\z/x', $one ) );
	check( '缺参数就空', '' === Client::customer_id( '', 'a@b.invalid' ) && '' === Client::customer_id( 'u', '' ) );

	echo 'client-response-pure: ' . $checks . " 项通过\n";
}
