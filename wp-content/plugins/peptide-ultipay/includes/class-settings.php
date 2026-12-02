<?php
/**
 * 总后台保存的 Ultipay 商户配置。只有总后台有这份配置，店铺永远拿不到。
 *
 * 一个商户一条配置（收单方那边就是一个商户号），所以这里不做多账号——panapay 的 20 个
 * 付款方式那套是另一回事，不往这边照搬。
 *
 * 为什么不加密：这份配置里没有对称密钥。商户号和网关地址本来就要发给收单方；平台公钥
 * 是公钥；回调 token 是入口凭证，而且要在后台页面上显示出来给人复制，加密只会多一层
 * 来回而挡不住任何能读总后台数据库的人。真正的资金凭据（卡号、API_KEY）不在这里。
 * API_KEY 属于 T+1 对账接口，本插件没有接，所以也不保存。
 */
namespace VialCove\Ultipay;

defined( 'ABSPATH' ) || exit;

final class Settings {

	public const OPTION = 'vc_ultipay_settings';
	private static array $public_hosts = array();

	public static function defaults(): array {
		return array(
			'enabled'       => 'no',
			'title'         => 'Credit card',
			'description'   => 'Continue to the secure payment page to pay for your order.',
			'gateway'       => '',
			'merchant_id'   => '',
			'platform_key'  => '',
			'notify_token'  => '',
			'payment_hosts' => array(),
			'all_sites'     => 'no',
			'sites'         => array(),
			'test_mode'     => 'yes',
			// 默认开（店主 2026-12-01 定的）：没存过这个开关的旧配置，升级后顾客直接走本站付款页。
			// 要退回原来的直接跳转，到总后台取消勾选并保存，60 秒内生效，不用发版。
			'embed'         => 'yes',
			// 同名顶替（店主 2026-12-02）：授权店铺里名称和本通道相同的原付款方式不再显示，本通道顶在它的位置。
			// 默认关：不勾就是老样子，结账页多出一项。
			'replace'       => 'no',
			// 回头客走原来的付款方式（店主 2026-12-02，「这个很重要」）：某位顾客上次用这条通道没付成，
			// 他再回来时结账页给他店里原来的付款方式。默认开。
			'fallback'      => 'yes',
			// 钱包入口（店主 2026-12-02）：收银台嵌在别的网站里时，Stripe 按最外层网站的域名核对钱包资格，
			// 我们店的域名不在收单方的 Stripe 账户里，所以内嵌框里不出现 Apple Pay / Google Pay。
			// 开着：本站付款页在有钱包的设备上多一个入口，整页打开收单方页面（钱包在那里才出现）。默认开。
			'wallet'        => 'yes',
		);
	}

	/** @return array{revision:int,raw:array,serialized:?string} */
	private static function snapshot(): array {
		global $wpdb;
		$serialized = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", self::OPTION ) );
		if ( '' !== (string) $wpdb->last_error ) { throw new \RuntimeException( 'Ultipay settings cannot be read.' ); }
		if ( null === $serialized ) { return array( 'revision' => 0, 'raw' => self::defaults(), 'serialized' => null ); }
		$book = @unserialize( $serialized, array( 'allowed_classes' => false ) );
		if ( ! is_array( $book ) || 1 !== ( $book['version'] ?? null ) || ! is_int( $book['revision'] ?? null ) || $book['revision'] < 1 || ! is_array( $book['settings'] ?? null ) ) {
			throw new \RuntimeException( 'Ultipay settings cannot be read.' );
		}
		$raw = array_merge( self::defaults(), array_intersect_key( $book['settings'], self::defaults() ) );
		return array( 'revision' => $book['revision'], 'raw' => $raw, 'serialized' => $serialized );
	}

	public static function revision(): int { return self::snapshot()['revision']; }

	/** 原始存储值（后台页面用）。 */
	public static function raw(): array {
		$snapshot = self::snapshot();
		$raw = $snapshot['raw'];
		$raw['revision'] = $snapshot['revision'];
		return $raw;
	}

	/** 规范化后的配置（服务端用）。 */
	public static function load(): array { return self::normalize( self::snapshot()['raw'] ); }

