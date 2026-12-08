<?php
/**
 * Blog Settings (Per-website publishing mode, auto-resolved URL, encrypted secrets, AI & WP-Cron schedule).
 *
 * @package SEO_Web
 */

if (!defined('ABSPATH')) {
	exit;
}

/**
 * Manages per-web_id Blog publishing configuration without exposing raw secrets to the browser.
 */
class SEO_Web_Blog_Settings
{

	/**
	 * Option prefix per website.
	 *
	 * @var string
	 */
	const OPTION_PREFIX = 'seo_web_blog_settings_';

	/**
	 * Default target audience.
	 *
	 * @var string
	 */
	const DEFAULT_TARGET_AUDIENCE = 'Khách quốc tế chuẩn bị đến Việt Nam du lịch';

	/**
	 * Masked placeholder shown when a password is already saved in DB.
	 *
	 * @var string
	 */
	const PASSWORD_MASK = '************';

	/**
	 * Allowed publish modes.
	 *
	 * @var string[]
	 */
	const ALLOWED_MODES = array('local', 'rest_api');

	/**
	 * Allowed post statuses after creation.
	 *
	 * @var string[]
	 */
	const ALLOWED_PUBLISH_STATUSES = array('draft', 'pending', 'publish');

	/**
	 * Allowed AI providers.
	 *
	 * @var string[]
	 */
	const ALLOWED_AI_PROVIDERS = array('fallback_seo_draft', 'openai', 'gemini');

	/**
	 * Allowed WP-Cron frequencies.
	 *
	 * @var string[]
	 */
	const ALLOWED_FREQUENCIES = array('hourly', 'twicedaily', 'daily');

	/**
	 * Constructor.
	 */
	public function __construct()
	{
		add_action('wp_ajax_seo_web_blog_save_settings', array($this, 'ajax_save_settings'));
		add_action('wp_ajax_seo_web_blog_test_connection', array($this, 'ajax_test_connection'));
	}

	/**
	 * Single source of truth for default SEO & Editorial Rules.
	 *
	 * @return string
	 */
	public static function get_default_editorial_rules()
	{
		return implode(
			"\n",
			array(
				'- Đóng vai người viết nội dung và biên tập viên giàu kinh nghiệm.',
				'- Giọng văn tự nhiên, gần gũi, chân thật như đang trò chuyện với người đọc nhưng vẫn rõ ràng, mạch lạc ở các phần tra cứu và FAQ.',
				'- Tránh cụm từ sáo rỗng của AI ("Many travelers wonder", "seasoned travelers", "In today\'s fast-paced world", "Look no further", "Delve into", "Whether you\'re", "Have you ever wondered", "nestled within", "pristine tropical gem", "slice of paradise", "unforgettable glimpse"), tránh cấu trúc lặp lại máy móc; thay đổi độ dài câu linh hoạt, chuyển ý mượt mà, thêm ví dụ thực tế và cảm xúc phù hợp.',
				'- Tuyệt đối không khuyên cho cá ăn ("fish feeding") hay chạm/đứng lên rạn san hô; tên địa phương tiếng Việt viết dạng "locally known in Vietnamese as [Name]" (không dùng "scientifically known as"); dùng chữ số cho thời gian/khoảng cách (20-25 minutes, 10 meters, 45 km) và chỉ dùng dấu gạch ngang "-".',
				'- Tối ưu SEO, GEO, E-E-A-T và khả năng được Google trích dẫn lên AI Overview.',
				'- Bám sát tâm lý khách quốc tế chuẩn bị đi du lịch Việt Nam (áp dụng linh hoạt đúng ngữ cảnh từng website và bài viết).',
				'- Nội dung độc quyền, có giá trị thực tế, không vi phạm bản quyền, không sao chép, không bị coi là spam.',
				'- Không đưa tên website bên ngoài vào nội dung bài dưới dạng nhắc thương hiệu đối thủ.',
				'- Tối ưu Focus Keyword và từ khóa phụ tự nhiên; Focus Keyword xuất hiện ở câu đầu Overview, rải qua 2-3 H2/câu mở mục và 2-3 câu trả lời FAQ với mật độ 0.8% - 1.5% (không thấp, không nhồi nhét).',
				'- Meta title và Meta description hấp dẫn, phù hợp search intent.',
				'- SEO title tối đa 60 ký tự và ưu tiên độ rộng hiển thị không quá 580px.',
				'- Meta description ưu tiên độ rộng không quá 920px.',
				'- Có internal links phù hợp từ URL thực tế của site đích với anchor text Title Case.',
				'- Có 1-2 dofollow outbound links tới bài Wikipedia (https://en.wikipedia.org/wiki/...) liên quan trong thân bài (không đặt trong đoạn GEO summary); không đặt tất cả outbound links ở trạng thái nofollow.',
				'- Không bịa nguồn, số liệu, giá cả, giờ mở cửa, trải nghiệm hoặc thông tin du lịch.',
				'- Mở bài (Overview) phải đi thẳng vào vấn đề trong 3 câu đầu, bám sát Focus Keyword và ưu tiên đưa ngay dữ kiện cốt lõi từ Ghi chú biên tập (vị trí, thời điểm đẹp, cách di chuyển, điểm nổi bật); cấm câu đệm sáo rỗng kiểu "If you are dreaming..." hay "In this guide, we will explore...".',
				'- Ngay dưới mỗi H2 nội dung chính phải có đúng 2 câu tóm tắt AI/GEO hoàn chỉnh tổng cộng 45-55 từ (cấm thêm câu đệm thứ 3) trước khi triển khai chi tiết.',
				'- Bài viết phải có ít nhất 1 bảng biểu tổng hợp/so sánh thực tế (table) đặt trong mục H2 Logistics/Pricing/Comparison (không đặt ở Section 1), có ít nhất 1 cột định lượng USD (ví dụ $25 - $45 USD, có thể kèm VND).',
				'- Trải nghiệm đọc trên mobile: mỗi đoạn văn giữ ngắn gọn khoảng 3-4 dòng (2-4 câu, ~40-70 từ).',
				'- Tổng độ dài nội dung chữ thực tế của bài viết (không tính thẻ HTML, shortcode hay comment block) tối thiểu 1.000 từ, đẹp nhất 1.000 - 1.200 từ (cho phép > 1.200 từ nếu có thêm bảng/ví dụ giá trị), phân bổ cân đối giữa Overview, Quick Facts, 3-5 H2 chính, 5 FAQs và Conclusion.',
				'- Các section H2 sau Quick Facts đánh số nối tiếp 1., 2., 3.... và đánh số tiếp tục cho N. Frequently Asked Questions cùng (N+1). Conclusion.',
			)
		);
	}


