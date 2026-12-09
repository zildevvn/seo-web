<?php
/**
 * Auto-Blog Engine (Content Generation + Dual-Mode Publishing + WP-Cron Scheduler).
 *
 * @package SEO_Web
 */

if (!defined('ABSPATH')) {
	exit;
}

/**
 * Connects seo_web_autoblog_engine and seo_web_autoblog_schedule_hook to publish queued posts.
 */
class SEO_Web_Blog_Autoblog
{

	/**
	 * WP-Cron hook name.
	 *
	 * @var string
	 */
	const CRON_HOOK = 'seo_web_autoblog_schedule_hook';

	/**
	 * Execution log option prefix per website.
	 *
	 * @var string
	 */
	const LOG_OPTION_PREFIX = 'seo_web_autoblog_logs_';

	/**
	 * Blog settings.
	 *
	 * @var SEO_Web_Blog_Settings
	 */
	private $settings;

	/**
	 * Blog queue.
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
	 * Google Drive client.
	 *
	 * @var SEO_Web_Google_Drive|null
	 */
	private $drive;

	/**
	 * Constructor.
	 *
	 * @param SEO_Web_Blog_Settings     $settings  Blog settings.
	 * @param SEO_Web_Blog_Queue        $queue     Blog queue.
	 * @param SEO_Web_Blog_Publisher    $publisher Blog publisher.
	 * @param SEO_Web_Google_Drive|null $drive     Google Drive client.
	 */
	public function __construct(SEO_Web_Blog_Settings $settings, SEO_Web_Blog_Queue $queue, SEO_Web_Blog_Publisher $publisher, SEO_Web_Google_Drive $drive = null)
	{
		$this->settings = $settings;
		$this->queue = $queue;
		$this->publisher = $publisher;
		$this->drive = $drive ? $drive : (class_exists('SEO_Web_Google_Drive') ? new SEO_Web_Google_Drive() : null);

		add_filter('seo_web_autoblog_engine', array($this, 'provide_engine_instance'));
		add_action('init', array($this, 'ensure_cron_scheduled'));
		add_action(self::CRON_HOOK, array($this, 'run_scheduled_batch'));

		add_action('wp_ajax_seo_web_autoblog_push_item', array($this, 'ajax_push_item'));
		add_action('wp_ajax_seo_web_autoblog_run_test', array($this, 'ajax_run_test'));
		add_action('wp_ajax_seo_web_blog_suggest_meta', array($this, 'ajax_suggest_meta'));
	}

	/**
	 * Provide active Auto-Blog engine instance via hook.
	 *
	 * @return self
	 */
	public function provide_engine_instance()
	{
		return $this;
	}

	/**
	 * Ensure WP-Cron event is scheduled if not already present.
	 *
	 * @return void
	 */
	public function ensure_cron_scheduled()
	{
		if (!wp_next_scheduled(self::CRON_HOOK)) {
			wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', self::CRON_HOOK);
		}
	}

	/**
	 * Unschedule Auto-Blog cron on plugin deactivation.
	 *
	 * @return void
	 */
	public static function unschedule_cron()
	{
		$ts = wp_next_scheduled(self::CRON_HOOK);
		if ($ts) {
			wp_unschedule_event($ts, self::CRON_HOOK);
		}
	}

	/**
	 * Retrieve recent execution logs for a website.
	 *
	 * @param int $web_id Website post ID.
	 * @return array[]
	 */
	public function get_logs($web_id)
	{
		$logs = get_option(self::LOG_OPTION_PREFIX . intval($web_id), array());
		return is_array($logs) ? $logs : array();
	}

	/**
	 * Append an execution log entry (capped at 15 entries).
	 *
	 * @param int   $web_id Website post ID.
	 * @param array $entry  Log entry.
	 * @return void
	 */
	private function append_log($web_id, array $entry)
	{
		$logs = $this->get_logs($web_id);
		array_unshift($logs, $entry);
		$logs = array_slice($logs, 0, 15);
		update_option(self::LOG_OPTION_PREFIX . intval($web_id), $logs, false);
	}

	/**
	 * WP-Cron callback: run Auto-Blog for enabled websites.
	 *
	 * @return void
	 */
	public function run_scheduled_batch()
	{
		$websites = get_posts(
			array(
				'post_type' => SEO_Web_CPT_Web::POST_TYPE,
				'post_status' => 'publish',
				'posts_per_page' => 50,
				'fields' => 'ids',
			)
		);

		foreach ($websites as $web_id) {
			$settings = $this->settings->get_settings($web_id);
			if (empty($settings['autoblog_enabled'])) {
				continue;
			}

			$freq = $settings['autoblog_frequency'] ?? 'daily';
			$interval = 'hourly' === $freq ? HOUR_IN_SECONDS : ('twicedaily' === $freq ? 12 * HOUR_IN_SECONDS : DAY_IN_SECONDS);
			$last_run = (int) get_option('seo_web_autoblog_last_run_' . $web_id, 0);
			if ($last_run > 0 && (time() - $last_run) < ($interval - 60)) {
				continue;
			}

			$max_items = max(1, min(5, intval($settings['autoblog_max_per_run'] ?? 1)));
			$candidates = $this->queue->get_items($web_id, array('status' => 'idea', 'sort' => 'priority'));
			if (empty($candidates)) {
				$candidates = $this->queue->get_items($web_id, array('status' => 'writing', 'sort' => 'priority'));
			}

			$processed = 0;
			foreach ($candidates as $item) {
				if ($processed >= $max_items) {
					break;
				}
				$this->process_queue_item((int) $item['id'], 'cron');
				++$processed;
			}

			update_option('seo_web_autoblog_last_run_' . $web_id, time(), false);
		}
	}

	/**
	 * Generate content and publish a single Blog Queue item with transient lock.
	 *
	 * @param int    $item_id  Queue item ID.
	 * @param string $trigger  'manual', 'manual_test', or 'cron'.
	 * @param array  $override Optional unsaved form overrides (mode/username/password).
	 * @return array|WP_Error
	 */
	public function process_queue_item($item_id, $trigger = 'manual', array $override = array())
	{
		$item = $this->queue->get_item($item_id);
		if (!$item) {
			return new WP_Error('not_found', __('Không tìm thấy bài viết trong Blog Queue.', 'seo-web'));
		}

		$web_id = (int) $item['web_id'];
		$lock_key = 'seo_web_autoblog_lock_' . $web_id;
		if (get_transient($lock_key)) {
			return new WP_Error('locked', __('Website này đang có một tiến trình Auto-Blog đang chạy. Vui lòng thử lại sau ít giây.', 'seo-web'));
		}
		set_transient($lock_key, 1, 120);

		// Pre-flight duplicate slug check BEFORE calling AI (slug 100% derived from Focus Keyword, fallback Title).
		$slug_source = !empty($item['focus_keyword']) ? (string) $item['focus_keyword'] : (string) ($item['title'] ?? '');
		$slug_check = $this->publisher->check_post_slug_exists($web_id, $slug_source, $override);
		if (is_wp_error($slug_check)) {
			delete_transient($lock_key);
			$this->append_log(
				$web_id,
				array(
					'time' => current_time('mysql'),
					'trigger' => $trigger,
					'title' => $item['title'] ?? '',
					'status' => 'error',
					'message' => $slug_check->get_error_message(),
				)
			);
			return $slug_check;
		}

		if (!empty($slug_check['exists'])) {
			delete_transient($lock_key);
			$post_status_remote = (string) ($slug_check['status'] ?? 'publish');
			$synced_q_status = ('publish' === $post_status_remote) ? 'published' : 'wp_draft';
			$ref_link = !empty($slug_check['permalink']) ? $slug_check['permalink'] : ($slug_check['edit_link'] ?? '');
			$dup_msg = sprintf(
				__('Trùng lặp: Bài viết có slug "%1$s" đã tồn tại trên website (Post #%2$d — trạng thái: %3$s%4$s). Đã dừng để không gọi AI hoặc tạo trùng.', 'seo-web'),
				$slug_check['slug'],
				intval($slug_check['post_id'] ?? 0),
				$post_status_remote,
				'' !== $ref_link ? ' — Link: ' . $ref_link : ''
			);

			$dup_note = trim(
				(!empty($item['notes']) ? $item['notes'] . "\n" : '')
				. sprintf(__('[%1$s] %2$s', 'seo-web'), current_time('mysql'), $dup_msg)
			);

			$this->queue->update_item(
				$item_id,
				array(
					'status' => $synced_q_status,
					'wp_post_id' => intval($slug_check['post_id'] ?? 0),
					'wp_post_url' => esc_url_raw($ref_link),
					'notes' => $dup_note,
				)
			);

			$this->append_log(
				$web_id,
				array(
					'time' => current_time('mysql'),
					'trigger' => $trigger,
					'title' => $item['title'] ?? '',
					'status' => 'error',
					'post_id' => intval($slug_check['post_id'] ?? 0),
					'post_url' => $ref_link,
					'edit_link' => $slug_check['edit_link'] ?? '',
					'message' => $dup_msg,
				)
			);

			return new WP_Error('duplicate_post_slug', $dup_msg);
		}

		$settings = $this->settings->get_settings($web_id);
		$gemini_cfg = method_exists($this->settings, 'get_verified_gemini_generation_config')
			? $this->settings->get_verified_gemini_generation_config($web_id)
			: new WP_Error('missing_gemini_helper', __('Thiếu phương thức đọc SKILL.md & cấu hình Gemini.', 'seo-web'));

		if (is_wp_error($gemini_cfg)) {
			delete_transient($lock_key);
			$this->append_log(
				$web_id,
				array(
					'time' => current_time('mysql'),
					'trigger' => $trigger,
					'title' => $item['title'] ?? '',
					'status' => 'error',
					'message' => $gemini_cfg->get_error_message(),
				)
			);
			return $gemini_cfg;
		}

		$ai_cfg = array(
			'ai_provider' => 'gemini',
			'ai_model' => $gemini_cfg['model'],
			'ai_fallback_model' => $gemini_cfg['fallback_model'],
			'ai_api_key' => $gemini_cfg['api_key'],
			'has_ai_api_key' => true,
			'editorial_rules' => $gemini_cfg['editorial_rules'],
		);
		$settings['seo_rules'] = $gemini_cfg['editorial_rules'];

		$intent_info = $this->detect_search_intent_from_serp($item, $settings['target_site_url'] ?? '');
		$item['search_intent'] = $intent_info['intent'];
		$item['serp_context'] = $intent_info['serp_context'];
		$item['content_type'] = 'blog';
		if (!empty($override['blog_type'])) {
			$item['blog_type'] = sanitize_key((string) $override['blog_type']);
		} elseif (empty($item['blog_type'])) {
			$item['blog_type'] = 'auto';
		}
		$item['target_site_url'] = $settings['target_site_url'] ?? '';
		$item['verified_internal_links'] = $this->collect_verified_internal_links($web_id, $item, $settings);

		$generated = $this->generate_post_payload($item, $settings, $ai_cfg);
		if (is_wp_error($generated)) {
			delete_transient($lock_key);
			$this->append_log(
				$web_id,
				array(
					'time' => current_time('mysql'),
					'trigger' => $trigger,
					'title' => $item['title'] ?? '',
					'status' => 'error',
					'message' => $generated->get_error_message(),
				)
			);
			return $generated;
		}
		$generated['slug'] = sanitize_title($this->clean_plain_seo_text($slug_source));
		if (!empty($item['category_ids']) && is_array($item['category_ids'])) {
			$generated['categories'] = array_values(array_filter(array_map('intval', $item['category_ids'])));
		}

		$drive_result = $this->attach_drive_images_to_payload($web_id, $item, $settings, $generated, $override);
		$generated = $drive_result['payload'];
		$drive_warnings = $drive_result['warnings'];

		$compliance = isset($generated['skill_compliance']) && is_array($generated['skill_compliance'])
			? $generated['skill_compliance']
			: array('passed' => false, 'score' => 0, 'passed_checks' => 0, 'total_checks' => 0, 'violations' => array(__('Không có kết quả kiểm tra tuân thủ SKILL.md.', 'seo-web')));

		if (empty($compliance['passed'])) {
			delete_transient($lock_key);
			$violations = !empty($compliance['violations']) && is_array($compliance['violations'])
				? $compliance['violations']
				: array(__('Bài viết chưa đạt đầy đủ quy tắc trong SKILL.md.', 'seo-web'));
			$violation_summary = implode(' | ', $violations);
			$block_msg = sprintf(
				/* translators: 1: passed checks, 2: total checks, 3: score, 4: violations list */
				__('Bị chặn xuất bản do chưa đạt tuyệt đối quy chuẩn SKILL.md (%1$d/%2$d tiêu chí - %3$d%%): %4$s', 'seo-web'),
				intval($compliance['passed_checks'] ?? 0),
				intval($compliance['total_checks'] ?? 0),
				intval($compliance['score'] ?? 0),
				$violation_summary
			);

			$fail_note = trim(
				(!empty($item['notes']) ? $item['notes'] . "\n" : '')
				. sprintf('[%1$s] %2$s', current_time('mysql'), $block_msg)
			);
			$this->queue->update_item($item_id, array('notes' => $fail_note));

			$this->append_log(
				$web_id,
				array(
					'time' => current_time('mysql'),
					'trigger' => $trigger,
					'title' => $item['title'] ?? '',
					'status' => 'error',
					'skill_compliance' => $compliance,
					'message' => $block_msg,
				)
			);

			return new WP_Error('skill_compliance_failed', $block_msg);
		}

		$published = $this->publisher->publish($web_id, $generated, $override);

		delete_transient($lock_key);

		if (is_wp_error($published)) {
			$this->append_log(
				$web_id,
				array(
					'time' => current_time('mysql'),
					'trigger' => $trigger,
					'title' => $item['title'],
					'status' => 'error',
					'message' => $published->get_error_message(),
				)
			);
			return $published;
		}

		$new_q_status = ('publish' === $published['status']) ? 'published' : 'wp_draft';
		$mode_label = ('rest_api' === $published['mode']) ? 'REST API' : __('Nội bộ', 'seo-web');
		$gen_source = $generated['source_label'];
		$all_warnings = array();
		if (!empty($generated['quality_notes']) && is_array($generated['quality_notes'])) {
			$all_warnings = array_merge($all_warnings, $generated['quality_notes']);
		}
		if (!empty($published['category_warnings']) && is_array($published['category_warnings'])) {
			$all_warnings = array_merge($all_warnings, $published['category_warnings']);
		}
		if (!empty($drive_warnings)) {
			$all_warnings = array_merge($all_warnings, $drive_warnings);
		}
		if (!empty($published['seo_warnings']) && is_array($published['seo_warnings'])) {
			$all_warnings = array_merge($all_warnings, $published['seo_warnings']);
		}
		$compliance_summary = sprintf(
			__('SKILL.md: %1$d/%2$d (%3$d%%)', 'seo-web'),
			intval($compliance['passed_checks'] ?? 0),
			intval($compliance['total_checks'] ?? 0),
			intval($compliance['score'] ?? 0)
		);
		$cat_warnings = implode(' ', $all_warnings);
		$exec_note = trim(
			(!empty($item['notes']) ? $item['notes'] . "\n" : '')
			. sprintf(
				__('[%1$s] Đã đẩy bài (%2$s | %3$s | %4$s) → Post ID #%5$d (%6$s).%7$s', 'seo-web'),
				current_time('mysql'),
				$mode_label,
				$gen_source,
				$compliance_summary,
				$published['post_id'],
				$published['status'],
				'' !== $cat_warnings ? ' ' . $cat_warnings : ''
			)
		);

		$updated_item = $this->queue->update_item(
			$item_id,
			array(
				'status' => $new_q_status,
				'search_intent' => $intent_info['intent'],
				'wp_post_id' => $published['post_id'],
				'wp_post_url' => $published['permalink'],
				'notes' => $exec_note,
			)
		);

		$log_msg = sprintf(__('Tạo bài #%1$d thành công (%2$s | %3$s).', 'seo-web'), $published['post_id'], $gen_source, $compliance_summary);
		if ('' !== $cat_warnings) {
			$log_msg .= ' ' . $cat_warnings;
		}

		$this->append_log(
			$web_id,
			array(
				'time' => current_time('mysql'),
				'trigger' => $trigger,
				'title' => $item['title'],
				'status' => 'success',
				'post_id' => $published['post_id'],
				'post_url' => $published['permalink'],
				'mode' => $mode_label,
				'edit_link' => $published['edit_link'],
				'skill_compliance' => $compliance,
				'message' => $log_msg,
			)
		);

		$ret_msg = sprintf(__('Đã tạo & đẩy bài #%1$d (%2$s | %3$s) thành công!', 'seo-web'), $published['post_id'], $mode_label, $compliance_summary);
		if ('' !== $cat_warnings) {
			$ret_msg .= ' ' . $cat_warnings;
		}

		return array(
			'item' => $updated_item,
			'published' => $published,
			'skill_compliance' => $compliance,
			'logs' => $this->get_logs($web_id),
			'message' => $ret_msg,
		);
	}

	/**
	 * Generate article HTML + SEO meta using configured AI provider or SEO-structured fallback draft.
	 *
	 * @param array $item     Queue item.
	 * @param array $settings Blog settings.
	 * @param array $ai_cfg   Effective AI config (from global Plugin Settings or legacy fallback).
	 * @return array
	 */
	public function generate_post_payload(array $item, array $settings, array $ai_cfg)
	{
		$title = (string) ($item['title'] ?? '');
		$focus_kw = (string) (!empty($item['focus_keyword']) ? $item['focus_keyword'] : $title);
		$provider = 'gemini';
		$api_key = trim((string) ($ai_cfg['ai_api_key'] ?? ''));

		if (1 === preg_match('/^\*+$/', $api_key)) {
			$api_key = '';
		}
		if (!empty($ai_cfg['ai_model'])) {
			$settings['ai_model'] = $ai_cfg['ai_model'];
		}
		if (!empty($ai_cfg['ai_fallback_model'])) {
			$settings['ai_fallback_model'] = $ai_cfg['ai_fallback_model'];
		}
		if (!empty($ai_cfg['editorial_rules'])) {
			$settings['seo_rules'] = $ai_cfg['editorial_rules'];
		}

		if ('' === $api_key) {
			return new WP_Error(
				'gemini_missing_key',
				__('Luồng tạo bài bắt buộc dùng Gemini nhưng chưa có Gemini API Key hợp lệ.', 'seo-web')
			);
		}

		return $this->call_gemini($item, $settings, $api_key);
	}

	/**
	 * Call OpenAI Chat Completions API to draft structured SEO article data.
	 *
	 * @param array  $item     Queue item.
	 * @param array  $settings Blog settings.
	 * @param string $api_key  Decrypted API key.
	 * @return array|WP_Error
	 */
	private function call_openai(array $item, array $settings, $api_key)
	{
		$model = !empty($settings['ai_model']) && false === stripos((string) $settings['ai_model'], 'gemini')
			? (string) $settings['ai_model']
			: 'gpt-4o-mini';
		$prompts = $this->build_prompts($item, $settings);

		$res = wp_remote_post(
			'https://api.openai.com/v1/chat/completions',
			array(
				'timeout' => 60,
				'headers' => array(
					'Authorization' => 'Bearer ' . $api_key,
					'Content-Type' => 'application/json',
				),
				'body' => wp_json_encode(
					array(
						'model' => $model,
						'messages' => array(
							array('role' => 'system', 'content' => $prompts['system']),
							array('role' => 'user', 'content' => $prompts['user']),
						),
					)
				),
			)
		);

		if (is_wp_error($res)) {
			return new WP_Error('openai_failed', 'OpenAI: ' . $res->get_error_message() . ' -> chuyển sang bản nháp SEO chuẩn.');
		}
		$code = (int) wp_remote_retrieve_response_code($res);
		$body = json_decode(wp_remote_retrieve_body($res), true);
		if (200 !== $code) {
			$err = trim((string) ($body['error']['message'] ?? ''));
			return new WP_Error('openai_failed', sprintf('OpenAI HTTP %1$d%2$s -> chuyển sang bản nháp SEO chuẩn.', $code, '' !== $err ? ' (' . $err . ')' : ''));
		}

		$raw = trim((string) ($body['choices'][0]['message']['content'] ?? ''));
		if ('' === $raw) {
			return new WP_Error('openai_empty', __('OpenAI trả về nội dung trống -> chuyển sang bản nháp SEO chuẩn.', 'seo-web'));
		}

		return $this->build_payload_from_ai_response(
			$raw,
			$item,
			$settings,
			'OpenAI (' . $model . ')',
			array(
				'provider' => 'openai',
				'model' => $model,
				'api_key' => $api_key,
			)
		);
	}

