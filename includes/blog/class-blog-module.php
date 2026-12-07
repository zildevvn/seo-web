<?php
/**
 * Blog Module (Independent Tab 2: Tạo Blog — Settings, Queue, SEO Topic Suggestions, Auto-Blog Prep).
 *
 * @package SEO_Web
 */

if (!defined('ABSPATH')) {
	exit;
}

/**
 * Orchestrates the Tạo Blog primary tab independently from Action Plan and SEO Analyzers.
 */
class SEO_Web_Blog_Module
{

	/**
	 * Blog settings handler.
	 *
	 * @var SEO_Web_Blog_Settings
	 */
	private $settings;

	/**
	 * Blog queue repository.
	 *
	 * @var SEO_Web_Blog_Queue
	 */
	private $queue;

	/**
	 * Dual-mode publisher.
	 *
	 * @var SEO_Web_Blog_Publisher
	 */
	private $publisher;

	/**
	 * Auto-Blog engine.
	 *
	 * @var SEO_Web_Blog_Autoblog
	 */
	private $autoblog;

	/**
	 * Google Drive client.
	 *
	 * @var SEO_Web_Google_Drive
	 */
	private $drive;

	/**
	 * Constructor.
	 *
	 * @param SEO_Web_Blog_Settings|null  $settings  Settings handler.
	 * @param SEO_Web_Blog_Queue|null     $queue     Queue handler.
	 * @param SEO_Web_Blog_Publisher|null $publisher Publisher handler.
	 * @param SEO_Web_Blog_Autoblog|null  $autoblog  Auto-Blog engine.
	 * @param SEO_Web_Google_Drive|null   $drive     Google Drive client.
	 */
	public function __construct(SEO_Web_Blog_Settings $settings = null, SEO_Web_Blog_Queue $queue = null, SEO_Web_Blog_Publisher $publisher = null, SEO_Web_Blog_Autoblog $autoblog = null, SEO_Web_Google_Drive $drive = null)
	{
		$this->settings = $settings ? $settings : new SEO_Web_Blog_Settings();
		$this->publisher = $publisher ? $publisher : new SEO_Web_Blog_Publisher($this->settings);
		$this->queue = $queue ? $queue : new SEO_Web_Blog_Queue($this->publisher);
		$this->drive = $drive ? $drive : new SEO_Web_Google_Drive();
		$this->autoblog = $autoblog ? $autoblog : new SEO_Web_Blog_Autoblog($this->settings, $this->queue, $this->publisher, $this->drive);

		add_action('wp_ajax_seo_web_blog_get_data', array($this, 'ajax_get_blog_data'));
		add_action('wp_ajax_seo_web_blog_get_categories', array($this, 'ajax_get_categories'));
		add_action('wp_ajax_seo_web_blog_test_drive', array($this, 'ajax_test_drive'));
	}

	/**
	 * AJAX handler: test Google Drive folder connection & count valid images.
	 *
	 * @return void
	 */
	public function ajax_test_drive()
	{
		check_ajax_referer('seo_web_admin_nonce', 'nonce');

		if (!current_user_can('manage_options')) {
			wp_send_json_error(array('message' => __('Bạn không có đủ quyền thực hiện thao tác này.', 'seo-web')), 403);
		}

		$web_id = isset($_POST['web_id']) ? intval($_POST['web_id']) : 0;
		if (!$web_id || SEO_Web_CPT_Web::POST_TYPE !== get_post_type($web_id)) {
			wp_send_json_error(array('message' => __('Website được chọn không hợp lệ.', 'seo-web')));
		}

		$raw_folder = isset($_POST['drive_folder_id']) ? trim((string) wp_unslash($_POST['drive_folder_id'])) : '';
		if ('' === $raw_folder) {
			$raw_folder = (string) ($this->settings->get_settings($web_id)['drive_folder_id'] ?? '');
		}

		$files = $this->drive->list_folder_images($raw_folder, true);
		if (is_wp_error($files)) {
			wp_send_json_error(array('message' => $files->get_error_message()));
		}

		wp_send_json_success(
			array(
				'count' => count($files),
				'message' => sprintf(
					__('Kết nối Google Drive thành công! Tìm thấy %d ảnh hợp lệ (JPG/PNG/WEBP) trong thư mục.', 'seo-web'),
					count($files)
				),
			)
		);
	}

	/**
	 * AJAX handler: fetch categories from target site (with optional force_refresh).
	 *
	 * @return void
	 */
	public function ajax_get_categories()
	{
		check_ajax_referer('seo_web_admin_nonce', 'nonce');

		if (!current_user_can('manage_options')) {
			wp_send_json_error(array('message' => __('Bạn không có đủ quyền thực hiện thao tác này.', 'seo-web')), 403);
		}

		$web_id = isset($_POST['web_id']) ? intval($_POST['web_id']) : 0;
		if (!$web_id || SEO_Web_CPT_Web::POST_TYPE !== get_post_type($web_id)) {
			wp_send_json_error(array('message' => __('Website được chọn không hợp lệ.', 'seo-web')));
		}

		$force = !empty($_POST['force_refresh']);
		$cats = $this->publisher->get_site_categories($web_id, $force, wp_unslash($_POST));
		if (is_wp_error($cats)) {
			wp_send_json_error(array('message' => $cats->get_error_message()));
		}

		wp_send_json_success(
			array(
				'categories' => $cats,
				'message' => sprintf(__('Đã đồng bộ %d chuyên mục từ website đích.', 'seo-web'), count($cats)),
			)
		);
	}

