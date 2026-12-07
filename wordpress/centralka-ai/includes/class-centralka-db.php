<?php
/**
 * Database layer for Centralka AI calls.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Centralka_AI_DB {

	const DB_VERSION_OPTION = 'centralka_ai_db_version';
	const DB_VERSION        = '1.0.0';

	/**
	 * Full table name with WP prefix.
	 */
	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'centralka_calls';
	}

	/**
	 * Create or update the custom calls table via dbDelta.
	 */
	public static function create_table() {
		global $wpdb;
		$table           = self::table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			call_uuid VARCHAR(64) NOT NULL,
			caller_phone VARCHAR(64) NOT NULL DEFAULT '',
			duration_sec INT(10) UNSIGNED NOT NULL DEFAULT 0,
			started_at DATETIME NULL DEFAULT NULL,
			created_at DATETIME NOT NULL,
			urgency VARCHAR(16) NOT NULL DEFAULT 'normal',
			status VARCHAR(24) NOT NULL DEFAULT 'new',
			work_mode VARCHAR(24) NOT NULL DEFAULT 'standard',
			off_topic_blocked TINYINT(1) NOT NULL DEFAULT 0,
			is_vip TINYINT(1) NOT NULL DEFAULT 0,
			vip_label VARCHAR(128) NOT NULL DEFAULT '',
			summary TEXT NULL,
			context TEXT NULL,
			personal_data LONGTEXT NULL,
			transcript LONGTEXT NULL,
			notes TEXT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY call_uuid (call_uuid),
			KEY status_idx (status),
			KEY urgency_idx (urgency),
			KEY created_idx (created_at),
			KEY caller_idx (caller_phone)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
	}

	/**
	 * Upgrade schema if plugin version bumped without reactivation.
	 */
	public static function maybe_upgrade() {
		if ( get_option( self::DB_VERSION_OPTION ) !== self::DB_VERSION ) {
			self::create_table();
		}
	}

	/**
	 * Insert or update a call record by call_uuid.
	 */
	public static function upsert_call( array $data ) {
		global $wpdb;
		$table = self::table_name();

		$existing_id = $wpdb->get_var(
			$wpdb->prepare( "SELECT id FROM {$table} WHERE call_uuid = %s", $data['call_uuid'] )
		);

		$row = array(
			'call_uuid'         => $data['call_uuid'],
			'caller_phone'      => $data['caller_phone'],
			'duration_sec'      => (int) $data['duration_sec'],
			'started_at'        => $data['started_at'],
			'urgency'           => $data['urgency'],
			'work_mode'         => $data['work_mode'],
			'off_topic_blocked' => ! empty( $data['off_topic_blocked'] ) ? 1 : 0,
			'is_vip'            => ! empty( $data['is_vip'] ) ? 1 : 0,
			'vip_label'         => $data['vip_label'],
			'summary'           => $data['summary'],
			'context'           => $data['context'],
			'personal_data'     => wp_json_encode( $data['personal_data'], JSON_UNESCAPED_UNICODE ),
			'transcript'        => wp_json_encode( $data['transcript'], JSON_UNESCAPED_UNICODE ),
		);

		if ( $existing_id ) {
			$wpdb->update( $table, $row, array( 'id' => (int) $existing_id ) );
			return (int) $existing_id;
		}

		$row['status']     = 'new';
		$row['created_at'] = current_time( 'mysql', true );
		$row['notes']      = '';

		$wpdb->insert( $table, $row );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Fetch a single call by ID.
	 */
	public static function get_call( $id ) {
		global $wpdb;
		$table = self::table_name();
		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", (int) $id ),
			ARRAY_A
		);
	}

	/**
	 * Query calls with filters and pagination.
	 */
	public static function query_calls( array $args = array() ) {
		global $wpdb;
		$table = self::table_name();

		$status   = isset( $args['status'] ) ? sanitize_key( $args['status'] ) : '';
		$urgency  = isset( $args['urgency'] ) ? sanitize_key( $args['urgency'] ) : '';
		$search   = isset( $args['search'] ) ? trim( (string) $args['search'] ) : '';
		$per_page = isset( $args['per_page'] ) ? max( 1, (int) $args['per_page'] ) : 20;
		$page     = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		$offset   = ( $page - 1 ) * $per_page;

		$where  = array( '1=1' );
		$params = array();

		if ( $status && 'all' !== $status ) {
			$where[]  = 'status = %s';
			$params[] = $status;
		}
		if ( $urgency && 'all' !== $urgency ) {
			$where[]  = 'urgency = %s';
			$params[] = $urgency;
		}
		if ( '' !== $search ) {
			$like     = '%' . $wpdb->esc_like( $search ) . '%';
			$where[]  = '(caller_phone LIKE %s OR summary LIKE %s OR context LIKE %s OR personal_data LIKE %s OR vip_label LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		$where_sql = implode( ' AND ', $where );

		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}";
		$total     = empty( $params )
			? (int) $wpdb->get_var( $count_sql )
			: (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) );

		$items_sql    = "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY id DESC LIMIT %d OFFSET %d";
		$items_params = array_merge( $params, array( $per_page, $offset ) );
		$items        = $wpdb->get_results( $wpdb->prepare( $items_sql, $items_params ), ARRAY_A );

		return array(
			'items' => is_array( $items ) ? $items : array(),
			'total' => $total,
		);
	}

	/**
	 * Count calls grouped by status.
	 */
	public static function count_by_status() {
		global $wpdb;
		$table = self::table_name();
		$rows  = $wpdb->get_results( "SELECT status, COUNT(*) AS cnt FROM {$table} GROUP BY status", ARRAY_A );

		$counts = array(
			'all'         => 0,
			'new'         => 0,
			'in_progress' => 0,
			'done'        => 0,
		);
		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$st            = $row['status'];
				$cnt           = (int) $row['cnt'];
				$counts['all'] += $cnt;
				if ( isset( $counts[ $st ] ) ) {
					$counts[ $st ] = $cnt;
				}
			}
		}
		return $counts;
	}

	/**
	 * Update status and notes for a call.
	 */
	public static function update_call( $id, $status, $notes ) {
		global $wpdb;
		$table   = self::table_name();
		$allowed = array( 'new', 'in_progress', 'done' );
		if ( ! in_array( $status, $allowed, true ) ) {
			$status = 'new';
		}
		return $wpdb->update(
			$table,
			array(
				'status' => $status,
				'notes'  => $notes,
			),
			array( 'id' => (int) $id )
		);
	}

	/**
	 * Permanently delete a call record (GDPR/RODO).
	 */
	public static function delete_call( $id ) {
		global $wpdb;
		$table = self::table_name();
		return $wpdb->delete( $table, array( 'id' => (int) $id ), array( '%d' ) );
	}

	/**
	 * Purge records older than N days.
	 */
	public static function purge_older_than( $days ) {
		global $wpdb;
		$table  = self::table_name();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( (int) $days * DAY_IN_SECONDS ) );
		return $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", $cutoff ) );
	}

	/**
	 * Summary statistics for dashboard widget.
	 */
	public static function get_stats() {
		global $wpdb;
		$table      = self::table_name();
		$today_utc  = gmdate( 'Y-m-d 00:00:00' );
		$month_utc  = gmdate( 'Y-m-01 00:00:00' );
		$today_cnt  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE created_at >= %s", $today_utc ) );
		$month_cnt  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE created_at >= %s", $month_utc ) );
		$off_cnt    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE off_topic_blocked = 1" );
		$status_cnt = self::count_by_status();

		return array(
			'today'             => $today_cnt,
			'month'             => $month_cnt,
			'off_topic_blocked' => $off_cnt,
			'counts'            => $status_cnt,
		);
	}
}