	/**
	 * Call Google Gemini API to draft structured SEO article data.
	 *
	 * @param array  $item     Queue item.
	 * @param array  $settings Blog settings.
	 * @param string $api_key  Decrypted API key.
	 * @return array|WP_Error
	 */
	private function call_gemini(array $item, array $settings, $api_key)
	{
		$model = !empty($settings['ai_model']) && false !== stripos((string) $settings['ai_model'], 'gemini')
			? trim((string) $settings['ai_model'])
			: 'gemini-3.5-flash-lite';
		$fallback_model = !empty($settings['ai_fallback_model']) && false !== stripos((string) $settings['ai_fallback_model'], 'gemini')
			? trim((string) $settings['ai_fallback_model'])
			: '';

		if (class_exists('SEO_Web_Blog_Settings') && method_exists('SEO_Web_Blog_Settings', 'get_mandatory_blog_rules')) {
			$mandatory_rules = SEO_Web_Blog_Settings::get_mandatory_blog_rules();
			if (is_wp_error($mandatory_rules)) {
				return $mandatory_rules;
			}
			$settings['seo_rules'] = $mandatory_rules;
		}

		$prompts = $this->build_prompts($item, $settings);

		$used_model = $model;
		$raw = $this->request_gemini_generate_content($api_key, $model, $prompts['system'], $prompts['user'], 75, true);

		if (is_wp_error($raw) && '' !== $fallback_model && 0 !== strcasecmp($fallback_model, $model)) {
			$raw_fb = $this->request_gemini_generate_content($api_key, $fallback_model, $prompts['system'], $prompts['user'], 75, true);
			if (!is_wp_error($raw_fb)) {
				$raw = $raw_fb;
				$used_model = $fallback_model;
			} else {
				return new WP_Error(
					'gemini_failed',
					sprintf(
						'%s | Fallback (%s): %s - Đã dừng tạo/đẩy bài (không dùng bản nháp tĩnh).',
						$raw->get_error_message(),
						$fallback_model,
						$raw_fb->get_error_message()
					)
				);
			}
		}

		if (is_wp_error($raw)) {
			return new WP_Error('gemini_failed', $raw->get_error_message() . ' - Đã dừng tạo/đẩy bài (không dùng bản nháp tĩnh).');
		}

		$decoded = $this->decode_ai_json_payload($raw);
		if (!$this->has_valid_article_json_structure($decoded)) {
			// Retry once (preferring configured fallback_model if different, otherwise same model) before failing.
			$retry_model = ('' !== $fallback_model && 0 !== strcasecmp($fallback_model, $used_model))
				? $fallback_model
				: $used_model;
			$raw_retry = $this->request_gemini_generate_content($api_key, $retry_model, $prompts['system'], $prompts['user'], 75, true);
			if (!is_wp_error($raw_retry)) {
				$decoded_retry = $this->decode_ai_json_payload($raw_retry);
				if ($this->has_valid_article_json_structure($decoded_retry)) {
					$raw = $raw_retry;
					$decoded = $decoded_retry;
					$used_model = $retry_model;
				} else {
					$raw = $raw_retry;
					$used_model = $retry_model;
				}
			}
		}

		if (!$this->has_valid_article_json_structure($decoded)) {
			$diag = $this->format_json_parse_diagnostic($raw);
			return new WP_Error(
				'gemini_invalid_response',
				sprintf(
					/* translators: 1: model name, 2: JSON diagnostic */
					__('Gemini (%1$s) trả về dữ liệu không đúng cấu trúc JSON bài viết. Đã dừng tạo/đẩy bài. Chi tiết: %2$s', 'seo-web'),
					$used_model,
					$diag
				)
			);
		}

		return $this->build_payload_from_ai_response(
			$raw,
			$item,
			$settings,
			'Gemini (' . $used_model . ')',
			array(
				'provider' => 'gemini',
				'model' => $used_model,
				'api_key' => $api_key,
			)
		);
	}

	/**
	 * Shared Google Gemini generateContent HTTP client with 1 short transient retry, JSON mode, and detailed errors.
	 *
	 * @param string $api_key     Decrypted Gemini API key.
	 * @param string $model       Gemini model name.
	 * @param string $system      System instruction.
	 * @param string $user        User prompt.
	 * @param int    $timeout     Request timeout in seconds.
	 * @param bool   $expect_json Whether to request application/json output.
	 * @return string|WP_Error
	 */
	private function request_gemini_generate_content($api_key, $model, $system, $user, $timeout = 60, $expect_json = true)
	{
		$resolved_model = ('' !== trim((string) $model) && false !== stripos((string) $model, 'gemini'))
			? trim((string) $model)
			: 'gemini-3.5-flash-lite';
		$url = sprintf(
			'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent?key=%s',
			rawurlencode($resolved_model),
			rawurlencode((string) $api_key)
		);

		$gen_cfg = array(
			'temperature' => 0.5,
			'maxOutputTokens' => 8192,
		);
		if ($expect_json) {
			$gen_cfg['responseMimeType'] = 'application/json';
		}

		$payload = wp_json_encode(
			array(
				'systemInstruction' => array(
					'parts' => array(array('text' => (string) $system)),
				),
				'contents' => array(
					array('parts' => array(array('text' => (string) $user))),
				),
				'generationConfig' => $gen_cfg,
			)
		);

		$transient_codes = array(429, 500, 502, 503, 504);
		$last_err = null;
		$max_attempts = 3; // Initial request + up to 2 retries on 503/429/transient errors.

		for ($attempt = 0; $attempt < $max_attempts; $attempt++) {
			if ($attempt > 0 && !defined('SEO_WEB_TEST_MODE')) {
				usleep(1 === $attempt ? 2000000 : 3000000);
			}

			$res = wp_remote_post(
				$url,
				array(
					'timeout' => max(15, intval($timeout)),
					'headers' => array('Content-Type' => 'application/json'),
					'body' => $payload,
				)
			);

			if (is_wp_error($res)) {
				$last_err = new WP_Error('gemini_http_error', 'Gemini (' . $resolved_model . '): ' . $res->get_error_message());
				continue;
			}

			$code = (int) wp_remote_retrieve_response_code($res);
			$body = json_decode(wp_remote_retrieve_body($res), true);
			if (200 !== $code) {
				$err_msg = trim((string) ($body['error']['message'] ?? ''));
				$last_err = new WP_Error(
					'gemini_api_error',
					sprintf('Gemini HTTP %1$d (%2$s)%3$s', $code, $resolved_model, '' !== $err_msg ? ': ' . $err_msg : '')
				);
				if ($attempt < ($max_attempts - 1) && in_array($code, $transient_codes, true)) {
					continue;
				}
				return $last_err;
			}

			$parts = $body['candidates'][0]['content']['parts'] ?? array();
			$text_chunks = array();
			if (is_array($parts)) {
				foreach ($parts as $part) {
					if (!is_array($part) || !empty($part['thought'])) {
						continue;
					}
					if (isset($part['text']) && is_string($part['text'])) {
						$text_chunks[] = $part['text'];
					}
				}
			}
			$text = trim(implode('', $text_chunks));
			if ('' === $text) {
				$text = trim((string) ($body['candidates'][0]['content']['parts'][0]['text'] ?? ''));
			}
			if ('' === $text) {
				return new WP_Error('gemini_empty', sprintf('Gemini (%s) trả về nội dung trống.', $resolved_model));
			}

			return $text;
		}

		return $last_err ? $last_err : new WP_Error('gemini_unknown_error', 'Gemini lỗi không xác định.');
	}

	/**
	 * Convert raw AI output (JSON or fallback HTML) into standardized Gutenberg payload,
	 * enforcing 1,000-1,200 clean words with at most 1 AI refinement pass.
	 *
	 * @param string $raw_text     AI response body.
	 * @param array  $item         Queue item.
	 * @param array  $settings     Blog settings.
	 * @param string $source_label Source label for queue logging.
	 * @param array  $refine_ctx   Optional AI context { provider, model, api_key } for 1-pass length refinement.
	 * @return array
	 */
	private function build_payload_from_ai_response($raw_text, array $item, array $settings, $source_label, array $refine_ctx = array())
	{
		$audit_out = array();
		$normalized = array();
		$content = $this->build_gutenberg_content_from_raw($raw_text, $item, $audit_out, $normalized);

		$clean_title = $this->clean_plain_seo_text($item['title'] ?? '');
		$clean_focus_kw = $this->clean_plain_seo_text(!empty($item['focus_keyword']) ? $item['focus_keyword'] : $clean_title);
		$custom_meta_desc = $this->clean_plain_seo_text($item['meta_description'] ?? '');
		$auto_desc = $this->fit_meta_description(wp_strip_all_tags($content), $clean_focus_kw);
		$final_desc = '' !== $custom_meta_desc ? $custom_meta_desc : $auto_desc;
		$site_url = (string) ($item['target_site_url'] ?? '');

		$seo_meta = array(
			'rank_math_title' => $clean_title,
			'rank_math_description' => $final_desc,
			'rank_math_focus_keyword' => $clean_focus_kw,
		);

		$compliance = $this->audit_strict_skill_compliance($normalized, $clean_focus_kw, $content, $site_url, $item, $seo_meta);
		$current_raw = $raw_text;
		$max_repair_passes = 2;
		$repair_attempts = 0;

		while (empty($compliance['passed']) && $repair_attempts < $max_repair_passes && !empty($refine_ctx['provider']) && !empty($refine_ctx['api_key'])) {
			++$repair_attempts;
			$word_count = $this->count_clean_article_words($content);
			$repair_issues = array();
			if (!empty($compliance['violation_details']) && is_array($compliance['violation_details'])) {
				foreach ($compliance['violation_details'] as $vd) {
					$repair_issues[] = sprintf(
						'[%s] Hiện tại: %s | Yêu cầu: %s | Fix instruction: %s',
						(string) ($vd['criterion'] ?? 'SKILL.md'),
						(string) ($vd['current'] ?? ''),
						(string) ($vd['required'] ?? ''),
						(string) ($vd['fix_instruction'] ?? ($vd['message'] ?? ''))
					);
				}
			} else {
				$repair_issues = $compliance['violations'];
			}

			$refined_raw = $this->refine_ai_article_length(
				$current_raw,
				$word_count,
				$item,
				$refine_ctx,
				$repair_issues,
				(string) ($settings['seo_rules'] ?? '')
			);
			if (is_wp_error($refined_raw)) {
				return $refined_raw;
			}
			if ('' === trim((string) $refined_raw)) {
				break;
			}

			$current_raw = $refined_raw;
			$refined_notes = array();
			$refined_normalized = array();
			$refined_content = $this->build_gutenberg_content_from_raw($refined_raw, $item, $refined_notes, $refined_normalized);
			$refined_auto_desc = $this->fit_meta_description(wp_strip_all_tags($refined_content), $clean_focus_kw);
			$refined_meta = array(
				'rank_math_title' => $clean_title,
				'rank_math_description' => '' !== $custom_meta_desc ? $custom_meta_desc : $refined_auto_desc,
				'rank_math_focus_keyword' => $clean_focus_kw,
			);
			$refined_compliance = $this->audit_strict_skill_compliance($refined_normalized, $clean_focus_kw, $refined_content, $site_url, $item, $refined_meta);

			$content = $refined_content;
			$audit_out = $refined_notes;
			$normalized = $refined_normalized;
			$final_desc = $refined_meta['rank_math_description'];
			$seo_meta = $refined_meta;
			$compliance = $refined_compliance;
		}
		$compliance['repair_attempts'] = $repair_attempts;

		if (!empty($compliance['warnings']) && is_array($compliance['warnings'])) {
			$audit_out = array_values(array_unique(array_merge($audit_out, $compliance['warnings'])));
		}

		return array(
			'title' => $clean_title,
			'slug' => sanitize_title('' !== $clean_focus_kw ? $clean_focus_kw : $clean_title),
			'content' => $content,
			'excerpt' => $final_desc,
			'status' => $settings['publish_status'] ?? 'draft',
			'source_label' => $source_label,
			'quality_notes' => $audit_out,
			'skill_compliance' => $compliance,
			'seo_meta' => $seo_meta,
		);
	}

	/**
	 * Identify critical quality/SEO/length gaps eligible for 1-pass targeted AI repair.
	 *
	 * @param string[] $audit_notes Audit notes from audit_content_quality().
	 * @param int      $word_count  Measured clean word count.
	 * @return string[]
	 */
	private function extract_repairable_audit_issues(array $audit_notes, $word_count)
	{
		$issues = array();
		if ($word_count < 980) {
			$issues[] = sprintf('Word count is %d words (below 1,000-word minimum). Expand H2 sections/subsections to reach 1,000 - 1,200 words.', $word_count);
		} elseif ($word_count > 1800) {
			$issues[] = sprintf('Word count is %d words (excessively long). Tighten verbose paragraphs to ~1,050 - 1,350 words.', $word_count);
		}

		foreach ($audit_notes as $note) {
			if (false !== strpos($note, 'Thiếu giá USD')) {
				$issues[] = 'Missing USD pricing: add an Est. Cost (USD) column (e.g., $25 - $45 USD) inside the wp:table placed in the Logistics/Pricing/Comparison H2 section.';
			} elseif (false !== strpos($note, 'Wikipedia')) {
				$issues[] = 'Missing Wikipedia outbound link: include 1-2 natural dofollow <a href="https://en.wikipedia.org/wiki/..."> links inside body paragraphs (never inside GEO summary).';
			} elseif (false !== strpos($note, 'Mật độ Focus Keyword') && false !== strpos($note, 'thấp')) {
				$issues[] = 'Focus Keyword density is below 0.8%: weave the exact Focus Keyword naturally into 2-3 H2 headings/openers and 2-3 FAQ answers to hit 0.8% - 1.5%.';
			}
		}

		return $issues;
	}

	/**
	 * Run 1 focused AI revision pass when generated draft fails length, USD, Wikipedia, or low keyword density checks.
	 *
	 * @param string   $raw_text      Previous AI JSON/HTML draft.
	 * @param int      $word_count    Measured clean word count.
	 * @param array    $item          Queue item context.
	 * @param array    $refine_ctx    Provider, model, api_key.
	 * @param string[] $repair_issues Specific issues to fix.
	 * @return string|WP_Error
	 */
	private function refine_ai_article_length($raw_text, $word_count, array $item, array $refine_ctx, array $repair_issues = array(), $skill_rules = '')
	{
		if (empty($repair_issues)) {
			$repair_issues[] = $word_count < 1000
				? sprintf('Currently %d words (below 1,000-word minimum). Expand H2 sections to reach 1,000 - 1,200 words.', $word_count)
				: sprintf('Currently %d words (excessively long). Tighten to 1,000 - 1,400 words.', $word_count);
		}

		$focus_kw = (string) ($item['focus_keyword'] ?? ($item['title'] ?? ''));
		$kw_range = $this->calculate_focus_keyword_target_range($focus_kw, 1100);
		$blog_type = sanitize_key((string) ($item['blog_type'] ?? 'auto'));
		$bt_instruction = '';
		if ('' !== $blog_type && 'auto' !== $blog_type && class_exists('SEO_Web_Blog_Settings') && method_exists('SEO_Web_Blog_Settings', 'get_skill_blog_type_definition')) {
			$bt_def = SEO_Web_Blog_Settings::get_skill_blog_type_definition($blog_type);
			if (!empty($bt_def['outline_markdown'])) {
				$bt_instruction = sprintf(
					"\nMandatory Selected Blog Type (%s - Section %s): Follow its exact Section 7 outline H2 order, table placement, and Quick Facts set:\n%s\n",
					(string) ($bt_def['english_name'] ?? $blog_type),
					(string) ($bt_def['section'] ?? '7'),
					(string) $bt_def['outline_markdown']
				);
			}
		}

		$sys = '';
		if ('' !== trim((string) $skill_rules)) {
			$sys .= "=== MANDATORY RULES FROM SKILL.MD (MUST FOLLOW STRICTLY) ===\n" . trim((string) $skill_rules) . "\n\n";
		}
		$sys .= sprintf(
			'You are an expert English SEO editor. Return ONLY a single valid JSON object matching {overview, quick_facts, sections[{heading, ai_summary, paragraphs, table, subsections, list}], faqs[5], conclusion}. Fix ALL listed SKILL.md violations while keeping: every ai_summary concise in 2-3 complete sentences (around 40-65 words, allowed 35-75 words) giving a direct answer to the H2 heading (avoid 1-sentence stubs <25 words or rambling >85 words / >=4 sentences); safe total length target of 1,050 - 1,250 visible words by enriching body paragraphs and FAQ answers with concrete traveler examples; Focus Keyword "%1$s" appearing %2$d - %3$d times naturally (1 in Overview sentence 1, 1-2 in H2 headings/body paragraphs, 1-2 in FAQ answers to stay strictly within 0.8%% - 1.8%% density); Overview <= 3 sentences; exactly 5 quick_facts; exactly 5 faqs; at least 1 USD table in a Logistics/Pricing/Comparison H2; 1-2 dofollow Wikipedia links in body paragraphs (never in ai_summary); zero em-dashes/en-dashes (use ASCII "-" only); zero banned cliches/anti-eco phrases.%4$s',
			$focus_kw,
			$kw_range['min'],
			$kw_range['max'],
			$bt_instruction
		);
		$usr = sprintf(
			"Focus Keyword: \"%s\" (minimum %d to %d natural occurrences for ~1,100 words: 1 in Overview sentence 1, 1-2 in H2 headings/body paragraphs, 1-2 in FAQ answers).\nTarget Safe Word Count: 1,050 - 1,250 visible words (add real traveler examples in body paragraphs and FAQ answers if short).\nVerified Internal Links (recommended if natural in body paragraphs): %s\nSTRICT SURGICAL REPAIR: Edit ONLY the specific items listed below following each Fix instruction. Preserve all already-passing sections, headings, tables, links, and JSON structure intact:\n- %s\n\nCurrent Draft JSON:\n%s",
			$focus_kw,
			$kw_range['min'],
			$kw_range['max'],
			!empty($item['verified_internal_links']) ? wp_json_encode($item['verified_internal_links']) : 'None',
			implode("\n- ", $repair_issues),
			mb_substr((string) $raw_text, 0, 14000, 'UTF-8')
		);

		if ('gemini' === $refine_ctx['provider']) {
			return $this->request_gemini_generate_content($refine_ctx['api_key'], $refine_ctx['model'], $sys, $usr, 45, true);
		}

		$res = wp_remote_post(
			'https://api.openai.com/v1/chat/completions',
			array(
				'timeout' => 45,
				'headers' => array(
					'Authorization' => 'Bearer ' . $refine_ctx['api_key'],
					'Content-Type' => 'application/json',
				),
				'body' => wp_json_encode(
					array(
						'model' => $refine_ctx['model'],
						'messages' => array(
							array('role' => 'system', 'content' => $sys),
							array('role' => 'user', 'content' => $usr),
						),
					)
				),
			)
		);
		if (is_wp_error($res) || 200 !== (int) wp_remote_retrieve_response_code($res)) {
			return new WP_Error('refine_failed', 'Length refine failed');
		}
		$body = json_decode(wp_remote_retrieve_body($res), true);
		return trim((string) ($body['choices'][0]['message']['content'] ?? ''));
	}

	/**
	 * Parse AI raw text (JSON preferred, HTML fallback) and render strict Gutenberg blocks.
	 *
	 * @param string $raw_text      Raw AI output.
	 * @param array  $item          Queue item context.
	 * @param array  $quality_notes Optional reference array receiving post-processing quality audit notes.
	 * @return string
	 */
	public function build_gutenberg_content_from_raw($raw_text, array $item, array &$quality_notes = array(), array &$normalized_out = array())
	{
		$decoded = $this->decode_ai_json_payload($raw_text);
		if (is_array($decoded) && (!empty($decoded['overview']) || !empty($decoded['sections']))) {
			$structured = $decoded;
		} else {
			$structured = $this->parse_html_to_structured((string) $raw_text, $item);
		}

		$normalized = $this->normalize_structured_article($structured, $item);
		$normalized = $this->trim_article_to_word_ceiling($normalized, $item, 1800);
		$normalized_out = $normalized;
		$content = $this->assemble_gutenberg_post_content($normalized, $item);
		if (class_exists('SEO_Web_Blog_Sanitizer')) {
			$content = SEO_Web_Blog_Sanitizer::sanitize($content);
		}
		$focus_kw = $this->clean_plain_seo_text(!empty($item['focus_keyword']) ? $item['focus_keyword'] : ($item['title'] ?? ''));
		$site_url = (string) ($item['target_site_url'] ?? '');
		$quality_notes = $this->audit_content_quality($normalized, $focus_kw, $content, $site_url);
		return $content;
	}

	/**
	 * Extract JSON article object from AI response, tolerating code fences or brief surrounding text.
	 *
	 * @param string $raw_text Raw AI text.
	 * @return array|null
	 */
	private function decode_ai_json_payload($raw_text)
	{
		$cleaned = (string) $raw_text;
		$cleaned = (string) preg_replace('/^\xEF\xBB\xBF/', '', $cleaned);
		$cleaned = trim($cleaned);
		$cleaned = (string) preg_replace('/^```(?:json|html)?\s*/i', '', $cleaned);
		$cleaned = (string) preg_replace('/\s*```$/', '', $cleaned);
		$cleaned = trim($cleaned);

		$decoded = json_decode($cleaned, true);
		if (is_array($decoded)) {
			return $decoded;
		}

		$start = strpos($cleaned, '{');
		$end = strrpos($cleaned, '}');
		if (false !== $start && false !== $end && $end > $start) {
			$sub = substr($cleaned, $start, $end - $start + 1);
			$decoded = json_decode($sub, true);
			if (is_array($decoded)) {
				return $decoded;
			}
		}

		return null;
	}

	/**
	 * Verify that decoded JSON article payload contains all required structural keys.
	 *
	 * @param mixed $decoded Decoded JSON value.
	 * @return bool
	 */
	private function has_valid_article_json_structure($decoded)
	{
		if (!is_array($decoded)) {
			return false;
		}
		foreach (array('overview', 'quick_facts', 'sections', 'faqs', 'conclusion') as $req_key) {
			if (!array_key_exists($req_key, $decoded)) {
				return false;
			}
		}
		return is_string($decoded['overview']) && '' !== trim($decoded['overview'])
			&& is_array($decoded['quick_facts']) && !empty($decoded['quick_facts'])
			&& is_array($decoded['sections']) && !empty($decoded['sections'])
			&& is_array($decoded['faqs']) && !empty($decoded['faqs'])
			&& is_string($decoded['conclusion']) && '' !== trim($decoded['conclusion']);
	}

	/**
	 * Format concise JSON decode diagnostic (json_last_error_msg + first/last 200 chars).
	 *
	 * @param string $raw_text Raw AI response text.
	 * @return string
	 */
	private function format_json_parse_diagnostic($raw_text)
	{
		$raw = trim((string) $raw_text);
		$json_err = function_exists('json_last_error_msg') ? json_last_error_msg() : 'JSON decode error';
		$len = mb_strlen($raw, 'UTF-8');
		$head = mb_substr($raw, 0, 200, 'UTF-8');
		$tail = $len > 200 ? mb_substr($raw, max(0, $len - 200), 200, 'UTF-8') : $head;

		return sprintf(
			'json_error="%s", len=%d, head="%s", tail="%s"',
			sanitize_text_field($json_err),
			$len,
			sanitize_text_field($head),
			sanitize_text_field($tail)
		);
	}

