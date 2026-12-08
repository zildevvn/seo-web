<?php
/**
 * Plugin Name: SEO Web
 * Description: SEO optimization for WordPress websites.
 * Version: 1.0.0
 * Author: zil
 * Text Domain: seo-web
 * Domain Path: /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SEO_WEB_VERSION', '1.0.0' );
define( 'SEO_WEB_FILE', __FILE__ );
define( 'SEO_WEB_PATH', plugin_dir_path( __FILE__ ) );
define( 'SEO_WEB_URL', plugin_dir_url( __FILE__ ) );

require_once SEO_WEB_PATH . 'includes/class-google-api.php';
require_once SEO_WEB_PATH . 'includes/class-cpt-web.php';
require_once SEO_WEB_PATH . 'includes/class-settings.php';
require_once SEO_WEB_PATH . 'includes/class-crawler.php';
require_once SEO_WEB_PATH . 'includes/action-plan/interface-seo-analyzer.php';
require_once SEO_WEB_PATH . 'includes/action-plan/class-serp-lookup.php';
require_once SEO_WEB_PATH . 'includes/action-plan/class-live-page-checker.php';
require_once SEO_WEB_PATH . 'includes/action-plan/class-seo-analysis-engine.php';
require_once SEO_WEB_PATH . 'includes/action-plan/class-action-plan-auditor.php';
require_once SEO_WEB_PATH . 'includes/action-plan/analyzers/class-c01-low-ctr-analyzer.php';
require_once SEO_WEB_PATH . 'includes/action-plan/analyzers/class-c02-page2-push-analyzer.php';
require_once SEO_WEB_PATH . 'includes/action-plan/analyzers/class-c03-engagement-gap-analyzer.php';
require_once SEO_WEB_PATH . 'includes/action-plan/analyzers/class-c04-traffic-drop-analyzer.php';
require_once SEO_WEB_PATH . 'includes/action-plan/class-action-plan-repository.php';
require_once SEO_WEB_PATH . 'includes/action-plan/class-impact-tracker.php';
require_once SEO_WEB_PATH . 'includes/action-plan/class-action-plan-engine.php';
require_once SEO_WEB_PATH . 'includes/roadmap/class-growth-roadmap-repository.php';
require_once SEO_WEB_PATH . 'includes/roadmap/class-growth-roadmap.php';
require_once SEO_WEB_PATH . 'includes/blog/class-blog-settings.php';
require_once SEO_WEB_PATH . 'includes/blog/class-blog-queue.php';
require_once SEO_WEB_PATH . 'includes/blog/class-blog-publisher.php';
require_once SEO_WEB_PATH . 'includes/blog/class-blog-sanitizer.php';
require_once SEO_WEB_PATH . 'includes/blog/class-google-drive.php';
require_once SEO_WEB_PATH . 'includes/blog/class-blog-autoblog.php';
require_once SEO_WEB_PATH . 'includes/blog/class-blog-module.php';
require_once SEO_WEB_PATH . 'includes/class-analytics.php';

/**
 * Main plugin bootstrap class.
 */
