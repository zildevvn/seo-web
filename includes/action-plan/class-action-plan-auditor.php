<?php
/**
 * Module 07 Action Plan Micro-Auditor (Technical SEO & Content Auditor).
 *
 * Collects real GSC/GA4/Live Page signals for a target URL, builds the
 * structured 18-variable prompt, invokes Gemini/OpenAI, and caches results.
 *
 * @package SEO_Web
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Generates copy-pasteable 4-block SEO Action Plans for a specific URL.
 */
class SEO_Web_Action_Plan_Auditor {

	/**
	 * Live page checker.
	 *
	 * @var SEO_Web_Live_Page_Checker
	 */
	private $live_checker;

	/**
	 * Constructor.
	 *
	 * @param SEO_Web_Live_Page_Checker|null $live_checker Optional checker override.
	 */
	public function __construct( $live_checker = null ) {
		$this->live_checker = ( $live_checker instanceof SEO_Web_Live_Page_Checker )
			? $live_checker
			: new SEO_Web_Live_Page_Checker();
	}

	/**
	 * Build the 18 prompt template variables from real analytics + deep HTML inspection.
	 *
	 * @param int    $web_id            Website post ID.
	 * @param string $url               Target URL to audit.
	 * @param array  $analytics_context Combined GSC/GA4 payload (optional; auto-loads cached transient if empty).
	 * @param array  $task              Optional Action Plan task record.
	 * @param bool   $force_refresh     Whether to bypass deep HTML cache.
	 * @return array
	 */
	public function build_prompt_variables( $web_id, $url, array $analytics_context = array(), array $task = array(), $force_refresh = false ) {
		$url = esc_url_raw( trim( (string) $url ) );
		if ( empty( $analytics_context ) ) {
			$analytics_context = $this->load_cached_analytics( $web_id );
		}

		$deep = $this->live_checker->inspect_url_deep( $url, $force_refresh );

		// Match GSC/GA4 page metrics for this URL.
		$page_row = $this->find_url_row( $analytics_context['pages'] ?? array(), $url );
		$clicks_curr    = intval( $page_row['clicks'] ?? ( $task['current_metrics']['clicks'] ?? ( $task['baseline_metrics']['clicks'] ?? 0 ) ) );
		$clicks_prev    = intval( $page_row['prev_clicks'] ?? ( $task['baseline_metrics']['clicks'] ?? $clicks_curr ) );
		$impr_curr      = intval( $page_row['impressions'] ?? ( $task['current_metrics']['impressions'] ?? ( $task['baseline_metrics']['impressions'] ?? 0 ) ) );
		$impr_prev      = intval( $page_row['prev_impressions'] ?? ( $task['baseline_metrics']['impressions'] ?? $impr_curr ) );
		$avg_position   = round( floatval( $page_row['position'] ?? ( $task['current_metrics']['position'] ?? ( $task['baseline_metrics']['position'] ?? 0 ) ) ), 1 );
		$ga4_sessions   = intval( $page_row['sessions'] ?? ( $task['current_metrics']['sessions'] ?? ( $task['baseline_metrics']['sessions'] ?? 0 ) ) );
		$eng_raw        = floatval( $page_row['engagementRate'] ?? ( $task['current_metrics']['engagement_rate'] ?? ( $task['baseline_metrics']['engagement_rate'] ?? 0 ) ) );
		$ga4_engagement = $eng_raw <= 1 ? round( $eng_raw * 100, 1 ) : round( $eng_raw, 1 );

		// 1. Resolve Focus Keyword strictly (never blindly pick an arbitrary GSC query).
		$focus_keyword = self::resolve_focus_keyword( $url, $task );

		// 2. Gather ALL GSC queries for this URL and classify into primary / variant_related / other.
		$queries        = $this->extract_url_queries( $analytics_context['query_pages'] ?? array(), $url );
		$grouped_gsc    = self::group_url_gsc_queries( $queries, $focus_keyword );
		$primary_group  = $grouped_gsc['primary'];
		$variant_group  = $grouped_gsc['variant_related'];
		$other_group    = $grouped_gsc['other'];

		$primary_query_text = $focus_keyword;
		$secondary_list     = array();
		foreach ( array_merge( $primary_group['queries'], $variant_group['queries'], $other_group['queries'] ) as $q_item ) {
			if ( intval( $q_item['impressions'] ?? 0 ) >= 5 ) {
				$secondary_list[] = sprintf(
					'[%s] %s (imp:%d, clk:%d, ctr:%.2f%%, pos:%.1f)',
					$q_item['group'] ?? 'other',
					$q_item['query'],
					intval( $q_item['impressions'] ),
					intval( $q_item['clicks'] ?? 0 ),
					floatval( $q_item['ctr'] ?? 0 ),
					floatval( $q_item['position'] ?? 0 )
				);
			}
			if ( count( $secondary_list ) >= 12 ) {
				break;
			}
		}

		// Related internal pages from same site (excluding current URL).
		$related_pages = $this->collect_related_internal_pages( $analytics_context['pages'] ?? array(), $url, $primary_query_text );

		$headings_lines = ! empty( $deep['headings_list'] ) ? $deep['headings_list'] : array();
		if ( ! empty( $deep['widget_h2_list'] ) ) {
			$headings_lines[] = '[Theme/Widget H2 ngoài nội dung chính]: ' . implode( ' | ', $deep['widget_h2_list'] );
		}
		if ( ! empty( $deep['html_lang'] ) || ! empty( $deep['canonical'] ) ) {
			$headings_lines[] = sprintf( '[Technical]: html_lang="%s", canonical="%s"', $deep['html_lang'] ?? '', $deep['canonical'] ?? '' );
		}

		$title            = (string) ( $deep['title'] ?? '' );
		$meta_description = (string) ( $deep['meta_description'] ?? '' );
		$title_meta_eval  = self::evaluate_title_meta_recommendation( $title, $meta_description, $focus_keyword, $grouped_gsc );

		$format_group_summary = function ( array $grp, $label ) {
			if ( empty( $grp['queries'] ) ) {
				return sprintf( '%s: Chưa có dữ liệu query GSC cho nhóm này.', $label );
			}
			return sprintf(
				'%s: %d queries | Imp: %d | Clicks: %d | CTR: %.2f%% | Vị trí TB (trọng số Imp): %.1f',
				$label,
				count( $grp['queries'] ),
				intval( $grp['impressions'] ),
				intval( $grp['clicks'] ),
				floatval( $grp['ctr'] ),
				floatval( $grp['weighted_position'] )
			);
		};

		return array(
			'url'                    => $url,
			'performance_group'      => (string) ( $task['rule_label'] ?? ( $task['rule_type'] ?? 'General Audit' ) ),
			'clicks_prev'            => $clicks_prev,
			'clicks_curr'            => $clicks_curr,
			'impr_prev'              => $impr_prev,
			'impr_curr'              => $impr_curr,
			'avg_position'           => $avg_position,
			'ga4_sessions'           => $ga4_sessions,
			'ga4_engagement'         => $ga4_engagement,
			'focus_keyword'          => $focus_keyword,
			'primary_query'          => $primary_query_text,
			'gsc_group_summary'      => $format_group_summary( $primary_group, 'Nhóm primary' ) . "\n  "
				. $format_group_summary( $variant_group, 'Nhóm variant_related' ) . "\n  "
				. $format_group_summary( $other_group, 'Nhóm other' ),
			'title_meta_verdict'     => $title_meta_eval['reason'],
			'title_meta_action'      => $title_meta_eval['action'],
			'secondary_queries'      => ! empty( $secondary_list ) ? implode( '; ', $secondary_list ) : 'Chưa có thêm truy vấn >= 5 impressions',
			'title_len'              => function_exists( 'mb_strlen' ) ? mb_strlen( $title, 'UTF-8' ) : strlen( $title ),
			'title'                  => '' !== $title ? $title : '[Không lấy được Title]',
			'meta_len'               => function_exists( 'mb_strlen' ) ? mb_strlen( $meta_description, 'UTF-8' ) : strlen( $meta_description ),
			'meta_description'       => '' !== $meta_description ? $meta_description : '[Thiếu Meta Description]',
			'headings_list'          => ! empty( $headings_lines ) ? implode( "\n", $headings_lines ) : '[Không tìm thấy H1/H2]',
			'images_audit_list'      => ! empty( $deep['images_audit_list'] ) ? implode( "\n", $deep['images_audit_list'] ) : '[Không tìm thấy thẻ ảnh trong bài]',
			'post_content'           => ! empty( $deep['post_content'] ) ? (string) $deep['post_content'] : ( ! empty( $deep['error'] ) ? '[Lỗi tải nội dung: ' . $deep['error'] . ']' : '[Nội dung trống]' ),
			'related_internal_pages' => ! empty( $related_pages ) ? implode( "\n", $related_pages ) : '[Chưa có danh sách trang liên quan trong cache]',
		);
	}