	/**
	 * AJAX handler: load settings, queue, SEO topic suggestions, and Auto-Blog readiness for a website.
	 *
	 * @return void
	 */
	public function ajax_get_blog_data()
	{
		check_ajax_referer('seo_web_admin_nonce', 'nonce');

		if (!current_user_can('manage_options')) {
			wp_send_json_error(array('message' => __('Bạn không có đủ quyền thực hiện thao tác này.', 'seo-web')), 403);
		}

		$web_id = isset($_POST['web_id']) ? intval($_POST['web_id']) : 0;
		$days = isset($_POST['date_range']) ? intval($_POST['date_range']) : 28;
		if (!$web_id || SEO_Web_CPT_Web::POST_TYPE !== get_post_type($web_id)) {
			wp_send_json_error(array('message' => __('Website được chọn không hợp lệ.', 'seo-web')));
		}

		$settings = $this->settings->get_safe_settings($web_id);
		$queue_items = $this->queue->get_items($web_id);
		$suggestions = $this->build_seo_topic_suggestions($web_id, $days, $queue_items);
		$autoblog = $this->get_autoblog_status($settings, $queue_items);
		$autoblog_logs = $this->autoblog->get_logs($web_id);
		$cats_res = $this->publisher->get_site_categories($web_id, false);

		wp_send_json_success(
			array(
				'web_id' => $web_id,
				'settings' => $settings,
				'queue' => $queue_items,
				'suggestions' => $suggestions,
				'autoblog' => $autoblog,
				'autoblog_logs' => $autoblog_logs,
				'categories' => is_wp_error($cats_res) ? array() : $cats_res,
				'categories_error' => is_wp_error($cats_res) ? $cats_res->get_error_message() : '',
			)
		);
	}

	/**
	 * Generate topic suggestions strictly from cached SEO data without duplicating Cannibalization or Queue items.
	 *
	 * @param int   $web_id      Website post ID.
	 * @param int   $days        Date range (7, 28, or 90).
	 * @param array $queue_items Existing queue items.
	 * @return array
	 */
	public function build_seo_topic_suggestions($web_id, $days, array $queue_items)
	{
		$days = in_array(intval($days), array(7, 28, 90), true) ? intval($days) : 28;
		$cache_key = sprintf('seo_web_analytics_%d_%d', intval($web_id), $days);
		$analytics = get_transient($cache_key);

		if (!is_array($analytics)) {
			return array(
				'has_seo_data' => false,
				'items' => array(),
			);
		}

		// Collect keywords already in Queue or flagged for Cannibalization to avoid duplicate/competing articles.
		$excluded_kws = array();
		foreach ($queue_items as $qi) {
			if (!empty($qi['focus_keyword'])) {
				$excluded_kws[mb_strtolower(trim($qi['focus_keyword']), 'UTF-8')] = true;
			}
		}
		$cannib_list = $analytics['content_intelligence']['cannibalization'] ?? array();
		foreach ($cannib_list as $c) {
			if (!empty($c['query'])) {
				$excluded_kws[mb_strtolower(trim($c['query']), 'UTF-8')] = true;
			}
		}

		$suggestions = array();
		$seen = array();

		// 1. Queries from query_pages with high impressions or striking/low-CTR opportunity.
		$query_pages = $analytics['query_pages'] ?? array();
		foreach ($query_pages as $qp) {
			$kw = trim((string) ($qp['query'] ?? ''));
			$url = (string) ($qp['page'] ?? '');
			$imp = (int) ($qp['impressions'] ?? 0);
			$clk = (int) ($qp['clicks'] ?? 0);
			$pos = (float) ($qp['position'] ?? 0.0);

			if ('' === $kw || $imp < 20) {
				continue;
			}
			$kw_lc = mb_strtolower($kw, 'UTF-8');
			if (isset($excluded_kws[$kw_lc]) || isset($seen[$kw_lc])) {
				continue;
			}

			$is_home_catchall = ('/' === (wp_parse_url($url, PHP_URL_PATH) ?: '/') && $pos > 8.0);
			$is_low_ctr_high = ($imp >= 50 && $clk <= 2 && $pos > 5.0);
			if (!$is_home_catchall && !$is_low_ctr_high) {
				continue;
			}

			$seen[$kw_lc] = true;
			$suggestions[] = array(
				'focus_keyword' => $kw,
				'impressions' => $imp,
				'clicks' => $clk,
				'position' => $pos,
				'url' => $url,
				'reason' => $is_home_catchall
					? __('Query đang đổ về trang chủ với thứ hạng > 8 — nên tách thành bài viết chuyên sâu riêng (tránh trùng lặp).', 'seo-web')
					: __('Query có Impressions cao nhưng Clicks rất thấp — có cơ hội mở rộng bài viết chuyên biệt theo cụm chủ đề.', 'seo-web'),
				'search_intent' => $this->infer_intent_from_query($kw),
				'priority' => $imp >= 100 ? 'high' : 'medium',
			);
			if (count($suggestions) >= 12) {
				break;
			}
		}

		// 2. Growing keywords (movers_up) suitable for cluster expansion.
		$movers_up = $analytics['keyword_analytics']['movers_up'] ?? array();
		foreach ($movers_up as $m) {
			$kw = trim((string) ($m['query'] ?? ''));
			if ('' === $kw) {
				continue;
			}
			$kw_lc = mb_strtolower($kw, 'UTF-8');
			if (isset($excluded_kws[$kw_lc]) || isset($seen[$kw_lc])) {
				continue;
			}
			$seen[$kw_lc] = true;
			$suggestions[] = array(
				'focus_keyword' => $kw,
				'impressions' => (int) ($m['impressions'] ?? 0),
				'clicks' => (int) ($m['clicks'] ?? 0),
				'position' => (float) ($m['position'] ?? 0.0),
				'url' => '',
				'reason' => sprintf(__('Từ khóa đang tăng +%s bậc so với kỳ trước — phù hợp mở rộng thành Content Cluster.', 'seo-web'), $m['pos_change'] ?? 0),
				'search_intent' => $this->infer_intent_from_query($kw),
				'priority' => 'medium',
			);
			if (count($suggestions) >= 15) {
				break;
			}
		}

		return array(
			'has_seo_data' => true,
			'items' => $suggestions,
		);
	}

