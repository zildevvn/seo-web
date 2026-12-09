<?php
/**
 * Impact Tracker: Automated 14-day & 28-day post-optimization measurement.
 *
 * @package SEO_Web
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Evaluates before-vs-after GSC & GA4 performance for completed Action Plan tasks.
 */
class SEO_Web_Impact_Tracker {

	/**
	 * WP-Cron hook name.
	 *
	 * @var string
	 */
	const CRON_HOOK = 'seo_web_daily_impact_check';

	/**
	 * Google API service.
	 *
	 * @var SEO_Web_Google_API
	 */
	private $google_api;

	/**
	 * Action Plan repository.
	 *
	 * @var SEO_Web_Action_Plan_Repository
	 */
	private $repository;

	/**
	 * Constructor.
	 *
	 * @param SEO_Web_Google_API             $google_api Google API service.
	 * @param SEO_Web_Action_Plan_Repository $repository Action Plan repository.
	 */
	public function __construct( SEO_Web_Google_API $google_api, SEO_Web_Action_Plan_Repository $repository ) {
		$this->google_api = $google_api;
		$this->repository = $repository;

		add_action( 'init', array( $this, 'ensure_cron_scheduled' ) );
		add_action( self::CRON_HOOK, array( $this, 'run_daily_checks' ) );
		add_action( 'wp_ajax_seo_web_check_task_impact', array( $this, 'ajax_check_task_impact' ) );
	}

