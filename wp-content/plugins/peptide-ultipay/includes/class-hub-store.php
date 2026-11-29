<?php
/**
 * 总后台的付款记录、结果投递队列和往来记录。三张自己的表，和 panapay 的表没有关系。
 *
 * 财务上的两道闸：
 *  - attempts.active_order 唯一索引：同一个店铺的同一个订单，同一时间只能有一次「在建/已建」的付款。
 *  - events.unique_order / unique_tx 唯一索引：同一个订单只能有一条成功事件，
 *    同一个上游交易号也只能记一次。回调重放、payout.ready、退款都不会再记一次收款。
 */
namespace VialCove\Ultipay;

defined( 'ABSPATH' ) || exit;

final class Hub_Store {

	public const VERSION = '1';
	public const OPTION  = 'vc_ultipay_db';

	public static function table( string $name ): string {
		global $wpdb;
		if ( ! in_array( $name, array( 'attempts', 'events', 'logs' ), true ) ) { throw new \RuntimeException( 'invalid_table' ); }
		return $wpdb->prefix . 'vc_ultipay_' . $name;
	}

	public static function installed(): bool { return self::VERSION === get_option( self::OPTION ); }

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$a = self::table( 'attempts' );
		$e = self::table( 'events' );
		$l = self::table( 'logs' );
		$collate = $wpdb->get_charset_collate();
		dbDelta( "CREATE TABLE {$a} (
 ref varchar(32) NOT NULL,
 site_id bigint(20) unsigned NOT NULL,
 site_uuid varchar(64) NOT NULL,
 order_id bigint(20) unsigned NOT NULL,
 local_reference varchar(96) NOT NULL,
 request_hash char(64) NOT NULL,
 state varchar(16) NOT NULL,
 owner_token char(32) NOT NULL,
 active_order char(64) DEFAULT NULL,
 amount varchar(40) NOT NULL,
 currency varchar(8) NOT NULL,
 merchant_id varchar(128) NOT NULL,
 gateway varchar(255) NOT NULL,
 platform_key text NOT NULL,
 payment_hosts text NOT NULL,
 checkout_url text NOT NULL,
 provider_order varchar(64) NOT NULL DEFAULT '',
 test_mode tinyint(1) NOT NULL DEFAULT 1,
 note varchar(255) NOT NULL DEFAULT '',
 created_at bigint(20) unsigned NOT NULL,
 updated_at bigint(20) unsigned NOT NULL,
 PRIMARY KEY  (ref),
 UNIQUE KEY store_reference (site_id,local_reference),
 UNIQUE KEY active_order (active_order),
 KEY store_order (site_id,order_id)
) {$collate};
CREATE TABLE {$e} (
 event_id char(64) NOT NULL,
 ref varchar(32) NOT NULL,
 status varchar(24) NOT NULL,
 checkout_id varchar(128) NOT NULL DEFAULT '',
 unique_tx char(64) DEFAULT NULL,
 unique_order char(64) DEFAULT NULL,
 delivery_state varchar(16) NOT NULL,
 disposition varchar(16) NOT NULL DEFAULT '',
 tries int(10) unsigned NOT NULL DEFAULT 0,
 next_delivery bigint(20) unsigned NOT NULL,
 last_error varchar(64) NOT NULL DEFAULT '',
 created_at bigint(20) unsigned NOT NULL,
 updated_at bigint(20) unsigned NOT NULL,
 PRIMARY KEY  (event_id),
 UNIQUE KEY unique_tx (unique_tx),
 UNIQUE KEY unique_order (unique_order),
 KEY delivery (delivery_state,next_delivery),
 KEY reference_id (ref)
) {$collate};
CREATE TABLE {$l} (
 id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 ref varchar(32) NOT NULL,
 kind varchar(16) NOT NULL,
 result varchar(120) NOT NULL,
 body text NOT NULL,
 created_at bigint(20) unsigned NOT NULL,
 PRIMARY KEY  (id),
 KEY reference_id (ref,id)
) {$collate};" );
		// 唯一索引是这套东西的财务前提：建不出来就不要把版本标记写上去。
		foreach ( array(
			$a => array( 'PRIMARY' => array( 'ref' ), 'store_reference' => array( 'site_id', 'local_reference' ), 'active_order' => array( 'active_order' ) ),
			$e => array( 'PRIMARY' => array( 'event_id' ), 'unique_tx' => array( 'unique_tx' ), 'unique_order' => array( 'unique_order' ) ),
		) as $table => $keys ) {
			foreach ( $keys as $key => $columns ) {
				$rows = $wpdb->get_results( $wpdb->prepare( "SHOW INDEX FROM {$table} WHERE Key_name=%s", $key ), ARRAY_A );
				if ( ! is_array( $rows ) || count( $rows ) !== count( $columns ) || '' !== (string) $wpdb->last_error ) { throw new \RuntimeException( 'ultipay_storage_unavailable' ); }
				foreach ( $rows as $i => $row ) {
					if ( 0 !== (int) $row['Non_unique'] || $row['Column_name'] !== $columns[ $i ] || null !== $row['Sub_part'] ) { throw new \RuntimeException( 'ultipay_storage_unavailable' ); }
				}
			}
		}
		update_option( self::OPTION, self::VERSION, false );
	}

	public static function get( string $ref ): ?array {
		global $wpdb;
		$t = self::table( 'attempts' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE ref=%s LIMIT 2", $ref ), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) { throw new \RuntimeException( 'ultipay_storage_unavailable' ); }
		return 1 === count( $rows ) ? $rows[0] : null;
	}

	public static function find( int $site_id, string $reference ): ?array {
		global $wpdb;
		$t = self::table( 'attempts' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE site_id=%d AND local_reference=%s LIMIT 2", $site_id, $reference ), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) { throw new \RuntimeException( 'ultipay_storage_unavailable' ); }
		return 1 === count( $rows ) ? $rows[0] : null;
	}

	/** 只有抢到这次唯一插入的调用方，才可以去收单方建单。 */
	public static function reserve( array $record ): array {
		global $wpdb;
		$record['active_order'] = hash( 'sha256', $record['site_id'] . '|' . $record['site_uuid'] . '|' . $record['order_id'] );
		$t = self::table( 'attempts' );
		$cols = array_keys( $record );
		$sql = 'INSERT IGNORE INTO ' . $t . ' (`' . implode( '`,`', $cols ) . '`) VALUES (' . implode( ',', array_fill( 0, count( $cols ), '%s' ) ) . ')';
		$inserted = $wpdb->query( $wpdb->prepare( $sql, ...array_values( $record ) ) );
		if ( false === $inserted || '' !== (string) $wpdb->last_error ) { throw new \RuntimeException( 'ultipay_storage_unavailable' ); }
		$row = self::find( (int) $record['site_id'], (string) $record['local_reference'] );
		if ( ! $row || ! hash_equals( (string) $record['site_uuid'], (string) $row['site_uuid'] )
			|| ! hash_equals( (string) $record['request_hash'], (string) $row['request_hash'] ) ) {
			throw new Protocol_Error( 'payment_reference_conflict', 409 );
		}
		return array( 'winner' => 1 === $inserted, 'row' => $row );
	}

	public static function finish_create( array $record, array $response ): void {
		global $wpdb;
		$state = in_array( $response['state'] ?? '', array( 'created', 'failed', 'unknown' ), true ) ? $response['state'] : 'unknown';
		$data = array( 'state' => $state, 'updated_at' => time(), 'checkout_url' => '', 'provider_order' => '', 'note' => substr( (string) ( $response['note'] ?? '' ), 0, 255 ) );
		// 创建失败才放掉订单占用：unknown 时请款可能已经建好，占用必须留着。
		if ( 'failed' === $state ) { $data['active_order'] = null; }
		if ( 'created' === $state ) {
			$data['checkout_url'] = (string) $response['url'];
			$data['provider_order'] = substr( (string) ( $response['provider_order_id'] ?? '' ), 0, 64 );
		}
		$updated = $wpdb->update( self::table( 'attempts' ), $data, array( 'ref' => $record['ref'], 'state' => 'creating', 'owner_token' => $record['owner_token'] ) );
		if ( 1 !== $updated ) { throw new \RuntimeException( 'ultipay_creation_unconfirmed' ); }
	}

	/**
	 * 记一条收单方结果。写进 events 就等于进了投递队列，收单方的 2xx 不依赖店铺在不在线。
	 * 只有 SUCCEEDED 占唯一索引；同一订单第二条成功、或同一上游交易号重复，都会落到
	 * review，保留证据而不会再给店铺回写一次收款。
	 */
	public static function receive( array $attempt, string $status, string $checkout_id ): array {
		global $wpdb;
		$t = self::table( 'events' );
		$event = hash( 'sha256', $attempt['ref'] . '|' . $status . '|' . $checkout_id );
		$success = 'SUCCEEDED' === $status;
		$unique_tx = $success ? hash( 'sha256', $attempt['gateway'] . '|' . $attempt['merchant_id'] . '|' . $checkout_id ) : '';
		$unique_order = $success ? hash( 'sha256', $attempt['site_id'] . '|' . $attempt['site_uuid'] . '|' . $attempt['order_id'] ) : '';
		$inserted = $wpdb->query( $wpdb->prepare(
			"INSERT IGNORE INTO {$t} (event_id,ref,status,checkout_id,unique_tx,unique_order,delivery_state,disposition,tries,next_delivery,last_error,created_at,updated_at)
			 VALUES (%s,%s,%s,%s,NULLIF(%s,''),NULLIF(%s,''),%s,'',0,%d,'',%d,%d)",
			$event, $attempt['ref'], $status, $checkout_id, $unique_tx, $unique_order, $success ? 'pending' : 'review', time(), time(), time()
		) );
		if ( false === $inserted || '' !== (string) $wpdb->last_error ) { throw new \RuntimeException( 'ultipay_event_unconfirmed' ); }
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE event_id=%s", $event ), ARRAY_A );
		if ( ! is_array( $row ) && 0 === $inserted ) {
			// 唯一索引被别的订单或别的交易号占了：留证据，绝不再回写一次成功。
			$inserted = $wpdb->query( $wpdb->prepare(
				"INSERT IGNORE INTO {$t} (event_id,ref,status,checkout_id,delivery_state,disposition,tries,next_delivery,last_error,created_at,updated_at)
				 VALUES (%s,%s,%s,%s,'review','review',0,%d,'conflict',%d,%d)",
				$event, $attempt['ref'], $status, $checkout_id, time(), time(), time()
			) );
			if ( false === $inserted || '' !== (string) $wpdb->last_error ) { throw new \RuntimeException( 'ultipay_event_unconfirmed' ); }
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE event_id=%s", $event ), ARRAY_A );
		}
		if ( ! is_array( $row ) || ! hash_equals( (string) $attempt['ref'], (string) $row['ref'] ) || $row['status'] !== $status ) {
			throw new \RuntimeException( 'ultipay_event_unconfirmed' );
		}
		return $row;
	}

	/**
	 * 一条收单方往来记录。诊断第一笔真实付款全靠它，所以每笔付款留到 40 条。
	 * 只存固定的几个字段，不存完整报文、不存签名。
	 */
	public static function log( string $ref, string $kind, string $result, array $fields = array() ): void {
		global $wpdb;
		try {
			$keep = array( 'event', 'status', 'checkout_id', 'provider_order', 'event_id', 'amount', 'currency', 'merchant', 'order_id', 'need_registration', 'message', 'detail', 'HTTP 状态' );
			$body = array();
			foreach ( $keep as $key ) {
				if ( ! array_key_exists( $key, $fields ) ) { continue; }
				$value = $fields[ $key ];
				$body[ $key ] = is_scalar( $value ) || null === $value
					? substr( (string) ( is_bool( $value ) ? var_export( $value, true ) : $value ), 0, 200 )
					: substr( (string) wp_json_encode( $value ), 0, 400 );
			}
			$t = self::table( 'logs' );
			$wpdb->query( $wpdb->prepare( "INSERT INTO {$t} (ref,kind,result,body,created_at) VALUES (%s,%s,%s,%s,%d)",
				substr( $ref, 0, 32 ), substr( $kind, 0, 16 ), substr( $result, 0, 120 ), (string) wp_json_encode( $body ), time() ) );
			// 每笔付款只留最近 40 条。
			$keep_from = $wpdb->get_var( $wpdb->prepare( "SELECT MIN(id) FROM (SELECT id FROM {$t} WHERE ref=%s ORDER BY id DESC LIMIT 40) k", $ref ) );
			if ( null !== $keep_from ) {
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$t} WHERE ref=%s AND id < %d", $ref, (int) $keep_from ) );
			}
		} catch ( \Throwable $ignored ) { /* 记日志失败不能影响收款。 */ }
	}

	/** @return array<int,array> 这笔付款的往来记录，新的在前。 */
	public static function logs( string $ref, int $limit = 40 ): array {
		global $wpdb;
		$t = self::table( 'logs' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT kind,result,body,created_at FROM {$t} WHERE ref=%s ORDER BY id DESC LIMIT %d", $ref, min( 40, max( 1, $limit ) ) ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	public static function pending( int $limit = 10 ): array {
		global $wpdb;
		$t = self::table( 'events' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE delivery_state='pending' AND next_delivery<=%d ORDER BY created_at,event_id LIMIT %d", time(), min( 30, max( 1, $limit ) ) ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/** 领一个短投递窗口；重复投递在店铺那边的订单闸门上仍然安全。 */
	public static function claim_delivery( string $event ): ?array {
		global $wpdb;
		$t = self::table( 'events' );
		$claimed = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET next_delivery=%d,tries=tries+1,updated_at=%d WHERE event_id=%s AND delivery_state='pending' AND next_delivery<=%d", time() + 120, time(), $event, time() ) );
		if ( false === $claimed || '' !== (string) $wpdb->last_error ) { throw new \RuntimeException( 'ultipay_event_unconfirmed' ); }
		return 1 === $claimed ? $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE event_id=%s", $event ), ARRAY_A ) : null;
	}

	public static function delivery_result( string $event, string $state, string $disposition = '', string $error = '' ): void {
		global $wpdb;
		if ( ! in_array( $state, array( 'pending', 'delivered', 'review' ), true ) || ! in_array( $disposition, array( '', 'paid', 'review' ), true ) ) {
			throw new \RuntimeException( 'ultipay_event_invalid' );
		}
		$wpdb->update( self::table( 'events' ), array(
			'delivery_state' => $state, 'disposition' => $disposition, 'last_error' => substr( $error, 0, 64 ),
			'next_delivery' => time() + 300, 'updated_at' => time(),
		), array( 'event_id' => $event ) );
	}

	/** 这个订单是不是已经有一条成功事件了。 */
	public static function has_success( int $site_id, string $uuid, int $order_id ): bool {
		global $wpdb;
		$a = self::table( 'attempts' );
		$e = self::table( 'events' );
		$found = $wpdb->get_var( $wpdb->prepare(
			"SELECT e.event_id FROM {$e} e INNER JOIN {$a} a ON a.ref=e.ref WHERE a.site_id=%d AND a.site_uuid=%s AND a.order_id=%d AND e.status='SUCCEEDED' AND e.unique_order IS NOT NULL LIMIT 1",
			$site_id, $uuid, $order_id
		) );
		if ( '' !== (string) $wpdb->last_error ) { throw new \RuntimeException( 'ultipay_storage_unavailable' ); }
		return null !== $found;
	}

	/** 后台列表：最近的付款和它最有代表性的那条事件。 */
	public static function ledger( int $site_id = 0, int $limit = 50 ): array {
		global $wpdb;
		$a = self::table( 'attempts' );
		$e = self::table( 'events' );
		$where = $site_id > 0 ? $wpdb->prepare( ' WHERE a.site_id=%d', $site_id ) : '';
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT a.*,
			 (SELECT status FROM {$e} x WHERE x.ref=a.ref ORDER BY (x.status='SUCCEEDED') DESC,x.created_at DESC LIMIT 1) AS event_status,
			 (SELECT delivery_state FROM {$e} x WHERE x.ref=a.ref ORDER BY (x.status='SUCCEEDED') DESC,x.created_at DESC LIMIT 1) AS delivery_state,
			 (SELECT disposition FROM {$e} x WHERE x.ref=a.ref ORDER BY (x.status='SUCCEEDED') DESC,x.created_at DESC LIMIT 1) AS disposition
			 FROM {$a} a{$where} ORDER BY a.created_at DESC,a.ref DESC LIMIT %d", min( 200, max( 1, $limit ) )
		), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	public static function summary(): array {
		global $wpdb;
		$a = self::table( 'attempts' );
		$e = self::table( 'events' );
		$currencies = $wpdb->get_results( "SELECT a.currency,CAST(SUM(CAST(a.amount AS DECIMAL(24,8))) AS CHAR) AS amount,COUNT(*) AS count FROM {$e} e INNER JOIN {$a} a ON a.ref=e.ref WHERE e.status='SUCCEEDED' AND e.unique_tx IS NOT NULL GROUP BY a.currency ORDER BY a.currency", ARRAY_A );
		$counts = $wpdb->get_row( "SELECT SUM(delivery_state='pending') AS pending, SUM(delivery_state='review' OR disposition='review') AS review FROM {$e}", ARRAY_A );
		return array(
			'currencies' => is_array( $currencies ) ? $currencies : array(),
			'pending'    => (int) ( $counts['pending'] ?? 0 ),
			'review'     => (int) ( $counts['review'] ?? 0 ),
		);
	}
}