	/** 字段规范化。不读库，所以保存前也能用它校验候选值。 */
	private static function normalize( array $raw ): array {
		return array(
			'enabled'       => self::flag( $raw['enabled'] ),
			'title'         => self::plain( $raw['title'], 120 ),
			'description'   => self::plain( $raw['description'], 1000 ),
			'gateway'       => self::origin( (string) $raw['gateway'] ),
			'merchant_id'   => self::merchant( $raw['merchant_id'] ),
			'platform_key'  => self::key_text( $raw['platform_key'] ),
			'notify_token'  => self::token( $raw['notify_token'] ),
			'payment_hosts' => self::hosts( $raw['payment_hosts'] ),
			'all_sites'     => self::flag( $raw['all_sites'] ),
			'sites'         => self::site_ids( $raw['sites'] ),
			'test_mode'     => self::flag( $raw['test_mode'] ),
			'embed'         => self::flag( $raw['embed'] ),
			'replace'       => self::flag( $raw['replace'] ),
			'fallback'      => self::flag( $raw['fallback'] ),
			'wallet'        => self::flag( $raw['wallet'] ),
		);
	}

	/** 这家店有没有被授权用 Ultipay 收款。 */
	public static function authorized( int $site_id ): bool {
		if ( $site_id < 1 ) { return false; }
		try { $config = self::load(); } catch ( \Throwable $error ) { return false; }
		if ( ! $config['enabled'] ) { return false; }
		return $config['all_sites'] || in_array( $site_id, $config['sites'], true );
	}

	/** 下发给店铺的展示策略：只有展示用的字段，没有任何商户参数。 */
	public static function policy( int $site_id ): array {
		$out = array( 'version' => 1, 'enabled' => false, 'title' => 'Credit card', 'description' => '', 'test_mode' => true, 'embed' => false, 'replace' => false, 'fallback' => false, 'wallet' => false );
		try { $config = self::load(); } catch ( \Throwable $error ) { return $out; }
		$out['title'] = '' !== $config['title'] ? $config['title'] : 'Credit card';
		$out['description'] = $config['description'];
		$out['test_mode'] = $config['test_mode'];
		$out['embed'] = $config['embed'];
		$out['replace'] = $config['replace'];
		$out['fallback'] = $config['fallback'];
		$out['wallet'] = $config['wallet'];
		if ( ! self::authorized( $site_id ) ) { return $out; }
		try { self::validate_enabled( $config ); } catch ( \Throwable $error ) { return $out; }
		$out['enabled'] = true;
		return $out;
	}

	/** 已反斜杠还原的后台表单输入。 */
	public static function save( array $input ): void {
		$snapshot = self::snapshot();
		self::guard_revision( $snapshot['revision'], $input['revision'] ?? null );
		$candidate = $snapshot['raw'];
		foreach ( array( 'enabled', 'all_sites', 'test_mode', 'embed', 'replace', 'fallback', 'wallet' ) as $key ) {
			$candidate[ $key ] = ( array_key_exists( $key, $input ) && self::flag( $input[ $key ] ) ) ? 'yes' : 'no';
		}
		foreach ( array( 'title' => 120, 'description' => 1000 ) as $key => $limit ) {
			if ( array_key_exists( $key, $input ) ) { $candidate[ $key ] = self::plain( $input[ $key ], $limit ); }
		}
		if ( '' === $candidate['title'] ) { throw new \InvalidArgumentException( 'Enter the payment method name.' ); }
		if ( array_key_exists( 'gateway', $input ) ) {
			if ( ! is_string( $input['gateway'] ) ) { throw new \InvalidArgumentException( 'Ultipay settings are invalid.' ); }
			$candidate['gateway'] = self::origin( $input['gateway'] );
		}
		if ( array_key_exists( 'merchant_id', $input ) ) { $candidate['merchant_id'] = self::merchant( $input['merchant_id'] ); }
		if ( array_key_exists( 'platform_key', $input ) ) { $candidate['platform_key'] = self::key_text( $input['platform_key'], true ); }
		if ( array_key_exists( 'payment_hosts', $input ) ) { $candidate['payment_hosts'] = self::hosts( $input['payment_hosts'] ); }
		if ( array_key_exists( 'sites', $input ) ) { $candidate['sites'] = self::site_ids( $input['sites'] ); }
		$registered = \PeptideHq\Sites::all();
		foreach ( $candidate['sites'] as $site_id ) {
			if ( ! isset( $registered[ $site_id ] ) ) { throw new \InvalidArgumentException( 'Store authorization changed. Reload and select the stores again.' ); }
		}
		// 回调入口 token：第一次保存时生成，之后保持不变；勾了重置才换。
		if ( array_key_exists( 'notify_token_reset', $input ) && self::flag( $input['notify_token_reset'] ) ) { $candidate['notify_token'] = ''; }
		if ( '' === self::token( $candidate['notify_token'] ) ) { $candidate['notify_token'] = bin2hex( random_bytes( 16 ) ); }
		$config = self::normalize( $candidate );
		if ( $config['enabled'] ) { self::validate_enabled( $config ); }
		self::commit( $snapshot, $candidate );
	}

