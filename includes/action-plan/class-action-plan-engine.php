<?php
/**
 * Action Plan Engine (Orchestrates Pluggable Analyzers + Repository Persistence).
 *
 * @package SEO_Web
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runs registered SEO analyzers, persists tasks, and exposes AJAX status/note handlers.
 */
class SEO_Web_Action_Plan_Engine {

	/**
	 * Persistence repository.
	 *
	 * @var SEO_Web_Action_Plan_Repository
	 */
	private $repository;

	/**
	 * Registered analyzers keyed by ID.
	 *
	 * @var SEO_Web_Analyzer_Interface[]
	 */
	private $analyzers = array();

	/**
	 * Constructor.
	 *
	 * @param SEO_Web_Action_Plan_Repository|null $repository Optional repository override.
	 */
	public function __construct( $repository = null ) {
		$this->repository = ( $repository instanceof SEO_Web_Action_Plan_Repository )
			? $repository
			: new SEO_Web_Action_Plan_Repository();

		$this->register_default_analyzers();

		add_action( 'wp_ajax_seo_web_action_plan_update_status', array( $this, 'ajax_update_status' ) );
		add_action( 'wp_ajax_seo_web_action_plan_add_note', array( $this, 'ajax_add_note' ) );
		add_action( 'wp_ajax_seo_web_action_plan_ai_audit', array( $this, 'ajax_ai_audit' ) );
	}

	/**
	 * Retrieve underlying persistence repository.
	 *
	 * @return SEO_Web_Action_Plan_Repository
	 */
	public function get_repository() {
		return $this->repository;
	}

	/**
	 * Register built-in analyzers and allow external plugins/modules to register more.
	 *
	 * @return void
	 */
	private function register_default_analyzers() {
		$live_checker = new SEO_Web_Live_Page_Checker();
		$defaults     = array(
			new SEO_Web_C01_Low_CTR_Analyzer( $live_checker ),
			new SEO_Web_C02_Page2_Push_Analyzer( $live_checker ),
			new SEO_Web_C03_Engagement_Gap_Analyzer( $live_checker ),
			new SEO_Web_C04_Traffic_Drop_Analyzer( $live_checker ),
		);

		$filtered = apply_filters( 'seo_web_action_plan_analyzers', $defaults );
		if ( is_array( $filtered ) ) {
			foreach ( $filtered as $analyzer ) {
				if ( $analyzer instanceof SEO_Web_Analyzer_Interface ) {
					$this->analyzers[ $analyzer->get_id() ] = $analyzer;
				}
			}
		}
	}

	/**
	 * Run all registered analyzers on the analytics context and merge with persisted tasks.
	 *
	 * @param int   $web_id            Website post ID.
	 * @param array $analytics_context Combined GSC + GA4 data.
	 * @return array
	 */
	public function run( $web_id, array $analytics_context ) {
		$analyzed = array();
		$labels   = array();

		foreach ( $this->analyzers as $id => $analyzer ) {
			$labels[ $id ] = $analyzer->get_label();
			$items         = $analyzer->analyze( $analytics_context );
			if ( is_array( $items ) ) {
				foreach ( $items as $item ) {
					$analyzed[] = $item;
				}
			}
		}

		if ( ! empty( $analyzed ) ) {
			$this->repository->upsert_tasks( $web_id, $analyzed );
		}

		$all_tasks = $this->repository->get_tasks_for_web( $web_id );
		$tasks     = array_values(
			array_filter(
				$all_tasks,
				function ( $task ) {
					return isset( $this->analyzers[ $task['rule_type'] ] );
				}
			)
		);

		$summary = array(
			'total'       => count( $tasks ),
			'pending'     => 0,
			'in_progress' => 0,
			'completed'   => 0,
			'dismissed'   => 0,
			'high'        => 0,
		);

		foreach ( $tasks as &$task ) {
			$task['rule_label'] = isset( $labels[ $task['rule_type'] ] ) ? $labels[ $task['rule_type'] ] : $task['rule_type'];
			if ( isset( $summary[ $task['status'] ] ) ) {
				++$summary[ $task['status'] ];
			}
			if ( 'high' === $task['priority'] && in_array( $task['status'], array( 'pending', 'in_progress' ), true ) ) {
				++$summary['high'];
			}
		}
		unset( $task );

		return array(
			'tasks'     => $tasks,
			'summary'   => $summary,
			'analyzers' => $labels,
		);
	}

	/**
	 * Verify AJAX nonce and capability.
	 *
	 * @return void
	 */
	private function authorize_ajax() {
		check_ajax_referer( 'seo_web_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Bạn không có đủ quyền thực hiện thao tác này.', 'seo-web' ) ), 403 );
		}
	}

	/**
	 * AJAX handler: update task status (with optional note).
	 *
	 * @return void
	 */
	public function ajax_update_status() {
		$this->authorize_ajax();

		$task_id = isset( $_POST['task_id'] ) ? intval( $_POST['task_id'] ) : 0;
		$status  = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '';
		$note    = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';

		$result = $this->repository->update_task_status( $task_id, $status, $note );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( array( 'task' => $result ) );
	}

	/**
	 * AJAX handler: append a user note to a task.
	 *
	 * @return void
	 */
	public function ajax_add_note() {
		$this->authorize_ajax();

		$task_id = isset( $_POST['task_id'] ) ? intval( $_POST['task_id'] ) : 0;
		$note    = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';

		$result = $this->repository->add_task_note( $task_id, $note );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( array( 'task' => $result ) );
	}

	/**
	 * AJAX handler: run 18-variable Micro-Audit AI for a target URL in Module 07.
	 *
	 * @return void
	 */
	public function ajax_ai_audit() {
		$this->authorize_ajax();

		$web_id  = isset( $_POST['web_id'] ) ? intval( $_POST['web_id'] ) : 0;
		$task_id = isset( $_POST['task_id'] ) ? intval( $_POST['task_id'] ) : 0;
		$url     = isset( $_POST['url'] ) ? esc_url_raw( trim( (string) wp_unslash( $_POST['url'] ) ) ) : '';
		$refresh = ! empty( $_POST['force_refresh'] );

		if ( '' === $url ) {
			wp_send_json_error( array( 'message' => __( 'Thiếu URL mục tiêu để phân tích Micro-Audit.', 'seo-web' ) ) );
		}

		$task = array();
		if ( $task_id > 0 && method_exists( $this->repository, 'get_task' ) ) {
			$found = $this->repository->get_task( $task_id );
			if ( is_array( $found ) ) {
				$task = $found;
				if ( $web_id <= 0 && ! empty( $found['web_id'] ) ) {
					$web_id = intval( $found['web_id'] );
				}
			}
		}

		$auditor = new SEO_Web_Action_Plan_Auditor();
		$res     = $auditor->generate_ai_audit_report( $web_id, $url, $task, $refresh );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}

		if ( $task_id > 0 && empty( $res['cached'] ) ) {
			$this->repository->add_task_note(
				$task_id,
				sprintf( __( '[Micro-Audit AI | %1$s | %2$s] Đã sinh kế hoạch 4 khối cho %3$s.', 'seo-web' ), current_time( 'mysql' ), $res['model'], $url )
			);
		}

		wp_send_json_success( $res );
	}
}
