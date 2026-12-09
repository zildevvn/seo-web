<?php
/**
 * Action Plan Repository (Persistent Custom Table Storage).
 *
 * @package SEO_Web
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Persists SEO Action Plan tasks, baseline metrics, user notes, and history logs.
 */
class SEO_Web_Action_Plan_Repository {

	/**
	 * Database schema version option key.
	 *
	 * @var string
	 */
	const DB_VERSION_OPTION = 'seo_web_action_plan_db_version';
	const DB_VERSION        = '1.1.0';

	/**
	 * Allowed task statuses.
	 *
	 * @var string[]
	 */
	const ALLOWED_STATUSES = array( 'pending', 'in_progress', 'completed', 'dismissed' );

	/**
	 * Full table name with WordPress prefix.
	 *
	 * @return string
	 */
	public static function get_table_name() {
		global $wpdb;
		return $wpdb->prefix . 'seo_web_action_plans';
	}

	/**
	 * Create or upgrade the custom action plans table.
	 *
	 * @return void
	 */
	public static function create_table() {
		global $wpdb;

		$table_name      = self::get_table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			web_id bigint(20) unsigned NOT NULL,
			task_key char(32) NOT NULL,
			rule_type varchar(64) NOT NULL,
			priority varchar(16) NOT NULL DEFAULT 'medium',
			priority_score smallint(5) unsigned NOT NULL DEFAULT 50,
			title varchar(255) NOT NULL,
			target_url text NOT NULL,
			target_keyword varchar(255) NOT NULL DEFAULT '',
			diagnosis text NOT NULL,
			checklist longtext NOT NULL,
			baseline_metrics longtext NOT NULL,
			current_metrics longtext NOT NULL,
			status varchar(24) NOT NULL DEFAULT 'pending',
			user_note text NOT NULL,
			history_log longtext NOT NULL,
			impact_tracking longtext NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY task_key (task_key),
			KEY web_status (web_id, status),
			KEY web_rule (web_id, rule_type)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
	}

	/**
	 * Ensure table exists even if plugin was updated without re-activation.
	 *
	 * @return void
	 */
	public function maybe_install_table() {
		if ( self::DB_VERSION !== get_option( self::DB_VERSION_OPTION ) ) {
			self::create_table();
		}
	}

	/**
	 * Build deterministic task key.
	 *
	 * @param int    $web_id         Website post ID.
	 * @param string $rule_type      Analyzer rule ID.
	 * @param string $target_url     Target URL.
	 * @param string $target_keyword Target keyword.
	 * @return string 32-char MD5 hash.
	 */
	public function build_task_key( $web_id, $rule_type, $target_url, $target_keyword ) {
		return md5( intval( $web_id ) . '|' . (string) $rule_type . '|' . (string) $target_url . '|' . (string) $target_keyword );
	}