	/**
	 * Return honest readiness statuses for the 6 Auto-Blog components.
	 *
	 * @param array $settings    Website safe blog settings.
	 * @param array $queue_items Website blog queue.
	 * @return array[]
	 */
	public function get_autoblog_status(array $settings, array $queue_items)
	{
		$has_queue = !empty($queue_items);
		$ai_provider = isset($settings['ai_provider']) ? $settings['ai_provider'] : 'fallback_seo_draft';
		$has_ai_key = !empty($settings['has_ai_api_key']);
		$publish_mode = isset($settings['publish_mode']) ? $settings['publish_mode'] : 'local';
		$rest_ready = !empty($settings['target_site_url']) && !empty($settings['remote_username']) && !empty($settings['has_remote_app_password']);
		$pub_ready = ('local' === $publish_mode && !empty($settings['target_site_url'])) || $rest_ready;
		$cron_enabled = !empty($settings['autoblog_enabled']);
		$next_cron = function_exists('wp_next_scheduled') ? wp_next_scheduled(SEO_Web_Blog_Autoblog::CRON_HOOK) : false;
		$has_published = false;
		foreach ($queue_items as $q_item) {
			if (in_array($q_item['status'], array('wp_draft', 'published'), true)) {
				$has_published = true;
				break;
			}
		}

		$skill_check = method_exists('SEO_Web_Blog_Settings', 'get_claude_seo_skill_rules')
			? SEO_Web_Blog_Settings::get_claude_seo_skill_rules()
			: new WP_Error('missing_skill_method', 'Missing skill loader');
		$skill_ready = !is_wp_error($skill_check);
		$ai_ready = $skill_ready && ('gemini' === $ai_provider) && $has_ai_key;

		return array(
			array(
				'title' => __('1. Sinh nội dung theo Focus Keyword & Outline H2/H3', 'seo-web'),
				'status' => $ai_ready ? __('Đã sẵn sàng', 'seo-web') : __('Thiếu AI API Key', 'seo-web'),
				'tone' => $ai_ready ? 'ok' : 'warn',
				'note' => ('fallback_seo_draft' === $ai_provider)
					? __('Đang dùng chế độ Bản nháp SEO H2/H3 chuẩn cấu trúc (Fallback không cần AI Key).', 'seo-web')
					: sprintf(__('Đang cấu hình AI Provider: %s.', 'seo-web'), strtoupper($ai_provider)),
			),
			array(
				'title' => __('2. Tối ưu SEO On-page (Rank Math Meta)', 'seo-web'),
				'status' => __('Đã sẵn sàng', 'seo-web'),
				'tone' => 'ok',
				'note' => __('Tự động ghi rank_math_title, rank_math_description và rank_math_focus_keyword khi xuất bản.', 'seo-web'),
			),
			array(
				'title' => __('3. Đề xuất Internal Link', 'seo-web'),
				'status' => $has_queue ? __('Đã sẵn sàng', 'seo-web') : __('Chờ dữ liệu Queue', 'seo-web'),
				'tone' => $has_queue ? 'ok' : 'warn',
				'note' => __('Tự động chèn liên kết nội bộ tới Landing Page liên quan nếu được khai báo trong Blog Queue.', 'seo-web'),
			),
			array(
				'title' => __('4. Kết nối xuất bản (Dual-Mode Publisher)', 'seo-web'),
				'status' => $pub_ready ? __('Đã sẵn sàng', 'seo-web') : __('Chờ cấu hình REST API', 'seo-web'),
				'tone' => $pub_ready ? 'ok' : 'warn',
				'note' => ('local' === $publish_mode)
					? __('Chế độ Nội bộ (local): đăng trực tiếp bằng wp_insert_post().', 'seo-web')
					: __('Chế độ WordPress REST API: đăng bài qua /wp-json/wp/v2/posts bằng Application Password.', 'seo-web'),
			),
			array(
				'title' => __('5. Lập lịch đăng bài (WP-Cron)', 'seo-web'),
				'status' => $cron_enabled ? __('Đang bật', 'seo-web') : __('Đang tắt', 'seo-web'),
				'tone' => $cron_enabled ? 'ok' : 'pending',
				'note' => $cron_enabled
					? ($next_cron ? sprintf(__('Lần chạy kế tiếp: %s', 'seo-web'), wp_date('Y-m-d H:i', $next_cron)) : __('Đã bật WP-Cron theo chu kỳ đã chọn.', 'seo-web'))
					: __('Bật "Tự động chạy Auto-Blog định kỳ" trong Cấu hình xuất bản để kích hoạt WP-Cron.', 'seo-web'),
			),
			array(
				'title' => __('6. Theo dõi kết quả sau xuất bản', 'seo-web'),
				'status' => $has_published ? __('Đang theo dõi', 'seo-web') : __('Chờ bài xuất bản', 'seo-web'),
				'tone' => $has_published ? 'ok' : 'warn',
				'note' => __('Lưu wp_post_id & link bài viết trong Blog Queue để đối chiếu với GSC/GA4.', 'seo-web'),
			),
		);
	}