	/**
	 * Relative path to mandatory Claude SEO rules skill file inside plugin root.
	 *
	 * @var string
	 */
	const CLAUDE_SEO_SKILL_REL_PATH = '.agents/skills/claude-seo-rules/SKILL.md';

	/**
	 * Relative path to mandatory Meta Title & Description skill file inside the plugin.
	 *
	 * @var string
	 */
	const SEO_META_SKILL_REL_PATH = '.agents/skills/claude-seo-rules/SEO-META-SKILL.md';

	/**
	 * Read mandatory rules from seo-web/.agents/skills/claude-seo-rules/SKILL.md.
	 * Fails explicitly with WP_Error if the file is missing, unreadable, or empty.
	 *
	 * @return string|WP_Error
	 */
	public static function get_claude_seo_skill_rules()
	{
		$base_dir = defined('SEO_WEB_PATH') ? trailingslashit(SEO_WEB_PATH) : trailingslashit(dirname(__DIR__, 2));
		$path = $base_dir . ltrim(self::CLAUDE_SEO_SKILL_REL_PATH, '/\\');

		if (!file_exists($path) || !is_readable($path)) {
			return new WP_Error(
				'missing_claude_seo_skill',
				sprintf(
					/* translators: %s: file path */
					__('Bắt buộc phải đọc file quy chuẩn %s nhưng không tìm thấy hoặc không đọc được.', 'seo-web'),
					$path
				)
			);
		}

		$raw = file_get_contents($path);
		if (!is_string($raw) || '' === trim($raw)) {
			return new WP_Error(
				'empty_claude_seo_skill',
				sprintf(
					/* translators: %s: file path */
					__('File quy chuẩn %s đang rỗng, dừng tạo bài để đảm bảo tuân thủ đầy đủ quy tắc.', 'seo-web'),
					$path
				)
			);
		}

		return trim($raw);
	}

	/**
	 * Build complete editorial rules by requiring SKILL.md first, then appending default rules.
	 *
	 * @return string|WP_Error
	 */
	public static function get_mandatory_blog_rules()
	{
		$skill_rules = self::get_claude_seo_skill_rules();
		if (is_wp_error($skill_rules)) {
			return $skill_rules;
		}

		$default_rules = trim((string) self::get_default_editorial_rules());

		return "=== MANDATORY RULES FROM SKILL.MD (MUST FOLLOW STRICTLY) ===\n"
			. $skill_rules
			. "\n\n=== ADDITIONAL BLOG EDITORIAL & FORMATTING RULES ===\n"
			. $default_rules;
	}

	/**
	 * Read mandatory meta rules from seo-web/.agents/skills/claude-seo-rules/SEO-META-SKILL.md.
	 * Fails explicitly with WP_Error if the file is missing, unreadable, or empty.
	 *
	 * @return string|WP_Error
	 */
	public static function get_seo_meta_skill_rules()
	{
		$base_dir = defined('SEO_WEB_PATH') ? trailingslashit(SEO_WEB_PATH) : trailingslashit(dirname(__DIR__, 2));
		$path = $base_dir . ltrim(self::SEO_META_SKILL_REL_PATH, '/\\');

		if (!file_exists($path) || !is_readable($path)) {
			return new WP_Error(
				'missing_seo_meta_skill',
				sprintf(
					/* translators: %s: file path */
					__('Bắt buộc phải đọc file quy chuẩn %s nhưng không tìm thấy hoặc không đọc được.', 'seo-web'),
					$path
				)
			);
		}

		$raw = file_get_contents($path);
		if (!is_string($raw) || '' === trim($raw)) {
			return new WP_Error(
				'empty_seo_meta_skill',
				sprintf(
					/* translators: %s: file path */
					__('File quy chuẩn %s đang rỗng, dừng gợi ý Meta để đảm bảo tuân thủ đầy đủ quy tắc.', 'seo-web'),
					$path
				)
			);
		}

		return trim($raw);
	}