	/**
	 * Upsert analyzed tasks while preserving status, baseline_metrics, notes, and history_log.
	 *
	 * @param int   $web_id         Website post ID.
	 * @param array $analyzed_tasks Array of normalized tasks from analyzers.
	 * @return void
	 */
	public function upsert_tasks( $web_id, array $analyzed_tasks ) {
		global $wpdb;

		$this->maybe_install_table();
		$table  = self::get_table_name();
		$web_id = intval( $web_id );
		$now    = current_time( 'mysql' );

		foreach ( $analyzed_tasks as $task ) {
			$rule_type      = sanitize_key( $task['rule_type'] ?? '' );
			$target_url     = (string) ( $task['target_url'] ?? '' );
			$target_keyword = sanitize_text_field( $task['target_keyword'] ?? '' );
			$task_key       = $this->build_task_key( $web_id, $rule_type, $target_url, $target_keyword );

			$priority       = in_array( $task['priority'] ?? '', array( 'high', 'medium', 'low' ), true ) ? $task['priority'] : 'medium';
			$priority_score = max( 0, min( 100, intval( $task['priority_score'] ?? 50 ) ) );
			$title          = sanitize_text_field( $task['title'] ?? '' );
			$diagnosis      = sanitize_textarea_field( $task['diagnosis'] ?? '' );
			$checklist_raw  = $task['checklist'] ?? array();
			$checklist_json = wp_json_encode( is_array( $checklist_raw ) ? $checklist_raw : array() );
			$metrics_json   = wp_json_encode( (array) ( $task['metrics'] ?? array() ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$existing_id = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM {$table} WHERE task_key = %s LIMIT 1",
					$task_key
				)
			);

			if ( $existing_id ) {
				// Preserve status, baseline_metrics, user_note, and history_log; update current_metrics & diagnosis.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->update(
					$table,
					array(
						'priority'        => $priority,
						'priority_score'  => $priority_score,
						'title'           => $title,
						'diagnosis'       => $diagnosis,
						'checklist'       => $checklist_json,
						'current_metrics' => $metrics_json,
						'updated_at'      => $now,
					),
					array( 'id' => intval( $existing_id ) ),
					array( '%s', '%d', '%s', '%s', '%s', '%s', '%s' ),
					array( '%d' )
				);
			} else {
				$initial_history = wp_json_encode(
					array(
						array(
							'timestamp' => $now,
							'action'    => 'created',
							'status'    => 'pending',
							'user'      => __( 'Hệ thống phân tích', 'seo-web' ),
							'note'      => __( 'Công việc được phát hiện từ dữ liệu hiệu suất GSC/GA4.', 'seo-web' ),
						),
					)
				);

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$wpdb->insert(
					$table,
					array(
						'web_id'           => $web_id,
						'task_key'         => $task_key,
						'rule_type'        => $rule_type,
						'priority'         => $priority,
						'priority_score'   => $priority_score,
						'title'            => $title,
						'target_url'       => $target_url,
						'target_keyword'   => $target_keyword,
						'diagnosis'        => $diagnosis,
						'checklist'        => $checklist_json,
						'baseline_metrics' => $metrics_json,
						'current_metrics'  => $metrics_json,
						'status'           => 'pending',
						'user_note'        => '',
						'history_log'      => $initial_history,
						'created_at'       => $now,
						'updated_at'       => $now,
					),
					array( '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
				);
			}
		}
	}

	/**
	 * Fetch all persisted tasks for a website.
	 *
	 * @param int $web_id Website post ID.
	 * @return array[]
	 */
	public function get_tasks_for_web( $web_id ) {
		global $wpdb;

		$this->maybe_install_table();
		$table  = self::get_table_name();
		$web_id = intval( $web_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE web_id = %d ORDER BY FIELD(status, 'in_progress', 'pending', 'completed', 'dismissed'), priority_score DESC, id ASC",
				$web_id
			),
			ARRAY_A
		);

		if ( empty( $rows ) ) {
			return array();
		}