	/**
	 * Render the Tab 2 (Tạo Blog) panel markup inside the website management screen.
	 *
	 * @param int $web_id Current website ID.
	 * @return void
	 */
	public function render_panel($web_id)
	{
		$settings = $this->settings->get_safe_settings($web_id);
		$is_rest = (isset($settings['publish_mode']) && 'rest_api' === $settings['publish_mode']);
		?>
		<div id="seo-web-primary-panel-blog" class="seo-web-primary-panel" hidden>
			<nav class="nav-tab-wrapper seo-web-nav-tabs seo-web-blog-tabs"
				aria-label="<?php esc_attr_e('Các mục quản lý Tạo Blog', 'seo-web'); ?>">
				<button type="button" class="nav-tab nav-tab-active" data-blog-tab="overview">
					<?php esc_html_e('Tổng quan', 'seo-web'); ?>
				</button>
				<button type="button" class="nav-tab" data-blog-tab="settings">
					<?php esc_html_e('Cấu hình xuất bản', 'seo-web'); ?>
				</button>
				<button type="button" class="nav-tab" data-blog-tab="queue">
					<?php esc_html_e('Blog Queue & Gợi ý SEO', 'seo-web'); ?>
					<span id="seo-web-blog-queue-badge" class="seo-web-count-badge">0</span>
				</button>
				<button type="button" class="nav-tab" data-blog-tab="autoblog">
					<?php esc_html_e('Auto-Blog', 'seo-web'); ?>
				</button>
			</nav>

			<!-- Blog Sub-tab 1: Tổng quan -->
			<div id="seo-web-blog-panel-overview" class="seo-web-blog-panel is-active">
				<div id="seo-web-blog-overview-content">
					<div class="seo-web-card">
						<div class="seo-web-card__body">
							<p><?php esc_html_e('Đang tải tổng quan Tạo Blog...', 'seo-web'); ?></p>
						</div>
					</div>
				</div>
			</div>

			<!-- Blog Sub-tab 2: Cấu hình xuất bản -->
			<div id="seo-web-blog-panel-settings" class="seo-web-blog-panel" hidden>
				<form id="seo-web-blog-settings-form" class="seo-web-card">
					<div class="seo-web-card__header">
						<h3><?php esc_html_e('Cấu hình xuất bản Blog & Auto-Blog theo Website', 'seo-web'); ?></h3>
						<p><?php esc_html_e('Hỗ trợ cả 2 chế độ: Nội bộ (wp_insert_post) và WordPress REST API (site khác). Mọi mật khẩu & API Key được mã hóa trước khi lưu.', 'seo-web'); ?>
						</p>
					</div>
					<div class="seo-web-card__body">
						<div class="seo-web-metabox">
							<div class="seo-web-field-row seo-web-field-row--full">
								<label
									for="seo_web_blog_publish_mode"><?php esc_html_e('Chế độ xuất bản', 'seo-web'); ?></label>
								<select id="seo_web_blog_publish_mode" name="publish_mode">
									<option value="local" <?php selected($settings['publish_mode'], 'local'); ?>>
										<?php esc_html_e('Nội bộ (Local — Đăng trực tiếp trên site đang cài seo-web)', 'seo-web'); ?>
									</option>
									<option value="rest_api" <?php selected($settings['publish_mode'], 'rest_api'); ?>>
										<?php esc_html_e('WordPress REST API (Site đích khác qua Application Password)', 'seo-web'); ?>
									</option>
								</select>
							</div>

							<div class="seo-web-field-row seo-web-field-row--full">
								<label><?php esc_html_e('Thông tin Website đích (tự động nhận diện theo Website đang chọn)', 'seo-web'); ?></label>
								<div class="seo-web-info-banner" style="margin:0;">
									<div><strong><?php esc_html_e('Website đích:', 'seo-web'); ?></strong> <code
											id="seo-web-blog-target-url"><?php echo esc_html(!empty($settings['target_site_url']) ? $settings['target_site_url'] : __('Chưa cấu hình URL Website', 'seo-web')); ?></code>
									</div>
									<div style="margin-top:4px;">
										<strong><?php esc_html_e('WordPress Admin:', 'seo-web'); ?></strong> <code
											id="seo-web-blog-target-admin"><?php echo esc_html(!empty($settings['target_admin_url']) ? $settings['target_admin_url'] : '—'); ?></code>
									</div>
									<div id="seo-web-blog-target-err" class="description" style="color:#b32d2e;margin-top:4px;"
										<?php echo empty($settings['target_site_error']) ? ' hidden' : ''; ?>>
										<?php echo esc_html($settings['target_site_error'] ?? ''); ?>
									</div>
								</div>
							</div>

							<div class="seo-web-field-row seo-web-blog-rest-only" <?php echo $is_rest ? '' : ' hidden'; ?>>
								<label
									for="seo_web_blog_remote_user"><?php esc_html_e('Username WordPress', 'seo-web'); ?></label>
								<input type="text" id="seo_web_blog_remote_user" name="remote_username" class="regular-text"
									autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false"
									value="<?php echo esc_attr($settings['remote_username']); ?>" />
							</div>

							<div class="seo-web-field-row seo-web-field-row--full seo-web-blog-rest-only" <?php echo $is_rest ? '' : ' hidden'; ?>>
								<label for="seo_web_blog_remote_pass">
									<?php esc_html_e('Application Password', 'seo-web'); ?>
									<span id="seo-web-blog-remote-pass-badge" class="seo-web-status-pill" <?php echo empty($settings['has_remote_app_password']) ? ' hidden' : ''; ?>><?php esc_html_e('Đã lưu (ẩn vì bảo mật)', 'seo-web'); ?></span>
								</label>
								<input type="password" id="seo_web_blog_remote_pass" name="remote_app_password"
									class="regular-text" autocomplete="new-password"
									placeholder="<?php esc_attr_e('Nhập mật khẩu mới để thay đổi', 'seo-web'); ?>"
									value="<?php echo !empty($settings['has_remote_app_password']) ? esc_attr(SEO_Web_Blog_Settings::PASSWORD_MASK) : ''; ?>" />
								<label class="seo-web-inline-check"
									style="margin-top:6px;display:inline-flex;align-items:center;gap:6px;font-weight:400;">
									<input type="checkbox" id="seo_web_blog_clear_remote_pass" name="clear_remote_app_password"
										value="1" />
									<?php esc_html_e('Xóa Application Password đã lưu', 'seo-web'); ?>
								</label>
							</div>

							<div class="seo-web-field-row seo-web-field-row--full">
								<div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;">
									<button type="button" class="button"
										id="seo-web-blog-test-conn-btn"><?php esc_html_e('Kiểm tra kết nối xuất bản', 'seo-web'); ?></button>
								</div>
								<div id="seo-web-blog-conn-notice" class="seo-web-notice" role="status" aria-live="polite"
									hidden style="margin-top:8px;"></div>
							</div>

							<div class="seo-web-field-row">
								<label
									for="seo_web_blog_publish_status"><?php esc_html_e('Trạng thái bài viết khi đẩy', 'seo-web'); ?></label>
								<select id="seo_web_blog_publish_status" name="publish_status">
									<option value="draft" <?php selected($settings['publish_status'], 'draft'); ?>>
										<?php esc_html_e('Bản nháp (Draft)', 'seo-web'); ?>
									</option>
									<option value="pending" <?php selected($settings['publish_status'], 'pending'); ?>>
										<?php esc_html_e('Chờ duyệt (Pending Review)', 'seo-web'); ?>
									</option>
									<option value="publish" <?php selected($settings['publish_status'], 'publish'); ?>>
										<?php esc_html_e('Xuất bản ngay (Publish)', 'seo-web'); ?>
									</option>
								</select>
							</div>

							<div class="seo-web-field-row seo-web-field-row--full">
								<label><?php esc_html_e('Cấu hình AI sinh nội dung (Cài đặt chung)', 'seo-web'); ?></label>
								<div class="seo-web-info-banner"
									style="margin:0;display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px;">
									<div>
										<strong><?php esc_html_e('Trạng thái AI API Key:', 'seo-web'); ?></strong>
										<span id="seo-web-blog-ai-status-pill"
											class="seo-web-ap-chip <?php echo !empty($settings['has_ai_api_key']) ? 'seo-web-ap-chip--ok' : 'seo-web-ap-chip--warn'; ?>">
											<?php echo !empty($settings['has_ai_api_key']) ? esc_html__('Đã cấu hình', 'seo-web') : esc_html__('Chưa cấu hình', 'seo-web'); ?>
										</span>
										<span class="description" style="margin-left:8px;">
											<?php esc_html_e('AI Provider:', 'seo-web'); ?>
											<code
												id="seo-web-blog-ai-provider-label"><?php echo esc_html($settings['ai_provider'] ?? 'fallback_seo_draft'); ?></code>
										</span>
									</div>
									<?php if (!empty($settings['global_settings_url'])): ?>
										<a href="<?php echo esc_url($settings['global_settings_url']); ?>"
											class="button button-secondary">
											<?php esc_html_e('Mở Cài đặt chung để cấu hình AI →', 'seo-web'); ?>
										</a>
									<?php endif; ?>
								</div>
							</div>

							<div class="seo-web-field-row">
								<label
									for="seo_web_blog_autoblog_enabled"><?php esc_html_e('Lịch chạy Auto-Blog (WP-Cron)', 'seo-web'); ?></label>
								<label style="display:inline-flex;align-items:center;gap:8px;font-weight:500;">
									<input type="checkbox" id="seo_web_blog_autoblog_enabled" name="autoblog_enabled" value="1"
										<?php checked(!empty($settings['autoblog_enabled'])); ?> />
									<?php esc_html_e('Tự động chạy Auto-Blog định kỳ từ Blog Queue', 'seo-web'); ?>
								</label>
							</div>

							<div class="seo-web-field-row">
								<label
									for="seo_web_blog_autoblog_freq"><?php esc_html_e('Chu kỳ WP-Cron & Số bài mỗi lượt', 'seo-web'); ?></label>
								<div style="display:flex;gap:8px;align-items:center;">
									<select id="seo_web_blog_autoblog_freq" name="autoblog_frequency">
										<option value="hourly" <?php selected($settings['autoblog_frequency'], 'hourly'); ?>>
											<?php esc_html_e('Mỗi giờ (Hourly)', 'seo-web'); ?>
										</option>
										<option value="twicedaily" <?php selected($settings['autoblog_frequency'], 'twicedaily'); ?>><?php esc_html_e('2 lần / ngày (Twicedaily)', 'seo-web'); ?>
										</option>
										<option value="daily" <?php selected($settings['autoblog_frequency'], 'daily'); ?>>
											<?php esc_html_e('Mỗi ngày (Daily)', 'seo-web'); ?>
										</option>
									</select>
									<input type="number" id="seo_web_blog_autoblog_max" name="autoblog_max_per_run" min="1"
										max="5" style="width:72px;"
										value="<?php echo esc_attr($settings['autoblog_max_per_run']); ?>" />
									<span class="description"><?php esc_html_e('bài/lượt', 'seo-web'); ?></span>
								</div>
							</div>

							<div class="seo-web-field-row seo-web-field-row--full">
								<label
									for="seo_web_blog_drive_folder"><?php esc_html_e('Google Drive Folder ID / URL (tự động chèn ảnh vào bài)', 'seo-web'); ?></label>
								<div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center;">
									<input type="text" id="seo_web_blog_drive_folder" name="drive_folder_id"
										class="regular-text"
										placeholder="1AbCDefGhIjKlMnOpQrStUvWxYz hoặc dán URL thư mục Drive"
										value="<?php echo esc_attr($settings['drive_folder_id'] ?? ''); ?>" />
									<button type="button" class="button"
										id="seo-web-blog-test-drive-btn"><?php esc_html_e('Kiểm tra thư mục Drive', 'seo-web'); ?></button>
								</div>
								<p class="description">
									<?php
									$sa_creds = get_option(SEO_Web_Google_API::CREDENTIALS_OPTION, array());
									$sa_email = is_array($sa_creds) && !empty($sa_creds['client_email']) ? $sa_creds['client_email'] : '';
									if ('' !== $sa_email) {
										printf(
											esc_html__('Bật Google Drive API trên Google Cloud và Share thư mục Drive (quyền Viewer) cho Service Account: %s', 'seo-web'),
											'<code>' . esc_html($sa_email) . '</code>'
										);
									} else {
										esc_html_e('Chưa có Service Account JSON. Hãy tải lên JSON tại Cài đặt → Cấu hình API trước.', 'seo-web');
									}
									?>
								</p>
								<div id="seo-web-blog-drive-notice" class="seo-web-notice" role="status" aria-live="polite"
									hidden style="margin-top:8px;"></div>
							</div>

							<div class="seo-web-field-row">
								<label
									for="seo_web_blog_drive_max"><?php esc_html_e('Giới hạn ảnh Drive tối đa / bài', 'seo-web'); ?></label>
								<input type="number" id="seo_web_blog_drive_max" name="drive_max_images" min="0" max="20"
									style="width:88px;" value="<?php echo esc_attr($settings['drive_max_images'] ?? 6); ?>" />
								<p class="description">
									<?php esc_html_e('Mặc định 1 ảnh đại diện + 1 ảnh mỗi thẻ H2 (nhập 0 để không giới hạn).', 'seo-web'); ?>
								</p>
							</div>

							<div class="seo-web-field-row">
								<label
									for="seo_web_blog_drive_reuse"><?php esc_html_e('Dùng lại ảnh khi hết ảnh mới', 'seo-web'); ?></label>
								<label style="display:inline-flex;align-items:center;gap:8px;font-weight:500;">
									<input type="checkbox" id="seo_web_blog_drive_reuse" name="drive_allow_reuse" value="1"
										<?php checked(!empty($settings['drive_allow_reuse'])); ?> />
									<?php esc_html_e('Cho phép dùng lại ảnh cũ nếu thư mục đã dùng hết ảnh mới', 'seo-web'); ?>
								</label>
							</div>
						</div>
						<div id="seo-web-blog-settings-notice" class="seo-web-notice" role="status" aria-live="polite" hidden>
						</div>
					</div>
					<div class="seo-web-card__footer">
						<button type="submit" class="button button-primary"
							id="seo-web-blog-save-settings-btn"><?php esc_html_e('Lưu cấu hình Blog', 'seo-web'); ?></button>
					</div>
				</form>
			</div>

			<!-- Blog Sub-tab 3: Blog Queue & Gợi ý SEO -->
			<div id="seo-web-blog-panel-queue" class="seo-web-blog-panel" hidden>
				<section class="seo-web-card" style="margin-bottom:20px;">
					<div class="seo-web-card__header">
						<h3><?php esc_html_e('Thêm ý tưởng bài viết vào Blog Queue', 'seo-web'); ?></h3>
						<p><?php esc_html_e('Lưu kế hoạch bài viết vào hàng đợi riêng (chưa tự động tạo bài viết WordPress thật).', 'seo-web'); ?>
						</p>
					</div>
					<form id="seo-web-blog-add-form" class="seo-web-card__body">
						<div class="seo-web-metabox">
							<div class="seo-web-field-row">
								<label for="seo_web_bq_kw"><?php esc_html_e('Focus Keyword', 'seo-web'); ?></label>
								<input type="text" id="seo_web_bq_kw" name="focus_keyword" class="regular-text" />
							</div>
							<div class="seo-web-field-row">
								<label for="seo_web_bq_sec"><?php esc_html_e('Nhóm từ khóa phụ', 'seo-web'); ?></label>
								<input type="text" id="seo_web_bq_sec" name="secondary_keywords" class="regular-text" />
							</div>
							<div class="seo-web-field-row">
								<label
									for="seo_web_bq_cluster"><?php esc_html_e('Chủ đề / Content Cluster', 'seo-web'); ?></label>
								<input type="text" id="seo_web_bq_cluster" name="topic_cluster" class="regular-text" />
							</div>
							<div class="seo-web-field-row">
								<label
									for="seo_web_bq_blog_type"><?php esc_html_e('Loại Blog (theo Mục 7 SKILL.md)', 'seo-web'); ?></label>
								<select id="seo_web_bq_blog_type" name="blog_type" class="regular-text">
									<?php
									$skill_blog_types = class_exists('SEO_Web_Blog_Settings') && method_exists('SEO_Web_Blog_Settings', 'get_skill_blog_types')
										? SEO_Web_Blog_Settings::get_skill_blog_types()
										: array('auto' => array('label' => __('Tự động nhận diện theo từ khóa', 'seo-web')));
									foreach ($skill_blog_types as $bt_slug => $bt_info):
										?>
										<option value="<?php echo esc_attr($bt_slug); ?>">
											<?php echo esc_html($bt_info['label'] ?? $bt_slug); ?>
										</option>
									<?php endforeach; ?>
								</select>
							</div>
							<div class="seo-web-field-row seo-web-field-row--full">
								<div
									style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px;margin-bottom:4px;">
									<label for="seo_web_bq_title"
										style="margin:0;"><?php esc_html_e('Tiêu đề dự kiến (Chuẩn Meta Title SEO)', 'seo-web'); ?></label>
									<button type="button" class="button button-small"
										id="seo-web-bq-suggest-title-btn"><?php esc_html_e('Gợi ý Meta Title & Description', 'seo-web'); ?></button>
								</div>
								<input type="text" id="seo_web_bq_title" name="title" class="large-text" required />
								<div class="seo-web-bq-title-meta">
									<span id="seo-web-bq-title-counter" class="seo-web-bq-title-counter">0 / 60 ký tự &bull; 0 /
										580px</span>
									<span id="seo-web-bq-title-warn" class="seo-web-bq-title-warn" hidden></span>
								</div>
								<div id="seo-web-bq-meta-suggestions" class="seo-web-bq-meta-suggestions" hidden></div>
							</div>
							<div class="seo-web-field-row seo-web-field-row--full">
								<label
									for="seo_web_bq_meta_desc"><?php esc_html_e('Meta Description (Chuẩn SEO)', 'seo-web'); ?></label>
								<textarea id="seo_web_bq_meta_desc" name="meta_description" rows="2" class="large-text"
									placeholder="<?php esc_attr_e('Mô tả ngắn gọn chuẩn SEO (tối đa ~160 ký tự / ~920px), chứa Focus Keyword tự nhiên và lời kêu gọi nhấp chuột...', 'seo-web'); ?>"></textarea>
								<div class="seo-web-bq-title-meta">
									<span id="seo-web-bq-desc-counter" class="seo-web-bq-title-counter">0 / 160 ký tự &bull; 0 /
										920px</span>
									<span id="seo-web-bq-desc-warn" class="seo-web-bq-title-warn" hidden></span>
								</div>
							</div>
							<div class="seo-web-field-row seo-web-field-row--full">
								<div
									style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px;margin-bottom:6px;">
									<label for="seo_web_bq_cat_search"
										style="margin:0;"><?php esc_html_e('Chuyên mục (Categories) trên website đích', 'seo-web'); ?></label>
									<button type="button" class="button button-small"
										id="seo-web-bq-refresh-cats-btn"><?php esc_html_e('Làm mới danh mục', 'seo-web'); ?></button>
								</div>
								<input type="search" id="seo_web_bq_cat_search" class="regular-text" style="margin-bottom:6px;"
									placeholder="<?php esc_attr_e('Tìm nhanh chuyên mục...', 'seo-web'); ?>" />
								<div id="seo-web-bq-cats-box" class="seo-web-bq-cats-box">
									<p class="description"><?php esc_html_e('Đang tải danh sách chuyên mục...', 'seo-web'); ?>
									</p>
								</div>
								<div id="seo-web-bq-cats-status" class="description" style="margin-top:4px;"></div>
							</div>
							<div class="seo-web-field-row seo-web-field-row--full">
								<label for="seo_web_bq_notes"><?php esc_html_e('Ghi chú biên tập', 'seo-web'); ?></label>
								<textarea id="seo_web_bq_notes" name="notes" rows="2" class="large-text"></textarea>
							</div>
						</div>
						<div id="seo-web-blog-queue-notice" class="seo-web-notice" role="status" aria-live="polite" hidden>
						</div>
						<p style="margin-top:12px;">
							<button type="submit" class="button button-primary"
								id="seo-web-blog-add-btn"><?php esc_html_e('Thêm vào Blog Queue', 'seo-web'); ?></button>
						</p>
					</form>
				</section>

				<section class="seo-web-card" style="margin-bottom:20px;">
					<div class="seo-web-card__header seo-web-card__header--split">
						<div>
							<h3><?php esc_html_e('Danh sách Blog Queue', 'seo-web'); ?></h3>
							<p><?php esc_html_e('Quản lý ý tưởng, trạng thái biên tập và liên kết bài viết WordPress.', 'seo-web'); ?>
							</p>
						</div>
						<div class="seo-web-ap-filters">
							<input type="search" id="seo-web-bq-search" class="regular-text"
								placeholder="<?php esc_attr_e('Tìm tiêu đề / từ khóa...', 'seo-web'); ?>" />
							<select id="seo-web-bq-filter-status">
								<option value="all"><?php esc_html_e('Tất cả trạng thái', 'seo-web'); ?></option>
								<option value="idea"><?php esc_html_e('Ý tưởng', 'seo-web'); ?></option>
								<option value="writing"><?php esc_html_e('Đang biên soạn', 'seo-web'); ?></option>
								<option value="wp_draft"><?php esc_html_e('Bản nháp WP', 'seo-web'); ?></option>
								<option value="published"><?php esc_html_e('Đã đăng', 'seo-web'); ?></option>
							</select>
							<select id="seo-web-bq-filter-category">
								<option value="all"><?php esc_html_e('Tất cả chuyên mục', 'seo-web'); ?></option>
							</select>
						</div>
					</div>
					<div class="seo-web-card__body" id="seo-web-blog-queue-list">
						<p><?php esc_html_e('Đang tải Blog Queue...', 'seo-web'); ?></p>
					</div>
				</section>

				<section class="seo-web-card">
					<div class="seo-web-card__header">
						<h3><?php esc_html_e('Gợi ý chủ đề từ dữ liệu SEO (GSC)', 'seo-web'); ?></h3>
						<p><?php esc_html_e('Lọc từ dữ liệu GSC thực tế và tự động loại trừ các từ khóa đã có trong Queue hoặc có nguy cơ Cannibalization.', 'seo-web'); ?>
						</p>
					</div>
					<div class="seo-web-card__body" id="seo-web-blog-suggestions-list">
						<p><?php esc_html_e('Đang tải gợi ý từ dữ liệu SEO...', 'seo-web'); ?></p>
					</div>
				</section>
			</div>

			<!-- Blog Sub-tab 4: Auto-Blog -->
			<div id="seo-web-blog-panel-autoblog" class="seo-web-blog-panel" hidden>
				<section class="seo-web-card" style="margin-bottom:20px;">
					<div class="seo-web-card__header seo-web-card__header--split">
						<div>
							<h3><?php esc_html_e('Auto-Blog Engine & Chạy thử nghiệm', 'seo-web'); ?></h3>
							<p><?php esc_html_e('Kiểm tra trạng thái sẵn sàng của 6 thành phần và chạy thử đẩy 1 bài từ Blog Queue theo cấu hình hiện tại.', 'seo-web'); ?>
							</p>
						</div>
						<div>
							<button type="button" class="button button-primary"
								id="seo-web-autoblog-run-test-btn"><?php esc_html_e('Chạy thử 1 bài ngay', 'seo-web'); ?></button>
						</div>
					</div>
					<div class="seo-web-card__body" id="seo-web-autoblog-test-notice-wrap">
						<div id="seo-web-autoblog-test-notice" class="seo-web-notice" role="status" aria-live="polite" hidden>
						</div>
					</div>
				</section>
				<div id="seo-web-blog-autoblog-content">
					<div class="seo-web-card">
						<div class="seo-web-card__body">
							<p><?php esc_html_e('Đang tải trạng thái Auto-Blog...', 'seo-web'); ?></p>
						</div>
					</div>
				</div>
				<div id="seo-web-autoblog-logs-wrap" style="margin-top:20px;"></div>
			</div>
		</div><!-- #seo-web-primary-panel-blog -->
		<?php
	}

	/**
	 * Lightweight Search Intent inference from query text.
	 *
	 * @param string $query Query text.
	 * @return string
	 */
	private function infer_intent_from_query($query)
	{
		$q = mb_strtolower((string) $query, 'UTF-8');
		if (preg_match('/(price|gia|bao nhieu|book|dat|ticket|ve|tour)/u', $q)) {
			return 'Commercial';
		}
		if (preg_match('/(review|best|top|so sanh|vs)/u', $q)) {
			return 'Commercial';
		}
		return 'Informational';
	}
}