	/**
	 * Resolve Gemini configuration and verify SEO-META-SKILL.md is readable before suggesting Meta Title & Description.
	 *
	 * @param int $web_id Website post ID.
	 * @return array|WP_Error
	 */
	public function get_verified_gemini_meta_config($web_id)
	{
		$meta_rules = self::get_seo_meta_skill_rules();
		if (is_wp_error($meta_rules)) {
			return $meta_rules;
		}

		$ai_cfg = $this->get_effective_ai_config($web_id);
		$provider = sanitize_key((string) ($ai_cfg['ai_provider'] ?? ''));
		$api_key = trim((string) ($ai_cfg['ai_api_key'] ?? ''));
		$model = trim((string) ($ai_cfg['ai_model'] ?? ''));

		if ('gemini' !== $provider) {
			return new WP_Error(
				'gemini_provider_required',
				__('Tính năng Gợi ý Meta Title & Description yêu cầu sử dụng AI Provider là Gemini. Hãy chuyển AI Provider sang Gemini trong cấu hình.', 'seo-web')
			);
		}

		if ('' === $api_key || 1 === preg_match('/^\*+$/', $api_key)) {
			return new WP_Error(
				'missing_gemini_api_key',
				__('Chưa có Gemini API Key để gợi ý Meta Title & Description. Vui lòng cấu hình API Key Gemini trước khi sử dụng.', 'seo-web')
			);
		}

		if ('' === $model) {
			$model = 'gemini-3.5-flash-lite';
		}

		return array(
			'provider' => 'gemini',
			'model' => $model,
			'fallback_model' => trim((string) ($ai_cfg['ai_fallback_model'] ?? '')),
			'api_key' => $api_key,
			'meta_rules' => $meta_rules,
		);
	}

	/**
	 * Resolve Gemini configuration and verify SKILL.md is readable before generating blog posts.
	 *
	 * @param int $web_id Website post ID.
	 * @return array|WP_Error
	 */
	public function get_verified_gemini_generation_config($web_id)
	{
		$rules = self::get_mandatory_blog_rules();
		if (is_wp_error($rules)) {
			return $rules;
		}

		$ai_cfg = $this->get_effective_ai_config($web_id);
		$provider = sanitize_key((string) ($ai_cfg['ai_provider'] ?? ''));
		$api_key = trim((string) ($ai_cfg['ai_api_key'] ?? ''));
		$model = trim((string) ($ai_cfg['ai_model'] ?? ''));

		if ('gemini' !== $provider) {
			return new WP_Error(
				'gemini_provider_required',
				__('Luồng tạo blog/post yêu cầu sử dụng AI Provider là Gemini. Hãy chuyển AI Provider sang Gemini trong cấu hình.', 'seo-web')
			);
		}

		if ('' === $api_key) {
			return new WP_Error(
				'missing_gemini_api_key',
				__('Chưa có Gemini API Key để viết bài. Vui lòng cấu hình API Key Gemini trước khi chạy tạo bài.', 'seo-web')
			);
		}

		if ('' === $model) {
			$model = 'gemini-3.5-flash-lite';
		}

		return array(
			'provider' => 'gemini',
			'model' => $model,
			'fallback_model' => trim((string) ($ai_cfg['ai_fallback_model'] ?? '')),
			'api_key' => $api_key,
			'editorial_rules' => $rules,
		);
	}