		$formatted = array();
		foreach ( $rows as $row ) {
			$formatted[] = $this->format_row( $row );
		}
		return $formatted;
	}

	/**
	 * Update task status and append an audit entry to history_log.
	 *
	 * @param int    $task_id    Task row ID.
	 * @param string $new_status Target status.
	 * @param string $note       Optional note.
	 * @return array|WP_Error Updated formatted task or WP_Error.
	 */
	public function update_task_status( $task_id, $new_status, $note = '' ) {
		global $wpdb;

		$this->maybe_install_table();
		$new_status = sanitize_key( $new_status );
		if ( ! in_array( $new_status, self::ALLOWED_STATUSES, true ) ) {
			return new WP_Error( 'invalid_status', __( 'Trạng thái công việc không hợp lệ.', 'seo-web' ) );
		}

		$table = self::get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", intval( $task_id ) ), ARRAY_A );
		if ( ! $row ) {
			return new WP_Error( 'task_not_found', __( 'Không tìm thấy công việc trong Action Plan.', 'seo-web' ) );
		}

		$history = json_decode( (string) $row['history_log'], true );
		$history = is_array( $history ) ? $history : array();

		$user       = wp_get_current_user();
		$user_name  = ( $user && $user->exists() ) ? $user->display_name : __( 'Quản trị viên', 'seo-web' );
		$now        = current_time( 'mysql' );
		$clean_note = sanitize_textarea_field( $note );

		$existing_impact = ! empty( $row['impact_tracking'] ) ? json_decode( (string) $row['impact_tracking'], true ) : null;
		$existing_impact = is_array( $existing_impact ) ? $existing_impact : null;
		$new_impact      = $existing_impact;
		$history_note    = $clean_note;

		$live_checks = ( is_array( $checklist_arr ) && ! empty( $checklist_arr['live_checks'] ) && is_array( $checklist_arr['live_checks'] ) )
			? $checklist_arr['live_checks']
			: array();

		if ( 'in_progress' === $new_status && 'in_progress' !== $row['status'] && 'completed' !== $row['status'] ) {
			$curr_metrics  = json_decode( (string) ( $row['current_metrics'] ?? '{}' ), true );
			$curr_metrics  = is_array( $curr_metrics ) ? $curr_metrics : array();
			$checklist_arr = json_decode( (string) ( $row['checklist'] ?? '[]' ), true );
			$targets       = ( is_array( $checklist_arr ) && ! empty( $checklist_arr['targets'] ) && is_array( $checklist_arr['targets'] ) )
				? $checklist_arr['targets']
				: array();
			$live_checks   = ( is_array( $checklist_arr ) && ! empty( $checklist_arr['live_checks'] ) && is_array( $checklist_arr['live_checks'] ) )
				? $checklist_arr['live_checks']
				: array();

			$base_impact = is_array( $existing_impact ) ? $existing_impact : array();
			if ( empty( $base_impact['pre_fix_snapshot'] ) ) {
				$base_impact['pre_fix_snapshot'] = array(
					'captured_at'   => $now,
					'baseline'      => $this->build_impact_baseline( $curr_metrics, $targets ),
					'url_snapshots' => $this->build_url_baseline_snapshots( $targets, $live_checks, $now ),
				);
			}
			$new_impact = $base_impact;
			if ( '' === $history_note ) {
				$history_note = __( 'Đã chụp snapshot dữ liệu trước khi fix để đối chiếu sau tối ưu.', 'seo-web' );
			}
		} elseif ( 'completed' === $new_status && 'completed' !== $row['status'] ) {
			$now_ts          = time();
			$curr_metrics    = json_decode( (string) ( $row['current_metrics'] ?? '{}' ), true );
			$curr_metrics    = is_array( $curr_metrics ) ? $curr_metrics : array();
			$checklist_arr   = json_decode( (string) ( $row['checklist'] ?? '[]' ), true );
			$targets         = ( is_array( $checklist_arr ) && ! empty( $checklist_arr['targets'] ) && is_array( $checklist_arr['targets'] ) )
				? $checklist_arr['targets']
				: array();
			$live_checks     = ( is_array( $checklist_arr ) && ! empty( $checklist_arr['live_checks'] ) && is_array( $checklist_arr['live_checks'] ) )
				? $checklist_arr['live_checks']
				: array();
			$prev_round      = ( $existing_impact && ! empty( $existing_impact['round'] ) ) ? intval( $existing_impact['round'] ) : 0;
			$last_round_data = ( $existing_impact && ! empty( $existing_impact['last_round'] ) ) ? $existing_impact['last_round'] : null;

			if ( $existing_impact && ! empty( $existing_impact['checkpoints'] ) ) {
				$last_evaluated = $this->extract_latest_checkpoint( $existing_impact['checkpoints'] );
				if ( $last_evaluated ) {
					$last_round_data = array(
						'round'        => $prev_round > 0 ? $prev_round : 1,
						'completed_at' => $existing_impact['completed_at'] ?? '',
						'checkpoint'   => $last_evaluated,
					);
				}
			}

			$pre_fix       = ( is_array( $existing_impact ) && ! empty( $existing_impact['pre_fix_snapshot'] ) && is_array( $existing_impact['pre_fix_snapshot'] ) )
				? $existing_impact['pre_fix_snapshot']
				: null;
			$baseline_data = ( $pre_fix && ! empty( $pre_fix['baseline'] ) )
				? $pre_fix['baseline']
				: $this->build_impact_baseline( $curr_metrics, $targets );
			$url_snapshots = ( $pre_fix && ! empty( $pre_fix['url_snapshots'] ) )
				? $pre_fix['url_snapshots']
				: $this->build_url_baseline_snapshots( $targets, $live_checks, $now );

			$new_impact = array(
				'round'           => $prev_round + 1,
				'tracking_active' => true,
				'completed_at'    => $now,
				'completed_ts'    => $now_ts,
				'completed_date'  => gmdate( 'Y-m-d', $now_ts ),
				'baseline'        => $baseline_data,
				'url_snapshots'   => $url_snapshots,
				'targets'         => array_slice( $targets, 0, 10 ),
				'checkpoints'     => array(
					'14d' => array(
						'status'   => 'pending',
						'due_date' => gmdate( 'Y-m-d', $now_ts + ( 17 * DAY_IN_SECONDS ) ),
						'due_ts'   => $now_ts + ( 17 * DAY_IN_SECONDS ),
					),
					'28d' => array(
						'status'   => 'pending',
						'due_date' => gmdate( 'Y-m-d', $now_ts + ( 31 * DAY_IN_SECONDS ) ),
						'due_ts'   => $now_ts + ( 31 * DAY_IN_SECONDS ),
					),
				),
				'manual_check'    => null,
				'last_round'      => $last_round_data,
			);

			if ( '' === $history_note ) {
				$history_note = __( 'Đã chụp mốc chỉ số gốc (baseline) để tự động đo lường hiệu quả sau 14 & 28 ngày.', 'seo-web' );
			}
		} elseif ( 'completed' === $row['status'] && 'completed' !== $new_status && is_array( $existing_impact ) ) {
			$existing_impact['tracking_active'] = false;
			$last_evaluated                     = ! empty( $existing_impact['checkpoints'] ) ? $this->extract_latest_checkpoint( $existing_impact['checkpoints'] ) : ( $existing_impact['manual_check'] ?? null );
			if ( $last_evaluated ) {
				$existing_impact['last_round'] = array(
					'round'        => ! empty( $existing_impact['round'] ) ? intval( $existing_impact['round'] ) : 1,
					'completed_at' => $existing_impact['completed_at'] ?? '',
					'checkpoint'   => $last_evaluated,
				);
			}
			$new_impact = $existing_impact;
			if ( '' === $history_note ) {
				$history_note = __( 'Đã mở lại công việc để tiếp tục tối ưu (lưu kết quả đo lường đợt trước).', 'seo-web' );
			}
		}

		$history[] = array(
			'timestamp'   => $now,
			'action'      => 'status_change',
			'from_status' => $row['status'],
			'status'      => $new_status,
			'user'        => $user_name,
			'note'        => $history_note,
		);

		$update_data = array(
			'status'          => $new_status,
			'history_log'     => wp_json_encode( $history ),
			'impact_tracking' => null !== $new_impact ? wp_json_encode( $new_impact ) : null,
			'updated_at'      => $now,
		);
		$formats = array( '%s', '%s', '%s', '%s' );

		if ( '' !== $clean_note ) {
			$update_data['user_note'] = $clean_note;
			$formats[]                = '%s';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$table,
			$update_data,
			array( 'id' => intval( $task_id ) ),
			$formats,
			array( '%d' )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", intval( $task_id ) ), ARRAY_A );
		return $this->format_row( $updated );
	}

	/**
	 * Add a personal note to a task and record it in history_log.
	 *
	 * @param int    $task_id Task row ID.
	 * @param string $note    Note content.
	 * @return array|WP_Error Updated formatted task or WP_Error.
	 */
	public function add_task_note( $task_id, $note ) {
		global $wpdb;

		$this->maybe_install_table();
		$clean_note = sanitize_textarea_field( $note );
		if ( '' === trim( $clean_note ) ) {
			return new WP_Error( 'empty_note', __( 'Vui lòng nhập nội dung ghi chú trước khi lưu.', 'seo-web' ) );
		}

		$table = self::get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", intval( $task_id ) ), ARRAY_A );
		if ( ! $row ) {
			return new WP_Error( 'task_not_found', __( 'Không tìm thấy công việc trong Action Plan.', 'seo-web' ) );
		}

		$history = json_decode( (string) $row['history_log'], true );
		$history = is_array( $history ) ? $history : array();

		$user      = wp_get_current_user();
		$user_name = ( $user && $user->exists() ) ? $user->display_name : __( 'Quản trị viên', 'seo-web' );
		$now       = current_time( 'mysql' );

		$history[] = array(
			'timestamp' => $now,
			'action'    => 'note_added',
			'status'    => $row['status'],
			'user'      => $user_name,
			'note'      => $clean_note,
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$table,
			array(
				'user_note'   => $clean_note,
				'history_log' => wp_json_encode( $history ),
				'updated_at'  => $now,
			),
			array( 'id' => intval( $task_id ) ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", intval( $task_id ) ), ARRAY_A );
		return $this->format_row( $updated );
	}

	/**
	 * Fetch a single task by ID.
	 *
	 * @param int $task_id Task row ID.
	 * @return array|null
	 */
	public function get_task_by_id( $task_id ) {
		global $wpdb;

		$this->maybe_install_table();
		$table = self::get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", intval( $task_id ) ), ARRAY_A );

		return $row ? $this->format_row( $row ) : null;
	}

	/**
	 * Fetch all completed tasks that have active impact tracking.
	 *
	 * @return array[]
	 */
	public function get_completed_tasks_for_impact() {
		global $wpdb;

		$this->maybe_install_table();
		$table = self::get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			"SELECT * FROM {$table} WHERE status = 'completed' AND impact_tracking IS NOT NULL AND impact_tracking != ''",
			ARRAY_A
		);

		if ( empty( $rows ) ) {
			return array();
		}

		$formatted = array();
		foreach ( $rows as $row ) {
			$formatted[] = $this->format_row( $row );
		}
		return $formatted;
	}

	/**
	 * Persist updated impact_tracking payload and append a history_log entry.
	 *
	 * @param int    $task_id      Task row ID.
	 * @param array  $impact_data  Updated impact tracking data.
	 * @param string $history_note Optional history log note.
	 * @return array|WP_Error
	 */
	public function save_impact_tracking( $task_id, array $impact_data, $history_note = '' ) {
		global $wpdb;

		$this->maybe_install_table();
		$table = self::get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", intval( $task_id ) ), ARRAY_A );
		if ( ! $row ) {
			return new WP_Error( 'task_not_found', __( 'Không tìm thấy công việc trong Action Plan.', 'seo-web' ) );
		}

		$now     = current_time( 'mysql' );
		$history = json_decode( (string) ( $row['history_log'] ?? '[]' ), true );
		$history = is_array( $history ) ? $history : array();

		if ( '' !== trim( $history_note ) ) {
			$user      = wp_get_current_user();
			$user_name = ( $user && $user->exists() ) ? $user->display_name : __( 'Hệ thống đo lường', 'seo-web' );
			$history[] = array(
				'timestamp' => $now,
				'action'    => 'impact_check',
				'status'    => $row['status'],
				'user'      => $user_name,
				'note'      => sanitize_textarea_field( $history_note ),
			);
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$table,
			array(
				'impact_tracking' => wp_json_encode( $impact_data ),
				'history_log'     => wp_json_encode( $history ),
				'updated_at'      => $now,
			),
			array( 'id' => intval( $task_id ) ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", intval( $task_id ) ), ARRAY_A );
		return $this->format_row( $updated );
	}

	/**
	 * Build normalized baseline snapshot for impact tracking.
	 *
	 * @param array $curr_metrics Current aggregate metrics.
	 * @param array $targets      Target URLs/keywords.
	 * @return array
	 */
	private function build_impact_baseline( array $curr_metrics, array $targets ) {
		$clicks          = isset( $curr_metrics['total_clicks'] ) ? (int) $curr_metrics['total_clicks'] : (int) ( $curr_metrics['clicks'] ?? 0 );
		$impressions     = isset( $curr_metrics['total_impressions'] ) ? (int) $curr_metrics['total_impressions'] : (int) ( $curr_metrics['impressions'] ?? 0 );
		$ctr             = isset( $curr_metrics['avg_ctr'] ) ? (float) $curr_metrics['avg_ctr'] : (float) ( $curr_metrics['ctr'] ?? 0.0 );
		$position        = isset( $curr_metrics['avg_position'] ) ? (float) $curr_metrics['avg_position'] : (float) ( $curr_metrics['position'] ?? 0.0 );
		$sessions        = isset( $curr_metrics['total_sessions'] ) ? (int) $curr_metrics['total_sessions'] : (int) ( $curr_metrics['sessions'] ?? 0 );
		$engagement_rate = isset( $curr_metrics['engagement_rate'] ) ? (float) $curr_metrics['engagement_rate'] : 0.0;

		if ( 0.0 === $ctr && $impressions > 0 ) {
			$ctr = round( ( $clicks / $impressions ) * 100, 2 );
		}
		if ( 0.0 === $position && ! empty( $targets ) ) {
			$pos_sum   = 0.0;
			$pos_count = 0;
			foreach ( $targets as $t ) {
				if ( ! empty( $t['position'] ) ) {
					$pos_sum += (float) $t['position'];
					++$pos_count;
				}
			}
			if ( $pos_count > 0 ) {
				$position = round( $pos_sum / $pos_count, 1 );
			}
		}

		return array(
			'clicks'          => $clicks,
			'impressions'     => $impressions,
			'ctr'             => round( $ctr, 2 ),
			'position'        => round( $position, 1 ),
			'sessions'        => $sessions,
			'engagement_rate' => round( $engagement_rate, 1 ),
		);
	}

	/**
	 * Capture per-URL Baseline Snapshot (Focus Keyword, GSC query groups, Title/Meta & technical state).
	 *
	 * @param array  $targets     Checklist target items.
	 * @param array  $live_checks Checklist live_checks keyed by URL.
	 * @param string $captured_at Timestamp string.
	 * @return array[]
	 */
	private function build_url_baseline_snapshots( array $targets, array $live_checks, $captured_at = '' ) {
		$snapshots = array();
		foreach ( array_slice( $targets, 0, 10 ) as $t ) {
			if ( ! is_array( $t ) ) {
				continue;
			}
			$url = trim( (string) ( $t['url'] ?? ( $t['path'] ?? '' ) ) );
			if ( '' === $url ) {
				continue;
			}
			$chk = isset( $live_checks[ $url ] ) && is_array( $live_checks[ $url ] ) ? $live_checks[ $url ] : array();
			$snapshots[] = array(
				'url'           => $url,
				'captured_at'   => '' !== $captured_at ? $captured_at : current_time( 'mysql' ),
				'action_type'   => sanitize_key( (string) ( $t['verdict'] ?? 'optimize' ) ),
				'focus_keyword' => sanitize_text_field( (string) ( $t['keyword'] ?? '' ) ),
				'intent'        => sanitize_text_field( (string) ( $t['intent'] ?? '' ) ),
				'primary_group' => array(
					'impressions' => intval( $t['impressions'] ?? 0 ),
					'clicks'      => intval( $t['clicks'] ?? 0 ),
					'ctr'         => round( floatval( $t['ctr'] ?? 0.0 ), 2 ),
					'position'    => round( floatval( $t['position'] ?? 0.0 ), 1 ),
				),
				'variant_group' => array(
					'impressions' => intval( $t['variant_imp'] ?? 0 ),
					'ctr'         => round( floatval( $t['variant_ctr'] ?? 0.0 ), 2 ),
				),
				'technical_snapshot' => array(
					'fetched'          => ! empty( $chk['fetched'] ),
					'http_code'        => intval( $chk['http_code'] ?? 0 ),
					'noindex'          => ! empty( $chk['noindex'] ),
					'title'            => sanitize_text_field( (string) ( $chk['title'] ?? '' ) ),
					'title_len'        => intval( $chk['title_len'] ?? 0 ),
					'meta_description' => sanitize_text_field( (string) ( $chk['meta_description'] ?? '' ) ),
					'meta_len'         => intval( $chk['meta_len'] ?? 0 ),
					'canonical'        => esc_url_raw( (string) ( $chk['canonical'] ?? '' ) ),
				),
			);
		}
		return $snapshots;
	}

	/**
	 * Extract the most recent evaluated checkpoint (28d > 14d).
	 *
	 * @param array $checkpoints Checkpoints map.
	 * @return array|null
	 */
	private function extract_latest_checkpoint( array $checkpoints ) {
		foreach ( array( '28d', '14d' ) as $key ) {
			if ( ! empty( $checkpoints[ $key ]['status'] ) && 'completed' === $checkpoints[ $key ]['status'] ) {
				return $checkpoints[ $key ];
			}
		}
		return null;
	}

	/**
	 * Decode JSON fields on a DB row for API/UI consumption.
	 *
	 * @param array $row Raw DB row.
	 * @return array
	 */
	private function format_row( array $row ) {
		$checklist = json_decode( (string) ( $row['checklist'] ?? '[]' ), true );
		$baseline  = json_decode( (string) ( $row['baseline_metrics'] ?? '{}' ), true );
		$current   = json_decode( (string) ( $row['current_metrics'] ?? '{}' ), true );
		$history   = json_decode( (string) ( $row['history_log'] ?? '[]' ), true );
		$impact    = ! empty( $row['impact_tracking'] ) ? json_decode( (string) $row['impact_tracking'], true ) : null;

		return array(
			'id'               => (int) $row['id'],
			'web_id'           => (int) $row['web_id'],
			'task_key'         => (string) $row['task_key'],
			'rule_type'        => (string) $row['rule_type'],
			'priority'         => (string) $row['priority'],
			'priority_score'   => (int) $row['priority_score'],
			'title'            => (string) $row['title'],
			'target_url'       => (string) $row['target_url'],
			'target_keyword'   => (string) $row['target_keyword'],
			'diagnosis'        => (string) $row['diagnosis'],
			'checklist'        => is_array( $checklist ) ? $checklist : array(),
			'baseline_metrics' => is_array( $baseline ) ? $baseline : array(),
			'current_metrics'  => is_array( $current ) ? $current : array(),
			'status'           => (string) $row['status'],
			'user_note'        => (string) $row['user_note'],
			'history_log'      => is_array( $history ) ? $history : array(),
			'impact_tracking'  => is_array( $impact ) ? $impact : null,
			'created_at'       => (string) $row['created_at'],
			'updated_at'       => (string) $row['updated_at'],
		);
	}
}