final class SEO_Web_Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var SEO_Web_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Google API handler.
	 *
	 * @var SEO_Web_Google_API
	 */
	public $google_api;

	/**
	 * CPT Web handler.
	 *
	 * @var SEO_Web_CPT_Web
	 */
	public $cpt_web;

	/**
	 * Settings page handler.
	 *
	 * @var SEO_Web_Settings
	 */
	public $settings;

	/**
	 * Analytics dashboard handler.
	 *
	 * @var SEO_Web_Analytics
	 */
	public $analytics;

	/**
	 * Action Plan engine handler.
	 *
	 * @var SEO_Web_Action_Plan_Engine
	 */
	public $action_plan;

	/**
	 * Impact Tracker handler.
	 *
	 * @var SEO_Web_Impact_Tracker
	 */
	public $impact_tracker;

	/**
	 * Growth Roadmap handler.
	 *
	 * @var SEO_Web_Growth_Roadmap
	 */
	public $growth_roadmap;

	/**
	 * Blog Module handler (Tab 2: Tạo Blog).
	 *
	 * @var SEO_Web_Blog_Module
	 */
	public $blog_module;

	/**
	 * Retrieve singleton instance.
	 *
	 * @return SEO_Web_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		$this->google_api     = new SEO_Web_Google_API();
		$this->cpt_web        = new SEO_Web_CPT_Web();
		$this->settings       = new SEO_Web_Settings( $this->google_api );
		$this->action_plan    = new SEO_Web_Action_Plan_Engine();
		$this->impact_tracker = new SEO_Web_Impact_Tracker( $this->google_api, $this->action_plan->get_repository() );
		$this->growth_roadmap = new SEO_Web_Growth_Roadmap();
		$this->blog_module    = new SEO_Web_Blog_Module();
		$this->analytics      = new SEO_Web_Analytics( $this->google_api, $this->action_plan, null, $this->growth_roadmap, $this->blog_module );

		add_action( 'init', array( $this, 'load_textdomain' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
	}

	/**
	 * Load plugin translation files.
	 *
	 * @return void
	 */
	public function load_textdomain() {
		load_plugin_textdomain(
			'seo-web',
			false,
			dirname( plugin_basename( SEO_WEB_FILE ) ) . '/languages'
		);
	}

	/**
	 * Enqueue admin CSS and JS on plugin screens only.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 * @return void
	 */
	public function enqueue_admin_assets( $hook_suffix ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		$is_web_screen       = $screen && 'web' === $screen->post_type;
		$is_settings_screen  = 'web_page_seo-web-settings' === $hook_suffix;
		$is_analytics_screen = 'web_page_seo-web-analytics' === $hook_suffix;

		if ( ! $is_web_screen && ! $is_settings_screen && ! $is_analytics_screen ) {
			return;
		}

		wp_enqueue_style(
			'seo-web-admin',
			SEO_WEB_URL . 'assets/css/admin.css',
			array(),
			SEO_WEB_VERSION
		);

		$js_deps = array();
		if ( $is_analytics_screen ) {
			wp_enqueue_script(
				'seo-web-chartjs',
				'https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js',
				array(),
				'4.4.3',
				true
			);
			$js_deps[] = 'seo-web-chartjs';
		}

		wp_enqueue_script(
			'seo-web-admin',
			SEO_WEB_URL . 'assets/js/admin.js',
			$js_deps,
			SEO_WEB_VERSION,
			true
		);

		if ( $is_analytics_screen ) {
			wp_enqueue_script(
				'seo-web-blog',
				SEO_WEB_URL . 'assets/js/blog.js',
				array( 'seo-web-admin' ),
				SEO_WEB_VERSION,
				true
			);
		}

		wp_localize_script(
			'seo-web-admin',
			'seoWebAdmin',
			array(
				'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
				'analyticsUrl'  => admin_url( 'admin.php?page=seo-web-analytics' ),
				'nonce'         => wp_create_nonce( 'seo_web_admin_nonce' ),
				'currentUserId' => get_current_user_id(),
				'i18n'         => array(
					'testing'              => __( 'Đang kiểm tra kết nối...', 'seo-web' ),
					'uploading'            => __( 'Đang tải lên và xác thực JSON key...', 'seo-web' ),
					'clearing'             => __( 'Đang xóa thông tin xác thực...', 'seo-web' ),
					'selectFile'           => __( 'Vui lòng chọn tệp Service Account .json hợp lệ.', 'seo-web' ),
					'confirmClear'         => __( 'Bạn có chắc muốn xóa thông tin Google Service Account đã lưu không?', 'seo-web' ),
					'requestFailed'        => __( 'Yêu cầu thất bại. Vui lòng kiểm tra kết nối mạng hoặc nhật ký máy chủ.', 'seo-web' ),
					'configured'           => __( 'Đã cấu hình', 'seo-web' ),
					'notConfigured'        => __( 'Chưa cấu hình', 'seo-web' ),
					'saved'                => __( 'Đã lưu.', 'seo-web' ),
					'uploadFailed'         => __( 'Tải lên thất bại.', 'seo-web' ),
					'removed'              => __( 'Đã xóa.', 'seo-web' ),
					'actionFailed'         => __( 'Thao tác thất bại.', 'seo-web' ),
					'success'              => __( 'Thành công.', 'seo-web' ),
					'connectionFailed'     => __( 'Kết nối thất bại.', 'seo-web' ),
					'gscClicks'            => __( 'Clicks (GSC)', 'seo-web' ),
					'ga4Sessions'          => __( 'Organic Sessions (GA4)', 'seo-web' ),
					'noKeywords'           => __( 'Không tìm thấy từ khóa phù hợp trong chế độ xem này.', 'seo-web' ),
					'noLandingPages'       => __( 'Chưa có dữ liệu trang đích trong khoảng thời gian này.', 'seo-web' ),
					'lowEngagement'        => __( 'Tương tác thấp', 'seo-web' ),
					'noData'               => __( 'Chưa có dữ liệu.', 'seo-web' ),
					'unableLoadAnalytics'  => __( 'Không thể tải dữ liệu phân tích.', 'seo-web' ),
					'ajaxCommFailed'       => __( 'Không thể kết nối tới điểm cuối AJAX của WordPress.', 'seo-web' ),
					'cached'               => __( 'Dữ liệu đệm (Cache)', 'seo-web' ),
					'live'                 => __( 'Dữ liệu trực tiếp', 'seo-web' ),
					'allAnalyzers'         => __( 'Tất cả bộ phân tích', 'seo-web' ),
					'noMatchingTasks'      => __( 'Không có công việc nào khớp với bộ lọc đã chọn.', 'seo-web' ),
					'noTasksYet'           => __( 'Chưa có công việc tối ưu nào được tạo cho khoảng thời gian này.', 'seo-web' ),
					'noActivityYet'        => __( 'Chưa có lịch sử hoạt động.', 'seo-web' ),
					'statusPending'        => __( 'Chưa làm', 'seo-web' ),
					'statusInProgress'     => __( 'Đang làm', 'seo-web' ),
					'statusCompleted'      => __( 'Đã hoàn tất', 'seo-web' ),
					'statusDismissed'      => __( 'Bỏ qua', 'seo-web' ),
					'priorityLabel'        => __( 'Mức độ:', 'seo-web' ),
					'priorityHigh'         => __( 'Cao', 'seo-web' ),
					'priorityMedium'       => __( 'Trung bình', 'seo-web' ),
					'priorityLow'          => __( 'Thấp', 'seo-web' ),
					'copyBrief'            => __( 'Sao chép tóm tắt', 'seo-web' ),
					'copied'               => __( 'Đã sao chép!', 'seo-web' ),
					'keywordLabel'         => __( 'Từ khóa:', 'seo-web' ),
					'noteLabel'            => __( 'Ghi chú:', 'seo-web' ),
					'notePlaceholder'      => __( 'Thêm ghi chú tối ưu (vd: Đã cập nhật thẻ H1 và Meta Description)...', 'seo-web' ),
					'saveNote'             => __( 'Lưu ghi chú', 'seo-web' ),
					'historyLabel'         => __( 'Lịch sử', 'seo-web' ),
					'totalTasks'           => __( 'Tổng số:', 'seo-web' ),
					'highPriorityOpen'     => __( 'Ưu tiên cao đang mở:', 'seo-web' ),
					'inProgressCount'      => __( 'Đang thực hiện:', 'seo-web' ),
					'completedCount'       => __( 'Hoàn thành:', 'seo-web' ),
					'metricClicks'         => __( 'Clicks', 'seo-web' ),
					'metricImpressions'    => __( 'Impressions', 'seo-web' ),
					'metricCtr'            => __( 'CTR (%)', 'seo-web' ),
					'metricPosition'       => __( 'Vị trí', 'seo-web' ),
					'metricSessions'       => __( 'Organic Sessions', 'seo-web' ),
					'metricEngagement'     => __( 'Engagement Rate (%)', 'seo-web' ),
					'metricAvgTime'        => __( 'Thời gian TB (giây)', 'seo-web' ),
					'briefTitle'           => __( 'Công việc tối ưu SEO:', 'seo-web' ),
					'briefRule'            => __( 'Bộ phân tích:', 'seo-web' ),
					'briefPriority'        => __( 'Mức độ ưu tiên:', 'seo-web' ),
					'briefUrl'             => __( 'URL mục tiêu:', 'seo-web' ),
					'briefKeyword'         => __( 'Từ khóa mục tiêu:', 'seo-web' ),
					'briefDiagnosis'       => __( 'Chẩn đoán:', 'seo-web' ),
					'briefActions'         => __( 'Hành động đề xuất:', 'seo-web' ),
					'briefNote'            => __( 'Ghi chú nhóm:', 'seo-web' ),
				),
			)
		);
	}

	/**
	 * Plugin activation callback.
	 *
	 * @return void
	 */
	public static function activate() {
		$cpt = new SEO_Web_CPT_Web();
		$cpt->register_post_type();
		SEO_Web_Action_Plan_Repository::create_table();
		SEO_Web_Growth_Roadmap_Repository::create_table();
		SEO_Web_Blog_Queue::create_table();
		flush_rewrite_rules();
	}

	/**
	 * Plugin deactivation callback.
	 *
	 * @return void
	 */
	public static function deactivate() {
		SEO_Web_Impact_Tracker::unschedule_cron();
		SEO_Web_Blog_Autoblog::unschedule_cron();
		flush_rewrite_rules();
	}
}

register_activation_hook( __FILE__, array( 'SEO_Web_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'SEO_Web_Plugin', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'SEO_Web_Plugin', 'instance' ) );