	/**
	 * Parse blog types and outlines dynamically from Section 7 of SKILL.md.
	 *
	 * @return array<string,array>
	 */
	public static function get_skill_blog_types()
	{
		$types = array(
			'auto' => array(
				'slug' => 'auto',
				'section' => '7.0',
				'english_name' => 'Auto-detect from Focus Keyword',
				'label' => __('Tự động nhận diện theo từ khóa (Mục 7.0)', 'seo-web'),
				'h2_headings' => array(),
				'outline_markdown' => '',
			),
		);

		$skill_raw = self::get_claude_seo_skill_rules();
		if (is_wp_error($skill_raw)) {
			return $types;
		}

		$slug_map = array(
			'7.1' => array('slug' => 'destination_guide', 'english_name' => 'Destination Guide'),
			'7.2' => array('slug' => 'ticket_price', 'english_name' => 'Ticket Price'),
			'7.3' => array('slug' => 'food_guide', 'english_name' => 'Food Guide'),
			'7.4' => array('slug' => 'event_guide', 'english_name' => 'Event Guide'),
			'7.5' => array('slug' => 'weather_guide', 'english_name' => 'Weather Guide'),
			'7.6' => array('slug' => 'activities_guide', 'english_name' => 'Activities Guide'),
		);

		if (preg_match_all('/^###\s+(7\.[1-6])\s+([^\r\n]+)(.*?)(?=^###\s+7\.\d+|\z)/ms', $skill_raw, $matches, PREG_SET_ORDER)) {
			foreach ($matches as $m) {
				$sec_num = trim((string) $m[1]);
				$raw_title = trim((string) $m[2]);
				$body = trim((string) $m[3]);

				$slug = $slug_map[$sec_num]['slug'] ?? sanitize_key(str_replace('.', '_', $sec_num));
				$eng_name = $slug_map[$sec_num]['english_name'] ?? $raw_title;
				if (preg_match('/\(([^)]+)\)/', $raw_title, $pm)) {
					$eng_candidate = trim($pm[1]);
					if (false !== stripos($eng_candidate, 'Guide') || false !== stripos($raw_title, 'Ticket Price')) {
						$eng_name = false !== stripos($raw_title, 'Ticket Price') ? 'Ticket Price' : $eng_candidate;
					}
				}

				$h2_headings = array();
				if (preg_match_all('/^\|\s*\d+\s*\|\s*\*\*([^*|]+)\*\*\s*\|/m', $body, $hm)) {
					foreach ($hm[1] as $h_title) {
						$h2_headings[] = trim((string) $h_title);
					}
				}

				$types[$slug] = array(
					'slug' => $slug,
					'section' => $sec_num,
					'english_name' => $eng_name,
					'label' => sprintf('%s (%s)', $raw_title, $sec_num),
					'h2_headings' => $h2_headings,
					'outline_markdown' => "### {$sec_num} {$raw_title}\n{$body}",
				);
			}
		}

		$types['other'] = array(
			'slug' => 'other',
			'section' => '7.0',
			'english_name' => 'Other (Destination Guide fallback)',
			'label' => __('Loại khác - dùng khung Destination Guide (7.0)', 'seo-web'),
			'h2_headings' => $types['destination_guide']['h2_headings'] ?? array(),
			'outline_markdown' => $types['destination_guide']['outline_markdown'] ?? '',
		);

		return $types;
	}

	/**
	 * Resolve a single blog type definition from Section 7 of SKILL.md.
	 *
	 * @param string $blog_type Blog type slug.
	 * @return array
	 */
	public static function get_skill_blog_type_definition($blog_type)
	{
		$types = self::get_skill_blog_types();
		$key = sanitize_key((string) $blog_type);
		if (isset($types[$key])) {
			return $types[$key];
		}
		return $types['auto'];
	}


	/**
	 * Resolve normalized target Site URL and WordPress Admin URL from CPT web_id.
	 * Never uses home_url() of the host site or untrusted frontend URLs.
	 *
	 * @param int $web_id Website post ID.
	 * @return array|WP_Error { site_url: string, admin_url: string }
	 */
	public function get_target_site_info($web_id)
	{
		$web_id = intval($web_id);
		if ($web_id <= 0) {
			return new WP_Error('invalid_web_id', __('Website được chọn không hợp lệ.', 'seo-web'));
		}

		if (function_exists('get_post_type')) {
			$post_type = get_post_type($web_id);
			if (false === $post_type || SEO_Web_CPT_Web::POST_TYPE !== $post_type) {
				return new WP_Error('website_not_found', __('Không tìm thấy bản ghi Website tương ứng.', 'seo-web'));
			}
		}

		$raw_url = (string) get_post_meta($web_id, '_seo_web_url', true);
		$raw_url = trim($raw_url);
		if ('' === $raw_url) {
			return new WP_Error('missing_site_url', __('Website này chưa được cấu hình URL Website trong mục Quản lý Website.', 'seo-web'));
		}

		$sanitized = untrailingslashit(esc_url_raw($raw_url));
		$parsed = function_exists('wp_parse_url') ? wp_parse_url($sanitized) : parse_url($sanitized);
		if (!is_array($parsed) || empty($parsed['scheme']) || empty($parsed['host']) || !in_array(strtolower($parsed['scheme']), array('http', 'https'), true)) {
			return new WP_Error('invalid_site_url', __('URL Website đích không hợp lệ (cần có http:// hoặc https:// và tên miền).', 'seo-web'));
		}

		$port = !empty($parsed['port']) ? ':' . intval($parsed['port']) : '';
		$path = !empty($parsed['path']) ? untrailingslashit($parsed['path']) : '';
		$site_url = strtolower($parsed['scheme']) . '://' . $parsed['host'] . $port . $path;
		$admin_url = $site_url . '/wp-admin';

		return array(
			'site_url' => $site_url,
			'admin_url' => $admin_url,
		);
	}