	/**
	 * Build full Technical SEO & Content Auditor prompt from filled variables.
	 *
	 * @param array $vars 18 template variables from build_prompt_variables().
	 * @return string
	 */
	public function build_audit_prompt_text( array $vars ) {
		return sprintf(
			"Bạn là Chuyên gia Technical SEO & Content Auditor thực chiến cho hệ thống website du lịch Việt Nam (Hoi An Travel DMC / VM Travel).\n"
			. "Nhiệm vụ của bạn là phân tích dữ liệu thực tế của một URL và tạo ra **07. Kế hoạch hành động SEO (Action Plan)** CỤ THỂ, CÓ THỂ COPY-PASTE LÀM NGAY, tuyệt đối không viết lời khuyên lý thuyết chung chung.\n\n"
			. "### DỮ LIỆU ĐẦU VÀO CỦA URL:\n"
			. "- **URL cần tối ưu:** %s\n"
			. "- **Nhóm hiệu suất:** %s (Clicks: %d -> %d, Impressions: %d -> %d, Vị trí TB: %s)\n"
			. "- **GA4:** Sessions: %d, Engagement Rate: %s%%\n"
			. "- **Focus Keyword mục tiêu của URL:** %s\n"
			. "- **Phân nhóm truy vấn GSC theo URL (Primary / Variant / Other):**\n  %s\n"
			. "- **Đánh giá sơ bộ điều kiện sửa Title/Meta:** [%s] %s\n"
			. "- **Chi tiết các truy vấn GSC của URL (Impressions >= 5):** %s\n"
			. "- **Title hiện tại (%d ký tự):** %s\n"
			. "- **Meta Description (%d ký tự):** %s\n"
			. "- **Cấu trúc H1/H2 trong nội dung bài viết:**\n%s\n"
			. "- **Danh sách hình ảnh & Caption/Alt hiện tại trong bài:**\n%s\n"
			. "- **Nội dung bài viết (Plain text / HTML sạch):**\n%s\n"
			. "- **Danh sách các trang/tour/bài viết liên quan trên cùng website (để đi Internal Link):**\n%s\n\n"
			. "### QUY TẮC BẮT BUỘC KHI PHÂN TÍCH & ĐỀ XUẤT:\n"
			. "1. Không đoán mò & tách bạch Focus Keyword với GSC Query đơn lẻ: Tuyệt đối KHÔNG lấy một query biến thể/rộng đơn lẻ (như 'hoi an bridge') để kết luận Title/Meta kém hiệu quả cho Focus Keyword nếu nhóm primary chưa đủ dữ liệu. Nếu Title (30-60 ký tự) và Meta Description (110-160 ký tự) đã chứa Focus Keyword, khớp Search Intent và không có bằng chứng CTR thấp rõ ràng ở nhóm primary/biến thể sát nghĩa, hãy GIỮ NGUYÊN hoặc ghi rõ cần thu thập/đối chiếu thêm dữ liệu GSC của URL. Nếu bài viết dài (>1.200 từ) và Engagement Rate GA4 cao (>60%%), tuyệt đối KHÔNG khuyên viết thêm cho dài; tập trung làm tươi dữ liệu (năm, giá USD/VND), tối ưu snippet/caption ảnh, sửa lỗi kỹ thuật và đi Internal Link.\n"
			. "2. Bắt lỗi chi tiết từng thành phần (Micro-Audit): Kiểm tra từng ảnh trong danh sách; chỉ rõ ảnh nào alt/caption thô/viết thường và viết sẵn Caption + Alt Text mới. Chỉ ra chính xác H2 cần cập nhật hoặc ghi rõ đạt chuẩn. Tách riêng mục Lưu ý kỹ thuật Theme/Plugin nếu có H2 rác ngoài nội dung bài hoặc lỗi lang/canonical.\n"
			. "3. Kế hoạch Internal Link thực thi ngay: Chọn 2 trang nguồn cụ thể từ danh sách liên quan; với mỗi trang nguồn viết sẵn 1 đoạn văn mẫu (2-3 câu tiếng Anh tự nhiên) gắn sẵn Anchor Text chứa Primary Query trỏ về URL đang tối ưu.\n"
			. "4. Hành động trên Google Search Console: Checklist thao tác cụ thể sau khi sửa (Xóa cache LiteSpeed -> URL Inspection -> Request Indexing).\n\n"
			. "### ĐỊNH DẠNG ĐẦU RA (Trả về bằng tiếng Việt rõ ràng, chia 4 khối hành động, chỉ dùng dấu '-' thay cho dấu gạch dài):\n"
			. "1. **Chẩn đoán nhanh & Trạng thái On-Page**\n"
			. "2. **Việc 1: Tối ưu trực tiếp trong bài viết (Before -> After)**\n"
			. "3. **Việc 2: Bổ sung Internal Link từ bài/tour liên quan**\n"
			. "4. **Việc 3: Thao tác kỹ thuật & Index sau khi cập nhật**",
			$vars['url'],
			$vars['performance_group'],
			$vars['clicks_prev'],
			$vars['clicks_curr'],
			$vars['impr_prev'],
			$vars['impr_curr'],
			$vars['avg_position'],
			$vars['ga4_sessions'],
			$vars['ga4_engagement'],
			$vars['focus_keyword'] ?? $vars['primary_query'],
			$vars['gsc_group_summary'] ?? '',
			strtoupper( (string) ( $vars['title_meta_action'] ?? 'keep' ) ),
			$vars['title_meta_verdict'] ?? '',
			$vars['secondary_queries'],
			$vars['title_len'],
			$vars['title'],
			$vars['meta_len'],
			$vars['meta_description'],
			$vars['headings_list'],
			$vars['images_audit_list'],
			$vars['post_content'],
			$vars['related_internal_pages']
		);
	}