	/**
	 * Schedule daily WP-Cron event if not already scheduled.
	 *
	 * @return void
	 */
	public function ensure_cron_scheduled() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Unschedule cron event on plugin deactivation.
	 *
	 * @return void
	 */
	public static function unschedule_cron() {
		$timestamp = wp_next_scheduled( self::CRON_HOOK );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, self::CRON_HOOK );
		}
	}

	/**
	 * WP-Cron callback: evaluate all completed tasks with due 14d/28d checkpoints.
	 *
	 * @return void
	 */
	public function run_daily_checks() {
		if ( ! $this->google_api->has_credentials() ) {
			return;
		}

		$tasks = $this->repository->get_completed_tasks_for_impact();
		foreach ( $tasks as $task ) {
			$this->evaluate_task( (int) $task['id'], false );
		}
	}

	/**
	 * AJAX handler: manually check impact for a completed task.
	 *
	 * @return void
	 */
	public function ajax_check_task_impact() {
		check_ajax_referer( 'seo_web_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Bạn không có đủ quyền thực hiện thao tác này.', 'seo-web' ) ), 403 );
		}

		$task_id = isset( $_POST['task_id'] ) ? intval( $_POST['task_id'] ) : 0;
		if ( ! $task_id ) {
			wp_send_json_error( array( 'message' => __( 'Thiếu mã công việc hợp lệ.', 'seo-web' ) ) );
		}

		$result = $this->evaluate_task( $task_id, true );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success(
			array(
				'task'    => $result['task'],
				'message' => $result['message'],
			)
		);
	}

	/**
	 * Evaluate due checkpoints (or interim manual check) for a single task.
	 *
	 * @param int  $task_id      Task row ID.
	 * @param bool $force_manual Whether triggered manually by user.
	 * @return array|WP_Error
	 */
	public function evaluate_task( $task_id, $force_manual = false ) {
		$task = $this->repository->get_task_by_id( $task_id );
		if ( ! $task ) {
			return new WP_Error( 'task_not_found', __( 'Không tìm thấy công việc trong Action Plan.', 'seo-web' ) );
		}

		if ( 'completed' !== $task['status'] ) {
			return new WP_Error( 'not_completed', __( 'Chỉ có thể đo lường hiệu quả cho công việc ở trạng thái Đã hoàn tất.', 'seo-web' ) );
		}

		$impact = ! empty( $task['impact_tracking'] ) && is_array( $task['impact_tracking'] )
			? $task['impact_tracking']
			: null;

		if ( ! $impact || empty( $impact['completed_ts'] ) ) {
			return new WP_Error( 'missing_snapshot', __( 'Công việc này chưa có mốc dữ liệu gốc (snapshot). Hãy đổi trạng thái sang Đang làm rồi chọn lại Đã hoàn tất để chụp mốc.', 'seo-web' ) );
		}

		$now_ts         = time();
		$completed_ts   = (int) $impact['completed_ts'];
		$completed_date = ! empty( $impact['completed_date'] ) ? $impact['completed_date'] : gmdate( 'Y-m-d', $completed_ts );
		$updated        = false;
		$history_notes  = array();

		// 1. Evaluate 14d and 28d official checkpoints when due (includes 3-day GSC lag).
		$windows = array(
			'14d' => array(
				'days'    => 14,
				'due_lag' => 17,
				'label'   => __( '14 ngày', 'seo-web' ),
			),
			'28d' => array(
				'days'    => 28,
				'due_lag' => 31,
				'label'   => __( '28 ngày', 'seo-web' ),
			),
		);

		foreach ( $windows as $key => $cfg ) {
			$cp_status = $impact['checkpoints'][ $key ]['status'] ?? 'pending';
			$due_ts    = $completed_ts + ( $cfg['due_lag'] * DAY_IN_SECONDS );

			if ( 'completed' !== $cp_status && $now_ts >= $due_ts ) {
				$before_start = gmdate( 'Y-m-d', strtotime( '-' . $cfg['days'] . ' days', strtotime( $completed_date ) ) );
				$before_end   = gmdate( 'Y-m-d', strtotime( '-1 day', strtotime( $completed_date ) ) );
				$after_start  = $completed_date;
				$after_end    = gmdate( 'Y-m-d', strtotime( '+' . ( $cfg['days'] - 1 ) . ' days', strtotime( $completed_date ) ) );

				$eval = $this->compare_windows( $task, $impact, $before_start, $before_end, $after_start, $after_end, $key, $cfg['label'], $force_manual );
				if ( is_wp_error( $eval ) ) {
					if ( $force_manual ) {
						return $eval;
					}
					continue;
				}

				$impact['checkpoints'][ $key ] = $eval;
				$updated                       = true;
				$history_notes[]               = sprintf(
					__( 'Đo lường mốc %1$s: %2$s.', 'seo-web' ),
					$cfg['label'],
					$eval['verdict_label']
				);
			}
		}

		// 2. If manual check requested and no official checkpoint was newly evaluated yet, run interim check.
		if ( $force_manual && ! $updated ) {
			$yesterday_ts = strtotime( 'yesterday' );
			$comp_day_ts  = strtotime( $completed_date );
			$elapsed_days = (int) floor( ( $yesterday_ts - $comp_day_ts ) / DAY_IN_SECONDS ) + 1;

			if ( $elapsed_days < 1 ) {
				return new WP_Error(
					'too_early',
					__( 'Chưa đủ dữ liệu sau ngày hoàn tất (dữ liệu Google Search Console thường cập nhật trễ 2–3 ngày).', 'seo-web' )
				);
			}

			$span_days    = min( 28, $elapsed_days );
			$before_start = gmdate( 'Y-m-d', strtotime( '-' . $span_days . ' days', $comp_day_ts ) );
			$before_end   = gmdate( 'Y-m-d', strtotime( '-1 day', $comp_day_ts ) );
			$after_start  = $completed_date;
			$after_end    = gmdate( 'Y-m-d', $yesterday_ts );

			$label = sprintf( __( 'Tạm tính (%d ngày)', 'seo-web' ), $span_days );
			$eval  = $this->compare_windows( $task, $impact, $before_start, $before_end, $after_start, $after_end, 'manual', $label, true );
			if ( is_wp_error( $eval ) ) {
				return $eval;
			}

			$impact['manual_check'] = $eval;
			$updated                = true;
			$history_notes[]        = sprintf(
				__( 'Kiểm tra thủ công (%1$d ngày sau hoàn tất): %2$s.', 'seo-web' ),
				$span_days,
				$eval['verdict_label']
			);
		}

		if ( $updated ) {
			$saved = $this->repository->save_impact_tracking( $task_id, $impact, implode( ' ', $history_notes ) );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
			return array(
				'task'    => $saved,
				'message' => implode( ' ', $history_notes ),
			);
		}

		return array(
			'task'    => $task,
			'message' => __( 'Các mốc đo lường đã được cập nhật trước đó.', 'seo-web' ),
		);
	}

	/**
	 * Fetch GSC + GA4 metrics for before/after windows and evaluate Issue verdict.
	 *
	 * @param array  $task          Task array.
	 * @param array  $impact        Impact tracking state.
	 * @param string $before_start  Before window start YYYY-MM-DD.
	 * @param string $before_end    Before window end YYYY-MM-DD.
	 * @param string $after_start   After window start YYYY-MM-DD.
	 * @param string $after_end     After window end YYYY-MM-DD.
	 * @param string $window_key    '14d', '28d', or 'manual'.
	 * @param string $window_label  Human label.
	 * @param bool   $force_refresh Bypass transient cache.
	 * @return array|WP_Error
	 */
	private function compare_windows( array $task, array $impact, $before_start, $before_end, $after_start, $after_end, $window_key, $window_label, $force_refresh = false ) {
		$web_id       = (int) $task['web_id'];
		$gsc_property = trim( (string) get_post_meta( $web_id, '_seo_web_gsc_property', true ) );
		$ga4_property = preg_replace( '/\D/', '', (string) get_post_meta( $web_id, '_seo_web_ga4_property_id', true ) );

		$targets = ! empty( $impact['targets'] ) && is_array( $impact['targets'] )
			? $impact['targets']
			: ( ! empty( $task['checklist']['targets'] ) && is_array( $task['checklist']['targets'] ) ? $task['checklist']['targets'] : array() );

		$before_metrics = $this->fetch_window_metrics( $gsc_property, $ga4_property, $targets, $before_start, $before_end, $force_refresh );
		$after_metrics  = $this->fetch_window_metrics( $gsc_property, $ga4_property, $targets, $after_start, $after_end, $force_refresh );

		if ( is_wp_error( $after_metrics ) ) {
			return $after_metrics;
		}
		if ( is_wp_error( $before_metrics ) ) {
			$before_metrics = $impact['baseline'] ?? array(
				'clicks'          => 0,
				'impressions'     => 0,
				'ctr'             => 0.0,
				'position'        => 0.0,
				'sessions'        => 0,
				'engagement_rate' => 0.0,
			);
		}

		$elapsed_days = max( 0, (int) floor( ( time() - strtotime( (string) ( $impact['completed_date'] ?? gmdate( 'Y-m-d' ) ) ) ) / DAY_IN_SECONDS ) );
		$live_comparison = ( $force_refresh && 'manual' === $window_key || ( $force_refresh && in_array( $window_key, array( '14d', '28d' ), true ) ) )
			? $this->compare_live_snapshots( $impact['url_snapshots'] ?? array(), $targets )
			: array();

		$action_type = 'optimize';
		if ( ! empty( $impact['url_snapshots'][0]['action_type'] ) ) {
			$action_type = sanitize_key( (string) $impact['url_snapshots'][0]['action_type'] );
		} elseif ( ! empty( $targets[0]['verdict'] ) ) {
			$action_type = sanitize_key( (string) $targets[0]['verdict'] );
		}

		$verdict_data = $this->evaluate_issue_criteria(
			(string) $task['rule_type'],
			$before_metrics,
			$after_metrics,
			array(
				'window_key'      => $window_key,
				'elapsed_days'    => $elapsed_days,
				'action_type'     => $action_type,
				'live_comparison' => $live_comparison,
			)
		);

		$deltas = array(
			'clicks_diff'      => (int) $after_metrics['clicks'] - (int) $before_metrics['clicks'],
			'clicks_pct'       => $this->calc_pct( $after_metrics['clicks'], $before_metrics['clicks'] ),
			'impressions_diff' => (int) $after_metrics['impressions'] - (int) $before_metrics['impressions'],
			'ctr_diff'         => round( (float) $after_metrics['ctr'] - (float) $before_metrics['ctr'], 2 ),
			'ctr_rel_pct'      => $this->calc_pct( $after_metrics['ctr'], $before_metrics['ctr'] ),
			'position_gain'    => ( $before_metrics['position'] > 0 && $after_metrics['position'] > 0 )
				? round( (float) $before_metrics['position'] - (float) $after_metrics['position'], 1 )
				: 0.0,
			'sessions_diff'    => (int) $after_metrics['sessions'] - (int) $before_metrics['sessions'],
			'sessions_pct'     => $this->calc_pct( $after_metrics['sessions'], $before_metrics['sessions'] ),
			'engagement_diff'  => round( (float) $after_metrics['engagement_rate'] - (float) $before_metrics['engagement_rate'], 1 ),
		);

		return array(
			'status'          => 'completed',
			'window'          => $window_key,
			'window_label'    => $window_label,
			'evaluated_at'    => current_time( 'mysql' ),
			'before_period'   => array(
				'start' => $before_start,
				'end'   => $before_end,
			),
			'after_period'    => array(
				'start' => $after_start,
				'end'   => $after_end,
			),
			'before'          => $before_metrics,
			'after'           => $after_metrics,
			'deltas'          => $deltas,
			'verdict'         => $verdict_data['verdict'],
			'verdict_label'   => $verdict_data['verdict_label'],
			'summary'         => $verdict_data['summary'],
			'next_steps'      => $verdict_data['next_steps'],
			'live_comparison' => $live_comparison,
		);
	}

	/**
	 * Fetch aggregated GSC + GA4 metrics for the target URLs/keywords over a date range.
	 *
	 * @param string $gsc_property  GSC property.
	 * @param string $ga4_property  GA4 property ID.
	 * @param array  $targets       Target items.
	 * @param string $start_date    Start date.
	 * @param string $end_date      End date.
	 * @param bool   $force_refresh Bypass transient cache.
	 * @return array|WP_Error
	 */
	private function fetch_window_metrics( $gsc_property, $ga4_property, array $targets, $start_date, $end_date, $force_refresh = false ) {
		$target_paths = array();
		$target_kws   = array();
		foreach ( $targets as $t ) {
			if ( ! empty( $t['url'] ) ) {
				$target_paths[ $this->normalize_path( $t['url'] ) ] = true;
			} elseif ( ! empty( $t['path'] ) ) {
				$target_paths[ $this->normalize_path( $t['path'] ) ] = true;
			}
			if ( ! empty( $t['keyword'] ) ) {
				$target_kws[ mb_strtolower( trim( (string) $t['keyword'] ), 'UTF-8' ) ] = true;
			}
		}

		$cache_key = 'seo_web_impact_win_' . md5( $gsc_property . '|' . $ga4_property . '|' . $start_date . '|' . $end_date . '|' . wp_json_encode( array_keys( $target_paths ) ) . '|' . wp_json_encode( array_keys( $target_kws ) ) );
		if ( ! $force_refresh ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$clicks          = 0;
		$impressions     = 0;
		$pos_weighted    = 0.0;
		$sessions        = 0;
		$engaged         = 0;
		$has_any_source  = false;

		if ( '' !== $gsc_property ) {
			$dims = ! empty( $target_kws ) ? array( 'query', 'page' ) : array( 'page' );
			$res  = $this->google_api->query_gsc_search_analytics(
				$gsc_property,
				array(
					'startDate'  => $start_date,
					'endDate'    => $end_date,
					'dimensions' => $dims,
					'rowLimit'   => 250,
				)
			);
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$has_any_source = true;
			if ( ! empty( $res['rows'] ) && is_array( $res['rows'] ) ) {
				foreach ( $res['rows'] as $row ) {
					if ( ! empty( $target_kws ) ) {
						$kw   = mb_strtolower( trim( (string) ( $row['keys'][0] ?? '' ) ), 'UTF-8' );
						$path = $this->normalize_path( (string) ( $row['keys'][1] ?? '' ) );
						if ( ! isset( $target_kws[ $kw ] ) && ( empty( $target_paths ) || ! isset( $target_paths[ $path ] ) ) ) {
							continue;
						}
					} elseif ( ! empty( $target_paths ) ) {
						$path = $this->normalize_path( (string) ( $row['keys'][0] ?? '' ) );
						if ( ! isset( $target_paths[ $path ] ) ) {
							continue;
						}
					}

					$c             = (int) ( $row['clicks'] ?? 0 );
					$i             = (int) ( $row['impressions'] ?? 0 );
					$p             = (float) ( $row['position'] ?? 0.0 );
					$clicks       += $c;
					$impressions  += $i;
					$pos_weighted += ( $p * max( 1, $i ) );
				}
			}
		}

		if ( '' !== $ga4_property ) {
			$ga4_res = $this->google_api->query_ga4_run_report(
				$ga4_property,
				array(
					'dateRanges'      => array(
						array(
							'startDate' => $start_date,
							'endDate'   => $end_date,
						),
					),
					'dimensions'      => array( array( 'name' => 'landingPagePlusQueryString' ) ),
					'metrics'         => array(
						array( 'name' => 'sessions' ),
						array( 'name' => 'engagedSessions' ),
					),
					'dimensionFilter' => array(
						'filter' => array(
							'fieldName'    => 'sessionDefaultChannelGroup',
							'stringFilter' => array(
								'matchType' => 'EXACT',
								'value'     => 'Organic Search',
							),
						),
					),
					'limit'           => 200,
				)
			);

			if ( ! is_wp_error( $ga4_res ) ) {
				$has_any_source = true;
				$rows           = ! empty( $ga4_res['rows'] ) && is_array( $ga4_res['rows'] ) ? $ga4_res['rows'] : array();
				foreach ( $rows as $row ) {
					$path = $this->normalize_path( (string) ( $row['dimensionValues'][0]['value'] ?? '' ) );
					if ( ! empty( $target_paths ) && ! isset( $target_paths[ $path ] ) ) {
						continue;
					}
					$sessions += (int) ( $row['metricValues'][0]['value'] ?? 0 );
					$engaged  += (int) ( $row['metricValues'][1]['value'] ?? 0 );
				}
			}
		}

		if ( ! $has_any_source ) {
			return new WP_Error( 'no_sources', __( 'Website chưa cấu hình GSC Property hoặc GA4 Property ID để đo lường.', 'seo-web' ) );
		}

		$metrics = array(
			'clicks'          => $clicks,
			'impressions'     => $impressions,
			'ctr'             => $impressions > 0 ? round( ( $clicks / $impressions ) * 100, 2 ) : 0.0,
			'position'        => $impressions > 0 ? round( $pos_weighted / $impressions, 1 ) : 0.0,
			'sessions'        => $sessions,
			'engagement_rate' => $sessions > 0 ? round( ( $engaged / $sessions ) * 100, 1 ) : 0.0,
		);

		set_transient( $cache_key, $metrics, 6 * HOUR_IN_SECONDS );
		return $metrics;
	}

	/**
	 * Compare live on-page Title/Meta/Index status against stored pre-fix url_snapshots (manual check only).
	 *
	 * @param array $url_snapshots Stored baseline snapshots.
	 * @param array $targets       Target URLs fallback.
	 * @return array[]
	 */
	private function compare_live_snapshots( array $url_snapshots, array $targets ) {
		if ( ! class_exists( 'SEO_Web_Live_Page_Checker' ) ) {
			return array();
		}

		$urls       = array();
		$kw_map     = array();
		$snap_by_u  = array();
		foreach ( $url_snapshots as $snap ) {
			$u = trim( (string) ( $snap['url'] ?? '' ) );
			if ( '' !== $u && preg_match( '#^https?://#i', $u ) ) {
				$urls[]         = $u;
				$kw_map[ $u ]   = (string) ( $snap['focus_keyword'] ?? '' );
				$snap_by_u[ $u ] = $snap;
			}
		}
		if ( empty( $urls ) ) {
			foreach ( array_slice( $targets, 0, 5 ) as $t ) {
				$u = trim( (string) ( $t['url'] ?? '' ) );
				if ( '' !== $u && preg_match( '#^https?://#i', $u ) ) {
					$urls[]       = $u;
					$kw_map[ $u ] = (string) ( $t['keyword'] ?? '' );
				}
			}
		}
		if ( empty( $urls ) ) {
			return array();
		}

		$checker     = new SEO_Web_Live_Page_Checker();
		$live_checks = $checker->inspect_urls( $urls, $kw_map, 5, true );
		$comparisons = array();

		foreach ( $live_checks as $u => $now_chk ) {
			$before_tech   = $snap_by_u[ $u ]['technical_snapshot'] ?? array();
			$before_title  = (string) ( $before_tech['title'] ?? '' );
			$after_title   = (string) ( $now_chk['title'] ?? '' );
			$before_meta   = (string) ( $before_tech['meta_description'] ?? '' );
			$after_meta    = (string) ( $now_chk['meta_description'] ?? '' );
			$still_noindex = ! empty( $now_chk['noindex'] );

			$comparisons[] = array(
				'url'           => $u,
				'title_changed' => ( '' !== $before_title && '' !== $after_title && $before_title !== $after_title ),
				'meta_changed'  => ( '' !== $before_meta && '' !== $after_meta && $before_meta !== $after_meta ),
				'before_title'  => $before_title,
				'after_title'   => $after_title,
				'still_noindex' => $still_noindex,
				'http_code'     => intval( $now_chk['http_code'] ?? 0 ),
				'has_tech_err'  => ( $still_noindex || intval( $now_chk['http_code'] ?? 200 ) >= 400 || empty( $now_chk['fetched'] ) ),
			);
		}

		return $comparisons;
	}

	/**
	 * Evaluate post-fix outcome into 4 clear classifications + tailored next_steps.
	 *
	 * @param string $rule_type Rule ID.
	 * @param array  $before    Before metrics.
	 * @param array  $after     After metrics.
	 * @param array  $context   Optional { window_key, elapsed_days, action_type, live_comparison }.
	 * @return array{verdict:string,verdict_label:string,summary:string,next_steps:string[]}
	 */
	private function evaluate_issue_criteria( $rule_type, array $before, array $after, array $context = array() ) {
		$window_key   = (string) ( $context['window_key'] ?? 'manual' );
		$elapsed_days = intval( $context['elapsed_days'] ?? 14 );
		$action_type  = (string) ( $context['action_type'] ?? 'optimize' );
		$live_comp    = is_array( $context['live_comparison'] ?? null ) ? $context['live_comparison'] : array();

		$has_tech_blocker = false;
		foreach ( $live_comp as $lc ) {
			if ( ! empty( $lc['has_tech_err'] ) ) {
				$has_tech_blocker = true;
				break;
			}
		}

		$is_improved = false;
		$is_regressed = false;
		$summary      = '';

		switch ( $rule_type ) {
			case 'c01_low_ctr':
				$ctr_diff     = (float) $after['ctr'] - (float) $before['ctr'];
				$ctr_rel      = (float) $before['ctr'] > 0 ? ( $ctr_diff / (float) $before['ctr'] ) * 100 : ( $ctr_diff > 0 ? 100.0 : 0.0 );
				$pos_drop     = ( (float) $before['position'] > 0 && (float) $after['position'] > 0 )
					? ( (float) $after['position'] - (float) $before['position'] )
					: 0.0;
				$is_improved  = ( $ctr_diff >= 0.5 || $ctr_rel >= 15.0 ) && $pos_drop <= 2.0;
				$is_regressed = ( $ctr_diff <= -0.5 || $pos_drop > 2.5 );
				$summary      = $is_improved
					? sprintf( __( 'CTR tăng từ %.2f%% lên %.2f%% và giữ vững thứ hạng.', 'seo-web' ), $before['ctr'], $after['ctr'] )
					: sprintf( __( 'CTR hiện tại %.2f%% (trước fix %.2f%%), chênh lệch %+.2f%%.', 'seo-web' ), $after['ctr'], $before['ctr'], $ctr_diff );
				break;

			case 'c02_page2_push':
				$pos_gain     = ( (float) $before['position'] > 0 && (float) $after['position'] > 0 )
					? ( (float) $before['position'] - (float) $after['position'] )
					: 0.0;
				$in_top10     = ( (float) $after['position'] > 0 && (float) $after['position'] <= 10.0 );
				$is_improved  = ( $pos_gain >= 2.0 || $in_top10 );
				$is_regressed = ( $pos_gain <= -2.0 );
				$summary      = $is_improved
					? sprintf( __( 'Vị trí trung bình cải thiện từ %.1f lên %.1f.', 'seo-web' ), $before['position'], $after['position'] )
					: sprintf( __( 'Vị trí hiện tại %.1f (trước fix %.1f).', 'seo-web' ), $after['position'], $before['position'] );
				break;

			case 'c03_engagement_gap':
				$eng_diff     = (float) $after['engagement_rate'] - (float) $before['engagement_rate'];
				$is_improved  = $eng_diff >= 5.0;
				$is_regressed = $eng_diff <= -5.0;
				$summary      = $is_improved
					? sprintf( __( 'Engagement Rate (GA4) tăng từ %.1f%% lên %.1f%% (+%.1f%%).', 'seo-web' ), $before['engagement_rate'], $after['engagement_rate'], $eng_diff )
					: sprintf( __( 'Engagement Rate hiện tại %.1f%% (trước fix %.1f%%).', 'seo-web' ), $after['engagement_rate'], $before['engagement_rate'] );
				break;

			case 'c04_traffic_drop':
			default:
				$is_improved  = ( (int) $after['clicks'] > (int) $before['clicks'] ) || ( (int) $after['sessions'] > (int) $before['sessions'] );
				$is_regressed = ( (int) $after['clicks'] < (int) $before['clicks'] * 0.85 ) && ( (int) $after['sessions'] < (int) $before['sessions'] * 0.85 );
				$summary      = $is_improved
					? sprintf( __( 'Lưu lượng phục hồi tích cực: Clicks %d → %d, Sessions %d → %d.', 'seo-web' ), $before['clicks'], $after['clicks'], $before['sessions'], $after['sessions'] )
					: sprintf( __( 'Lưu lượng hiện tại: Clicks %d → %d, Sessions %d → %d.', 'seo-web' ), $before['clicks'], $after['clicks'], $before['sessions'], $after['sessions'] );
				break;
		}

		// Determine 4-tier verdict respecting GSC lag, low sample size, and keep/monitoring action types.
		$low_sample = ( (int) $after['impressions'] < 30 && (int) $after['sessions'] < 20 );
		$early_win  = ( 'manual' === $window_key && $elapsed_days < 14 );

		if ( $has_tech_blocker || ( $is_regressed && ! $early_win ) ) {
			$verdict       = 'needs_review';
			$verdict_label = __( 'Cần rà soát lại', 'seo-web' );
			$next_steps    = array(
				$has_tech_blocker
					? __( 'Kiểm tra ngay lỗi kỹ thuật (noindex / HTTP >= 400) trên URL mục tiêu trong WP Admin và GSC URL Inspection.', 'seo-web' )
					: __( 'Đối chiếu lại Title/Meta và mức độ khớp Search Intent với các đối thủ Top 3 trên SERP.', 'seo-web' ),
				__( 'Nếu cần, bấm "Mở lại & Tối ưu lần 2" để điều chỉnh hướng tiếp cận khác.', 'seo-web' ),
			);
		} elseif ( $is_improved ) {
			$verdict       = 'improved';
			$verdict_label = __( 'Cải thiện tích cực', 'seo-web' );
			$next_steps    = array(
				'28d' !== $window_key
					? __( 'Giữ nguyên thay đổi hiện tại và tiếp tục theo dõi mốc đối chiếu 28 ngày.', 'seo-web' )
					: __( 'Duy trì nội dung hiện tại, kiểm tra thêm cơ hội đi Internal Link từ các bài viết mới.', 'seo-web' ),
			);
		} elseif ( $early_win || $low_sample || in_array( $action_type, array( 'keep', 'needs_more_gsc_data' ), true ) ) {
			$verdict       = 'monitoring';
			$verdict_label = __( 'Mới cập nhật / Cần theo dõi thêm', 'seo-web' );
			$next_steps    = array(
				__( 'Dữ liệu GSC thường trễ 2-3 ngày hoặc lượng impressions sau fix còn thấp — chờ đủ mốc 14-28 ngày trước khi kết luận.', 'seo-web' ),
				__( 'Kiểm tra GSC -> URL Inspection để chắc chắn Google đã index phiên bản mới sau khi xóa cache.', 'seo-web' ),
			);
		} else {
			$verdict       = 'no_clear_change';
			$verdict_label = __( 'Chưa có biến động rõ', 'seo-web' );
			$next_steps    = array(
				__( 'Kiểm tra lại xem Google đã cập nhật snippet mới trên SERP chưa (URL Inspection / tìm thử từ khóa chính).', 'seo-web' ),
				__( 'Bổ sung 1-2 Internal Link cùng chủ đề hoặc đợi hết mốc 28 ngày trước khi quyết định tối ưu vòng 2.', 'seo-web' ),
			);
		}

		return array(
			'verdict'       => $verdict,
			'verdict_label' => $verdict_label,
			'summary'       => $summary,
			'next_steps'    => $next_steps,
		);
	}

	/**
	 * Calculate percentage change.
	 *
	 * @param float $after  After value.
	 * @param float $before Before value.
	 * @return float|null
	 */
	private function calc_pct( $after, $before ) {
		$before = (float) $before;
		$after  = (float) $after;
		if ( 0.0 === $before ) {
			return $after > 0 ? 100.0 : 0.0;
		}
		return round( ( ( $after - $before ) / $before ) * 100, 1 );
	}

	/**
	 * Normalize URL or path to lowercase path without trailing slash.
	 *
	 * @param string $url_or_path Raw URL or path.
	 * @return string
	 */
	private function normalize_path( $url_or_path ) {
		$path = wp_parse_url( trim( (string) $url_or_path ), PHP_URL_PATH );
		if ( null === $path || '' === $path ) {
			$path = '/';
		}
		$path = '/' . ltrim( $path, '/' );
		if ( '/' !== $path ) {
			$path = untrailingslashit( $path );
		}
		return strtolower( $path );
	}
}