	/**
	 * Default settings for a website.
	 *
	 * @return array
	 */
	public function get_defaults()
	{
		return array(
			'publish_mode' => 'local',
			'remote_username' => '',
			'remote_app_password_enc' => '',
			'publish_status' => 'draft',
			'language' => 'English',
			'target_audience' => self::DEFAULT_TARGET_AUDIENCE,
			'seo_rules' => self::get_default_editorial_rules(),
			'ai_provider' => 'fallback_seo_draft',
			'ai_model' => 'gpt-4o-mini',
			'ai_api_key_enc' => '',
			'autoblog_enabled' => 0,
			'autoblog_frequency' => 'daily',
			'autoblog_max_per_run' => 1,
			'drive_folder_id' => '',
			'drive_max_images' => 6,
			'drive_allow_reuse' => 0,
			'updated_at' => '',
		);
	}

	/**
	 * Retrieve raw saved settings for internal server use (backward-compatible with legacy options).
	 *
	 * @param int $web_id Website post ID.
	 * @return array
	 */
	public function get_settings($web_id)
	{
		$web_id = intval($web_id);
		$saved = $web_id > 0 ? get_option(self::OPTION_PREFIX . $web_id, array()) : array();
		$arr = wp_parse_args(is_array($saved) ? $saved : array(), $this->get_defaults());

		// Backward compatibility for earlier 'future_prep' value.
		if (!in_array($arr['publish_status'] ?? '', self::ALLOWED_PUBLISH_STATUSES, true)) {
			$arr['publish_status'] = 'draft';
		}

		// Fixed English language, target audience, and editorial rules.
		$arr['language'] = 'English';
		$arr['target_audience'] = self::DEFAULT_TARGET_AUDIENCE;
		$arr['seo_rules'] = self::get_default_editorial_rules();

		$site_info = $this->get_target_site_info($web_id);
		if (is_wp_error($site_info)) {
			$arr['target_site_url'] = '';
			$arr['target_admin_url'] = '';
			$arr['target_site_error'] = $site_info->get_error_message();
		} else {
			$arr['target_site_url'] = $site_info['site_url'];
			$arr['target_admin_url'] = $site_info['admin_url'];
			$arr['target_site_error'] = '';
		}

		return $arr;
	}

	/**
	 * Resolve effective AI config from global Plugin Settings, with auto-migration from legacy per-web Blog settings.
	 *
	 * @param int $web_id Website post ID.
	 * @return array { ai_provider: string, ai_model: string, ai_api_key: string, has_ai_api_key: bool }
	 */
	public function get_effective_ai_config($web_id)
	{
		if (!class_exists('SEO_Web_Settings')) {
			$global = array(
				'ai_provider' => 'fallback_seo_draft',
				'ai_model' => 'gpt-4o-mini',
				'ai_fallback_model' => '',
				'ai_api_key' => '',
				'has_ai_api_key' => false,
			);
		} else {
			$global = SEO_Web_Settings::get_ai_settings();
		}

		if (!empty($global['has_ai_api_key'])) {
			return $global;
		}

		// Backward compatibility: fallback to legacy per-web AI API Key and auto-migrate to global settings.
		$blog_settings = $this->get_settings($web_id);
		$legacy_enc = (string) ($blog_settings['ai_api_key_enc'] ?? '');
		$legacy_key = trim($this->decrypt_secret($legacy_enc));
		if ('' !== $legacy_key && 1 !== preg_match('/^\*+$/', $legacy_key)) {
			$legacy_provider = (string) ($blog_settings['ai_provider'] ?? 'fallback_seo_draft');
			$eff_provider = ('fallback_seo_draft' !== $global['ai_provider']) ? $global['ai_provider'] : $legacy_provider;
			$eff_model = !empty($blog_settings['ai_model']) ? (string) $blog_settings['ai_model'] : $global['ai_model'];

			if (class_exists('SEO_Web_Settings')) {
				$raw_global = get_option(SEO_Web_Settings::OPTION_NAME, array());
				$raw_global = is_array($raw_global) ? $raw_global : array();
				if (empty($raw_global['ai_api_key_enc'])) {
					$raw_global['ai_api_key_enc'] = SEO_Web_Settings::encrypt_secret($legacy_key);
					if (empty($raw_global['ai_provider']) || 'fallback_seo_draft' === $raw_global['ai_provider']) {
						$raw_global['ai_provider'] = $eff_provider;
					}
					if (empty($raw_global['ai_model'])) {
						$raw_global['ai_model'] = $eff_model;
					}
					update_option(SEO_Web_Settings::OPTION_NAME, $raw_global, false);
				}
			}

			return array(
				'ai_provider' => $eff_provider,
				'ai_model' => $eff_model,
				'ai_api_key' => $legacy_key,
				'has_ai_api_key' => true,
			);
		}

		return $global;
	}

	/**
	 * Retrieve browser-safe settings (never returns raw encrypted secrets).
	 *
	 * @param int $web_id Website post ID.
	 * @return array
	 */
	public function get_safe_settings($web_id)
	{
		$s = $this->get_settings($web_id);
		$ai_cfg = $this->get_effective_ai_config($web_id);
		$s['has_remote_app_password'] = !empty($s['remote_app_password_enc']);
		$s['ai_provider'] = $ai_cfg['ai_provider'];
		$s['ai_model'] = $ai_cfg['ai_model'];
		$s['has_ai_api_key'] = !empty($ai_cfg['has_ai_api_key']);
		$s['global_settings_url'] = function_exists('admin_url')
			? admin_url('edit.php?post_type=' . SEO_Web_CPT_Web::POST_TYPE . '&page=seo-web-settings')
			: '';
		unset($s['remote_app_password_enc'], $s['ai_api_key_enc']);
		return $s;
	}