	public static function validate_enabled( array $config ): void {
		if ( '' === $config['gateway'] || '' === $config['merchant_id'] || '' === $config['notify_token'] ) {
			throw new \InvalidArgumentException( 'Complete the gateway, merchant and callback settings before enabling payment.' );
		}
		if ( ! $config['all_sites'] && ! $config['sites'] ) { throw new \InvalidArgumentException( 'Select at least one store before enabling payment.' ); }
		if ( $config['test_mode'] && 'production' === wp_get_environment_type() ) { throw new \InvalidArgumentException( 'Test payments cannot be enabled in production.' ); }
		if ( ! $config['test_mode'] && 'https' !== wp_parse_url( home_url( '/' ), PHP_URL_SCHEME ) ) { throw new \InvalidArgumentException( 'Use HTTPS on the management site before enabling live payment.' ); }
		if ( count( self::trusted_hosts( $config ) ) > 32 ) { throw new \InvalidArgumentException( 'Payment host trust must contain no more than 32 unique hosts including the gateway.' ); }
	}

	public static function trusted_hosts( array $config ): array {
		$hosts = self::hosts( $config['payment_hosts'] ?? array() );
		$host = wp_parse_url( (string) ( $config['gateway'] ?? '' ), PHP_URL_HOST );
		if ( is_string( $host ) && '' !== $host ) { $hosts[] = strtolower( $host ); }
		return array_values( array_unique( $hosts ) );
	}