	/**
	 * Run AI Micro-Audit for a URL and cache the generated 4-block Action Plan.
	 *
	 * @param int    $web_id        Website ID.
	 * @param string $url           Target URL.
	 * @param array  $task          Optional Action Plan task.
	 * @param bool   $force_refresh Force bypassing caches.
	 * @return array|WP_Error { url, report, model, cached, prompt_vars }
	 */
	public function generate_ai_audit_report( $web_id, $url, array $task = array(), $force_refresh = false ) {
		$url       = esc_url_raw( trim( (string) $url ) );
		$cache_key = 'seo_web_ap_audit_' . intval( $web_id ) . '_' . md5( $url );
		if ( ! $force_refresh ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) && ! empty( $cached['report'] ) ) {
				$cached['cached'] = true;
				return $cached;
			}
		}

		$ai_cfg = class_exists( 'SEO_Web_Settings' ) ? SEO_Web_Settings::get_ai_settings() : array();
		if ( empty( $ai_cfg['has_ai_api_key'] ) || 'fallback_seo_draft' === ( $ai_cfg['ai_provider'] ?? 'fallback_seo_draft' ) ) {
			return new WP_Error(
				'ai_not_configured',
				__( 'Chưa cấu hình AI Provider / API Key (Gemini hoặc OpenAI) trong Cài đặt chung để chạy Micro-Audit AI.', 'seo-web' )
			);
		}

		$vars   = $this->build_prompt_variables( $web_id, $url, array(), $task, $force_refresh );
		$prompt = $this->build_audit_prompt_text( $vars );
		$sys    = 'Bạn là Chuyên gia Technical SEO & Content Auditor thực chiến. Trả lời bằng tiếng Việt rõ ràng theo đúng 4 khối yêu cầu, sử dụng dấu gạch ngang "-" thay cho dấu gạch dài.';

		$provider = (string) $ai_cfg['ai_provider'];
		$api_key  = (string) $ai_cfg['ai_api_key'];
		$model    = (string) ( $ai_cfg['ai_model'] ?? '' );

		if ( 'gemini' === $provider ) {
			$res = $this->call_gemini_text( $api_key, $model, $ai_cfg['ai_fallback_model'] ?? '', $sys, $prompt );
		} else {
			$res = $this->call_openai_text( $api_key, $model, $sys, $prompt );
		}

		if ( is_wp_error( $res ) ) {
			return $res;
		}

		$out = array(
			'url'    => $url,
			'report' => (string) $res['text'],
			'model'  => (string) $res['model'],
			'cached' => false,
		);
		set_transient( $cache_key, $out, DAY_IN_SECONDS );
		return $out;
	}

	/**
	 * Call Gemini text generation with optional fallback model.
	 *
	 * @param string $api_key        API key.
	 * @param string $model          Primary model.
	 * @param string $fallback_model Optional fallback model.
	 * @param string $sys            System prompt.
	 * @param string $prompt         User prompt.
	 * @return array|WP_Error { text, model }
	 */
	private function call_gemini_text( $api_key, $model, $fallback_model, $sys, $prompt ) {
		$primary = ( '' !== trim( $model ) && false !== stripos( $model, 'gemini' ) ) ? trim( $model ) : 'gemini-3.5-flash-lite';
		$fb      = ( '' !== trim( (string) $fallback_model ) && false !== stripos( (string) $fallback_model, 'gemini' ) ) ? trim( (string) $fallback_model ) : '';

		$res = $this->post_gemini_text( $api_key, $primary, $sys, $prompt );
		if ( is_wp_error( $res ) && '' !== $fb && 0 !== strcasecmp( $fb, $primary ) ) {
			$res_fb = $this->post_gemini_text( $api_key, $fb, $sys, $prompt );
			if ( ! is_wp_error( $res_fb ) ) {
				return array( 'text' => $res_fb, 'model' => $fb );
			}
			return $res_fb;
		}
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return array( 'text' => $res, 'model' => $primary );
	}

	/**
	 * Single Gemini text request.
	 *
	 * @param string $api_key API key.
	 * @param string $model   Model name.
	 * @param string $sys     System instruction.
	 * @param string $prompt  User prompt.
	 * @return string|WP_Error
	 */
	private function post_gemini_text( $api_key, $model, $sys, $prompt ) {
		$url = sprintf( 'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent?key=%s', rawurlencode( $model ), rawurlencode( $api_key ) );
		$res = wp_remote_post(
			$url,
			array(
				'timeout' => 60,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'systemInstruction' => array( 'parts' => array( array( 'text' => $sys ) ) ),
						'contents'          => array( array( 'parts' => array( array( 'text' => $prompt ) ) ) ),
						'generationConfig'  => array( 'temperature' => 0.4 ),
					)
				),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== $code ) {
			$err = trim( (string) ( $body['error']['message'] ?? '' ) );
			return new WP_Error( 'gemini_audit_error', sprintf( 'Gemini HTTP %1$d (%2$s)%3$s', $code, $model, '' !== $err ? ': ' . $err : '' ) );
		}
		$text = trim( (string) ( $body['candidates'][0]['content']['parts'][0]['text'] ?? '' ) );
		if ( '' === $text ) {
			return new WP_Error( 'gemini_audit_empty', __( 'Gemini trả về kết quả Micro-Audit trống.', 'seo-web' ) );
		}
		return str_replace( array( "\xE2\x80\x94", "\xE2\x80\x93" ), '-', $text );
	}

	/**
	 * Call OpenAI chat completion for Micro-Audit.
	 *
	 * @param string $api_key API key.
	 * @param string $model   Model name.
	 * @param string $sys     System prompt.
	 * @param string $prompt  User prompt.
	 * @return array|WP_Error { text, model }
	 */
	private function call_openai_text( $api_key, $model, $sys, $prompt ) {
		$resolved = ( '' !== trim( $model ) && false === stripos( $model, 'gemini' ) ) ? trim( $model ) : 'gpt-4o-mini';
		$res      = wp_remote_post(
			'https://api.openai.com/v1/chat/completions',
			array(
				'timeout' => 60,
				'headers' => array(
					'Authorization' => 'Bearer ' . $api_key,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'model'    => $resolved,
						'messages' => array(
							array( 'role' => 'system', 'content' => $sys ),
							array( 'role' => 'user', 'content' => $prompt ),
						),
					)
				),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== $code ) {
			$err = trim( (string) ( $body['error']['message'] ?? '' ) );
			return new WP_Error( 'openai_audit_error', sprintf( 'OpenAI HTTP %1$d (%2$s)%3$s', $code, $resolved, '' !== $err ? ': ' . $err : '' ) );
		}
		$text = trim( (string) ( $body['choices'][0]['message']['content'] ?? '' ) );
		if ( '' === $text ) {
			return new WP_Error( 'openai_audit_empty', __( 'OpenAI trả về kết quả Micro-Audit trống.', 'seo-web' ) );
		}
		return array( 'text' => str_replace( array( "\xE2\x80\x94", "\xE2\x80\x93" ), '-', $text ), 'model' => $resolved );
	}

	/**
	 * Load cached analytics payload for a website.
	 *
	 * @param int $web_id Website ID.
	 * @return array
	 */
	private function load_cached_analytics( $web_id ) {
		foreach ( array( 28, 7, 90 ) as $d ) {
			$cached = get_transient( sprintf( 'seo_web_analytics_%d_%d', intval( $web_id ), $d ) );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		return array();
	}

	/**
	 * Match a page row by normalized URL.
	 *
	 * @param array  $pages Analytics pages list.
	 * @param string $url   Target URL.
	 * @return array
	 */
	private function find_url_row( array $pages, $url ) {
		$norm = untrailingslashit( strtolower( $url ) );
		foreach ( $pages as $pg ) {
			$p_url = untrailingslashit( strtolower( trim( (string) ( $pg['page'] ?? '' ) ) ) );
			if ( $p_url === $norm ) {
				return $pg;
			}
		}
		return array();
	}

	/**
	 * Filter and sort GSC queries for a specific URL by impressions descending.
	 *
	 * @param array  $query_pages GSC query_pages rows.
	 * @param string $url         Target URL.
	 * @return array
	 */
	private function extract_url_queries( array $query_pages, $url ) {
		$norm = untrailingslashit( strtolower( $url ) );
		$out  = array();
		foreach ( $query_pages as $qp ) {
			$p_url = untrailingslashit( strtolower( trim( (string) ( $qp['page'] ?? '' ) ) ) );
			if ( '' !== $p_url && $p_url === $norm && ! empty( $qp['query'] ) ) {
				$out[] = $qp;
			}
		}
		usort(
			$out,
			function ( $a, $b ) {
				return intval( $b['impressions'] ?? 0 ) <=> intval( $a['impressions'] ?? 0 );
			}
		);
		return $out;
	}

	/**
	 * Pick top related internal URLs on the same domain for Internal Link suggestions.
	 *
	 * @param array  $pages   Analytics pages list.
	 * @param string $url     Current URL to exclude.
	 * @param string $primary Primary query context.
	 * @return string[]
	 */
	private function collect_related_internal_pages( array $pages, $url, $primary ) {
		$norm_self = untrailingslashit( strtolower( $url ) );
		$self_host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$tokens    = array_filter(
			preg_split( '/\s+/u', strtolower( $primary ) ),
			function ( $w ) {
				return strlen( $w ) >= 3;
			}
		);

		$scored = array();
		foreach ( $pages as $pg ) {
			$p_url = trim( (string) ( $pg['page'] ?? '' ) );
			if ( '' === $p_url || untrailingslashit( strtolower( $p_url ) ) === $norm_self ) {
				continue;
			}
			$p_host = strtolower( (string) wp_parse_url( $p_url, PHP_URL_HOST ) );
			if ( '' !== $self_host && '' !== $p_host && $p_host !== $self_host ) {
				continue;
			}
			$score = intval( $pg['sessions'] ?? 0 ) + intval( $pg['clicks'] ?? 0 );
			$low_u = strtolower( $p_url );
			foreach ( $tokens as $tk ) {
				if ( false !== strpos( $low_u, $tk ) ) {
					$score += 500;
				}
			}
			$scored[] = array( 'url' => $p_url, 'score' => $score );
		}

		usort(
			$scored,
			function ( $a, $b ) {
				return $b['score'] <=> $a['score'];
			}
		);

		$lines = array();
		foreach ( array_slice( $scored, 0, 8 ) as $row ) {
			$lines[] = '- ' . $row['url'];
		}
		return $lines;
	}

	/**
	 * Resolve the true Focus Keyword for a URL without blindly picking an arbitrary GSC query.
	 *
	 * @param string $url  Target URL.
	 * @param array  $task Optional task context.
	 * @return string
	 */
	public static function resolve_focus_keyword( $url, array $task = array() ) {
		$explicit = trim( (string) ( $task['focus_keyword'] ?? ( $task['target_keyword'] ?? '' ) ) );
		if ( '' !== $explicit ) {
			return sanitize_text_field( $explicit );
		}

		if ( function_exists( 'url_to_postid' ) && function_exists( 'get_post_meta' ) ) {
			$post_id = url_to_postid( $url );
			if ( $post_id > 0 ) {
				$rm_kw = trim( (string) get_post_meta( $post_id, 'rank_math_focus_keyword', true ) );
				if ( '' !== $rm_kw ) {
					$parts = array_filter( array_map( 'trim', explode( ',', $rm_kw ) ) );
					if ( ! empty( $parts[0] ) ) {
						return sanitize_text_field( $parts[0] );
					}
				}
				$yoast_kw = trim( (string) get_post_meta( $post_id, '_yoast_wpseo_focuskw', true ) );
				if ( '' !== $yoast_kw ) {
					return sanitize_text_field( $yoast_kw );
				}
			}
		}

		$slug_part = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		$base      = '' !== $slug_part ? basename( $slug_part ) : '';
		$from_slug = trim( str_replace( array( '-', '_' ), ' ', $base ) );
		return sanitize_text_field( $from_slug );
	}

	/**
	 * Classify all GSC queries of a URL into primary, variant_related, and other,
	 * computing group impressions, clicks, CTR, and impression-weighted average position.
	 *
	 * @param array  $url_queries   GSC query rows belonging to the URL.
	 * @param string $focus_keyword Focus keyword for the URL.
	 * @return array
	 */
	public static function group_url_gsc_queries( array $url_queries, $focus_keyword ) {
		$groups = array(
			'primary'         => array( 'queries' => array(), 'impressions' => 0, 'clicks' => 0, 'ctr' => 0.0, 'weighted_position' => 0.0, '_pos_weight' => 0.0 ),
			'variant_related' => array( 'queries' => array(), 'impressions' => 0, 'clicks' => 0, 'ctr' => 0.0, 'weighted_position' => 0.0, '_pos_weight' => 0.0 ),
			'other'           => array( 'queries' => array(), 'impressions' => 0, 'clicks' => 0, 'ctr' => 0.0, 'weighted_position' => 0.0, '_pos_weight' => 0.0 ),
		);

		$norm_kw   = strtolower( trim( (string) preg_replace( '/\s+/u', ' ', (string) $focus_keyword ) ) );
		$kw_tokens = array_values(
			array_filter(
				preg_split( '/\s+/u', $norm_kw ),
				function ( $t ) {
					return strlen( $t ) >= 3;
				}
			)
		);

		foreach ( $url_queries as $row ) {
			$q_raw  = trim( (string) ( $row['query'] ?? '' ) );
			if ( '' === $q_raw ) {
				continue;
			}
			$q_norm   = strtolower( trim( (string) preg_replace( '/\s+/u', ' ', $q_raw ) ) );
			$q_tokens = array_values(
				array_filter(
					preg_split( '/\s+/u', $q_norm ),
					function ( $t ) {
						return strlen( $t ) >= 3;
					}
				)
			);

			$bucket = 'other';
			if ( '' !== $norm_kw ) {
				if ( $q_norm === $norm_kw ) {
					$bucket = 'primary';
				} elseif ( false !== strpos( $q_norm, $norm_kw ) && abs( count( $q_tokens ) - count( $kw_tokens ) ) <= 1 ) {
					$bucket = 'primary';
				} elseif ( ! empty( $kw_tokens ) ) {
					$overlap = count( array_intersect( $kw_tokens, $q_tokens ) );
					$ratio   = $overlap / max( 1, count( $kw_tokens ) );
					if ( $overlap >= 2 || $ratio >= 0.5 ) {
						$bucket = 'variant_related';
					}
				}
			}

			$imp   = max( 0, intval( $row['impressions'] ?? 0 ) );
			$clk   = max( 0, intval( $row['clicks'] ?? 0 ) );
			$pos   = max( 0.0, floatval( $row['position'] ?? 0.0 ) );
			$ctr   = isset( $row['ctr'] ) ? floatval( $row['ctr'] ) : ( $imp > 0 ? round( ( $clk / $imp ) * 100, 2 ) : 0.0 );
			$entry = array(
				'query'       => $q_raw,
				'group'       => $bucket,
				'impressions' => $imp,
				'clicks'      => $clk,
				'ctr'         => round( $ctr, 2 ),
				'position'    => round( $pos, 1 ),
			);

			$groups[ $bucket ]['queries'][]    = $entry;
			$groups[ $bucket ]['impressions'] += $imp;
			$groups[ $bucket ]['clicks']      += $clk;
			$groups[ $bucket ]['_pos_weight'] += ( $pos * $imp );
		}

		foreach ( $groups as $k => $g ) {
			$imp = $g['impressions'];
			$clk = $g['clicks'];
			$groups[ $k ]['ctr']               = $imp > 0 ? round( ( $clk / $imp ) * 100, 2 ) : 0.0;
			$groups[ $k ]['weighted_position'] = $imp > 0 ? round( $g['_pos_weight'] / $imp, 1 ) : 0.0;
			unset( $groups[ $k ]['_pos_weight'] );
		}

		return $groups;
	}

	/**
	 * Evaluate whether Title/Meta optimization is justified by grouped GSC evidence and on-page intent.
	 *
	 * @param string $title            Current HTML title.
	 * @param string $meta_description Current meta description.
	 * @param string $focus_keyword    Resolved Focus Keyword.
	 * @param array  $grouped_gsc      Output of group_url_gsc_queries().
	 * @return array{action:string,reason:string}
	 */
	public static function evaluate_title_meta_recommendation( $title, $meta_description, $focus_keyword, array $grouped_gsc ) {
		$t_len = function_exists( 'mb_strlen' ) ? mb_strlen( trim( (string) $title ), 'UTF-8' ) : strlen( trim( (string) $title ) );
		$m_len = function_exists( 'mb_strlen' ) ? mb_strlen( trim( (string) $meta_description ), 'UTF-8' ) : strlen( trim( (string) $meta_description ) );

		$low_title = strtolower( (string) $title );
		$low_kw    = strtolower( trim( (string) $focus_keyword ) );
		$has_kw    = '' === $low_kw || false !== strpos( $low_title, $low_kw );
		if ( ! $has_kw && '' !== $low_kw ) {
			$kw_parts = array_filter( preg_split( '/\s+/u', $low_kw ), function ( $w ) { return strlen( $w ) >= 3; } );
			$matched  = 0;
			foreach ( $kw_parts as $kp ) {
				if ( false !== strpos( $low_title, $kp ) ) {
					++$matched;
				}
			}
			$has_kw = ! empty( $kw_parts ) && $matched === count( $kw_parts );
		}

		if ( ! $has_kw || $t_len < 30 || $t_len > 60 || $m_len < 110 || $m_len > 160 ) {
			return array(
				'action' => 'optimize',
				'reason' => sprintf(
					'Cần tối ưu Title/Meta: %s (Title: %d ký tự, Meta: %d ký tự).',
					! $has_kw ? 'Title chưa chứa đầy đủ Focus Keyword "' . $focus_keyword . '"' : 'Độ dài Title/Meta chưa đạt chuẩn 30-60 / 110-160 ký tự',
					$t_len,
					$m_len
				),
			);
		}

		$p = $grouped_gsc['primary'] ?? array();
		$v = $grouped_gsc['variant_related'] ?? array();

		$p_imp = intval( $p['impressions'] ?? 0 );
		$p_pos = floatval( $p['weighted_position'] ?? 0.0 );
		$p_ctr = floatval( $p['ctr'] ?? 0.0 );

		if ( $p_imp >= 30 && $p_pos > 0 && $p_pos <= 10.0 ) {
			$expected = $p_pos <= 3.0 ? 5.0 : ( $p_pos <= 5.0 ? 3.5 : 2.0 );
			if ( $p_ctr < $expected ) {
				return array(
					'action' => 'optimize',
					'reason' => sprintf(
						'Có bằng chứng rõ từ nhóm primary ("%s"): %d impressions, vị trí TB %.1f nhưng CTR chỉ %.2f%% (ngưỡng kỳ vọng >= %.1f%%). Nên tối ưu Title/Meta.',
						$focus_keyword,
						$p_imp,
						$p_pos,
						$p_ctr,
						$expected
					),
				);
			}
			return array(
				'action' => 'keep',
				'reason' => sprintf(
					'GIỮ NGUYÊN Title/Meta: Title đã chứa Focus Keyword "%s", độ dài chuẩn và CTR nhóm primary đạt %.2f%% (%d imp, vị trí %.1f).',
					$focus_keyword,
					$p_ctr,
					$p_imp,
					$p_pos
				),
			);
		}

		$v_imp = intval( $v['impressions'] ?? 0 );
		$v_pos = floatval( $v['weighted_position'] ?? 0.0 );
		$v_ctr = floatval( $v['ctr'] ?? 0.0 );

		if ( $v_imp >= 50 && $v_pos > 0 && $v_pos <= 10.0 && $p_imp < 30 ) {
			return array(
				'action' => 'needs_more_gsc_data',
				'reason' => sprintf(
					'Nhóm primary ("%s") mới có %d impressions (chưa đủ kết luận); chỉ có nhóm biến thể variant_related (%d imp, pos %.1f, CTR %.2f%%). Cần thu thập/đối chiếu thêm dữ liệu GSC của URL thay vì ép đổi Title/Meta.',
					$focus_keyword,
					$p_imp,
					$v_imp,
					$v_pos,
					$v_ctr
				),
			);
		}

		return array(
			'action' => 'needs_more_gsc_data',
			'reason' => sprintf(
				'Title/Meta đã chứa Focus Keyword "%s" và đạt chuẩn độ dài, nhưng dữ liệu GSC cho nhóm primary (%d imp) và variant_related (%d imp) chưa đủ lớn. Cần thu thập/đối chiếu thêm dữ liệu GSC của URL thay vì ép đổi Title.',
				$focus_keyword,
				$p_imp,
				$v_imp
			),
		);
	}
}