	/**
	 * Retrieve decrypted secrets strictly for server-side API calls.
	 *
	 * @param int $web_id Website post ID.
	 * @return array
	 */
	public function get_decrypted_secrets($web_id)
	{
		$s = $this->get_settings($web_id);
		return array(
			'remote_app_password' => $this->decrypt_secret((string) ($s['remote_app_password_enc'] ?? '')),
			'ai_api_key' => $this->decrypt_secret((string) ($s['ai_api_key_enc'] ?? '')),
		);
	}

	/**
	 * Sanitize, encrypt sensitive fields, and save settings for a specific web_id.
	 * Preserves untouched legacy keys in DB without letting them affect active prompts/UI.
	 *
	 * @param int   $web_id Website post ID.
	 * @param array $raw    Raw input array.
	 * @return array Safe settings.
	 */
	public function save_settings($web_id, array $raw)
	{
		$web_id = intval($web_id);
		$saved = get_option(self::OPTION_PREFIX . $web_id, array());
		$saved = is_array($saved) ? $saved : array();
		$existing = $this->get_settings($web_id);
		$defaults = $this->get_defaults();

		$mode = isset($raw['publish_mode']) ? sanitize_key($raw['publish_mode']) : ($existing['publish_mode'] ?? 'local');
		if (!in_array($mode, self::ALLOWED_MODES, true)) {
			$mode = 'local';
		}

		$pub_status = isset($raw['publish_status']) ? sanitize_key($raw['publish_status']) : ($existing['publish_status'] ?? 'draft');
		if (!in_array($pub_status, self::ALLOWED_PUBLISH_STATUSES, true)) {
			$pub_status = 'draft';
		}

		$ai_provider = isset($raw['ai_provider']) ? sanitize_key($raw['ai_provider']) : ($existing['ai_provider'] ?? 'fallback_seo_draft');
		if (!in_array($ai_provider, self::ALLOWED_AI_PROVIDERS, true)) {
			$ai_provider = 'fallback_seo_draft';
		}

		$freq = isset($raw['autoblog_frequency']) ? sanitize_key($raw['autoblog_frequency']) : ($existing['autoblog_frequency'] ?? 'daily');
		if (!in_array($freq, self::ALLOWED_FREQUENCIES, true)) {
			$freq = 'daily';
		}

		$new_app_pw = isset($raw['remote_app_password']) ? trim((string) $raw['remote_app_password']) : '';
		$is_pw_mask = ('' === $new_app_pw || 1 === preg_match('/^\*+$/', $new_app_pw));
		$app_pw_enc = !empty($raw['clear_remote_app_password'])
			? ''
			: (!$is_pw_mask ? $this->encrypt_secret($new_app_pw) : (string) ($existing['remote_app_password_enc'] ?? ''));

		$new_ai_key = isset($raw['ai_api_key']) ? trim((string) $raw['ai_api_key']) : '';
		$is_key_mask = ('' === $new_ai_key || 1 === preg_match('/^\*+$/', $new_ai_key));
		$ai_key_enc = !empty($raw['clear_ai_api_key'])
			? ''
			: (!$is_key_mask ? $this->encrypt_secret($new_ai_key) : (string) ($existing['ai_api_key_enc'] ?? ''));

		$clean = array_merge(
			$saved,
			array(
				'publish_mode' => $mode,
				'remote_username' => isset($raw['remote_username']) ? sanitize_text_field($raw['remote_username']) : ($existing['remote_username'] ?? ''),
				'remote_app_password_enc' => $app_pw_enc,
				'publish_status' => $pub_status,
				'language' => 'English',
				'target_audience' => self::DEFAULT_TARGET_AUDIENCE,
				'seo_rules' => self::get_default_editorial_rules(),
				'ai_provider' => $ai_provider,
				'ai_model' => isset($raw['ai_model']) && '' !== trim((string) $raw['ai_model']) ? sanitize_text_field($raw['ai_model']) : $defaults['ai_model'],
				'ai_api_key_enc' => $ai_key_enc,
				'autoblog_enabled' => !empty($raw['autoblog_enabled']) ? 1 : 0,
				'autoblog_frequency' => $freq,
				'autoblog_max_per_run' => isset($raw['autoblog_max_per_run']) ? max(1, min(5, intval($raw['autoblog_max_per_run']))) : 1,
				'drive_folder_id' => isset($raw['drive_folder_id']) ? (class_exists('SEO_Web_Google_Drive') ? SEO_Web_Google_Drive::parse_folder_id($raw['drive_folder_id']) : sanitize_text_field($raw['drive_folder_id'])) : ($existing['drive_folder_id'] ?? ''),
				'drive_max_images' => isset($raw['drive_max_images']) ? max(0, min(20, intval($raw['drive_max_images']))) : intval($existing['drive_max_images'] ?? 6),
				'drive_allow_reuse' => array_key_exists('drive_allow_reuse', $raw) ? (!empty($raw['drive_allow_reuse']) ? 1 : 0) : intval($existing['drive_allow_reuse'] ?? 0),
				'updated_at' => current_time('mysql'),
			)
		);

		update_option(self::OPTION_PREFIX . $web_id, $clean, false);
		return $this->get_safe_settings($web_id);
	}