	/**
	 * Parse HTML article response into the canonical structured article array as fallback.
	 *
	 * @param string $raw_html Raw HTML response.
	 * @param array  $item     Queue item context.
	 * @return array
	 */
	private function parse_html_to_structured($raw_html, array $item)
	{
		$html = trim((string) preg_replace('/^```(?:html|json)?\s*|\s*```$/i', '', (string) $raw_html));
		$html = (string) preg_replace('#<!--\s*/?wp:[^>]*-->#', '', $html);
		$html = (string) preg_replace('#<h1\b[^>]*>.*?</h1>#is', '', $html);
		$html = str_ireplace('[vm_table_of_content]', '', $html);

		$focus_kw = $this->clean_plain_seo_text(!empty($item['focus_keyword']) ? $item['focus_keyword'] : ($item['title'] ?? ''));
		$out = array(
			'overview' => '',
			'quick_facts' => array(),
			'sections' => array(),
			'faqs' => array(),
			'conclusion' => '',
		);

		$parts = preg_split('#(<h2\b[^>]*>.*?</h2>)#is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
		if (is_array($parts) && !empty($parts[0])) {
			if (preg_match('#<p\b[^>]*>(.*?)</p>#is', $parts[0], $p_match)) {
				$out['overview'] = trim((string) $p_match[1]);
			}
			if (empty($out['overview'])) {
				$plain = $this->clean_plain_seo_text($parts[0]);
				if ('' !== $plain) {
					$out['overview'] = $plain;
				}
			}
			if (preg_match_all('#<li\b[^>]*>(.*?)</li>#is', $parts[0], $qf_pre)) {
				foreach ($qf_pre[1] as $li) {
					$li_clean = trim((string) $li);
					if ('' !== $this->clean_plain_seo_text($li_clean)) {
						$out['quick_facts'][] = $li_clean;
					}
				}
			}
		}

		$count_parts = is_array($parts) ? count($parts) : 0;
		for ($i = 1; $i < $count_parts; $i += 2) {
			$h2_tag = (string) ($parts[$i] ?? '');
			$body = (string) ($parts[$i + 1] ?? '');
			$h2_txt = $this->clean_plain_seo_text($h2_tag);
			$h2_low = strtolower(trim((string) preg_replace('/^\d+\.\s*/', '', $h2_txt)));

			if ('quick facts' === $h2_low || 0 === strpos($h2_low, 'quick facts')) {
				if (preg_match_all('#<li\b[^>]*>(.*?)</li>#is', $body, $qf_matches)) {
					foreach ($qf_matches[1] as $li) {
						$li_clean = trim((string) $li);
						if ('' !== $this->clean_plain_seo_text($li_clean)) {
							$out['quick_facts'][] = $li_clean;
						}
					}
				}
				continue;
			}

			if ('frequently asked questions' === $h2_low || 0 === strpos($h2_low, 'frequently asked questions') || 'faq' === $h2_low || 'faqs' === $h2_low) {
				$faq_chunks = preg_split('#(<h3\b[^>]*>.*?</h3>|<h4\b[^>]*>.*?</h4>)#is', $body, -1, PREG_SPLIT_DELIM_CAPTURE);
				if (is_array($faq_chunks) && count($faq_chunks) > 1) {
					for ($f = 1; $f < count($faq_chunks); $f += 2) {
						$q = $this->clean_plain_seo_text(preg_replace('/^\d+\.\d+\.\s*/', '', $faq_chunks[$f]));
						$a = $this->clean_plain_seo_text($faq_chunks[$f + 1] ?? '');
						if ('' !== $q && '' !== $a) {
							$out['faqs'][] = array('question' => $q, 'answer' => $a);
						}
					}
				}
				continue;
			}

			if ('conclusion' === $h2_low || 0 === strpos($h2_low, 'conclusion')) {
				if (preg_match_all('#<p\b[^>]*>(.*?)</p>#is', $body, $c_matches)) {
					$out['conclusion'] = trim(implode(' ', $c_matches[1]));
				} else {
					$out['conclusion'] = $this->clean_plain_seo_text($body);
				}
				continue;
			}

			$sec = array(
				'heading' => $h2_txt,
				'ai_summary' => '',
				'paragraphs' => array(),
				'table' => null,
				'subsections' => array(),
				'list' => array(),
			);
			$h3_split = preg_split('#(<h3\b[^>]*>.*?</h3>)#is', $body, -1, PREG_SPLIT_DELIM_CAPTURE);
			if (is_array($h3_split)) {
				$intro_html = (string) ($h3_split[0] ?? '');
				if (preg_match('#<table\b[^>]*>(.*?)</table>#is', $intro_html, $tbl_match)) {
					$sec['table'] = $this->parse_html_table_element($tbl_match[0]);
				}
				if (preg_match_all('#<p\b[^>]*>(.*?)</p>#is', $intro_html, $pm)) {
					$intro_ps = array_values(array_filter(array_map('trim', $pm[1])));
					if (!empty($intro_ps)) {
						$sec['ai_summary'] = array_shift($intro_ps);
						$sec['paragraphs'] = $intro_ps;
					}
				}
				if (preg_match_all('#<li\b[^>]*>(.*?)</li>#is', $intro_html, $lm)) {
					$sec['list'] = array_values(array_filter(array_map('trim', $lm[1])));
				}
				for ($j = 1; $j < count($h3_split); $j += 2) {
					$sub_h = $this->clean_plain_seo_text($h3_split[$j] ?? '');
					$sub_b = (string) ($h3_split[$j + 1] ?? '');
					$sub_p = array();
					$sub_l = array();
					if (empty($sec['table']) && preg_match('#<table\b[^>]*>(.*?)</table>#is', $sub_b, $st_match)) {
						$sec['table'] = $this->parse_html_table_element($st_match[0]);
					}
					if (preg_match_all('#<p\b[^>]*>(.*?)</p>#is', $sub_b, $spm)) {
						$sub_p = array_values(array_filter(array_map('trim', $spm[1])));
					}
					if (preg_match_all('#<li\b[^>]*>(.*?)</li>#is', $sub_b, $slm)) {
						$sub_l = array_values(array_filter(array_map('trim', $slm[1])));
					}
					if ('' !== $sub_h && (!empty($sub_p) || !empty($sub_l))) {
						$sec['subsections'][] = array(
							'heading' => $sub_h,
							'paragraphs' => $sub_p,
							'list' => $sub_l,
						);
					}
				}
			}

			if (empty($sec['ai_summary']) && empty($sec['paragraphs']) && empty($sec['subsections'])) {
				$sec['ai_summary'] = sprintf('Planning %s smoothly starts with checking realistic local timings, neighborhood routes, and seasonal conditions across Vietnam. Using verified schedules helps international travelers avoid rushed connections and focus on practical daily experiences.', $focus_kw);
			}
			$out['sections'][] = $sec;
		}

		return $out;
	}

	/**
	 * Extract structured headers and body rows from an HTML <table> fragment.
	 *
	 * @param string $table_html Raw HTML table.
	 * @return array|null
	 */
	private function parse_html_table_element($table_html)
	{
		$caption = '';
		if (preg_match('#<figcaption\b[^>]*>(.*?)</figcaption>#is', (string) $table_html, $cap_m)) {
			$caption = $this->clean_plain_seo_text($cap_m[1]);
		} elseif (preg_match('#<caption\b[^>]*>(.*?)</caption>#is', (string) $table_html, $cap_m)) {
			$caption = $this->clean_plain_seo_text($cap_m[1]);
		}

		if (!preg_match_all('#<tr\b[^>]*>(.*?)</tr>#is', (string) $table_html, $tr_matches)) {
			return null;
		}

		$headers = array();
		$rows = array();
		foreach ($tr_matches[1] as $idx => $tr_inner) {
			if (!preg_match_all('#<t[hd]\b[^>]*>(.*?)</t[hd]>#is', $tr_inner, $cell_m)) {
				continue;
			}
			$cells = array_map(
				function ($c) {
					return $this->clean_plain_seo_text($c);
				},
				$cell_m[1]
			);
			$cells = array_values(array_filter($cells, function ($c) {
				return '' !== $c;
			}));
			if (count($cells) < 2) {
				continue;
			}
			if (empty($headers) && (0 === $idx || false !== stripos($tr_inner, '<th'))) {
				$headers = $cells;
			} else {
				$rows[] = $cells;
			}
		}

		if (empty($headers) || count($rows) < 1) {
			return null;
		}

		return array(
			'caption' => $caption,
			'headers' => $headers,
			'rows' => $rows,
		);
	}

	/**
	 * Build fallback structured article matching our 9-block Gutenberg template + 4 content standards.
	 *
	 * @param array  $item     Queue item.
	 * @param string $focus_kw Resolved focus keyword.
	 * @return array
	 */
	private function build_fallback_structured_article(array $item, $focus_kw)
	{
		$clean_kw = $this->clean_plain_seo_text($focus_kw);
		$sec_kws = $this->clean_plain_seo_text($item['secondary_keywords'] ?? '');
		$intent = $this->clean_plain_seo_text(!empty($item['search_intent']) ? $item['search_intent'] : 'Informational');
		$cluster = $this->clean_plain_seo_text($item['topic_cluster'] ?? '');
		$ctype = $this->clean_plain_seo_text($item['content_type'] ?? '');
		$audience = 'International travelers preparing to visit Vietnam';
		$lp_url = !empty($item['related_landing_page']) ? esc_url_raw((string) $item['related_landing_page']) : '';
		if ('' === $lp_url && !empty($item['verified_internal_links'][0]['url'])) {
			$lp_url = esc_url_raw((string) $item['verified_internal_links'][0]['url']);
		}

		$facts = array();
		$facts[] = '<strong>Focus Keyword:</strong> ' . esc_html($clean_kw);
		$facts[] = '<strong>Target Audience:</strong> ' . esc_html($audience);
		$facts[] = '<strong>Search Intent:</strong> ' . esc_html($intent);
		$facts[] = '<strong>Language:</strong> English';
		$facts[] = '<strong>Local Currency Standard:</strong> VND (cash & mobile payments widely used)';
		if ('' !== $cluster) {
			$facts[] = '<strong>Topic Cluster:</strong> ' . esc_html($cluster);
		}
		if ('' !== $ctype) {
			$facts[] = '<strong>Content Format:</strong> ' . esc_html($ctype);
		}
		if ('' !== $lp_url) {
			$facts[] = '<strong>Related Guide:</strong> <a href="' . esc_url($lp_url) . '">' . esc_html($lp_url) . '</a>';
		}

		// Standard 1: Direct 3-sentence Overview using Focus Keyword + concrete facts from Editorial Notes (no fluff).
		$raw_notes = $this->clean_plain_seo_text($item['notes'] ?? '');
		if ('' !== $raw_notes) {
			$note_snippet = rtrim(mb_substr($raw_notes, 0, 140, 'UTF-8'), ".,;:- ");
			$overview = sprintf(
				'%1$s centers on practical logistics and key local highlights: %2$s. Travelers visiting Vietnam get clearer routing when timing, transport access, and VND payment expectations are confirmed upfront. The breakdown below organizes verified steps, comparisons, and FAQs so you can act right away.',
				esc_html($clean_kw),
				esc_html($note_snippet)
			);
		} else {
			$area_ctx = '' !== $cluster ? $cluster : 'Vietnam';
			$overview = sprintf(
				'%1$s across %2$s works best when you align your arrival timing, neighborhood transport, and seasonal weather expectations early. First-time international travelers save hours and avoid unexpected VND surcharges by grouping nearby stops into a single half-day route. Below are the verified logistics, a side-by-side comparison table, and practical FAQs to plan your visit.',
				esc_html($clean_kw),
				esc_html($area_ctx)
			);
		}

		$sections = array(
			array(
				'heading' => sprintf('1. Understanding %s in Context', $clean_kw),
				// Standard 2: Direct 40-60 word GEO summary directly beneath H2.
				'ai_summary' => sprintf(
					'%s shapes how smoothly you move between attractions, meals, and nearby towns in Vietnam. Most first-time international visitors benefit from checking opening schedules early, grouping stops by district, and carrying small VND notes for local purchases rather than cramming tight transfers.',
					esc_html($clean_kw)
				),
				'paragraphs' => array(
					sprintf('Understanding the neighborhood context around %s prevents common backtracking across busy streets. For example, starting earlier in the morning keeps walking routes quieter, cooler, and far more predictable for first-time guests.', esc_html($clean_kw)),
					sprintf('Many international visitors underestimate how local meal breaks and midday heat affect daily routes around %s. Planning two focused clusters per day rather than five scattered stops keeps energy high and lets you experience local life naturally.', esc_html($clean_kw)),
				),
				'subsections' => array(
					array(
						'heading' => sprintf('1.1. Why %s matters for your Vietnam trip', $clean_kw),
						'paragraphs' => array(
							sprintf('Focusing early on %s saves valuable travel time and removes last-minute guesswork. Travelers who group nearby stops logically enjoy calmer pacing without overpaying for hurried cross-town rides in VND.', esc_html($clean_kw)),
							'For instance, pairing a morning cultural walk with a nearby riverside lunch lets you explore without rushing back to your hotel in peak traffic.',
						),
					),
					array(
						'heading' => '1.2. Key local details to keep in mind',
						'paragraphs' => array(
							'' !== $sec_kws
							? sprintf('Practical stops and details closely tied to your route often include %s. Double-checking seasonal weather patterns and official opening hours keeps each transition comfortable on foot or by private transfer.', esc_html($sec_kws))
							: sprintf('Seasonal heat, sudden tropical showers, and late-afternoon rush hours all influence %s. Checking verified local conditions the evening before makes day-of decisions effortless.', esc_html($clean_kw)),
							'Keeping offline map pins saved on your phone also helps if cellular signal weakens inside older narrow lanes or rural stretches.',
						),
					),
				),
			),
			array(
				'heading' => '2. Practical Tips & Planning Comparison',
				// Standard 2: Direct 40-60 word GEO summary directly beneath H2.
				'ai_summary' => sprintf(
					'Preparing ahead for %s means matching your itinerary pace to seasonal weather, verifying current local regulations, and keeping flexible buffer time between stops. Comparing key planning factors side by side below helps international travelers choose practical daily routines without relying on guesswork.',
					esc_html($clean_kw)
				),
				'paragraphs' => array(
					sprintf('A reliable habit when planning %s is leaving 30 to 45 minutes of breathing room between major activities. That simple margin absorbs unexpected traffic delays, relaxed Vietnamese coffee breaks, or longer photo stops.', esc_html($clean_kw)),
					'Using the structured snapshot below makes it easier to balance comfort, local etiquette, and realistic transport pacing before booking accommodations or tours.',
				),
				// Standard 3: Original comparison table using verified qualitative planning dimensions (no fabricated numbers).
				'table' => array(
					'caption' => sprintf('Practical Planning Snapshot for %s', $clean_kw),
					'headers' => array('Planning Factor', 'Practical Recommendation', 'Traveler Impact'),
					'rows' => array(
						array('Daily Timing', 'Start outdoor stops early morning or late afternoon', 'Avoids midday heat and peak tour-bus crowds'),
						array('Payments & Budget', 'Keep small VND denominations alongside cards', 'Simplifies local stalls, tips, and entrance desks'),
						array('Route Pacing', 'Cluster 2 to 3 nearby stops per half-day', 'Reduces cross-town transit and fatigue'),
						array('Schedule Checks', 'Verify official local hours before departure', 'Prevents unexpected holiday or weather closures'),
					),
				),
				'subsections' => array(
					array(
						'heading' => '2.1. Preparing ahead of time',
						'paragraphs' => array(
							'Confirm official opening rules, seasonal forecasts, and modest dress guidelines before locking in intercity transfers. Carrying small VND bills alongside a backup bank card speeds up local purchases at family-run shops.',
							'If you are traveling during major Vietnamese public holidays, confirm transport availability early since domestic demand rises noticeably across coastal and heritage hubs.',
						),
					),
					array(
						'heading' => '2.2. Choosing the right pace for your trip',
						'paragraphs' => array(
							'Prioritize a balanced rhythm tailored to your travel style instead of chasing every checklist highlight in one afternoon. Leaving one flexible window in your schedule often leads to the most memorable neighborhood discoveries.',
							'Couples, solo travelers, and multi-generation families all benefit from scheduling heavier walking blocks before noon.',
						),
					),
				),
			),
			array(
				'heading' => sprintf('3. On-the-Ground Etiquette & Logistics for %s', $clean_kw),
				// Standard 2: Direct 40-60 word GEO summary directly beneath H2.
				'ai_summary' => sprintf(
					'Navigating local customs and transport smoothly around %s comes down to courteous communication, clear payment habits in VND, and realistic expectations during peak weather months. Following straightforward etiquette guidelines builds warm interactions with local hosts and keeps daily logistics predictable throughout your trip.',
					esc_html($clean_kw)
				),
				'paragraphs' => array(
					sprintf('A practical example when arranging local rides or guided walks for %s is confirming the exact pickup pin and currency in VND beforehand. Clear confirmation up front avoids misunderstandings once you arrive at busy junctions.', esc_html($clean_kw)),
				),
				'subsections' => array(
					array(
						'heading' => '3.1. Local communication and respectful habits',
						'paragraphs' => array(
							'A friendly greeting and unhurried tone go a long way when asking for directions or dining recommendations in Vietnam. When visiting historic homes, temples, or community spaces, dress respectfully with covered shoulders and knees.',
							'Always ask politely before taking close-up portraits of vendors or artisans at work.',
						),
					),
					array(
						'heading' => '3.2. Smart backup plans for weather shifts',
						'paragraphs' => array(
							'Tropical rain showers can arrive quickly depending on the season, so pack a compact rain jacket and breathable walking shoes. Having one indoor museum, cooking class, or covered market saved nearby turns sudden rain into an easy itinerary pivot.',
							'Reviewing next-day forecasts each evening keeps your outdoor plans adaptable without stress.',
						),
					),
				),
			),
		);

		$conclusion = '' !== $lp_url
			? sprintf(
				'With thoughtful preparation, exploring %1$s becomes one of the easiest parts of your Vietnam itinerary. Browse our related guide on %2$s when you are ready to finalize your next route.',
				esc_html($clean_kw),
				'<a href="' . esc_url($lp_url) . '">' . esc_html($clean_kw) . '</a>'
			)
			: sprintf(
				'With the right preparation, %s fits naturally into a relaxed and memorable Vietnam journey. Save these practical notes and review local timings shortly before departure.',
				esc_html($clean_kw)
			);

		return array(
			'overview' => $overview,
			'quick_facts' => $facts,
			'sections' => $sections,
			'faqs' => $this->build_fallback_faqs($clean_kw, $item),
			'conclusion' => $conclusion,
		);
	}

	/**
	 * Guarantee 5 helpful contextual FAQ pairs tailored to Focus Keyword and topic metadata.
	 *
	 * @param string $focus_kw      Clean focus keyword.
	 * @param array  $item          Queue item metadata.
	 * @param array  $existing_faqs Existing FAQ items parsed from AI.
	 * @return array
	 */
	private function build_fallback_faqs($focus_kw, array $item, array $existing_faqs = array())
	{
		$kw = '' !== $focus_kw ? $focus_kw : 'traveling in Vietnam';
		$cluster = $this->clean_plain_seo_text($item['topic_cluster'] ?? '');
		$sec_kws = $this->clean_plain_seo_text($item['secondary_keywords'] ?? '');
		$area = '' !== $cluster ? $cluster : 'your Vietnam';

		$candidates = array(
			array(
				'question' => sprintf('What should first-time visitors check first about %s?', $kw),
				'answer' => sprintf('Start by confirming updated local hours, seasonal weather patterns, and realistic transfer times related to %s before confirming accommodations.', $kw),
			),
			array(
				'question' => sprintf('When is the best time to experience %s?', $kw),
				'answer' => sprintf('Shoulder seasons and early morning hours usually offer calmer crowds and cooler walking conditions around %s, though exact timing shifts slightly by region.', $kw),
			),
			array(
				'question' => sprintf('How much time do travelers typically need for %s?', $kw),
				'answer' => sprintf('Most visitors comfortably combine %s with nearby stops by leaving flexible buffer time for transport, meals, and unexpected local discoveries.', $kw),
			),
			array(
				'question' => sprintf('How does %s fit into a wider %s itinerary?', $kw, $area),
				'answer' => '' !== $sec_kws
					? sprintf('Pairing %s with connected stops such as %s keeps transit smooth without backtracking across districts.', $kw, $sec_kws)
					: sprintf('Grouping %s with nearby cultural or coastal stops creates a balanced pace without rushing daily travel.', $kw),
			),
			array(
				'question' => sprintf('What common planning mistakes should travelers avoid with %s?', $kw),
				'answer' => sprintf('Avoid tightly back-to-back bookings around %s without buffer time for weather, local holidays, or domestic transport schedules.', $kw),
			),
			array(
				'question' => sprintf('Should travelers book or prepare anything in advance for %s?', $kw),
				'answer' => sprintf('Checking official rules and reserving peak-season essentials ahead of arrival helps ensure your plans for %s stay stress-free.', $kw),
			),
		);

		$seen = array();
		$out = array();
		foreach ($existing_faqs as $faq) {
			$q = $this->clean_plain_seo_text($faq['question'] ?? ($faq['title'] ?? ''));
			$a = $this->clean_plain_seo_text($faq['answer'] ?? ($faq['content'] ?? ''));
			if ('' !== $q && '' !== $a && !isset($seen[strtolower($q)])) {
				$seen[strtolower($q)] = true;
				$out[] = array('question' => $q, 'answer' => $a);
			}
			if (count($out) >= 5) {
				return array_slice($out, 0, 5);
			}
		}

		foreach ($candidates as $cand) {
			$key = strtolower($cand['question']);
			if (!isset($seen[$key])) {
				$seen[$key] = true;
				$out[] = $cand;
			}
			if (count($out) >= 5) {
				break;
			}
		}

		return array_slice($out, 0, 5);
	}

	/**
	 * Normalize structured article fields so every required Gutenberg section exists cleanly.
	 *
	 * @param array $data Raw parsed structured article.
	 * @param array $item Queue item.
	 * @return array
	 */
	private function normalize_structured_article(array $data, array $item)
	{
		$title = $this->clean_plain_seo_text($item['title'] ?? '');
		$focus_kw = $this->clean_plain_seo_text(!empty($item['focus_keyword']) ? $item['focus_keyword'] : $title);
		$fallback = $this->build_fallback_structured_article($item, $focus_kw);

		// Standard 1: Direct Overview strictly within first 3 sentences, containing Focus Keyword naturally.
		$overview = trim((string) ($data['overview'] ?? ''));
		if ('' === $this->clean_plain_seo_text($overview)) {
			$overview = $fallback['overview'];
		} else {
			$overview = $this->trim_overview_sentences($overview, 3);
			if ('' !== $focus_kw && false === stripos(wp_strip_all_tags($overview), $focus_kw)) {
				$overview = sprintf('Planning around %s? ', esc_html($focus_kw)) . $overview;
				$overview = $this->trim_overview_sentences($overview, 3);
			}
		}

		$quick_facts = array();
		if (!empty($data['quick_facts']) && is_array($data['quick_facts'])) {
			foreach ($data['quick_facts'] as $fact) {
				$fact_clean = trim((string) $fact);
				if ('' !== $this->clean_plain_seo_text($fact_clean)) {
					$quick_facts[] = $fact_clean;
				}
			}
		}
		if (empty($quick_facts)) {
			$quick_facts = $fallback['quick_facts'];
		}

		$sections = array();
		$sec_number = 1;
		$split_count = 0;
		$has_any_tbl = false;

		if (!empty($data['sections']) && is_array($data['sections'])) {
			foreach ($data['sections'] as $sec) {
				if (!is_array($sec)) {
					continue;
				}
				$raw_h = $this->clean_plain_seo_text($sec['heading'] ?? '');
				$pure = trim((string) preg_replace('/^\d+\.\s*/', '', $raw_h));
				if ('' === $pure || $this->is_non_main_drive_h2($pure)) {
					continue;
				}

				$raw_paragraphs = array();
				if (!empty($sec['paragraphs']) && is_array($sec['paragraphs'])) {
					foreach ($sec['paragraphs'] as $p) {
						if ('' !== $this->clean_plain_seo_text($p)) {
							$raw_paragraphs[] = trim((string) $p);
						}
					}
				}

				// Standard 2: Extract or normalize 40-60 word GEO summary directly below H2.
				$ai_summary = trim((string) ($sec['ai_summary'] ?? ($sec['summary'] ?? '')));
				if ('' === $this->clean_plain_seo_text($ai_summary) && !empty($raw_paragraphs)) {
					$ai_summary = array_shift($raw_paragraphs);
				}
				$ai_summary = $this->normalize_geo_summary($ai_summary, $raw_paragraphs, $pure, $focus_kw);

				// Standard 4: Split long paragraphs for comfortable mobile reading (~3-4 lines).
				$paragraphs = array();
				foreach ($raw_paragraphs as $rp) {
					foreach ($this->split_long_paragraph_for_mobile($rp, $split_count) as $short_p) {
						$paragraphs[] = $short_p;
					}
				}

				$list = array();
				if (!empty($sec['list']) && is_array($sec['list'])) {
					foreach ($sec['list'] as $li) {
						if ('' !== $this->clean_plain_seo_text($li)) {
							$list[] = trim((string) $li);
						}
					}
				}

				$table = null;
				if (!empty($sec['table']) && is_array($sec['table'])) {
					$table = $this->normalize_table_data($sec['table']);
					if (null !== $table) {
						$has_any_tbl = true;
					}
				}

				$subsections = array();
				if (!empty($sec['subsections']) && is_array($sec['subsections'])) {
					foreach ($sec['subsections'] as $sub) {
						if (!is_array($sub)) {
							continue;
						}
						$sub_h = $this->clean_plain_seo_text($sub['heading'] ?? '');
						$sub_p = array();
						if (!empty($sub['paragraphs']) && is_array($sub['paragraphs'])) {
							foreach ($sub['paragraphs'] as $sp) {
								if ('' !== $this->clean_plain_seo_text($sp)) {
									foreach ($this->split_long_paragraph_for_mobile(trim((string) $sp), $split_count) as $short_sp) {
										$sub_p[] = $short_sp;
									}
								}
							}
						}
						$sub_l = array();
						if (!empty($sub['list']) && is_array($sub['list'])) {
							foreach ($sub['list'] as $sli) {
								if ('' !== $this->clean_plain_seo_text($sli)) {
									$sub_l[] = trim((string) $sli);
								}
							}
						}
						if ('' !== $sub_h && (!empty($sub_p) || !empty($sub_l))) {
							$subsections[] = array(
								'heading' => $sub_h,
								'paragraphs' => $sub_p,
								'list' => $sub_l,
							);
						}
					}
				}

				if ('' === $ai_summary && empty($paragraphs) && empty($subsections) && empty($list) && null === $table) {
					continue;
				}

				$sections[] = array(
					'heading' => $sec_number . '. ' . $pure,
					'ai_summary' => $ai_summary,
					'paragraphs' => $paragraphs,
					'table' => $table,
					'list' => $list,
					'subsections' => $subsections,
				);
				++$sec_number;
			}
		}

		if (!$has_any_tbl && !empty($data['table']) && is_array($data['table']) && !empty($sections)) {
			$top_tbl = $this->normalize_table_data($data['table']);
			if (null !== $top_tbl) {
				$sections[count($sections) - 1]['table'] = $top_tbl;
				$has_any_tbl = true;
			}
		}

		if (empty($sections)) {
			$sections = $fallback['sections'];
			$has_any_tbl = true;
		}

		// Standard 3: Guarantee at least 1 synthesized comparison/reference table without inventing numbers.
		if (!$has_any_tbl) {
			$sections[count($sections) - 1]['table'] = $this->synthesize_table_from_article($sections, $quick_facts, $focus_kw);
		}

		$raw_faqs = !empty($data['faqs']) && is_array($data['faqs']) ? $data['faqs'] : array();
		$faqs = $this->build_fallback_faqs($focus_kw, $item, $raw_faqs);

		$raw_conclusion = trim((string) ($data['conclusion'] ?? ''));
		if ('' === $this->clean_plain_seo_text($raw_conclusion)) {
			$conclusion_parts = array($fallback['conclusion']);
		} else {
			$conclusion_parts = $this->split_long_paragraph_for_mobile($raw_conclusion, $split_count);
		}

		return array(
			'overview' => $overview,
			'quick_facts' => $quick_facts,
			'sections' => $sections,
			'faqs' => $faqs,
			'conclusion' => implode("\n\n", $conclusion_parts),
			'conclusion_blocks' => $conclusion_parts,
			'split_paragraph_cnt' => $split_count,
		);
	}

	/**
	 * Tokenize inline HTML tags, split text cleanly into sentences, and preserve inline links.
	 *
	 * @param string $html Input inline paragraph HTML.
	 * @return string[]
	 */
	private function split_sentences_preserving_html($html)
	{
		$tokens = array();
		$idx = 0;
		$tokenized = (string) preg_replace_callback(
			'#<(?:a\b[^>]*>.*?</a>|/?(?:strong|b|em|i)\b[^>]*>)|\b\d+\.\d+\b#is',
			function ($m) use (&$tokens, &$idx) {
				$key = '[[[TAG_' . $idx . ']]]';
				$tokens[$key] = $m[0];
				++$idx;
				return $key;
			},
			trim((string) preg_replace('/\s+/', ' ', (string) $html))
		);

		$raw_sentences = preg_split(
			'/(?<=[.!?])(?<!\bU\.S\.)(?<!\be\.g\.)(?<!\bi\.e\.)(?<!\bvs\.)(?<!\betc\.)(?<!\bDr\.)(?<!\bMr\.)(?<!\bMrs\.)(?<!\bMs\.)(?<!\bSt\.)(?<!\ba\.m\.)(?<!\bp\.m\.)\s+(?=[A-Z0-9"\'\(\[])/',
			$tokenized
		);
		if (!is_array($raw_sentences) || empty($raw_sentences)) {
			$raw_sentences = array($tokenized);
		}

		$out = array();
		foreach ($raw_sentences as $s) {
			$restored = !empty($tokens) ? strtr(trim((string) $s), $tokens) : trim((string) $s);
			if ('' !== $this->clean_plain_seo_text($restored)) {
				$out[] = $restored;
			}
		}

		return $out;
	}

	/**
	 * Trim Overview strictly to the opening $max_sentences sentences (default: 3).
	 *
	 * @param string $html          Overview paragraph HTML.
	 * @param int    $max_sentences Max opening sentences.
	 * @return string
	 */
	private function trim_overview_sentences($html, $max_sentences = 3)
	{
		$sentences = $this->split_sentences_preserving_html($html);
		if (count($sentences) <= $max_sentences) {
			return implode(' ', $sentences);
		}
		return implode(' ', array_slice($sentences, 0, $max_sentences));
	}

	/**
	 * Split paragraphs longer than 4 sentences or ~80 words into mobile-friendly 3-4 line paragraphs.
	 *
	 * @param string $html        Paragraph HTML.
	 * @param int    $split_count Incremented when split occurs.
	 * @return string[]
	 */
	private function split_long_paragraph_for_mobile($html, &$split_count = 0)
	{
		$clean = trim((string) $html);
		$words = str_word_count(wp_strip_all_tags($clean));
		$sents = $this->split_sentences_preserving_html($clean);

		if (count($sents) <= 1 || (count($sents) <= 4 && $words <= 80)) {
			return array($clean);
		}

		$chunks = array();
		$curr_sents = array();
		$curr_words = 0;
		foreach ($sents as $sent) {
			$w = str_word_count(wp_strip_all_tags($sent));
			if (!empty($curr_sents) && (count($curr_sents) >= 3 || ($curr_words + $w) > 68)) {
				$chunks[] = implode(' ', $curr_sents);
				$curr_sents = array($sent);
				$curr_words = $w;
			} else {
				$curr_sents[] = $sent;
				$curr_words += $w;
			}
		}
		if (!empty($curr_sents)) {
			$chunks[] = implode(' ', $curr_sents);
		}

		if (count($chunks) > 1) {
			++$split_count;
		}
		return $chunks;
	}

	/**
	 * Keep section GEO AI summary within ~40-60 words cleanly at sentence boundaries when needed.
	 *
	 * @param string $ai_summary     Candidate summary text.
	 * @param array  $raw_paragraphs Remaining section intro paragraphs (passed by ref).
	 * @param string $section_title  Clean H2 title.
	 * @param string $focus_kw       Focus keyword.
	 * @return string
	 */
	private function normalize_geo_summary($ai_summary, array &$raw_paragraphs, $section_title, $focus_kw)
	{
		$summary = trim((string) $ai_summary);
		$words = str_word_count(wp_strip_all_tags($summary));

		if ('' === $this->clean_plain_seo_text($summary)) {
			return sprintf(
				'%s plays an essential role when organizing %s for international visitors in Vietnam. Understanding practical local timing, realistic neighborhood access, and day-to-day expectations ensures you enjoy this part of your itinerary comfortably without unnecessary delays or last-minute changes.',
				esc_html($section_title),
				esc_html($focus_kw)
			);
		}

		if ($words < 38 && !empty($raw_paragraphs)) {
			$next_sents = $this->split_sentences_preserving_html((string) $raw_paragraphs[0]);
			$taken = 0;
			while ($taken < count($next_sents) && $words < 45) {
				$cand_w = str_word_count(wp_strip_all_tags($next_sents[$taken]));
				if ($words + $cand_w > 64) {
					break;
				}
				$summary .= ' ' . $next_sents[$taken];
				$words += $cand_w;
				++$taken;
			}
			if ($taken > 0) {
				$remaining = array_slice($next_sents, $taken);
				if (empty($remaining)) {
					array_shift($raw_paragraphs);
				} else {
					$raw_paragraphs[0] = implode(' ', $remaining);
				}
			}
		} elseif ($words > 68) {
			$sents = $this->split_sentences_preserving_html($summary);
			if (count($sents) > 1) {
				$kept = array();
				$kept_w = 0;
				$rest = array();
				foreach ($sents as $s) {
					$sw = str_word_count(wp_strip_all_tags($s));
					if (empty($kept) || ($kept_w + $sw <= 62)) {
						$kept[] = $s;
						$kept_w += $sw;
					} else {
						$rest[] = $s;
					}
				}
				if (!empty($rest) && $kept_w >= 30) {
					$summary = implode(' ', $kept);
					array_unshift($raw_paragraphs, implode(' ', $rest));
				}
			}
		}

		// Auto-trim only when >3 sentences exist and the opening 2-3 sentences already form 35-75 meaningful words.
		$sents_after = $this->split_sentences_preserving_html($summary);
		if (count($sents_after) > 3) {
			$trimmed = trim(implode(' ', array_slice($sents_after, 0, 3)));
			$trimmed_words = str_word_count(wp_strip_all_tags($trimmed));
			if ($trimmed_words > 75) {
				$trimmed = trim(implode(' ', array_slice($sents_after, 0, 2)));
				$trimmed_words = str_word_count(wp_strip_all_tags($trimmed));
			}
			if ($trimmed_words >= 35 && $trimmed_words <= 75) {
				if (1 !== preg_match('/[.!?]$/', wp_strip_all_tags($trimmed))) {
					$trimmed .= '.';
				}
				$summary = $trimmed;
			}
		}

		return trim($summary);
	}

	/**
	 * Calculate minimum and maximum natural Focus Keyword occurrences for ~1,100 words (0.8% - 1.8% density).
	 *
	 * @param string $focus_kw     Focus keyword.
	 * @param int    $target_words Target article word count (default 1,100).
	 * @return array{min:int,max:int,kw_words:int}
	 */
	private function calculate_focus_keyword_target_range($focus_kw, $target_words = 1100)
	{
		$kw_words = max(1, str_word_count($this->clean_plain_seo_text($focus_kw)));
		$min_hits = (int) max(2, ceil((0.0085 * $target_words) / $kw_words));
		$max_hits = (int) max($min_hits + 1, floor((0.0165 * $target_words) / $kw_words));

		return array(
			'min' => $min_hits,
			'max' => $max_hits,
			'kw_words' => $kw_words,
		);
	}

	/**
	 * Validate and normalize table structure (caption, headers, consistent column count across rows).
	 *
	 * @param array $table Raw table data.
	 * @return array|null
	 */
	private function normalize_table_data(array $table)
	{
		$headers = array();
		if (!empty($table['headers']) && is_array($table['headers'])) {
			foreach ($table['headers'] as $h) {
				$clean_h = $this->clean_plain_seo_text($h);
				if ('' !== $clean_h) {
					$headers[] = $clean_h;
				}
			}
		}
		if (count($headers) < 2) {
			return null;
		}

		$col_cnt = count($headers);
		$rows = array();
		if (!empty($table['rows']) && is_array($table['rows'])) {
			foreach ($table['rows'] as $row) {
				if (!is_array($row)) {
					continue;
				}
				$cells = array();
				for ($c = 0; $c < $col_cnt; $c++) {
					$cells[] = $this->clean_plain_seo_text($row[$c] ?? '-');
				}
				$non_empty = array_filter($cells, function ($v) {
					return '' !== $v && '-' !== $v;
				});
				if (count($non_empty) >= 1) {
					$rows[] = $cells;
				}
			}
		}

		if (count($rows) < 1) {
			return null;
		}

		return array(
			'caption' => $this->clean_plain_seo_text($table['caption'] ?? ''),
			'headers' => $headers,
			'rows' => $rows,
		);
	}

	/**
	 * Synthesize 1 factual summary table from existing article sections/quick facts when AI omitted a table.
	 *
	 * Never fabricates statistics, prices, or external facts.
	 *
	 * @param array  $sections    Normalized sections.
	 * @param array  $quick_facts Quick facts list.
	 * @param string $focus_kw    Focus keyword.
	 * @return array
	 */
	private function synthesize_table_from_article(array $sections, array $quick_facts, $focus_kw)
	{
		$rows = array();
		foreach ($quick_facts as $fact) {
			$plain = $this->clean_plain_seo_text($fact);
			if (false !== strpos($plain, ':')) {
				list($k, $v) = array_map('trim', explode(':', $plain, 2));
				if ('' !== $k && '' !== $v) {
					$rows[] = array($k, $v, 'Verified article reference');
				}
			}
			if (count($rows) >= 3) {
				break;
			}
		}

		foreach ($sections as $sec) {
			$h_pure = trim((string) preg_replace('/^\d+\.\s*/', '', $sec['heading'] ?? ''));
			$sum = wp_trim_words($this->clean_plain_seo_text($sec['ai_summary'] ?? ''), 14);
			if ('' !== $h_pure && '' !== $sum) {
				$rows[] = array($h_pure, $sum, 'Section takeaway');
			}
			if (count($rows) >= 5) {
				break;
			}
		}

		if (empty($rows)) {
			$rows[] = array('Topic Focus', $focus_kw, 'Primary itinerary anchor');
			$rows[] = array('Currency Note', 'VND preferred locally', 'Bring small bills alongside cards');
		}

		return array(
			'caption' => sprintf('Quick Summary Table: %s', $focus_kw),
			'headers' => array('Key Aspect', 'Article Highlight', 'Practical Context'),
			'rows' => $rows,
		);
	}

	/**
	 * Count visible reader words in Gutenberg post_content after stripping block comments,
	 * Rank Math FAQ JSON attributes, [vm_table_of_content] shortcode, and HTML tags.
	 *
	 * @param string $gutenberg_content Full post_content string.
	 * @return int
	 */
	public function count_clean_article_words($gutenberg_content)
	{
		$text = (string) $gutenberg_content;
		// Strip Gutenberg block comment delimiters (including JSON attrs like wp:rank-math/faq-block).
		$text = (string) preg_replace('#<!--\s*/?wp:[^>]*-->#s', ' ', $text);
		// Strip shortcode.
		$text = str_ireplace('[vm_table_of_content]', ' ', $text);
		// Ensure adjacent HTML tags like </p><div> or </td><td> stay word-separated before stripping tags.
		$text = str_replace('<', ' <', $text);
		// Strip HTML tags and decode entities cleanly.
		$text = html_entity_decode(wp_strip_all_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$clean = trim((string) preg_replace('/\s+/u', ' ', $text));
		if ('' === $clean) {
			return 0;
		}
		$words = preg_split('/\s+/u', $clean, -1, PREG_SPLIT_NO_EMPTY);
		return is_array($words) ? count($words) : 0;
	}

	/**
	 * Trim excess subsection trailing paragraphs if an article exceeds the 1,200-word ceiling.
	 *
	 * Preserves Overview, Quick Facts, all H2 GEO summaries, wp:table, 5 FAQs, and Conclusion.
	 *
	 * @param array $normalized   Normalized article structure.
	 * @param array $item         Queue item context.
	 * @param int   $max_words    Target word ceiling (default 1200).
	 * @return array
	 */
	private function trim_article_to_word_ceiling(array $normalized, array $item, $max_words = 1200)
	{
		$preview = $this->assemble_gutenberg_post_content($normalized, $item);
		$words = $this->count_clean_article_words($preview);
		if ($words <= $max_words || empty($normalized['sections'])) {
			return $normalized;
		}

		// Trim from the last sections' subsection trailing paragraphs first, keeping at least 1 paragraph per subsection.
		for ($s = count($normalized['sections']) - 1; $s >= 0 && $words > $max_words; $s--) {
			if (empty($normalized['sections'][$s]['subsections'])) {
				continue;
			}
			for ($sub = count($normalized['sections'][$s]['subsections']) - 1; $sub >= 0 && $words > $max_words; $sub--) {
				while (count($normalized['sections'][$s]['subsections'][$sub]['paragraphs']) > 1 && $words > $max_words) {
					array_pop($normalized['sections'][$s]['subsections'][$sub]['paragraphs']);
					$words = $this->count_clean_article_words($this->assemble_gutenberg_post_content($normalized, $item));
				}
			}
		}

		return $normalized;
	}

	/**
	 * Collect verified internal links from queue item, cached GSC/GA4 analytics pages, and local published posts.
	 *
	 * @param int   $web_id   Website ID.
	 * @param array $item     Queue item.
	 * @param array $settings Blog settings.
	 * @return array[] List of { url: string, label: string }
	 */
	public function collect_verified_internal_links($web_id, array $item, array $settings = array())
	{
		$links = array();
		$seen = array();

		$add_link = function ($url, $label = '') use (&$links, &$seen) {
			$clean_url = esc_url_raw(trim((string) $url));
			if ('' === $clean_url || isset($seen[$clean_url])) {
				return;
			}
			$seen[$clean_url] = true;
			$clean_label = $this->clean_plain_seo_text($label);
			if ('' === $clean_label) {
				$path_slug = trim((string) wp_parse_url($clean_url, PHP_URL_PATH), '/');
				$last_seg = false !== strrpos($path_slug, '/') ? substr($path_slug, strrpos($path_slug, '/') + 1) : $path_slug;
				$clean_label = trim(str_replace(array('-', '_'), ' ', (string) $last_seg));
			}
			if ('' !== $clean_label && mb_strtolower($clean_label, 'UTF-8') === $clean_label) {
				$clean_label = mb_convert_case($clean_label, MB_CASE_TITLE, 'UTF-8');
			}
			$links[] = array(
				'url' => $clean_url,
				'label' => '' !== $clean_label ? $clean_label : $clean_url,
			);
		};

		if (!empty($item['related_landing_page'])) {
			$lp_label = !empty($item['topic_cluster']) ? $item['topic_cluster'] : ($item['focus_keyword'] ?? '');
			$add_link($item['related_landing_page'], $lp_label);
		}

		$site_url = trim((string) ($settings['target_site_url'] ?? ($item['target_site_url'] ?? '')));
		$site_host = '' !== $site_url ? strtolower((string) wp_parse_url($site_url, PHP_URL_HOST)) : '';

		$focus_kw = $this->clean_plain_seo_text(!empty($item['focus_keyword']) ? $item['focus_keyword'] : ($item['title'] ?? ''));
		$cluster = $this->clean_plain_seo_text($item['topic_cluster'] ?? '');
		if ($web_id > 0 && '' !== $focus_kw) {
			$signals = $this->collect_gsc_ga_signals($web_id, $focus_kw, $cluster);
			if (!empty($signals['related_pages']) && is_array($signals['related_pages'])) {
				foreach ($signals['related_pages'] as $page_entry) {
					$raw_u = trim((string) strtok((string) $page_entry, ' '));
					$u_host = strtolower((string) wp_parse_url($raw_u, PHP_URL_HOST));
					if ('' !== $raw_u && ('' === $site_host || '' === $u_host || $u_host === $site_host)) {
						$add_link($raw_u, '');
					}
					if (count($links) >= 4) {
						return $links;
					}
				}
			}
		}

		$mode = $settings['publish_mode'] ?? 'local';
		if ('local' === $mode && count($links) < 4 && function_exists('get_posts')) {
			$recent = get_posts(
				array(
					'post_type' => 'post',
					'post_status' => 'publish',
					'posts_per_page' => 5,
					'orderby' => 'date',
					'order' => 'DESC',
				)
			);
			if (is_array($recent)) {
				foreach ($recent as $rp) {
					if (empty($rp->ID) || !function_exists('get_permalink')) {
						continue;
					}
					$add_link(get_permalink($rp->ID), $rp->post_title ?? '');
					if (count($links) >= 4) {
						break;
					}
				}
			}
		}

		return $links;
	}

	/**
	 * Audit the normalized article against blog content standards, Rank Math checks, and anti-cliche rules (non-blocking).
	 *
	 * @param array  $normalized        Normalized article from normalize_structured_article().
	 * @param string $focus_kw          Focus keyword.
	 * @param string $gutenberg_content Optional assembled Gutenberg content for exact visible word & link counts.
	 * @param string $site_url          Target site base URL for internal vs outbound link verification.
	 * @return string[] Non-blocking quality audit notes.
	 */
	public function audit_content_quality(array $normalized, $focus_kw, $gutenberg_content = '', $site_url = '')
	{
		$notes = array();

		$overview_sents = $this->split_sentences_preserving_html($normalized['overview'] ?? '');
		if (count($overview_sents) > 3) {
			$notes[] = sprintf('SEO Content Check: Overview hiện có %d câu (khuyến nghị <= 3 câu).', count($overview_sents));
		}
		if ('' !== $focus_kw && false === stripos(wp_strip_all_tags((string) ($normalized['overview'] ?? '')), $focus_kw)) {
			$notes[] = 'SEO Content Check: Overview chưa chứa Focus Keyword rõ ràng.';
		}

		$table_count = 0;
		$all_text = (string) ($normalized['overview'] ?? '') . ' ' . (string) ($normalized['conclusion'] ?? '');
		foreach (($normalized['sections'] ?? array()) as $sec) {
			$sum_words = str_word_count(wp_strip_all_tags((string) ($sec['ai_summary'] ?? '')));
			if ($sum_words < 38 || $sum_words > 62) {
				$notes[] = sprintf('GEO Check (%s): đoạn tóm tắt AI hiện %d từ (chuẩn 45-55 từ, ngưỡng 38-62 từ).', $sec['heading'] ?? 'H2', $sum_words);
			}
			if (!empty($sec['table'])) {
				++$table_count;
			}
			$all_text .= ' ' . wp_strip_all_tags((string) ($sec['ai_summary'] ?? '')) . ' ' . implode(' ', $sec['paragraphs'] ?? array());
		}
		if ($table_count < 1) {
			$notes[] = 'Content Check: Chưa có bảng biểu wp:table.';
		}

		$check_source = '' !== $gutenberg_content ? $gutenberg_content : $all_text;
		if (1 !== preg_match('/\$[0-9]+|\bUSD\b/i', wp_strip_all_tags($check_source))) {
			$notes[] = 'Currency Check: Thiếu giá USD tham khảo trong nội dung/bảng so sánh.';
		}

		$cliches = array(
			'many travelers wonder',
			'in today\'s fast-paced world',
			'look no further',
			'whether you\'re',
			'seasoned travelers',
			'delve into',
			'have you ever wondered',
			'if you are dreaming',
			'if you\'re dreaming',
			'in this guide, we will explore',
			'in this comprehensive guide',
			'does not have to feel overwhelming',
			'nestled within',
			'pristine tropical gem',
			'slice of paradise',
			'unforgettable glimpse',
			'fish feeding',
			'scientifically known as',
		);
		$low_all = strtolower(wp_strip_all_tags($all_text));
		foreach ($cliches as $cliche) {
			if (false !== strpos($low_all, $cliche)) {
				$notes[] = sprintf('Style Check: Phát hiện cụm sáo rỗng "%s" - nên thay bằng diễn đạt tự nhiên hơn.', $cliche);
				break;
			}
		}

		if ('' !== $gutenberg_content) {
			$word_count = $this->count_clean_article_words($gutenberg_content);
			if ($word_count < 1000) {
				$notes[] = sprintf('Word Count Check: Bài viết hiện %d từ thực tế (tối thiểu 1.000 từ, đẹp nhất 1.000 - 1.200 từ).', $word_count);
			}

			if ('' !== $focus_kw && $word_count > 0) {
				$clean_body_for_kw = strtolower(html_entity_decode(wp_strip_all_tags((string) preg_replace('#<!--\s*/?wp:[^>]*-->#s', ' ', $gutenberg_content)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
				$kw_hits = substr_count($clean_body_for_kw, strtolower($focus_kw));
				$kw_words = max(1, str_word_count($focus_kw));
				$density = (($kw_hits * $kw_words) / $word_count) * 100;
				if ($density < 0.8) {
					$notes[] = sprintf('Rank Math Check: Mật độ Focus Keyword hiện %.2f%% (%d lần - thấp hơn ngưỡng 0.8%% - 1.8%%).', $density, $kw_hits);
				} elseif ($density > 1.8) {
					$notes[] = sprintf('Rank Math Check: Mật độ Focus Keyword hiện %.2f%% (%d lần - cao hơn ngưỡng 0.8%% - 1.8%%).', $density, $kw_hits);
				}
			}

			$site_host = '' !== $site_url ? strtolower((string) wp_parse_url($site_url, PHP_URL_HOST)) : '';
			$wiki_dofollow = 0;
			if (preg_match_all('#<a\b([^>]*href=["\']([^"\']+)["\'][^>]*)>#is', $gutenberg_content, $a_matches, PREG_SET_ORDER)) {
				$internal_cnt = 0;
				$out_cnt = 0;
				$out_nofollow = 0;
				foreach ($a_matches as $am) {
					$href = (string) $am[2];
					$a_host = strtolower((string) wp_parse_url($href, PHP_URL_HOST));
					$is_nf = (1 === preg_match('#\brel=["\'][^"\']*nofollow[^"\']*["\']#i', $am[1]));
					if ('' === $a_host || ('' !== $site_host && $a_host === $site_host)) {
						++$internal_cnt;
					} else {
						++$out_cnt;
						if ($is_nf) {
							++$out_nofollow;
						} elseif (false !== strpos($a_host, 'wikipedia.org')) {
							++$wiki_dofollow;
						}
					}
				}
				if ('' !== $site_host && 0 === $internal_cnt) {
					$notes[] = 'Rank Math Check: Chưa có internal link trỏ về domain site đích.';
				}
				if (0 === $wiki_dofollow) {
					$notes[] = 'Rank Math Check: Chưa có outbound link dofollow tới Wikipedia (wikipedia.org).';
				}
				if ($out_cnt > 0 && $out_nofollow === $out_cnt) {
					$notes[] = 'Rank Math Check: Toàn bộ outbound links đang gắn nofollow - khuyến nghị giữ link tham khảo chính thống tự nhiên.';
				}
			} else {
				if ('' !== $site_host) {
					$notes[] = 'Rank Math Check: Chưa có internal link trỏ về domain site đích.';
				}
				$notes[] = 'Rank Math Check: Chưa có outbound link dofollow tới Wikipedia (wikipedia.org).';
			}
		}

		if (!empty($normalized['split_paragraph_cnt'])) {
			$notes[] = sprintf('Readability: Đã tự tách %d đoạn văn dài về chuẩn ~3-4 dòng trên mobile.', intval($normalized['split_paragraph_cnt']));
		}

		return $notes;
	}

	/**
	 * Strict blocking compliance audit against mandatory rules in SKILL.md.
	 *
	 * @param array  $normalized        Normalized article structure.
	 * @param string $focus_kw          Focus keyword.
	 * @param string $gutenberg_content Final sanitized Gutenberg HTML.
	 * @param string $site_url          Target site URL.
	 * @param array  $item              Queue item context.
	 * @param array  $seo_meta          Rank Math SEO meta array.
	 * @return array{passed:bool,score:int,passed_checks:int,total_checks:int,violations:string[]}
	 */
	public function audit_strict_skill_compliance(array $normalized, $focus_kw, $gutenberg_content = '', $site_url = '', array $item = array(), array $seo_meta = array())
	{
		$violations = array();
		$violation_details = array();
		$warnings = array();
		$total_checks = 0;
		$passed_checks = 0;

		$record_check = function ($ok, $violation_msg = '', $criterion = '', $current = '', $required = '', $fix_instruction = '') use (&$total_checks, &$passed_checks, &$violations, &$violation_details) {
			++$total_checks;
			if ($ok) {
				++$passed_checks;
			} elseif ('' !== $violation_msg) {
				$violations[] = $violation_msg;
				$violation_details[] = array(
					'criterion' => '' !== $criterion ? $criterion : 'SKILL.md',
					'current' => (string) $current,
					'required' => (string) $required,
					'fix_instruction' => '' !== $fix_instruction ? $fix_instruction : $violation_msg,
					'message' => $violation_msg,
				);
			}
		};

		// 1. Overview <= 3 sentences and contains Focus Keyword (SKILL.md 5.1 & 5.7b).
		$overview_raw = (string) ($normalized['overview'] ?? '');
		$overview_plain = wp_strip_all_tags($overview_raw);
		$overview_sents = $this->split_sentences_preserving_html($overview_raw);
		$overview_ok = count($overview_sents) >= 1 && count($overview_sents) <= 3;
		$record_check(
			$overview_ok,
			sprintf('Mục 5.1: Overview có %d câu (bắt buộc 1-3 câu đi thẳng vào vấn đề).', count($overview_sents)),
			'Mục 5.1: Overview',
			sprintf('%d câu', count($overview_sents)),
			'1-3 câu',
			'Rút gọn hoặc viết lại Overview còn đúng 2-3 câu ngắn gọn, đi thẳng vào vấn đề.'
		);

		$overview_kw_ok = ('' === $focus_kw || false !== stripos($overview_plain, $focus_kw));
		$record_check(
			$overview_kw_ok,
			'Mục 5.1 & 5.7b: Overview chưa chứa Focus Keyword.',
			'Mục 5.1 & 5.7b: Focus Keyword trong Overview',
			'Thiếu Focus Keyword',
			sprintf('Chứa "%s"', $focus_kw),
			sprintf('Chèn chính xác cụm Focus Keyword "%s" vào câu đầu tiên của Overview.', $focus_kw)
		);

		// 2. No em-dash (—) or en-dash (–) anywhere (SKILL.md 3 & 5.4).
		$dash_target = $gutenberg_content . ' ' . implode(' ', array_map('strval', $seo_meta));
		$no_dashes = (false === strpos($dash_target, '—') && false === strpos($dash_target, '–'));
		$record_check(
			$no_dashes,
			'Mục 3 & 5.4: Phát hiện ký tự cấm "—" hoặc "–" (bắt buộc chỉ dùng dấu "-").',
			'Mục 3 & 5.4: Dấu gạch ngang',
			'Có ký tự — hoặc –',
			'Chỉ dùng ASCII "-"',
			'Thay toàn bộ dấu "—" và "–" trong văn bản bằng dấu gạch ngang chuẩn "-".'
		);

		// 3. No banned AI clichés or anti-eco advice (SKILL.md 3).
		$banned_phrases = array(
			'in today\'s fast-paced world',
			'look no further',
			'whether you\'re a seasoned traveler',
			'whether you\'re',
			'have you ever wondered',
			'if you are dreaming',
			'if you\'re dreaming',
			'in this guide, we will explore',
			'in this comprehensive guide',
			'ultimate guide',
			'everything you need to know',
			'delve into',
			'in conclusion',
			'scientifically known as',
			'many travelers wonder',
			'seasoned travelers',
			'pristine tropical gem',
			'slice of paradise',
			'unforgettable glimpse',
			'fish feeding',
			'feed the fish',
			'stand on coral',
			'touch coral',
			'touching coral',
		);
		$clean_plain_all = strtolower(html_entity_decode(wp_strip_all_tags((string) preg_replace('#<!--\s*/?wp:[^>]*-->#s', ' ', $gutenberg_content)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
		$found_banned = array();
		foreach ($banned_phrases as $bp) {
			if (false !== strpos($clean_plain_all, $bp)) {
				$found_banned[] = $bp;
			}
		}
		$record_check(
			empty($found_banned),
			'Mục 3: Phát hiện cụm từ cấm / trái quy tắc sinh thái: "' . implode('", "', $found_banned) . '".',
			'Mục 3: Cụm từ cấm & Sinh thái',
			implode(', ', $found_banned),
			'0 cụm từ cấm',
			'Xóa hoặc viết lại tự nhiên các cụm từ bị cấm: ' . implode(', ', $found_banned) . '.'
		);

		// 4. Gutenberg structure: TOC, Quick Facts (5 items), >= 3 main H2s, FAQ (5 items + titleWrapper:p), Conclusion (SKILL.md 5.6 & 5.8).
		$has_toc = (false !== strpos($gutenberg_content, '[vm_table_of_content]'));
		$record_check($has_toc, 'Mục 5.8: Thiếu shortcode [vm_table_of_content].', 'Mục 5.8: TOC Shortcode', 'Thiếu', 'Có [vm_table_of_content]', 'Giữ nguyên cấu trúc JSON chuẩn để hệ thống render [vm_table_of_content].');

		$qf_count = count($normalized['quick_facts'] ?? array());
		$has_qf = (5 === $qf_count && false !== stripos($gutenberg_content, 'Quick Facts'));
		$record_check(
			$has_qf,
			sprintf('Mục 5.6 & 5.8: Quick Facts hiện có %d mục (bắt buộc đúng 5 mục).', $qf_count),
			'Mục 5.6: Quick Facts',
			sprintf('%d mục', $qf_count),
			'Đúng 5 mục',
			'Điều chỉnh mảng quick_facts có đúng 5 mục ngắn gọn.'
		);

		$sections = $normalized['sections'] ?? array();
		$record_check(
			count($sections) >= 3,
			sprintf('Mục 5.7 & 5.8: Hiện có %d H2 chính (tối thiểu 3 H2 chính).', count($sections)),
			'Mục 5.7 & 5.8: Số lượng H2 chính',
			sprintf('%d H2', count($sections)),
			'Tối thiểu 3 H2',
			'Bổ sung thêm mục H2 chính trong mảng sections để đạt tối thiểu 3-5 H2.'
		);

		$faqs = $normalized['faqs'] ?? array();
		$has_faq_block = (5 === count($faqs) && false !== strpos($gutenberg_content, 'wp:rank-math/faq-block') && false !== strpos($gutenberg_content, '"titleWrapper":"p"'));
		$record_check(
			$has_faq_block,
			sprintf('Mục 5.8: Rank Math FAQ Block hiện có %d câu hỏi hoặc thiếu "titleWrapper":"p" (bắt buộc đúng 5 FAQs).', count($faqs)),
			'Mục 5.8: FAQ Block',
			sprintf('%d FAQs', count($faqs)),
			'Đúng 5 FAQs',
			'Đảm bảo mảng faqs có đúng 5 cặp {question, answer} thực tế.'
		);

		$has_conclusion = ('' !== trim(wp_strip_all_tags((string) ($normalized['conclusion'] ?? ''))) && false !== stripos($gutenberg_content, 'Conclusion'));
		$record_check($has_conclusion, 'Mục 5.8: Thiếu mục H2 Conclusion hợp lệ.', 'Mục 5.8: Conclusion', 'Thiếu', 'Có Conclusion', 'Viết đoạn conclusion hoàn chỉnh (2-4 câu) ở cuối JSON.');

		// 5. GEO AI summary under every main H2: 2-3 complete sentences (target 40-65w, allowed 35-75w; fail only if missing, <25w / <2 sentences, or >85w / >=4 sentences), no outbound links (SKILL.md 5.2 & 5.7b).
		$geo_errors = array();
		foreach ($sections as $idx => $sec) {
			$sum_html = (string) ($sec['ai_summary'] ?? '');
			$sum_plain = trim(wp_strip_all_tags($sum_html));
			$sum_sents = $this->split_sentences_preserving_html($sum_html);
			$sum_words = str_word_count($sum_plain);
			$sec_label = (string) ($sec['heading'] ?? ('H2 #' . ($idx + 1)));
			$sent_count = count($sum_sents);
			if ('' === $sum_plain) {
				$geo_errors[] = sprintf('"%s" (H2 #%d) bị thiếu đoạn tóm tắt GEO', $sec_label, $idx + 1);
			} elseif ($sent_count < 2 || $sum_words < 25) {
				$geo_errors[] = sprintf('"%s" (H2 #%d) quá ngắn (%d câu, %d từ; cần 2-3 câu và khoảng 35-75 từ)', $sec_label, $idx + 1, $sent_count, $sum_words);
			} elseif ($sent_count >= 4 || $sum_words > 85) {
				$geo_errors[] = sprintf('"%s" (H2 #%d) quá dài lan man (%d câu, %d từ; giới hạn 2-3 câu và 35-75 từ)', $sec_label, $idx + 1, $sent_count, $sum_words);
			}
			if (false !== stripos($sum_html, 'wikipedia.org')) {
				$geo_errors[] = sprintf('%s đặt link Wikipedia trong đoạn GEO (cấm)', $sec_label);
			}
		}
		$record_check(
			empty($geo_errors),
			'Mục 5.2 (GEO): ' . implode('; ', $geo_errors) . '.',
			'Mục 5.2: GEO Summary dưới mỗi H2',
			implode('; ', $geo_errors),
			'2-3 câu hoàn chỉnh, 35-75 từ, không có link Wikipedia',
			'Điều chỉnh các đoạn ai_summary bị báo lỗi về đúng 2-3 câu ngắn gọn (40-65 từ), không chứa link Wikipedia.'
		);

		// 6. Table + USD pricing (SKILL.md 5.3).
		$table_count = 0;
		$table_in_first_non_pricing = false;
		foreach ($sections as $idx => $sec) {
			if (!empty($sec['table'])) {
				++$table_count;
				if (0 === $idx && false === stripos((string) ($sec['heading'] ?? ''), 'price') && false === stripos((string) ($sec['heading'] ?? ''), 'ticket') && false === stripos((string) ($sec['heading'] ?? ''), 'cost')) {
					$table_in_first_non_pricing = true;
				}
			}
		}
		$has_table = ($table_count >= 1 && false !== strpos($gutenberg_content, 'wp:table'));
		$record_check($has_table, 'Mục 5.3: Thiếu bảng biểu <!-- wp:table -->.', 'Mục 5.3: Bảng biểu', '0 bảng', 'Tối thiểu 1 bảng', 'Thêm 1 object table vào mục H2 Logistics/Pricing/Comparison.');
		$record_check(!$table_in_first_non_pricing, 'Mục 5.3: Bảng wp:table không được đặt ở Section 1 (trừ blog Ticket Price).', 'Mục 5.3: Vị trí bảng', 'Đang ở Section 1', 'Đặt ở H2 Logistics/Pricing/Comparison', 'Chuyển object table từ Section 1 sang H2 Logistics/Pricing/Comparison.');

		$has_usd = (1 === preg_match('/\$[0-9]+|\bUSD\b/i', wp_strip_all_tags($gutenberg_content)));
		$record_check($has_usd, 'Mục 5.3: Thiếu giá/chi phí tham khảo bằng đơn vị USD.', 'Mục 5.3: Đơn vị USD', 'Thiếu USD', 'Có cột/giá USD (vd $25 - $45 USD)', 'Thêm giá tham khảo bằng USD (ví dụ $25 - $45 USD) vào bảng so sánh.');

		// 7. Minimum 1,000 clean visible words (SKILL.md 5.7).
		$word_count = '' !== $gutenberg_content ? $this->count_clean_article_words($gutenberg_content) : 0;
		$words_needed = max(0, 1050 - $word_count);
		$record_check(
			$word_count >= 1000,
			sprintf('Mục 5.7: Tổng độ dài hiện đạt %d từ thực tế (bắt buộc tối thiểu 1.000 từ).', $word_count),
			'Mục 5.7: Tổng độ dài bài',
			sprintf('%d từ', $word_count),
			'Tối thiểu 1.000 từ (mục tiêu 1.050 - 1.250 từ)',
			sprintf('Bổ sung thêm khoảng %d từ bằng ví dụ thực tế cho khách du lịch ở các đoạn thân bài H2 và câu trả lời FAQ.', $words_needed)
		);

		// 8. Focus Keyword density 0.8% - 1.8% (SKILL.md 5.7b).
		if ('' !== $focus_kw && $word_count > 0) {
			$kw_hits = substr_count($clean_plain_all, strtolower($focus_kw));
			$kw_words = max(1, str_word_count($focus_kw));
			$density = (($kw_hits * $kw_words) / $word_count) * 100;
			$density_ok = ($density >= 0.8 && $density <= 1.8);
			$kw_target_range = $this->calculate_focus_keyword_target_range($focus_kw, $word_count);
			if ($density > 1.8) {
				$excess = max(1, (int) ceil($kw_hits - (($word_count * 0.016) / $kw_words)));
				$kw_fix = sprintf('Bớt %d lần xuất hiện Focus Keyword "%s" ở phần thân bài sao cho tự nhiên (thay bằng đại từ hoặc cụm đồng nghĩa), giữ nguyên câu đầu Overview.', $excess, $focus_kw);
			} else {
				$needed = max(1, (int) ceil((($word_count * 0.009) / $kw_words) - $kw_hits));
				$kw_fix = sprintf('Thêm %d lần Focus Keyword "%s" vào vị trí tự nhiên trong thân bài H2 hoặc câu trả lời FAQ.', $needed, $focus_kw);
			}
			$record_check(
				$density_ok,
				sprintf('Mục 5.7b: Mật độ Focus Keyword hiện %.2f%% (%d lần, bắt buộc 0.8%% - 1.8%%).', $density, $kw_hits),
				'Mục 5.7b: Mật độ Focus Keyword',
				sprintf('%.2f%% (%d lần)', $density, $kw_hits),
				sprintf('0.8%% - 1.8%% (%d - %d lần)', $kw_target_range['min'], $kw_target_range['max']),
				$kw_fix
			);
		}

		// 9. Links: 1-2 dofollow Wikipedia outbound links + internal links when verified URLs exist (SKILL.md 5.7b).
		$site_host = '' !== $site_url ? strtolower((string) wp_parse_url($site_url, PHP_URL_HOST)) : '';
		$wiki_dofollow = 0;
		$internal_cnt = 0;
		if (preg_match_all('#<a\b([^>]*href=["\']([^"\']+)["\'][^>]*)>#is', $gutenberg_content, $a_matches, PREG_SET_ORDER)) {
			foreach ($a_matches as $am) {
				$href = (string) $am[2];
				$a_host = strtolower((string) wp_parse_url($href, PHP_URL_HOST));
				$is_nf = (1 === preg_match('#\brel=["\'][^"\']*nofollow[^"\']*["\']#i', $am[1]));
				if ('' === $a_host || ('' !== $site_host && $a_host === $site_host)) {
					++$internal_cnt;
				} elseif (!$is_nf && false !== strpos($a_host, 'wikipedia.org')) {
					++$wiki_dofollow;
				}
			}
		}
		$record_check(
			$wiki_dofollow >= 1,
			'Mục 5.7b: Thiếu 1-2 outbound link dofollow tới Wikipedia (en.wikipedia.org) trong thân bài.',
			'Mục 5.7b: Outbound Link Wikipedia',
			sprintf('%d link', $wiki_dofollow),
			'1-2 link dofollow tới Wikipedia',
			'Chèn 1-2 thẻ <a href="https://en.wikipedia.org/wiki/..."> tự nhiên trong đoạn thân bài (không đặt trong ai_summary).'
		);
		if (!empty($item['verified_internal_links']) && '' !== $site_host && 0 === $internal_cnt) {
			$warnings[] = 'Gợi ý Mục 5.7b: Đã có danh sách URL nội bộ hợp lệ nhưng bài chưa chèn Internal Link về domain đích (khuyến khích bổ sung tự nhiên, không chặn xuất bản).';
		}

		// 10. SEO Meta completeness (SKILL.md 2).
		$meta_ok = ('' !== trim((string) ($seo_meta['rank_math_title'] ?? ''))
			&& '' !== trim((string) ($seo_meta['rank_math_description'] ?? ''))
			&& '' !== trim((string) ($seo_meta['rank_math_focus_keyword'] ?? '')));
		$record_check($meta_ok, 'Mục 2: Thiếu dữ liệu SEO Meta (rank_math_title / rank_math_description / rank_math_focus_keyword).');

		// 11. Blog Type Outline Compliance when explicitly selected (SKILL.md Section 7).
		$selected_blog_type = sanitize_key((string) ($item['blog_type'] ?? 'auto'));
		if ('' !== $selected_blog_type && 'auto' !== $selected_blog_type) {
			$min_h2_by_type = array(
				'destination_guide' => 4,
				'ticket_price' => 4,
				'food_guide' => 4,
				'event_guide' => 4,
				'weather_guide' => 5,
				'activities_guide' => 5,
				'other' => 4,
			);
			$req_h2 = $min_h2_by_type[$selected_blog_type] ?? 4;
			$record_check(
				count($sections) >= $req_h2,
				sprintf('Mục 7 (%s): Hiện có %d H2 chính (loại blog này yêu cầu tối thiểu %d H2 theo outline chuẩn).', $selected_blog_type, count($sections), $req_h2)
			);

			if ('weather_guide' === $selected_blog_type) {
				$has_temp_units = (1 === preg_match('/°\s*C\b|\bC\s*\//i', wp_strip_all_tags($gutenberg_content)) && 1 === preg_match('/°\s*F\b/i', wp_strip_all_tags($gutenberg_content)));
				$record_check($has_temp_units, 'Mục 7.5 (Weather Guide): Thiếu quy đổi đồng thời đơn vị nhiệt độ °C và °F theo quy tắc dữ liệu thời tiết.');
			} elseif ('food_guide' === $selected_blog_type) {
				$has_h3_places = (false !== stripos($gutenberg_content, '<h3'));
				$record_check($has_h3_places, 'Mục 7.3 (Food Guide): Thiếu các mục <h3> chi tiết từng quán ăn trong danh sách.');
			} elseif ('activities_guide' === $selected_blog_type) {
				$has_h3_groups = (false !== stripos($gutenberg_content, '<h3'));
				$record_check($has_h3_groups, 'Mục 7.6 (Activities Guide): Thiếu các mục <h3> phân nhóm khu vực / mùa / nhóm khách / lịch trình gợi ý.');
			} elseif ('event_guide' === $selected_blog_type) {
				$has_when = false;
				foreach ($sections as $sec) {
					if (1 === preg_match('/\b(when|date|dates|schedule|timing)\b/i', (string) ($sec['heading'] ?? ''))) {
						$has_when = true;
						break;
					}
				}
				$record_check($has_when, 'Mục 7.4 (Event Guide): Thiếu mục H2 trả lời thời điểm/lịch diễn ra sự kiện (When/Dates/Timing).');
			}
		}

		$score = $total_checks > 0 ? (int) round(($passed_checks / $total_checks) * 100) : 0;

		return array(
			'passed' => empty($violations),
			'score' => $score,
			'passed_checks' => $passed_checks,
			'total_checks' => $total_checks,
			'violations' => $violations,
			'violation_details' => $violation_details,
			'warnings' => $warnings,
		);
	}

	/**
	 * Assemble standardized top-to-bottom Gutenberg blocks for WordPress post_content.
	 *
	 * Order:
	 * 1. Overview (wp:paragraph)
	 * 2. [Drive overview image inserted later if available]
	 * 3. [vm_table_of_content] (wp:shortcode)
	 * 4. Quick Facts heading (wp:heading level 4)
	 * 5. Quick Facts list (wp:list + wp:list-item)
	 * 6. Main content sections (wp:heading level 2 -> [Drive image later] -> paragraphs/subsections/lists)
	 * 7. Frequently Asked Questions heading (wp:heading level 2)
	 * 8. Rank Math FAQ Block (titleWrapper: "p", 5 FAQs)
	 * 9. Conclusion heading (wp:heading level 2) + paragraph (wp:paragraph)
	 *
	 * @param array $structured Normalized article sections.
	 * @param array $item       Optional queue item context.
	 * @return string
	 */
	public function assemble_gutenberg_post_content(array $structured, array $item = array())
	{
		$blocks = array();

		// 1. Overview paragraph.
		$blocks[] = "<!-- wp:paragraph -->\n<p>" . $this->sanitize_inline_block_html($structured['overview'] ?? '') . "</p>\n<!-- /wp:paragraph -->";

		// 2. Shortcode Table of Contents (Overview Drive image will be inserted right before this block).
		$blocks[] = "<!-- wp:shortcode -->\n[vm_table_of_content]\n<!-- /wp:shortcode -->";

		// 3. Heading Quick Facts (h4).
		$blocks[] = "<!-- wp:heading {\"level\":4} -->\n<h4 class=\"wp-block-heading\">Quick Facts</h4>\n<!-- /wp:heading -->";

		// 4. Quick Facts List.
		$facts = !empty($structured['quick_facts']) && is_array($structured['quick_facts']) ? $structured['quick_facts'] : array();
		if (!empty($facts)) {
			$blocks[] = $this->build_gutenberg_list_block($facts);
		}

		// 5. Main content sections starting directly with numbered H2s -> GEO AI summary (40-60w) -> [Drive image inserted after AI summary per Option 2] -> body/table/H3.
		$sections = !empty($structured['sections']) && is_array($structured['sections']) ? $structured['sections'] : array();
		foreach ($sections as $sec) {
			$h2_text = $this->clean_plain_seo_text($sec['heading'] ?? '');
			$blocks[] = "<!-- wp:heading {\"level\":2} -->\n<h2 class=\"wp-block-heading\">" . esc_html($h2_text) . "</h2>\n<!-- /wp:heading -->";

			if (!empty($sec['ai_summary'])) {
				$blocks[] = "<!-- wp:paragraph -->\n<p>" . $this->sanitize_inline_block_html($sec['ai_summary']) . "</p>\n<!-- /wp:paragraph -->";
			}

			if (!empty($sec['paragraphs']) && is_array($sec['paragraphs'])) {
				foreach ($sec['paragraphs'] as $p) {
					$blocks[] = "<!-- wp:paragraph -->\n<p>" . $this->sanitize_inline_block_html($p) . "</p>\n<!-- /wp:paragraph -->";
				}
			}

			if (!empty($sec['table']) && is_array($sec['table'])) {
				$table_block = $this->build_gutenberg_table_block($sec['table']);
				if ('' !== $table_block) {
					$blocks[] = $table_block;
				}
			}

			if (!empty($sec['list']) && is_array($sec['list'])) {
				$blocks[] = $this->build_gutenberg_list_block($sec['list']);
			}

			if (!empty($sec['subsections']) && is_array($sec['subsections'])) {
				foreach ($sec['subsections'] as $sub) {
					$h3_text = $this->clean_plain_seo_text($sub['heading'] ?? '');
					$blocks[] = "<!-- wp:heading {\"level\":3} -->\n<h3 class=\"wp-block-heading\">" . esc_html($h3_text) . "</h3>\n<!-- /wp:heading -->";

					if (!empty($sub['paragraphs']) && is_array($sub['paragraphs'])) {
						foreach ($sub['paragraphs'] as $sp) {
							$blocks[] = "<!-- wp:paragraph -->\n<p>" . $this->sanitize_inline_block_html($sp) . "</p>\n<!-- /wp:paragraph -->";
						}
					}

					if (!empty($sub['list']) && is_array($sub['list'])) {
						$blocks[] = $this->build_gutenberg_list_block($sub['list']);
					}
				}
			}
		}

		$next_h2_num = count($sections) + 1;

		// 6. Numbered Frequently Asked Questions H2.
		$blocks[] = "<!-- wp:heading {\"level\":2} -->\n<h2 class=\"wp-block-heading\">" . esc_html($next_h2_num . '. Frequently Asked Questions') . "</h2>\n<!-- /wp:heading -->";

		// 7. Rank Math FAQ Block (titleWrapper = p, 5 FAQs).
		$faqs = !empty($structured['faqs']) && is_array($structured['faqs'])
			? $structured['faqs']
			: $this->build_fallback_faqs((string) ($item['focus_keyword'] ?? ''), $item);
		$blocks[] = $this->build_rank_math_faq_block($faqs);

		// 8. Numbered Conclusion H2 + Paragraphs.
		$blocks[] = "<!-- wp:heading {\"level\":2} -->\n<h2 class=\"wp-block-heading\">" . esc_html(($next_h2_num + 1) . '. Conclusion') . "</h2>\n<!-- /wp:heading -->";
		$conclusion_blocks = !empty($structured['conclusion_blocks']) && is_array($structured['conclusion_blocks'])
			? $structured['conclusion_blocks']
			: array((string) ($structured['conclusion'] ?? ''));
		foreach ($conclusion_blocks as $cp) {
			if ('' !== $this->clean_plain_seo_text($cp)) {
				$blocks[] = "<!-- wp:paragraph -->\n<p>" . $this->sanitize_inline_block_html($cp) . "</p>\n<!-- /wp:paragraph -->";
			}
		}

		return implode("\n\n", $blocks);
	}

	/**
	 * Render a valid WP 6.6+/7.x Gutenberg core/table block (with has-fixed-layout).
	 *
	 * @param array $table Normalized table { caption, headers, rows }.
	 * @return string
	 */
	private function build_gutenberg_table_block(array $table)
	{
		if (empty($table['headers']) || empty($table['rows'])) {
			return '';
		}

		$thead = '<thead><tr>';
		foreach ($table['headers'] as $th) {
			$thead .= '<th>' . esc_html($this->clean_plain_seo_text($th)) . '</th>';
		}
		$thead .= '</tr></thead>';

		$tbody = '<tbody>';
		foreach ($table['rows'] as $row) {
			$tbody .= '<tr>';
			foreach ($row as $td) {
				$tbody .= '<td>' . esc_html($this->clean_plain_seo_text($td)) . '</td>';
			}
			$tbody .= '</tr>';
		}
		$tbody .= '</tbody>';

		return "<!-- wp:table -->\n"
			. '<figure class="wp-block-table"><table class="has-fixed-layout">' . $thead . $tbody . "</table></figure>\n"
			. '<!-- /wp:table -->';
	}

	/**
	 * Render a valid WP 6+ Gutenberg unordered list block with wp:list-item children.
	 *
	 * @param array $items List item texts/inline HTML.
	 * @return string
	 */
	private function build_gutenberg_list_block(array $items)
	{
		$lis = array();
		foreach ($items as $item_html) {
			$clean = $this->sanitize_inline_block_html($item_html);
			if ('' !== trim(wp_strip_all_tags($clean))) {
				$lis[] = "<!-- wp:list-item -->\n<li>" . $clean . "</li>\n<!-- /wp:list-item -->";
			}
		}
		return "<!-- wp:list -->\n<ul class=\"wp-block-list\">" . implode('', $lis) . "</ul>\n<!-- /wp:list -->";
	}

	/**
	 * Build a canonical Rank Math FAQ Gutenberg block matching save.js & Rank Math schema requirements.
	 *
	 * @param array $faqs List of 5 FAQ entries { question, answer }.
	 * @return string
	 */
	private function build_rank_math_faq_block(array $faqs)
	{
		$questions_attrs = array();
		$items_html = '';

		foreach (array_slice(array_values($faqs), 0, 5) as $idx => $faq) {
			$q_text = $this->clean_plain_seo_text($faq['question'] ?? ($faq['title'] ?? ''));
			$a_text = $this->clean_plain_seo_text($faq['answer'] ?? ($faq['content'] ?? ''));
			if ('' === $q_text || '' === $a_text) {
				continue;
			}

			// Match KSES entity normalization so attribute strings stay synced with rendered HTML.
			$q_safe = esc_html($q_text);
			$a_safe = esc_html($a_text);

			$questions_attrs[] = array(
				'id' => 'faq-question-' . substr(md5($idx . '|' . $q_text), 0, 13),
				'title' => $q_safe,
				'content' => $a_safe,
				'visible' => true,
			);

			$items_html .= '<div class="rank-math-faq-item">'
				. '<p class="rank-math-question">' . $q_safe . '</p>'
				. '<div class="rank-math-answer">' . $a_safe . '</div>'
				. '</div>';
		}

		$attrs = array(
			'titleWrapper' => 'p',
			'questions' => $questions_attrs,
		);

		return '<!-- wp:rank-math/faq-block ' . $this->serialize_block_attrs($attrs) . " -->\n"
			. '<div class="wp-block-rank-math-faq-block">' . $items_html . "</div>\n"
			. '<!-- /wp:rank-math/faq-block -->';
	}

	/**
	 * Build a canonical Gutenberg core/image block from uploaded attachment metadata.
	 *
	 * @param array  $uploaded_media Uploaded media array { id, url }.
	 * @param string $alt            Image alt attribute.
	 * @return string
	 */
	private function build_gutenberg_image_block(array $uploaded_media, $alt)
	{
		$url = !empty($uploaded_media['url']) ? esc_url($uploaded_media['url']) : '';
		if ('' === $url) {
			return '';
		}

		$att_id = !empty($uploaded_media['id']) ? intval($uploaded_media['id']) : 0;
		$attrs = $att_id > 0
			? array('id' => $att_id, 'sizeSlug' => 'large', 'linkDestination' => 'none')
			: array('sizeSlug' => 'large', 'linkDestination' => 'none');
		$class = $att_id > 0 ? ' class="wp-image-' . $att_id . '"' : '';

		return "\n\n<!-- wp:image " . $this->serialize_block_attrs($attrs) . " -->\n"
			. '<figure class="wp-block-image size-large"><img src="' . $url . '" alt="' . esc_attr($alt) . '"' . $class . "/></figure>\n"
			. '<!-- /wp:image -->';
	}

	/**
	 * Encode Gutenberg block attributes using WordPress comment-safe escaping.
	 *
	 * @param array $attrs Block attributes.
	 * @return string
	 */
	private function serialize_block_attrs(array $attrs)
	{
		if (function_exists('serialize_block_attributes')) {
			return serialize_block_attributes($attrs);
		}

		$encoded = wp_json_encode($attrs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
		return strtr(
			(string) $encoded,
			array(
				'\\\\' => '\\u005c',
				'--' => '\\u002d\\u002d',
				'<' => '\\u003c',
				'>' => '\\u003e',
				'&' => '\\u0026',
				'\\"' => '\\u0022',
			)
		);
	}

	/**
	 * Allow clean inline formatting inside paragraph/list Gutenberg blocks without block wrapper tags.
	 *
	 * @param string $html Inline text or simple anchor/strong HTML.
	 * @return string
	 */
	private function sanitize_inline_block_html($html)
	{
		$str = trim((string) preg_replace('#^\s*<(?:p|li)\b[^>]*>|</(?:p|li)>\s*$#i', '', (string) $html));
		return trim(
			wp_kses(
				$str,
				array(
					'a' => array(
						'href' => true,
						'title' => true,
						'target' => true,
						'rel' => true,
					),
					'strong' => array(),
					'b' => array(),
					'em' => array(),
					'i' => array(),
				)
			)
		);
	}

	/**
	 * Check whether an H2 heading belongs to non-main boilerplate sections excluded from Drive image slots.
	 *
	 * @param string $heading_text Clean H2 text.
	 * @return bool
	 */
	private function is_non_main_drive_h2($heading_text)
	{
		$pure = strtolower(trim((string) preg_replace('/^\d+\.\s*/', '', wp_strip_all_tags((string) $heading_text))));
		if ('' === $pure) {
			return true;
		}
		if ('quick facts' === $pure || 0 === strpos($pure, 'quick facts')) {
			return true;
		}
		if ('frequently asked questions' === $pure || 0 === strpos($pure, 'frequently asked questions') || 'faq' === $pure || 'faqs' === $pure) {
			return true;
		}
		if ('conclusion' === $pure || 0 === strpos($pure, 'conclusion')) {
			return true;
		}
		return false;
	}

	/**
	 * Decode HTML entities cleanly to plain text (e.g., &amp; -> &) for SEO meta and Schema.
	 *
	 * @param string $text Raw text.
	 * @return string
	 */
	private function clean_plain_seo_text($text)
	{
		$stripped = wp_strip_all_tags((string) $text);
		$decoded = html_entity_decode($stripped, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		return trim(sanitize_text_field($decoded));
	}

	/**
	 * Ensure auto-generated Meta Description fits cleanly within ~158 chars (~920px) at word boundary.
	 *
	 * @param string $raw_text Plain text source.
	 * @param string $focus_kw Focus keyword context.
	 * @return string
	 */
	private function fit_meta_description($raw_text, $focus_kw)
	{
		$clean = $this->clean_plain_seo_text($raw_text);
		$clean = (string) preg_replace('/\s+/', ' ', $clean);
		if ('' === $clean) {
			$clean = sprintf('Practical guide to %s for Vietnam travelers: Quick Facts, tips, and FAQs.', $focus_kw);
		}
		if (mb_strlen($clean, 'UTF-8') <= 158) {
			return $clean;
		}
		$cut = mb_substr($clean, 0, 155, 'UTF-8');
		$last_spc = mb_strrpos($cut, ' ', 0, 'UTF-8');
		if (false !== $last_spc && $last_spc > 100) {
			$cut = mb_substr($cut, 0, $last_spc, 'UTF-8');
		}
		return rtrim($cut, ".,;:- ") . '...';
	}

	/**
	 * Automatically detect Search Intent from top SERP results (via SEO_Web_SERP_Lookup) or keyword signals.
	 *
	 * @param array  $item       Queue item.
	 * @param string $target_url Target website URL.
	 * @return array { intent: string, source: string, serp_context: string }
	 */
	public function detect_search_intent_from_serp(array $item, $target_url = '')
	{
		$focus_kw = trim((string) (!empty($item['focus_keyword']) ? $item['focus_keyword'] : ($item['title'] ?? '')));
		$sec_kws = trim((string) ($item['secondary_keywords'] ?? ''));
		$title = trim((string) ($item['title'] ?? ''));

		$serp_texts = array();
		$serp_context = '';
		$source = 'keyword_signals';

		if ('' !== $focus_kw && class_exists('SEO_Web_SERP_Lookup')) {
			$serp = SEO_Web_SERP_Lookup::lookup($focus_kw, $target_url);
			if (is_array($serp) && 'fetched' === ($serp['status'] ?? '') && !empty($serp['results'])) {
				$source = 'serp';
				$angles = array();
				foreach (array_slice($serp['results'], 0, 5) as $res) {
					$r_title = sanitize_text_field((string) ($res['title'] ?? ''));
					$r_snippet = sanitize_text_field((string) ($res['snippet'] ?? ''));
					if ('' !== $r_title) {
						$serp_texts[] = $r_title . ' ' . $r_snippet;
						$angles[] = '- ' . $r_title;
					}
				}
				if (!empty($angles)) {
					$serp_context = "Top SERP topic angles (for intent reference only, do NOT mention external website names):\n" . implode("\n", $angles);
				}
			}
		}

		$corpus = mb_strtolower(trim(implode(' ', $serp_texts) . ' ' . $focus_kw . ' ' . $sec_kws . ' ' . $title), 'UTF-8');
		$intent = 'Informational';

		if (preg_match('/\b(book|booking|ticket|tickets|buy|order|reserve|reservation|package|deal|discount|price|prices|cost|fee|tour)\b/u', $corpus)) {
			$intent = 'Transactional';
		} elseif (preg_match('/\b(best|top|review|reviews|compare|comparison|vs|worth it|alternative|alternatives|recommended)\b/u', $corpus)) {
			$intent = 'Commercial';
		} elseif (preg_match('/\b(official|login|website|address|contact|map|hours)\b/u', $corpus)) {
			$intent = 'Navigational';
		}

		return array(
			'intent' => $intent,
			'source' => $source,
			'serp_context' => $serp_context,
		);
	}

	/**
	 * Fetch, match, and upload 1 featured image + 1 overview image + 1 image per main <h2> from Google Drive (graceful fallback on error).
	 *
	 * Slot formula: 1 Featured + 1 Overview (right before [vm_table_of_content]) + N main content <h2> sections
	 * (strictly excluding Quick Facts, Frequently Asked Questions, and Conclusion).
	 *
	 * @param int   $web_id    Website ID.
	 * @param array $item      Queue item.
	 * @param array $settings  Blog settings.
	 * @param array $generated Generated post payload.
	 * @param array $override  Optional unsaved form overrides.
	 * @return array { payload: array, warnings: string[] }
	 */
	public function attach_drive_images_to_payload($web_id, array $item, array $settings, array $generated, array $override = array())
	{
		$folder_id = trim((string) ($settings['drive_folder_id'] ?? ''));
		if ('' === $folder_id || !$this->drive) {
			return array(
				'payload' => $generated,
				'warnings' => array(),
			);
		}

		$focus_kw = $this->clean_plain_seo_text(!empty($item['focus_keyword']) ? $item['focus_keyword'] : ($item['title'] ?? ''));
		$cluster = $this->clean_plain_seo_text($item['topic_cluster'] ?? '');
		$content = (string) ($generated['content'] ?? '');

		$h2_pattern = '#(?:<!--\s*wp:heading(?:\s+\{[^}]*\})?\s*-->\s*<h2\b[^>]*>(.*?)</h2>\s*<!--\s*/wp:heading\s*-->(?:\s*<!--\s*wp:paragraph(?:\s+\{[^}]*\})?\s*-->\s*<p\b[^>]*>.*?</p>\s*<!--\s*/wp:paragraph\s*-->)?|<h2\b[^>]*>(.*?)</h2>(?:\s*<p\b[^>]*>.*?</p>)?)#is';
		preg_match_all($h2_pattern, $content, $h2_matches, PREG_SET_ORDER);

		$slots = array();
		$alt_map = array();

		$slots[] = array(
			'key' => 'featured',
			'query' => trim($focus_kw . ' ' . $cluster),
			'alt' => $focus_kw,
		);
		$alt_map['featured'] = $focus_kw;

		$overview_alt = '' !== $cluster ? trim($focus_kw . ' - ' . $cluster) : $focus_kw;
		$slots[] = array(
			'key' => 'overview',
			'query' => trim($focus_kw . ' overview ' . $cluster),
			'alt' => $overview_alt,
		);
		$alt_map['overview'] = $overview_alt;

		foreach ($h2_matches as $idx => $m) {
			$h2_inner = '' !== (string) ($m[1] ?? '') ? $m[1] : ($m[2] ?? '');
			$h2_raw = trim(wp_strip_all_tags((string) $h2_inner));
			$h2_pure = trim((string) preg_replace('/^\d+\.\s*/', '', $h2_raw));
			if ($this->is_non_main_drive_h2($h2_pure)) {
				continue;
			}

			$alt = ('' !== $focus_kw && false === stripos($h2_pure, $focus_kw))
				? trim($h2_pure . ' - ' . $focus_kw)
				: $h2_pure;
			$skey = 'h2_' . $idx;
			$alt_map[$skey] = $alt;
			$slots[] = array(
				'key' => $skey,
				'query' => trim($h2_pure . ' ' . $focus_kw),
				'alt' => $alt,
				'h2_index' => $idx,
			);
		}

		$max_images = intval($settings['drive_max_images'] ?? 6);
		if ($max_images > 0 && count($slots) > $max_images) {
			$slots = array_slice($slots, 0, $max_images);
		}

		$pick_res = $this->drive->pick_images_for_slots($web_id, $folder_id, $slots, !empty($settings['drive_allow_reuse']));
		if (is_wp_error($pick_res)) {
			return array(
				'payload' => $generated,
				'warnings' => array('Google Drive: ' . $pick_res->get_error_message()),
			);
		}

		$warnings = is_array($pick_res['warnings'] ?? null) ? $pick_res['warnings'] : array();
		$picked = is_array($pick_res['picked'] ?? null) ? $pick_res['picked'] : array();
		$overview_insert = '';
		$body_inserts = array();
		$used_ids = array();

		foreach ($picked as $skey => $file) {
			$tmp = $this->drive->download_file_to_temp($file['id']);
			if (is_wp_error($tmp)) {
				$warnings[] = $tmp->get_error_message();
				continue;
			}

			$alt = $alt_map[$skey] ?? $focus_kw;
			$up = $this->publisher->upload_media($web_id, $tmp, $file['name'], $file['mime_type'], $alt, $override);
			@unlink($tmp);

			if (is_wp_error($up)) {
				$warnings[] = 'Upload ảnh (' . $file['name'] . '): ' . $up->get_error_message();
				continue;
			}

			$used_ids[] = $file['id'];
			if ('featured' === $skey) {
				$generated['featured_media'] = (int) $up['id'];
			} elseif ('overview' === $skey && !empty($up['url'])) {
				$overview_insert = $this->build_gutenberg_image_block($up, $alt);
			} elseif (0 === strpos($skey, 'h2_') && !empty($up['url'])) {
				$h2_idx = intval(substr($skey, 3));
				$body_inserts[$h2_idx] = $this->build_gutenberg_image_block($up, $alt);
			}
		}

		if (!empty($used_ids)) {
			$this->drive->mark_files_used($web_id, $used_ids);
		}

		if ('' !== $overview_insert) {
			if (1 === preg_match('#<!--\s*wp:shortcode\s*-->#i', $content)) {
				$content = (string) preg_replace(
					'#(\s*)(<!--\s*wp:shortcode\s*-->)#i',
					$overview_insert . "\n\n$2",
					$content,
					1
				);
			} else {
				$content = (string) preg_replace(
					'#(<!--\s*/wp:paragraph\s*-->|</p>)#i',
					'$1' . $overview_insert,
					$content,
					1
				);
			}
		}

		if (!empty($body_inserts)) {
			$counter = 0;
			$content = (string) preg_replace_callback(
				$h2_pattern,
				function ($match) use (&$counter, $body_inserts) {
					$out = $match[0];
					if (isset($body_inserts[$counter])) {
						$out .= $body_inserts[$counter];
					}
					++$counter;
					return $out;
				},
				$content
			);
		}

		$generated['content'] = $content;

		return array(
			'payload' => $generated,
			'warnings' => $warnings,
		);
	}

	/**
	 * Build System + User prompts from website settings + queue item using single source of truth.
	 *
	 * @param array $item     Queue item.
	 * @param array $settings Blog settings.
	 * @return array { system: string, user: string }
	 */
	/**
	 * Parse comma-separated secondary keywords cleanly, deduplicated and trimmed.
	 *
	 * @param string $raw_sec_kws Raw comma-separated keywords string.
	 * @return string[]
	 */
	public function parse_secondary_keywords_list($raw_sec_kws)
	{
		$raw = trim((string) $raw_sec_kws);
		if ('' === $raw) {
			return array();
		}
		$parts = explode(',', $raw);
		$seen = array();
		$out = array();
		foreach ($parts as $p) {
			$clean = $this->clean_plain_seo_text($p);
			$key = strtolower($clean);
			if ('' !== $clean && !isset($seen[$key])) {
				$seen[$key] = true;
				$out[] = $clean;
			}
		}
		return $out;
	}

	/**
	 * Build System + User prompts from website settings + queue item using single source of truth.
	 *
	 * @param array $item     Queue item.
	 * @param array $settings Blog settings.
	 * @return array { system: string, user: string }
	 */
	public function build_prompts(array $item, array $settings)
	{
		$audience = SEO_Web_Blog_Settings::DEFAULT_TARGET_AUDIENCE . ' (International travelers preparing to visit Vietnam)';
		$editorial_rules = !empty($settings['seo_rules'])
			? (string) $settings['seo_rules']
			: (method_exists('SEO_Web_Blog_Settings', 'get_mandatory_blog_rules') && !is_wp_error(SEO_Web_Blog_Settings::get_mandatory_blog_rules())
				? SEO_Web_Blog_Settings::get_mandatory_blog_rules()
				: SEO_Web_Blog_Settings::get_default_editorial_rules());
		$language = 'English';
		$focus_kw = !empty($item['focus_keyword']) ? (string) $item['focus_keyword'] : (string) ($item['title'] ?? '');
		$lp_url = trim((string) ($item['related_landing_page'] ?? ''));
		$web_id = intval($item['web_id'] ?? 0);
		$site_notes = $web_id > 0 && function_exists('get_post_meta') ? trim((string) get_post_meta($web_id, '_seo_web_notes', true)) : '';
		$sec_kw_list = $this->parse_secondary_keywords_list($item['secondary_keywords'] ?? '');
		$editorial_notes = trim((string) ($item['notes'] ?? ''));
		$kw_range = $this->calculate_focus_keyword_target_range($focus_kw, 1100);
		$blog_type = sanitize_key((string) ($item['blog_type'] ?? 'auto'));
		$blog_type_prompt_block = '';
		if ('' !== $blog_type && 'auto' !== $blog_type && class_exists('SEO_Web_Blog_Settings') && method_exists('SEO_Web_Blog_Settings', 'get_skill_blog_type_definition')) {
			$bt_def = SEO_Web_Blog_Settings::get_skill_blog_type_definition($blog_type);
			if (!empty($bt_def['outline_markdown'])) {
				$blog_type_prompt_block = sprintf(
					"\nSelected Blog Type (MANDATORY - Section %s: %s):\nFollow this exact Section 7 outline, H2 sequence, table placement, and Quick Facts set (do NOT invent a different structure):\n%s\n",
					(string) ($bt_def['section'] ?? '7'),
					(string) ($bt_def['english_name'] ?? $blog_type),
					(string) $bt_def['outline_markdown']
				);
			}
		}

		$sec_kw_instruction = !empty($sec_kw_list)
			? sprintf(
				"Secondary Keywords (comma-separated list): %s.\nIntegrate relevant secondary keywords naturally and selectively across H2/H3 headings, paragraphs, the comparison table, or FAQs where contextually helpful - never keyword-stuff.",
				implode(', ', $sec_kw_list)
			)
			: 'Secondary Keywords: None (focus cleanly on the Focus Keyword and natural semantic synonyms).';

		$verified_links_list = !empty($item['verified_internal_links']) && is_array($item['verified_internal_links'])
			? $item['verified_internal_links']
			: array();
		if (empty($verified_links_list) && '' !== $lp_url) {
			$verified_links_list[] = array('url' => $lp_url, 'label' => $focus_kw);
		}
		$internal_links_text = 'None';
		if (!empty($verified_links_list)) {
			$link_lines = array();
			foreach ($verified_links_list as $lnk) {
				$link_lines[] = '- ' . ($lnk['url'] ?? '') . (!empty($lnk['label']) ? ' (' . $lnk['label'] . ')' : '');
			}
			$internal_links_text = implode("\n", $link_lines);
		}

		$editorial_mode_instruction = '' !== $editorial_notes
			? sprintf(
				"Mandatory Editorial Notes (follow closely and prioritize these user directions):\n%s",
				$editorial_notes
			)
			: 'Autonomous Research & Context Mode (Editorial Notes empty): Synthesize verified, practical travel knowledge anchored to the Focus Keyword, Secondary Keywords, Search Intent, SERP context, and Vietnam site realities (use VND consistently or pair USD equivalents cleanly when helpful; never fabricate numbers or unverified claims).';

		$kw_instruction = sprintf(
			"- Rank Math Optimization & Links: For Focus Keyword \"%s\" (%d word(s)), include it %d - %d times naturally across the ~1,100-word article to hit 0.8%% - 1.8%% density: 1 time in the first sentence of Overview, 1-2 times in main H2 headings or body paragraphs, and 1-2 times in FAQ answers (no keyword stuffing). All proper noun anchor texts MUST be Title Case. Include 1-2 natural internal <a href=\"...\"> links from the verified site URLs below when relevant AND 1-2 dofollow outbound <a href=\"https://en.wikipedia.org/wiki/...\"> links inside body paragraphs (NEVER inside GEO summary blocks).\n",
			$focus_kw,
			$kw_range['kw_words'],
			$kw_range['min'],
			$kw_range['max']
		);

		$system = sprintf(
			"You are an experienced travel content writer and SEO editor.\n"
			. "Write strictly in %s for: %s.\n\n"
			. "Mandatory SEO, GEO, E-E-A-T & Editorial Rules:\n%s\n\n"
			. "Mandatory Output Format:\n"
			. "Return ONLY a single valid JSON object (no markdown fences, no commentary) with this exact structure:\n"
			. "{\n"
			. "  \"overview\": \"Exactly 2 to 3 direct opening sentences containing the Focus Keyword and leading immediately with concrete facts from Editorial Notes (location, best timing, access, standout highlight, or direct answer) - ZERO fluff or filler openers.\",\n"
			. "  \"quick_facts\": [\"Label: concise factual highlight...\", \"4 to 6 helpful quick-reference points\"],\n"
			. "  \"sections\": [\n"
			. "    {\n"
			. "      \"heading\": \"1. Numbered Main Section Title (do NOT include Quick Facts, FAQ, or Conclusion here)\",\n"
			. "      \"ai_summary\": \"MANDATORY 40-60 word direct GEO summary answering this H2 topic cleanly for AI Search citation.\",\n"
			. "      \"paragraphs\": [\"Short practical paragraph (2-4 sentences, ~40-70 words for 3-4 mobile lines) with real traveler examples.\"],\n"
			. "      \"table\": {\"caption\": \"Short caption\", \"headers\": [\"Col 1\", \"Col 2\", \"Col 3\"], \"rows\": [[\"Row 1\", \"Verified detail\", \"Practical takeaway\"]]},\n"
			. "      \"subsections\": [\n"
			. "        {\"heading\": \"1.1. Subsection Title\", \"paragraphs\": [\"Short 2-4 sentence paragraph (max ~4 mobile lines).\"], \"list\": [\"Optional concise bullet point\"]}\n"
			. "      ],\n"
			. "      \"list\": [\"Optional bullet items\"]\n"
			. "    }\n"
			. "  ],\n"
			. "  \"faqs\": [\n"
			. "    {\"question\": \"Question 1?\", \"answer\": \"Clear practical answer (2-3 sentences).\"}\n"
			. "  ],\n"
			. "  \"conclusion\": \"Closing paragraph (2-4 sentences) with natural CTA tailored to Vietnam travelers (may link verified related landing page HTML if provided).\"\n"
			. "}\n\n"
			. "Strict Content & Structural Standards:\n"
			. "- Target Length: MINIMUM 1,000 visible words total; SAFE TARGET is 1,050 - 1,250 visible words (avoid stopping at 950-990 words) by adding concrete, practical traveler examples in body paragraphs and FAQ answers (Overview ~45-65w, Quick Facts ~50-80w, 3-5 main H2 sections ~750-900w total, 5 FAQs ~150-210w, Conclusion ~45-75w). Exceeding 1,250 words is acceptable when adding genuinely useful tables or verified details - never pad with fluff.\n"
			. "- Formatting Hygiene: Always use standard ASCII hyphen '-' instead of em-dash or en-dash in prose. Use digits for time, distance, and measurements (e.g., 20-25 minutes, 10 meters, 45 km). Format local Vietnamese names as \"locally known in Vietnamese as [Name]\" (NEVER \"scientifically known as\").\n"
			. "- Voice, Anti-Cliche & Eco-Compliance: Write like an experienced travel editor speaking naturally with the reader. STRICTLY BAN AI cliches (\"Many travelers wonder\", \"seasoned travelers\", \"In today's fast-paced world\", \"Look no further\", \"Whether you're\", \"Delve into\", \"Have you ever wondered\", \"nestled within\", \"pristine tropical gem\", \"slice of paradise\", \"unforgettable glimpse\", \"In conclusion\"). Strictly FORBID recommending \"fish feeding\" or touching/standing on coral reefs.\n"
			. "%s"
			. "- Overview: Go straight to the point in the first 3 sentences using the Focus Keyword and concrete facts from Editorial Notes (location, timing, access, highlight, or direct answer). Strictly BAN filler/cliche openers like \"If you are dreaming...\", \"In this guide, we will explore...\", \"In this comprehensive guide...\", \"Have you ever wondered...\", or \"Planning X does not have to feel overwhelming...\".\n"
			. "- GEO AI Summaries: Every main H2 section MUST have an \"ai_summary\" containing 2-3 short, complete, self-contained sentences (around 40-65 words) giving a direct answer to the H2 heading.\n"
			. "- Table Placement & USD Pricing: Place the \"table\" object ONLY inside the Logistics, Pricing, or Comparison H2 section (NEVER in Section 1). The table MUST include at least one quantitative USD column (e.g., Est. Cost (USD) such as \$25 - \$45 USD, optionally paired with VND); if exact prices are absent from Editorial Notes, provide realistic estimated market ranges clearly labeled as estimated.\n"
			. "- Mobile Readability: Keep EVERY paragraph short (2-4 sentences, ~3-4 lines on mobile screens).\n"
			. "- Include 3 to 5 numbered main sections (\"1. ...\", \"2. ...\", \"3. ...\"), never put Quick Facts, FAQ, or Conclusion inside \"sections\".\n"
			. "- Provide EXACTLY 5 high-value, realistic traveler FAQs in \"faqs\".\n"
			. "- Never include raw <h1>, [vm_table_of_content], or Gutenberg comments inside JSON strings.\n"
			. "- Do not mention external third-party website names in the body; include verified internal links when provided.\n"
			. '- Keep Rank Math SEO title <= 60 chars / <= 580px and Meta description <= 920px.',
			$language,
			$audience,
			$editorial_rules,
			$kw_instruction
		);

		$user = sprintf(
			"Write a complete SEO article in %s for the title: \"%s\".\n"
			. "Focus Keyword: %s.\n"
			. "%s\n"
			. "Search Intent (auto-detected): %s.\n"
			. "Topic Cluster: %s.\n"
			. "Content Type: %s.\n"
			. "%s"
			. "Verified Internal Links Pool (from target site - pick 1 - 2 naturally if relevant):\n%s\n"
			. "Target Audience: %s.\n"
			. "Site Facts & Currency Guidance: %s\n"
			. "%s\n"
			. "%s\n"
			. "Apply all SEO & Editorial Rules:\n%s",
			$language,
			(string) ($item['title'] ?? ''),
			$focus_kw,
			$sec_kw_instruction,
			(string) ($item['search_intent'] ?? 'Informational'),
			(string) ($item['topic_cluster'] ?? ''),
			(string) (!empty($item['content_type']) ? $item['content_type'] : 'blog'),
			$blog_type_prompt_block,
			$internal_links_text,
			$audience,
			'' !== $site_notes ? $site_notes : 'Use VND consistently for Vietnam prices if verified facts exist (otherwise focus on verified qualitative logistics; never fabricate numbers).',
			$editorial_mode_instruction,
			!empty($item['serp_context']) ? "\n" . $item['serp_context'] . "\n" : '',
			$editorial_rules
		);

		return array(
			'system' => $system,
			'user' => $user,
		);
	}

	/**
	 * AJAX handler: manually push a single Blog Queue item immediately.
	 *
	 * @return void
	 */
	public function ajax_push_item()
	{
		check_ajax_referer('seo_web_admin_nonce', 'nonce');

		if (!current_user_can('manage_options')) {
			wp_send_json_error(array('message' => __('Bạn không có đủ quyền thực hiện thao tác này.', 'seo-web')), 403);
		}

		$item_id = isset($_POST['item_id']) ? intval($_POST['item_id']) : 0;
		$override = wp_unslash($_POST);
		$res = $this->process_queue_item($item_id, 'manual', $override);
		if (is_wp_error($res)) {
			wp_send_json_error(array('message' => $res->get_error_message()));
		}

		wp_send_json_success($res);
	}

	/**
	 * AJAX handler: run a test publish for 1 pending item from Blog Queue.
	 *
	 * @return void
	 */
	public function ajax_run_test()
	{
		check_ajax_referer('seo_web_admin_nonce', 'nonce');

		if (!current_user_can('manage_options')) {
			wp_send_json_error(array('message' => __('Bạn không có đủ quyền thực hiện thao tác này.', 'seo-web')), 403);
		}

		$web_id = isset($_POST['web_id']) ? intval($_POST['web_id']) : 0;
		if (!$web_id) {
			wp_send_json_error(array('message' => __('Thiếu web_id hợp lệ.', 'seo-web')));
		}

		$items = $this->queue->get_items($web_id, array('status' => 'idea', 'sort' => 'priority'));
		if (empty($items)) {
			$items = $this->queue->get_items($web_id, array('status' => 'writing', 'sort' => 'priority'));
		}
		if (empty($items)) {
			wp_send_json_error(array('message' => __('Chưa có bài viết nào ở trạng thái "Ý tưởng" hoặc "Đang biên soạn" trong Blog Queue để chạy thử.', 'seo-web')));
		}

		$override = wp_unslash($_POST);
		$res = $this->process_queue_item((int) $items[0]['id'], 'manual_test', $override);
		if (is_wp_error($res)) {
			wp_send_json_error(array('message' => $res->get_error_message()));
		}

		wp_send_json_success($res);
	}

	/**
	 * Suggest 3 SEO Meta Title & Meta Description pairs from Focus Keyword, Cluster, SERP, GSC/GA4, and Google Trends.
	 *
	 * @param int   $web_id Website post ID.
	 * @param array $input  Input fields (focus_keyword, secondary_keywords, topic_cluster).
	 * @return array|WP_Error
	 */
	public function suggest_seo_meta($web_id, array $input, array $meta_cfg = null)
	{
		if (null === $meta_cfg) {
			$meta_cfg = method_exists($this->settings, 'get_verified_gemini_meta_config')
				? $this->settings->get_verified_gemini_meta_config($web_id)
				: new WP_Error('missing_gemini_meta_helper', __('Thiếu phương thức đọc SEO-META-SKILL.md & cấu hình Gemini.', 'seo-web'));
			if (is_wp_error($meta_cfg)) {
				return $meta_cfg;
			}
		}

		$focus_kw = sanitize_text_field(trim((string) ($input['focus_keyword'] ?? '')));
		$sec_kws = sanitize_text_field(trim((string) ($input['secondary_keywords'] ?? '')));
		$cluster = sanitize_text_field(trim((string) ($input['topic_cluster'] ?? '')));
		$blog_type = sanitize_key((string) ($input['blog_type'] ?? 'auto'));
		$title = sanitize_text_field(trim((string) ($input['title'] ?? '')));
		$notes = sanitize_textarea_field(trim((string) ($input['notes'] ?? '')));

		if ('' === $focus_kw) {
			return new WP_Error('missing_focus_keyword', __('Vui lòng nhập Focus Keyword trước khi tạo gợi ý Meta Title & Description.', 'seo-web'));
		}

		$settings = $this->settings->get_settings($web_id);
		$target_url = (string) ($settings['target_site_url'] ?? '');

		// 1. Top SERP + Intent.
		$intent_info = $this->detect_search_intent_from_serp(
			array(
				'focus_keyword' => $focus_kw,
				'secondary_keywords' => $sec_kws,
				'title' => '' !== $title ? $title : $cluster,
			),
			$target_url
		);
		$serp_status = ('serp' === $intent_info['source'])
			? sprintf(__('SERP API: Đã phân tích Top SERP (Intent: %s)', 'seo-web'), $intent_info['intent'])
			: sprintf(__('SERP API: Chưa cấu hình provider (suy luận Intent từ từ khóa: %s)', 'seo-web'), $intent_info['intent']);

		// 2. GSC + GA4 cache.
		$gsc_ga = $this->collect_gsc_ga_signals($web_id, $focus_kw, $cluster);
		$gsc_status = $gsc_ga['has_data']
			? sprintf(__('GSC/GA4: Đã đọc %d tín hiệu liên quan từ cache (%d ngày)', 'seo-web'), count($gsc_ga['related_queries']) + count($gsc_ga['related_pages']), $gsc_ga['days'])
			: __('GSC/GA4: Chưa có dữ liệu cache (hãy mở Tab SEO để đồng bộ)', 'seo-web');

		// 3. Google Trends hook + GSC movers_up fallback.
		$trends_data = apply_filters('seo_web_google_trends_lookup', null, $focus_kw, $cluster);
		$trends_status = '';
		$trends_notes = '';
		if (!empty($trends_data) && !is_wp_error($trends_data)) {
			$trends_status = __('Google Trends: Đã lấy dữ liệu xu hướng từ provider', 'seo-web');
			$trends_notes = is_string($trends_data) ? sanitize_text_field($trends_data) : wp_json_encode($trends_data);
		} else {
			if (!empty($gsc_ga['movers_up'])) {
				$trends_status = __('Google Trends: Chưa gắn provider ngoài — đang kết hợp tín hiệu tăng trưởng GSC', 'seo-web');
				$trends_notes = 'Trending GSC queries: ' . implode(', ', array_slice($gsc_ga['movers_up'], 0, 4));
			} else {
				$trends_status = __('Google Trends: Chưa gắn provider ngoài (hook seo_web_google_trends_lookup)', 'seo-web');
			}
		}

		// 4. Strict Gemini + SEO-META-SKILL.md generation (fail-fast, no static fallback).
		$ai_res = $this->call_gemini_for_meta_suggestions(
			$meta_cfg,
			array(
				'focus_keyword' => $focus_kw,
				'secondary_keywords' => $sec_kws,
				'topic_cluster' => $cluster,
				'blog_type' => $blog_type,
				'title' => $title,
				'notes' => $notes,
				'target_site_url' => $target_url,
				'intent' => $intent_info['intent'],
				'serp_context' => $intent_info['serp_context'],
				'gsc_ga' => $gsc_ga,
				'trends_notes' => $trends_notes,
			)
		);
		if (is_wp_error($ai_res)) {
			return $ai_res;
		}
		if (empty($ai_res['suggestions'])) {
			return new WP_Error('empty_gemini_meta_suggestions', __('Gemini không trả về phương án Meta Title & Description hợp lệ nào.', 'seo-web'));
		}

		return array(
			'mode' => 'ai',
			'intent' => $intent_info['intent'],
			'blog_type' => $ai_res['blog_type'] ?? '',
			'suggestions' => $ai_res['suggestions'],
			'sources' => array(
				sprintf(__('AI & Quy chuẩn: Gemini (%s) + SEO-META-SKILL.md', 'seo-web'), $ai_res['model_used'] ?? $meta_cfg['model']),
				$serp_status,
				$gsc_status,
				$trends_status,
			),
		);
	}

	/**
	 * Extract related GSC queries, movers_up, and GA4 page signals from cached Analytics transient.
	 *
	 * @param int    $web_id   Website ID.
	 * @param string $focus_kw Focus keyword.
	 * @param string $cluster  Topic cluster.
	 * @return array
	 */
	private function collect_gsc_ga_signals($web_id, $focus_kw, $cluster)
	{
		$analytics = null;
		$used_days = 28;
		foreach (array(28, 7, 90) as $d) {
			$cached = get_transient(sprintf('seo_web_analytics_%d_%d', intval($web_id), $d));
			if (is_array($cached)) {
				$analytics = $cached;
				$used_days = $d;
				break;
			}
		}

		if (!is_array($analytics)) {
			return array(
				'has_data' => false,
				'days' => 0,
				'related_queries' => array(),
				'related_pages' => array(),
				'movers_up' => array(),
			);
		}

		$needle_parts = array_filter(
			preg_split('/\s+/', mb_strtolower(trim($focus_kw . ' ' . $cluster), 'UTF-8')),
			function ($w) {
				return mb_strlen($w, 'UTF-8') >= 3;
			}
		);

		$related_queries = array();
		foreach (($analytics['query_pages'] ?? array()) as $qp) {
			$q = (string) ($qp['query'] ?? '');
			if ('' === $q) {
				continue;
			}
			$qlc = mb_strtolower($q, 'UTF-8');
			foreach ($needle_parts as $np) {
				if (false !== mb_strpos($qlc, $np, 0, 'UTF-8')) {
					$related_queries[] = sprintf('%s (imp:%d, clk:%d, pos:%.1f)', $q, (int) ($qp['impressions'] ?? 0), (int) ($qp['clicks'] ?? 0), (float) ($qp['position'] ?? 0));
					break;
				}
			}
			if (count($related_queries) >= 5) {
				break;
			}
		}

		$movers_up = array();
		foreach (($analytics['keyword_analytics']['movers_up'] ?? array()) as $m) {
			$mq = trim((string) ($m['query'] ?? ''));
			if ('' !== $mq) {
				$movers_up[] = $mq;
			}
			if (count($movers_up) >= 6) {
				break;
			}
		}

		$related_pages = array();
		foreach (($analytics['pages'] ?? array()) as $pg) {
			$url = (string) ($pg['page'] ?? '');
			if ('' === $url) {
				continue;
			}
			$ulc = mb_strtolower($url, 'UTF-8');
			foreach ($needle_parts as $np) {
				if (false !== mb_strpos($ulc, $np, 0, 'UTF-8')) {
					$related_pages[] = sprintf('%s (sessions:%d, eng:%.0f%%)', $url, (int) ($pg['sessions'] ?? 0), (float) (($pg['engagementRate'] ?? 0) * 100));
					break;
				}
			}
			if (count($related_pages) >= 3) {
				break;
			}
		}

		return array(
			'has_data' => true,
			'days' => $used_days,
			'related_queries' => $related_queries,
			'related_pages' => $related_pages,
			'movers_up' => $movers_up,
		);
	}

	/**
	 * Call Google Gemini with mandatory SEO-META-SKILL.md rules to generate 3 Meta Title + Meta Description pairs.
	 *
	 * @param array $meta_cfg Verified Gemini + SEO-META-SKILL.md config.
	 * @param array $context  Collected SEO signals & request context.
	 * @return array|WP_Error
	 */
	private function call_gemini_for_meta_suggestions(array $meta_cfg, array $context)
	{
		$api_key = $meta_cfg['api_key'];
		$model = !empty($meta_cfg['model']) ? $meta_cfg['model'] : 'gemini-3.5-flash-lite';
		$fallback_model = trim((string) ($meta_cfg['fallback_model'] ?? ''));
		$meta_rules = trim((string) ($meta_cfg['meta_rules'] ?? ''));
		$sec_kws = $this->parse_secondary_keywords_list($context['secondary_keywords'] ?? '');

		$sys = "=== MANDATORY RULES FROM SEO-META-SKILL.MD (MUST FOLLOW STRICTLY) ===\n"
			. $meta_rules
			. "\n\n=== OUTPUT & TECHNICAL CONSTRAINTS ===\n"
			. "- Write all meta_title and meta_description in natural English for international travelers visiting Vietnam.\n"
			. "- Strictly use standard ASCII hyphen '-' instead of em-dash '—' or en-dash '–'.\n"
			. "- STRICT RANK MATH GREEN-ZONE LIMITS:\n"
			. "  * meta_title: 50-60 characters AND <= 580px.\n"
			. "  * meta_description: 120-150 characters (ABSOLUTE MAX 155 characters, ~780-890px, strictly <= 900px). Keep it concise in 1-2 short sentences with natural Focus Keyword + clear CTA. NEVER write 2-3 long sentences or stuffed lists that exceed 155 chars / 900px.\n"
			. "- Return ONLY valid JSON (no markdown fences) matching Section 9 of SEO-META-SKILL.md with exactly 3 items in \"options\":\n"
			. '{"blog_type":"destination_guide|ticket_price|food_guide","focus_keyword":"...","options":[{"angle":"...","meta_title":"...","title_length":55,"meta_description":"...","description_length":142,"reason":"..."}]}';

		$usr = sprintf(
			"Current Year: %s\nTarget Site URL: %s\nSelected Blog Type: %s\nFocus Keyword: %s\nSecondary Keywords: %s\nContent Cluster: %s\nDraft / Working Title: %s\nEditorial Brief / Notes: %s\nDetected Search Intent: %s\nSERP Context: %s\nGSC Related Queries: %s\nGA4 Related Pages: %s\nTrends: %s",
			gmdate('Y'),
			!empty($context['target_site_url']) ? $context['target_site_url'] : 'None',
			!empty($context['blog_type']) && 'auto' !== $context['blog_type'] ? $context['blog_type'] : 'auto-detect from keyword',
			$context['focus_keyword'],
			!empty($sec_kws) ? implode(', ', $sec_kws) : 'None',
			!empty($context['topic_cluster']) ? $context['topic_cluster'] : 'None',
			!empty($context['title']) ? $context['title'] : 'None',
			!empty($context['notes']) ? $context['notes'] : 'None',
			$context['intent'],
			!empty($context['serp_context']) ? $context['serp_context'] : 'None',
			!empty($context['gsc_ga']['related_queries']) ? implode('; ', $context['gsc_ga']['related_queries']) : 'None',
			!empty($context['gsc_ga']['related_pages']) ? implode('; ', $context['gsc_ga']['related_pages']) : 'None',
			!empty($context['trends_notes']) ? $context['trends_notes'] : 'None'
		);

		$model_used = $model;
		$gem_res = $this->request_gemini_generate_content($api_key, $model, $sys, $usr, 45, true);
		if (is_wp_error($gem_res)) {
			$primary_err = $gem_res->get_error_message();
			if ('' !== $fallback_model && 0 !== strcasecmp($fallback_model, $model)) {
				$model_used = $fallback_model;
				$gem_res = $this->request_gemini_generate_content($api_key, $fallback_model, $sys, $usr, 45, true);
				if (is_wp_error($gem_res)) {
					return new WP_Error(
						'gemini_meta_failed',
						sprintf(
							/* translators: 1: primary model error, 2: fallback model error */
							__('Gemini model chính lỗi (%1$s) và model dự phòng cũng lỗi (%2$s).', 'seo-web'),
							$primary_err,
							$gem_res->get_error_message()
						)
					);
				}
			} else {
				return $gem_res;
			}
		}

		$raw_text = trim((string) preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim((string) $gem_res)));
		$decoded = json_decode($raw_text, true);
		if (!is_array($decoded)) {
			$obj_start = strpos($raw_text, '{');
			$obj_end = strrpos($raw_text, '}');
			if (false !== $obj_start && false !== $obj_end && $obj_end > $obj_start) {
				$decoded = json_decode(substr($raw_text, $obj_start, $obj_end - $obj_start + 1), true);
			}
		}
		if (!is_array($decoded)) {
			$arr_start = strpos($raw_text, '[');
			$arr_end = strrpos($raw_text, ']');
			if (false !== $arr_start && false !== $arr_end && $arr_end > $arr_start) {
				$decoded = json_decode(substr($raw_text, $arr_start, $arr_end - $arr_start + 1), true);
			}
		}
		if (!is_array($decoded)) {
			return new WP_Error('ai_meta_parse_failed', __('Gemini không trả về JSON hợp lệ cho gợi ý Meta.', 'seo-web'));
		}

		$blog_type = isset($decoded['blog_type']) ? sanitize_key((string) $decoded['blog_type']) : '';
		$rows = (isset($decoded['options']) && is_array($decoded['options'])) ? $decoded['options'] : $decoded;
		if (!is_array($rows)) {
			return new WP_Error('ai_meta_parse_failed', __('Gemini không trả về danh sách phương án Meta hợp lệ.', 'seo-web'));
		}

		$raw_rows = array();
		$needs_shorten = false;
		foreach (array_slice($rows, 0, 3) as $row) {
			if (!is_array($row)) {
				continue;
			}
			$t = $this->sanitize_meta_suggestion_text((string) ($row['meta_title'] ?? ($row['title'] ?? '')));
			$d = $this->sanitize_meta_suggestion_text((string) ($row['meta_description'] ?? ($row['description'] ?? '')));
			if ('' === $t || '' === $d) {
				continue;
			}
			$t_px = $this->estimate_serp_pixel_width($t, 20);
			$d_px = $this->estimate_serp_pixel_width($d, 14);
			if (mb_strlen($t, 'UTF-8') > 60 || $t_px > 580 || mb_strlen($d, 'UTF-8') > 155 || $d_px > 900) {
				$needs_shorten = true;
			}
			$raw_rows[] = array(
				'angle' => sanitize_text_field((string) ($row['angle'] ?? 'SEO')),
				'title' => $t,
				'meta_description' => $d,
				'reason' => sanitize_text_field((string) ($row['reason'] ?? '')),
			);
		}

		// One-pass Gemini tightening if any option exceeds 155 chars / 900px (description) or 60 chars / 580px (title).
		if ($needs_shorten && !empty($raw_rows)) {
			$shorten_sys = 'You are an English SEO editor. Tighten the provided meta_title and meta_description options so EVERY meta_title is 50-60 chars (<= 580px) and EVERY meta_description is 125-150 chars (ABSOLUTE MAX 155 chars, <= 900px) while keeping the exact Focus Keyword and clear CTA. Return ONLY valid JSON: {"options":[{"angle":"...","meta_title":"...","meta_description":"...","reason":"..."}]}.';
			$shorten_usr = sprintf(
				"Focus Keyword: %s\nShorten any over-limit items cleanly into the Rank Math green zone (125-150 chars, <= 900px):\n%s",
				$context['focus_keyword'],
				wp_json_encode(array('options' => $raw_rows))
			);
			$short_res = $this->request_gemini_generate_content($api_key, $model_used, $shorten_sys, $shorten_usr, 35, true);
			if (!is_wp_error($short_res)) {
				$short_decoded = $this->decode_ai_json_payload($short_res);
				$short_rows = (is_array($short_decoded) && isset($short_decoded['options']) && is_array($short_decoded['options']))
					? $short_decoded['options']
					: (is_array($short_decoded) ? $short_decoded : array());
				if (!empty($short_rows)) {
					$updated_rows = array();
					foreach (array_slice($short_rows, 0, 3) as $sr) {
						if (!is_array($sr)) {
							continue;
						}
						$st = $this->sanitize_meta_suggestion_text((string) ($sr['meta_title'] ?? ($sr['title'] ?? '')));
						$sd = $this->sanitize_meta_suggestion_text((string) ($sr['meta_description'] ?? ($sr['description'] ?? '')));
						if ('' !== $st && '' !== $sd) {
							$updated_rows[] = array(
								'angle' => sanitize_text_field((string) ($sr['angle'] ?? 'SEO')),
								'title' => $st,
								'meta_description' => $sd,
								'reason' => sanitize_text_field((string) ($sr['reason'] ?? '')),
							);
						}
					}
					if (!empty($updated_rows)) {
						$raw_rows = $updated_rows;
					}
				}
			}
		}

		$out = array();
		foreach ($raw_rows as $item_row) {
			$t = $this->smart_trim_meta_text($item_row['title'], 60, 580, 20);
			$d = $this->smart_trim_meta_text($item_row['meta_description'], 155, 900, 14);
			$t_chars = mb_strlen($t, 'UTF-8');
			$d_chars = mb_strlen($d, 'UTF-8');
			$t_px = $this->estimate_serp_pixel_width($t, 20);
			$d_px = $this->estimate_serp_pixel_width($d, 14);

			$out[] = array(
				'angle' => $item_row['angle'],
				'title' => $t,
				'meta_description' => $d,
				'title_length' => $t_chars,
				'title_pixel_width' => $t_px,
				'description_length' => $d_chars,
				'char_count' => $d_chars,
				'pixel_width' => $d_px,
				'max_pixel' => 920,
				'reason' => $item_row['reason'],
			);
		}

		return array(
			'blog_type' => $blog_type,
			'model_used' => $model_used,
			'suggestions' => $out,
		);
	}

	/**
	 * Estimate Google SERP pixel width (Arial 14px for description, 20px for title).
	 *
	 * @param string $text      Input text.
	 * @param int    $font_size Font size in px (14 or 20).
	 * @return int
	 */
	private function estimate_serp_pixel_width($text, $font_size = 14)
	{
		$str = (string) $text;
		if ('' === $str) {
			return 0;
		}
		$scale = ((float) $font_size) / 14.0;
		$chars = preg_split('//u', $str, -1, PREG_SPLIT_NO_EMPTY);
		if (!is_array($chars)) {
			return (int) round(mb_strlen($str, 'UTF-8') * 7.8 * $scale);
		}

		$narrow = array(' ', 'i', 'l', 'I', 'j', 'f', 't', 'r', '.', ',', ':', ';', '!', '|', '\'', '"', '-', '(', ')');
		$wide = array('m', 'w', 'M', 'W', 'G', 'O', 'Q', 'D', 'H', 'N', 'R', 'U', 'B', 'C', 'K', 'S', 'V', 'X', 'Y', 'Z', '@', '%', '&');

		$px = 0.0;
		foreach ($chars as $ch) {
			if (in_array($ch, $narrow, true)) {
				$px += 4.2;
			} elseif (in_array($ch, $wide, true)) {
				$px += 10.6;
			} elseif (1 === preg_match('/^[A-Z]$/', $ch)) {
				$px += 9.2;
			} elseif (1 === preg_match('/^[0-9]$/', $ch)) {
				$px += 7.8;
			} else {
				$px += 7.5;
			}
		}

		return (int) round($px * $scale);
	}

	/**
	 * Trim Meta Title or Description cleanly on sentence/word boundaries within char and pixel limits.
	 *
	 * @param string $text      Input text.
	 * @param int    $max_chars Max character count.
	 * @param int    $max_px    Max estimated pixel width.
	 * @param int    $font_size Font size in px (14 or 20).
	 * @return string
	 */
	private function smart_trim_meta_text($text, $max_chars = 155, $max_px = 900, $font_size = 14)
	{
		$clean = trim((string) $text);
		if ('' === $clean) {
			return '';
		}
		if (mb_strlen($clean, 'UTF-8') <= $max_chars && $this->estimate_serp_pixel_width($clean, $font_size) <= $max_px) {
			return $clean;
		}

		// Prefer keeping complete sentences if they fit comfortably (>= 90 chars for description).
		if ($max_chars >= 120 && preg_match_all('/[^.!?]+[.!?]/u', $clean, $sm) && count($sm[0]) > 1) {
			$built = '';
			foreach ($sm[0] as $sent) {
				$cand = '' === $built ? trim($sent) : ($built . ' ' . trim($sent));
				if (mb_strlen($cand, 'UTF-8') <= $max_chars && $this->estimate_serp_pixel_width($cand, $font_size) <= $max_px) {
					$built = $cand;
				} else {
					break;
				}
			}
			if ('' !== $built && mb_strlen($built, 'UTF-8') >= 90) {
				return $built;
			}
		}

		// Fallback: trim cleanly on word boundary without cutting mid-word.
		$words = preg_split('/\s+/u', $clean, -1, PREG_SPLIT_NO_EMPTY);
		if (!is_array($words) || empty($words)) {
			return mb_substr($clean, 0, $max_chars, 'UTF-8');
		}

		$result = '';
		foreach ($words as $w) {
			$cand = '' === $result ? $w : ($result . ' ' . $w);
			if (mb_strlen($cand, 'UTF-8') <= $max_chars && $this->estimate_serp_pixel_width($cand, $font_size) <= $max_px) {
				$result = $cand;
			} else {
				break;
			}
		}

		if ('' === $result) {
			$result = mb_substr($clean, 0, $max_chars, 'UTF-8');
		}

		return rtrim($result, " \t\n\r\0\x0B,;:-");
	}

	/**
	 * Normalize hyphens, strip surrounding quotes, and clean SEO meta text.
	 *
	 * @param string $text Raw meta text.
	 * @return string
	 */
	private function sanitize_meta_suggestion_text($text)
	{
		$clean = str_replace(array('—', '–', "\xE2\x80\x94", "\xE2\x80\x93"), '-', (string) $text);
		$clean = sanitize_text_field(trim($clean));
		$clean = trim($clean, "\"'“”‘’");
		return trim((string) preg_replace('/\s{2,}/', ' ', $clean));
	}

	/**
	 * AJAX handler: generate SEO Meta Title & Meta Description suggestions.
	 *
	 * @return void
	 */
	public function ajax_suggest_meta()
	{
		check_ajax_referer('seo_web_admin_nonce', 'nonce');

		if (!current_user_can('manage_options')) {
			wp_send_json_error(array('message' => __('Bạn không có đủ quyền thực hiện thao tác này.', 'seo-web')), 403);
		}

		$web_id = isset($_POST['web_id']) ? intval($_POST['web_id']) : 0;
		if (!$web_id || SEO_Web_CPT_Web::POST_TYPE !== get_post_type($web_id)) {
			wp_send_json_error(array('message' => __('Website được chọn không hợp lệ.', 'seo-web')));
		}

		$meta_cfg = method_exists($this->settings, 'get_verified_gemini_meta_config')
			? $this->settings->get_verified_gemini_meta_config($web_id)
			: new WP_Error('missing_gemini_meta_helper', __('Thiếu phương thức đọc SEO-META-SKILL.md & cấu hình Gemini.', 'seo-web'));
		if (is_wp_error($meta_cfg)) {
			wp_send_json_error(array('message' => $meta_cfg->get_error_message()));
		}

		$res = $this->suggest_seo_meta($web_id, wp_unslash($_POST), $meta_cfg);
		if (is_wp_error($res)) {
			wp_send_json_error(array('message' => $res->get_error_message()));
		}

		wp_send_json_success($res);
	}
}