	private static function commit( array $snapshot, array $settings ): void {
		global $wpdb;
		$next = serialize( array( 'version' => 1, 'revision' => $snapshot['revision'] + 1, 'settings' => array_intersect_key( $settings, self::defaults() ) ) );
		if ( null === $snapshot['serialized'] ) {
			$changed = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,%s,'no')", self::OPTION, $next ) );
		} else {
			$changed = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value=%s,autoload='no' WHERE option_name=%s AND BINARY option_value=BINARY %s", $next, self::OPTION, $snapshot['serialized'] ) );
		}
		if ( false === $changed || '' !== (string) $wpdb->last_error ) { throw new \RuntimeException( 'Ultipay settings were not saved.' ); }
		if ( 1 !== $changed ) { throw new \RuntimeException( 'Ultipay settings changed. Reload before saving again.' ); }
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
	}

	private static function guard_revision( int $current, $value ): void {
		if ( ! is_int( $value ) && ( ! is_string( $value ) || ! preg_match( '/\A(?:0|[1-9][0-9]{0,14})\z/', $value ) ) ) {
			throw new \InvalidArgumentException( 'Ultipay settings changed. Reload before saving again.' );
		}
		if ( (string) $current !== (string) $value ) { throw new \InvalidArgumentException( 'Ultipay settings changed. Reload before saving again.' ); }
	}

	// ---- 字段规范化 ----

	public static function flag( $value ): bool {
		if ( ! in_array( $value, array( true, false, 'yes', 'no', '1', '0', 1, 0, '' ), true ) ) { throw new \InvalidArgumentException( 'Ultipay settings are invalid.' ); }
		return in_array( $value, array( true, 'yes', '1', 1 ), true );
	}

	private static function plain( $value, int $limit ): string {
		if ( ! is_string( $value ) || mb_strlen( $value ) > $limit ) { throw new \InvalidArgumentException( 'Payment display text is invalid.' ); }
		return trim( wp_strip_all_tags( $value, true ) );
	}

	private static function merchant( $value ): string {
		if ( ! is_string( $value ) ) { throw new \InvalidArgumentException( 'Ultipay merchant configuration is invalid.' ); }
		$value = trim( $value );
		if ( '' !== $value && ! preg_match( '/\A[A-Za-z0-9_-]{1,128}\z/D', $value ) ) { throw new \InvalidArgumentException( 'Ultipay merchant configuration is invalid.' ); }
		return $value;
	}

	/** 平台公钥：公开资料，原样保存。$strict 时真正解析一次，解不出来就不收。 */
	private static function key_text( $value, bool $strict = false ): string {
		if ( ! is_string( $value ) || strlen( $value ) > 4096 || preg_match( '/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value ) ) {
			throw new \InvalidArgumentException( 'Payment platform public key is invalid.' );
		}
		$value = trim( $value );
		if ( $strict && '' !== $value && '' === Signature::public_key( $value ) ) { throw new \InvalidArgumentException( 'Payment platform public key is invalid.' ); }
		return $value;
	}

	private static function token( $value ): string {
		return is_string( $value ) && 1 === preg_match( '/\A[a-f0-9]{32}\z/D', $value ) ? $value : '';
	}

	private static function site_ids( $value ): array {
		if ( ! is_array( $value ) || count( $value ) > 1000 ) { throw new \InvalidArgumentException( 'Store authorization is invalid.' ); }
		$out = array();
		foreach ( $value as $id ) {
			if ( ( ! is_int( $id ) && ! is_string( $id ) ) || ! preg_match( '/\A[1-9][0-9]{0,18}\z/', (string) $id ) ) { throw new \InvalidArgumentException( 'Store authorization is invalid.' ); }
			$out[] = (int) $id;
		}
		sort( $out, SORT_NUMERIC );
		return array_values( array_unique( $out ) );
	}

	public static function hosts( $input ): array {
		if ( is_string( $input ) ) { $input = preg_split( '/[\s,]+/', $input, -1, PREG_SPLIT_NO_EMPTY ); }
		if ( ! is_array( $input ) || count( $input ) > 32 ) { throw new \InvalidArgumentException( 'Payment hosts are invalid.' ); }
		$hosts = array();
		foreach ( $input as $value ) {
			if ( ! is_string( $value ) ) { throw new \InvalidArgumentException( 'Payment hosts are invalid.' ); }
			$host = strtolower( trim( $value ) );
			if ( ! self::hostname( $host ) ) { throw new \InvalidArgumentException( 'Payment hosts are invalid.' ); }
			$hosts[] = $host;
		}
		return array_values( array_unique( $hosts ) );
	}

	/** 只接受公网 HTTPS 源，不带路径和查询串。 */
	public static function origin( string $origin ): string {
		$origin = trim( $origin );
		if ( '' === $origin ) { return ''; }
		$parts = wp_parse_url( $origin );
		if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || empty( $parts['host'] )
			|| isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] )
			|| ( isset( $parts['port'] ) && 443 !== $parts['port'] ) || ! in_array( $parts['path'] ?? '', array( '', '/' ), true ) ) {
			throw new \InvalidArgumentException( 'Ultipay gateway must be a public HTTPS origin.' );
		}
		$host = strtolower( $parts['host'] );
		$canonical = 'https://' . $host;
		if ( ! self::hostname( $host ) || false === wp_http_validate_url( $canonical ) || ! self::public_host( $host ) ) {
			throw new \InvalidArgumentException( 'Ultipay gateway must be a public HTTPS origin.' );
		}
		return $canonical;
	}

	/** 收银台地址只认明确放行过的域名，不认返回里带来的任意主机。 */
	public static function payment_url( string $url, array $config ): bool {
		try {
			if ( '' === $url || strlen( $url ) > 8192 || preg_match( '/[\x00-\x20\x7f\\\\]/', $url ) ) { return false; }
			$parts = wp_parse_url( $url );
			if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || empty( $parts['host'] )
				|| isset( $parts['user'] ) || isset( $parts['pass'] ) || ( isset( $parts['port'] ) && 443 !== $parts['port'] ) ) { return false; }
			$host = strtolower( $parts['host'] );
			$trusted = self::hosts( $config['payment_hosts'] ?? array() );
			$gateway_host = wp_parse_url( (string) ( $config['gateway'] ?? '' ), PHP_URL_HOST );
			if ( is_string( $gateway_host ) && '' !== $gateway_host ) { $trusted[] = strtolower( $gateway_host ); }
			return self::hostname( $host ) && in_array( $host, $trusted, true )
				&& false !== wp_http_validate_url( $url ) && self::public_host( $host );
		} catch ( \Throwable $error ) { return false; }
	}

	private static function hostname( string $host ): bool {
		return strlen( $host ) <= 253 && false === filter_var( $host, FILTER_VALIDATE_IP )
			&& 1 === preg_match( '/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?\z/', $host );
	}

	private static function public_host( string $host ): bool {
		if ( array_key_exists( $host, self::$public_hosts ) ) { return self::$public_hosts[ $host ]; }
		$addresses = @gethostbynamel( $host );
		$addresses = is_array( $addresses ) ? $addresses : array();
		if ( function_exists( 'dns_get_record' ) ) {
			$records = @dns_get_record( $host, DNS_AAAA );
			if ( is_array( $records ) ) {
				foreach ( $records as $record ) {
					if ( isset( $record['ipv6'] ) && is_string( $record['ipv6'] ) ) { $addresses[] = $record['ipv6']; }
				}
			}
		}
		$public = array() !== $addresses;
		foreach ( $addresses as $ip ) {
			if ( ! self::public_ip( $ip ) ) { $public = false; break; }
		}
		self::$public_hosts[ $host ] = $public;
		return $public;
	}

	private static function public_ip( string $ip ): bool {
		$flags = defined( 'FILTER_FLAG_GLOBAL_RANGE' ) ? FILTER_FLAG_GLOBAL_RANGE : FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, $flags ) ) { return false; }
		$binary = inet_pton( $ip );
		if ( false === $binary ) { return false; }
		if ( 16 === strlen( $binary ) ) {
			if ( substr( $binary, 0, 12 ) === str_repeat( "\0", 10 ) . "\xff\xff" ) {
				$mapped = inet_ntop( substr( $binary, 12 ) );
				return is_string( $mapped ) && self::public_ip( $mapped );
			}
			return ( ord( $binary[0] ) & 0xe0 ) === 0x20
				&& substr( $binary, 0, 4 ) !== "\x20\x01\x0d\xb8"
				&& substr( $binary, 0, 2 ) !== "\x20\x02"
				&& ! ( substr( $binary, 0, 2 ) === "\x20\x01" && ( ord( $binary[2] ) & 0xfe ) === 0 );
		}
		$octets = array_values( unpack( 'C4', $binary ) );
		if ( 0 === $octets[0] || 10 === $octets[0] || 127 === $octets[0] || $octets[0] >= 224
			|| ( 169 === $octets[0] && 254 === $octets[1] )
			|| ( 172 === $octets[0] && $octets[1] >= 16 && $octets[1] <= 31 )
			|| ( 192 === $octets[0] && 168 === $octets[1] ) ) { return false; }
		if ( 100 === $octets[0] && $octets[1] >= 64 && $octets[1] <= 127 ) { return false; }
		if ( 192 === $octets[0] && ( ( 0 === $octets[1] && in_array( $octets[2], array( 0, 2 ), true ) ) || ( 88 === $octets[1] && 99 === $octets[2] ) ) ) { return false; }
		return ! ( ( 198 === $octets[0] && ( in_array( $octets[1], array( 18, 19 ), true ) || ( 51 === $octets[1] && 100 === $octets[2] ) ) )
			|| ( 203 === $octets[0] && 0 === $octets[1] && 113 === $octets[2] ) );
	}
}