	/**
	 * Encrypt a secret string before storing in DB.
	 *
	 * @param string $plain Plaintext secret.
	 * @return string
	 */
	public function encrypt_secret($plain)
	{
		$plain = (string) $plain;
		if ('' === $plain) {
			return '';
		}
		$key = hash('sha256', (function_exists('wp_salt') ? wp_salt('auth') : 'seo-web-salt'), true);
		if (function_exists('openssl_encrypt')) {
			$iv_len = openssl_cipher_iv_length('AES-256-CBC');
			$iv = openssl_random_pseudo_bytes($iv_len);
			$enc = openssl_encrypt($plain, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
			if (false !== $enc) {
				return 'enc1:' . base64_encode($iv . $enc);
			}
		}
		return 'b64:' . base64_encode($plain);
	}

	/**
	 * Decrypt a stored secret string.
	 *
	 * @param string $stored Stored ciphertext.
	 * @return string
	 */
	public function decrypt_secret($stored)
	{
		$stored = (string) $stored;
		if ('' === $stored) {
			return '';
		}
		if (0 === strpos($stored, 'enc1:') && function_exists('openssl_decrypt')) {
			$raw = base64_decode(substr($stored, 5), true);
			$iv_len = openssl_cipher_iv_length('AES-256-CBC');
			if (false !== $raw && strlen($raw) > $iv_len) {
				$iv = substr($raw, 0, $iv_len);
				$enc = substr($raw, $iv_len);
				$key = hash('sha256', (function_exists('wp_salt') ? wp_salt('auth') : 'seo-web-salt'), true);
				$dec = openssl_decrypt($enc, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv);
				return false !== $dec ? $dec : '';
			}
		}
		if (0 === strpos($stored, 'b64:')) {
			$dec = base64_decode(substr($stored, 4), true);
			return false !== $dec ? $dec : '';
		}
		return $stored;
	}

	/**
	 * AJAX handler: save blog publishing settings for a website.
	 *
	 * @return void
	 */
	public function ajax_save_settings()
	{
		check_ajax_referer('seo_web_admin_nonce', 'nonce');

		if (!current_user_can('manage_options')) {
			wp_send_json_error(array('message' => __('Bạn không có đủ quyền thực hiện thao tác này.', 'seo-web')), 403);
		}

		$web_id = isset($_POST['web_id']) ? intval($_POST['web_id']) : 0;
		if (!$web_id || SEO_Web_CPT_Web::POST_TYPE !== get_post_type($web_id)) {
			wp_send_json_error(array('message' => __('Website được chọn không hợp lệ.', 'seo-web')));
		}

		$saved = $this->save_settings($web_id, wp_unslash($_POST));
		wp_send_json_success(
			array(
				'settings' => $saved,
				'message' => __('Đã lưu cấu hình xuất bản & Auto-Blog cho website này.', 'seo-web'),
			)
		);
	}

	/**
	 * Build credentials and target URL for connection testing (works even before Save).
	 *
	 * @param int   $web_id   Website post ID.
	 * @param array $override Optional unsaved form inputs (only username/password/mode respected, never URL).
	 * @return array|WP_Error
	 */
	public function resolve_connection_params($web_id, array $override = array())
	{
		$site_info = $this->get_target_site_info($web_id);
		if (is_wp_error($site_info)) {
			return $site_info;
		}

		$settings = $this->get_settings($web_id);
		$secrets = $this->get_decrypted_secrets($web_id);
		$mode = !empty($override['publish_mode']) ? sanitize_key($override['publish_mode']) : ($settings['publish_mode'] ?? 'local');
		if (!in_array($mode, self::ALLOWED_MODES, true)) {
			$mode = 'local';
		}

		$username_in = isset($override['remote_username']) ? trim(sanitize_text_field($override['remote_username'])) : '';
		$username = '' !== $username_in ? $username_in : trim((string) ($settings['remote_username'] ?? ''));

		$app_pw_in = isset($override['remote_app_password']) ? trim((string) $override['remote_app_password']) : '';
		$is_mask = ('' === $app_pw_in || 1 === preg_match('/^\*+$/', $app_pw_in));
		$app_pw = !$is_mask ? $app_pw_in : trim((string) ($secrets['remote_app_password'] ?? ''));

		return array(
			'mode' => $mode,
			'site_url' => $site_info['site_url'],
			'admin_url' => $site_info['admin_url'],
			'remote_username' => $username,
			'remote_app_password' => $app_pw,
		);
	}

	/**
	 * Build standardized HTTP headers for WordPress REST API Basic Authentication.
	 *
	 * @param string $username WordPress username or email.
	 * @param string $app_pw   Application Password.
	 * @param bool   $is_json  Whether request includes a JSON body.
	 * @return array
	 */
	public function build_rest_auth_headers($username, $app_pw, $is_json = false)
	{
		$clean_user = trim((string) $username);
		$clean_pass = preg_replace('/\s+/', '', (string) $app_pw);

		$headers = array(
			'Authorization' => 'Basic ' . base64_encode($clean_user . ':' . $clean_pass),
			'Accept' => 'application/json',
		);

		if ($is_json) {
			$headers['Content-Type'] = 'application/json; charset=utf-8';
		}

		return $headers;
	}

	/**
	 * Format a clear REST API error message with HTTP code, WP error code, and troubleshooting hint.
	 *
	 * @param int        $code HTTP status code.
	 * @param array|null $body Decoded JSON response body.
	 * @return string
	 */
	public function format_rest_error($code, $body)
	{
		$code = (int) $code;
		$err_code = is_array($body) && !empty($body['code']) ? sanitize_text_field((string) $body['code']) : 'unknown_error';
		$api_msg = is_array($body) && !empty($body['message']) ? sanitize_text_field(wp_strip_all_tags((string) $body['message'])) : __('Không có thông báo chi tiết từ REST API.', 'seo-web');

		if ('rest_not_logged_in' === $err_code || 401 === $code) {
			$hint = __('Gợi ý: Site đích không nhận được header Authorization (hoặc bị redirect http/https, www/non-www làm rơi header). Hãy kiểm tra URL Website khớp chính xác site đích, đảm bảo server đích cho phép truyền HTTP_AUTHORIZATION (Apache cần CGIPassAuth On / rule Rewrite), và kiểm tra lại Username + Application Password.', 'seo-web');
		} else {
			$hint = __('Gợi ý: Kiểm tra lại Username, Application Password, quyền tạo/đăng bài của tài khoản và kết nối REST API (/wp-json/wp/v2) trên site đích.', 'seo-web');
		}

		return sprintf(
			__('Lỗi REST API [HTTP %1$d | %2$s]: %3$s — %4$s', 'seo-web'),
			$code,
			$err_code,
			$api_msg,
			$hint
		);
	}

	/**
	 * AJAX handler: test local permissions or remote WordPress REST API connection.
	 *
	 * @return void
	 */
	public function ajax_test_connection()
	{
		check_ajax_referer('seo_web_admin_nonce', 'nonce');

		if (!current_user_can('manage_options')) {
			wp_send_json_error(array('message' => __('Bạn không có đủ quyền thực hiện thao tác này.', 'seo-web')), 403);
		}

		$web_id = isset($_POST['web_id']) ? intval($_POST['web_id']) : 0;
		if (!$web_id || SEO_Web_CPT_Web::POST_TYPE !== get_post_type($web_id)) {
			wp_send_json_error(array('message' => __('Website được chọn không hợp lệ.', 'seo-web')));
		}

		$params = $this->resolve_connection_params($web_id, wp_unslash($_POST));
		if (is_wp_error($params)) {
			wp_send_json_error(array('message' => $params->get_error_message()));
		}

		if ('local' === $params['mode']) {
			if (!current_user_can('publish_posts')) {
				wp_send_json_error(array('message' => __('Tài khoản hiện tại không có quyền đăng bài (publish_posts) trên website này.', 'seo-web')));
			}
			wp_send_json_success(
				array(
					'site_url' => $params['site_url'],
					'admin_url' => $params['admin_url'],
					'message' => sprintf(
						__('Chế độ Nội bộ sẵn sàng cho %s: Đã xác nhận quyền tạo bài viết trực tiếp.', 'seo-web'),
						$params['site_url']
					),
				)
			);
		}

		if ('' === $params['remote_username'] || '' === $params['remote_app_password']) {
			wp_send_json_error(array('message' => __('Vui lòng nhập đầy đủ Username WordPress và Application Password.', 'seo-web')));
		}

		$user_res = wp_remote_get(
			$params['site_url'] . '/wp-json/wp/v2/users/me',
			array(
				'timeout' => 15,
				'headers' => $this->build_rest_auth_headers($params['remote_username'], $params['remote_app_password'], false),
			)
		);

		if (is_wp_error($user_res)) {
			wp_send_json_error(array('message' => $user_res->get_error_message()));
		}

		$code = (int) wp_remote_retrieve_response_code($user_res);
		$body = json_decode(wp_remote_retrieve_body($user_res), true);
		if (200 !== $code || empty($body['id'])) {
			wp_send_json_error(array('message' => $this->format_rest_error($code, $body)));
		}

		wp_send_json_success(
			array(
				'site_url' => $params['site_url'],
				'admin_url' => $params['admin_url'],
				'message' => sprintf(
					__('Kết nối WordPress REST API thành công tới %1$s! Tài khoản: %2$s (ID: %3$d).', 'seo-web'),
					$params['site_url'],
					sanitize_text_field($body['name'] ?? $params['remote_username']),
					intval($body['id'])
				),
			)
		);
	}
}
