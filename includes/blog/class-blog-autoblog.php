<?php
/**
 * Auto-Blog Engine (Content Generation + Dual-Mode Publishing + WP-Cron Scheduler).
 *
 * @package SEO_Web
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Connects seo_web_autoblog_engine and seo_web_autoblog_schedule_hook to publish queued posts.
 */
class SEO_Web_Blog_Autoblog {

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
	 * Constructor.
	 *
	 * @param SEO_Web_Blog_Settings  $settings  Blog settings.
	 * @param SEO_Web_Blog_Queue     $queue     Blog queue.
	 * @param SEO_Web_Blog_Publisher $publisher Blog publisher.
	 */
	public function __construct( SEO_Web_Blog_Settings $settings, SEO_Web_Blog_Queue $queue, SEO_Web_Blog_Publisher $publisher ) {
		$this->settings  = $settings;
		$this->queue     = $queue;
		$this->publisher = $publisher;

		add_filter( 'seo_web_autoblog_engine', array( $this, 'provide_engine_instance' ) );
		add_action( 'init', array( $this, 'ensure_cron_scheduled' ) );
		add_action( self::CRON_HOOK, array( $this, 'run_scheduled_batch' ) );

		add_action( 'wp_ajax_seo_web_autoblog_push_item', array( $this, 'ajax_push_item' ) );
		add_action( 'wp_ajax_seo_web_autoblog_run_test', array( $this, 'ajax_run_test' ) );
	}

	/**
	 * Provide active Auto-Blog engine instance via hook.
	 *
	 * @return self
	 */
	public function provide_engine_instance() {
		return $this;
	}

	/**
	 * Ensure WP-Cron event is scheduled if not already present.
	 *
	 * @return void
	 */
	public function ensure_cron_scheduled() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::CRON_HOOK );
		}
	}

	/**
	 * Unschedule Auto-Blog cron on plugin deactivation.
	 *
	 * @return void
	 */
	public static function unschedule_cron() {
		$ts = wp_next_scheduled( self::CRON_HOOK );
		if ( $ts ) {
			wp_unschedule_event( $ts, self::CRON_HOOK );
		}
	}

	/**
	 * Retrieve recent execution logs for a website.
	 *
	 * @param int $web_id Website post ID.
	 * @return array[]
	 */
	public function get_logs( $web_id ) {
		$logs = get_option( self::LOG_OPTION_PREFIX . intval( $web_id ), array() );
		return is_array( $logs ) ? $logs : array();
	}

	/**
	 * Append an execution log entry (capped at 15 entries).
	 *
	 * @param int   $web_id Website post ID.
	 * @param array $entry  Log entry.
	 * @return void
	 */
	private function append_log( $web_id, array $entry ) {
		$logs = $this->get_logs( $web_id );
		array_unshift( $logs, $entry );
		$logs = array_slice( $logs, 0, 15 );
		update_option( self::LOG_OPTION_PREFIX . intval( $web_id ), $logs, false );
	}

	/**
	 * WP-Cron callback: run Auto-Blog for enabled websites.
	 *
	 * @return void
	 */
	public function run_scheduled_batch() {
		$websites = get_posts(
			array(
				'post_type'      => SEO_Web_CPT_Web::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 50,
				'fields'         => 'ids',
			)
		);

		foreach ( $websites as $web_id ) {
			$settings = $this->settings->get_settings( $web_id );
			if ( empty( $settings['autoblog_enabled'] ) ) {
				continue;
			}

			$freq     = $settings['autoblog_frequency'] ?? 'daily';
			$interval = 'hourly' === $freq ? HOUR_IN_SECONDS : ( 'twicedaily' === $freq ? 12 * HOUR_IN_SECONDS : DAY_IN_SECONDS );
			$last_run = (int) get_option( 'seo_web_autoblog_last_run_' . $web_id, 0 );
			if ( $last_run > 0 && ( time() - $last_run ) < ( $interval - 60 ) ) {
				continue;
			}

			$max_items = max( 1, min( 5, intval( $settings['autoblog_max_per_run'] ?? 1 ) ) );
			$candidates = $this->queue->get_items( $web_id, array( 'status' => 'idea', 'sort' => 'priority' ) );
			if ( empty( $candidates ) ) {
				$candidates = $this->queue->get_items( $web_id, array( 'status' => 'writing', 'sort' => 'priority' ) );
			}

			$processed = 0;
			foreach ( $candidates as $item ) {
				if ( $processed >= $max_items ) {
					break;
				}
				$this->process_queue_item( (int) $item['id'], 'cron' );
				++$processed;
			}

			update_option( 'seo_web_autoblog_last_run_' . $web_id, time(), false );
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
	public function process_queue_item( $item_id, $trigger = 'manual', array $override = array() ) {
		$item = $this->queue->get_item( $item_id );
		if ( ! $item ) {
			return new WP_Error( 'not_found', __( 'Không tìm thấy bài viết trong Blog Queue.', 'seo-web' ) );
		}

		$web_id   = (int) $item['web_id'];
		$lock_key = 'seo_web_autoblog_lock_' . $web_id;
		if ( get_transient( $lock_key ) ) {
			return new WP_Error( 'locked', __( 'Website này đang có một tiến trình Auto-Blog đang chạy. Vui lòng thử lại sau ít giây.', 'seo-web' ) );
		}
		set_transient( $lock_key, 1, 120 );

		$settings = $this->settings->get_settings( $web_id );
		$secrets  = $this->settings->get_decrypted_secrets( $web_id );

		$generated = $this->generate_post_payload( $item, $settings, $secrets );
		$published = $this->publisher->publish( $web_id, $generated, $override );

		delete_transient( $lock_key );

		if ( is_wp_error( $published ) ) {
			$this->append_log(
				$web_id,
				array(
					'time'    => current_time( 'mysql' ),
					'trigger' => $trigger,
					'title'   => $item['title'],
					'status'  => 'error',
					'message' => $published->get_error_message(),
				)
			);
			return $published;
		}

		$new_q_status = ( 'publish' === $published['status'] ) ? 'published' : 'wp_draft';
		$mode_label   = ( 'rest_api' === $published['mode'] ) ? 'REST API' : __( 'Nội bộ', 'seo-web' );
		$gen_source   = $generated['source_label'];
		$exec_note    = trim(
			( ! empty( $item['notes'] ) ? $item['notes'] . "\n" : '' )
			. sprintf(
				__( '[%1$s] Đã đẩy bài (%2$s | %3$s) → Post ID #%4$d (%5$s).', 'seo-web' ),
				current_time( 'mysql' ),
				$mode_label,
				$gen_source,
				$published['post_id'],
				$published['status']
			)
		);

		$updated_item = $this->queue->update_item(
			$item_id,
			array(
				'status'      => $new_q_status,
				'wp_post_id'  => $published['post_id'],
				'wp_post_url' => $published['permalink'],
				'notes'       => $exec_note,
			)
		);

		$this->append_log(
			$web_id,
			array(
				'time'      => current_time( 'mysql' ),
				'trigger'   => $trigger,
				'title'     => $item['title'],
				'status'    => 'success',
				'post_id'   => $published['post_id'],
				'post_url'  => $published['permalink'],
				'mode'      => $mode_label,
				'edit_link' => $published['edit_link'],
				'message'   => sprintf( __( 'Tạo bài #%1$d thành công (%2$s).', 'seo-web' ), $published['post_id'], $gen_source ),
			)
		);

		return array(
			'item'      => $updated_item,
			'published' => $published,
			'logs'      => $this->get_logs( $web_id ),
			'message'   => sprintf( __( 'Đã tạo & đẩy bài #%1$d (%2$s) thành công!', 'seo-web' ), $published['post_id'], $mode_label ),
		);
	}

	/**
	 * Generate article HTML + SEO meta using configured AI provider or SEO-structured fallback draft.
	 *
	 * @param array $item     Queue item.
	 * @param array $settings Blog settings.
	 * @param array $secrets  Decrypted secrets.
	 * @return array
	 */
	public function generate_post_payload( array $item, array $settings, array $secrets ) {
		$title    = (string) ( $item['title'] ?? '' );
		$focus_kw = (string) ( ! empty( $item['focus_keyword'] ) ? $item['focus_keyword'] : $title );
		$provider = $settings['ai_provider'] ?? 'fallback_seo_draft';
		$api_key  = (string) ( $secrets['ai_api_key'] ?? '' );

		if ( 'openai' === $provider && '' !== $api_key ) {
			$ai_res = $this->call_openai( $item, $settings, $api_key );
			if ( ! is_wp_error( $ai_res ) ) {
				return $ai_res;
			}
		} elseif ( 'gemini' === $provider && '' !== $api_key ) {
			$ai_res = $this->call_gemini( $item, $settings, $api_key );
			if ( ! is_wp_error( $ai_res ) ) {
				return $ai_res;
			}
		}

		// Fallback: structured English SEO-ready HTML draft with Intro, Quick Facts, numbered H2/H3, and natural CTA.
		$sec_kws  = ! empty( $item['secondary_keywords'] ) ? (string) $item['secondary_keywords'] : '';
		$intent   = ! empty( $item['search_intent'] ) ? (string) $item['search_intent'] : 'Informational';
		$cluster  = ! empty( $item['topic_cluster'] ) ? (string) $item['topic_cluster'] : '';
		$ctype    = ! empty( $item['content_type'] ) ? (string) $item['content_type'] : '';
		$audience = 'International travelers preparing to visit Vietnam';
		$lp_url   = ! empty( $item['related_landing_page'] ) ? esc_url_raw( (string) $item['related_landing_page'] ) : '';

		$facts   = array();
		$facts[] = '<li><strong>Focus Keyword:</strong> ' . esc_html( $focus_kw ) . '</li>';
		$facts[] = '<li><strong>Target Audience:</strong> ' . esc_html( $audience ) . '</li>';
		$facts[] = '<li><strong>Search Intent:</strong> ' . esc_html( $intent ) . '</li>';
		$facts[] = '<li><strong>Language:</strong> English</li>';
		if ( '' !== $cluster ) {
			$facts[] = '<li><strong>Topic Cluster:</strong> ' . esc_html( $cluster ) . '</li>';
		}
		if ( '' !== $ctype ) {
			$facts[] = '<li><strong>Content Format:</strong> ' . esc_html( $ctype ) . '</li>';
		}
		if ( '' !== $lp_url ) {
			$facts[] = '<li><strong>Related Guide:</strong> <a href="' . esc_url( $lp_url ) . '">' . esc_html( $lp_url ) . '</a></li>';
		}

		$content  = '<p>' . esc_html( sprintf( 'Planning your trip around %1$s? This practical guide breaks down what international travelers preparing to visit Vietnam actually need to know before they go.', $focus_kw ) ) . "</p>\n\n";
		$content .= "<h2>Quick Facts</h2>\n";
		$content .= "<ul>\n\t" . implode( "\n\t", $facts ) . "\n</ul>\n\n";
		$content .= '<h2>' . esc_html( sprintf( '1. Overview of %s', $focus_kw ) ) . "</h2>\n";
		$content .= '<h3>' . esc_html( sprintf( '1.1. Why %s matters for your Vietnam trip', $focus_kw ) ) . "</h3>\n";
		$content .= '<p>' . esc_html( sprintf( 'Understand the core context around %s so you can plan smoothly and avoid common first-time surprises.', $focus_kw ) ) . "</p>\n";
		$content .= "<h3>1.2. Related details to keep in mind</h3>\n";
		$content .= '<p>' . esc_html( '' !== $sec_kws ? sprintf( 'Key related topics to factor into your itinerary include: %s.', $sec_kws ) : sprintf( 'Consider timing, local customs, and practical logistics connected to %s.', $focus_kw ) ) . "</p>\n\n";
		$content .= "<h2>2. Practical Tips &amp; What to Know Before Going</h2>\n";
		$content .= "<h3>2.1. Preparing ahead of time</h3>\n";
		$content .= "<p>Double-check verified local schedules, booking requirements, and seasonal weather notes before finalizing your plans.</p>\n";
		$content .= "<h3>2.2. Choosing the best option for your travel style</h3>\n";
		$content .= "<p>Compare pacing, comfort, and accessibility based on your itinerary rather than rushing through too many stops in one day.</p>\n\n";
		$content .= '<h2>' . esc_html( sprintf( '3. Frequently Asked Questions About %s', $focus_kw ) ) . "</h2>\n";
		$content .= "<h3>3.1. What should first-time visitors check first?</h3>\n";
		$content .= '<p>' . esc_html( sprintf( 'Start with verified official details, realistic travel times, and local recommendations tailored to %s.', $focus_kw ) ) . "</p>\n\n";
		$content .= "<h2>Conclusion</h2>\n";
		if ( '' !== $lp_url ) {
			$content .= '<p>' . sprintf(
				'With a little preparation, exploring %1$s can be one of the highlights of your Vietnam journey. Explore our related page on %2$s when you are ready to plan your next step.',
				esc_html( $focus_kw ),
				'<a href="' . esc_url( $lp_url ) . '">' . esc_html( $focus_kw ) . '</a>'
			) . "</p>\n";
		} else {
			$content .= '<p>' . esc_html( sprintf( 'With the right preparation, %s fits naturally into a relaxed and memorable Vietnam itinerary. Save these notes and refine your route as your travel dates approach.', $focus_kw ) ) . "</p>\n";
		}

		return array(
			'title'        => $title,
			'content'      => $content,
			'excerpt'      => sprintf( 'Practical English guide on %s for international travelers visiting Vietnam, including Quick Facts and FAQs.', $focus_kw ),
			'status'       => $settings['publish_status'] ?? 'draft',
			'source_label' => __( 'Bản nháp SEO H2/H3 chuẩn (English)', 'seo-web' ),
			'seo_meta'     => array(
				'rank_math_title'         => $title,
				'rank_math_description'   => sprintf( 'Essential %s guide for Vietnam travelers: Quick Facts, practical tips, and FAQs.', $focus_kw ),
				'rank_math_focus_keyword' => $focus_kw,
			),
		);
	}

	/**
	 * Call OpenAI Chat Completions API to draft structured SEO HTML.
	 *
	 * @param array  $item     Queue item.
	 * @param array  $settings Blog settings.
	 * @param string $api_key  Decrypted API key.
	 * @return array|WP_Error
	 */
	private function call_openai( array $item, array $settings, $api_key ) {
		$model   = ! empty( $settings['ai_model'] ) ? $settings['ai_model'] : 'gpt-4o-mini';
		$prompts = $this->build_prompts( $item, $settings );

		$res = wp_remote_post(
			'https://api.openai.com/v1/chat/completions',
			array(
				'timeout' => 45,
				'headers' => array(
					'Authorization' => 'Bearer ' . $api_key,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'model'    => $model,
						'messages' => array(
							array( 'role' => 'system', 'content' => $prompts['system'] ),
							array( 'role' => 'user', 'content' => $prompts['user'] ),
						),
					)
				),
			)
		);

		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return new WP_Error( 'openai_failed', __( 'OpenAI API lỗi, chuyển sang bản nháp SEO chuẩn.', 'seo-web' ) );
		}

		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		$html = trim( (string) ( $body['choices'][0]['message']['content'] ?? '' ) );
		if ( '' === $html ) {
			return new WP_Error( 'openai_empty', __( 'OpenAI trả về nội dung trống.', 'seo-web' ) );
		}

		$focus_kw = (string) ( $item['focus_keyword'] ?: $item['title'] );
		return array(
			'title'        => $item['title'],
			'content'      => $html,
			'excerpt'      => wp_trim_words( wp_strip_all_tags( $html ), 28 ),
			'status'       => $settings['publish_status'] ?? 'draft',
			'source_label' => 'OpenAI (' . $model . ')',
			'seo_meta'     => array(
				'rank_math_title'         => $item['title'],
				'rank_math_description'   => wp_trim_words( wp_strip_all_tags( $html ), 24 ),
				'rank_math_focus_keyword' => $focus_kw,
			),
		);
	}

	/**
	 * Call Google Gemini API to draft structured SEO HTML.
	 *
	 * @param array  $item     Queue item.
	 * @param array  $settings Blog settings.
	 * @param string $api_key  Decrypted API key.
	 * @return array|WP_Error
	 */
	private function call_gemini( array $item, array $settings, $api_key ) {
		$model   = ! empty( $settings['ai_model'] ) && false !== stripos( $settings['ai_model'], 'gemini' ) ? $settings['ai_model'] : 'gemini-1.5-flash';
		$prompts = $this->build_prompts( $item, $settings );
		$url     = sprintf( 'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent?key=%s', rawurlencode( $model ), rawurlencode( $api_key ) );

		$res = wp_remote_post(
			$url,
			array(
				'timeout' => 45,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'systemInstruction' => array(
							'parts' => array( array( 'text' => $prompts['system'] ) ),
						),
						'contents'          => array(
							array( 'parts' => array( array( 'text' => $prompts['user'] ) ) ),
						),
					)
				),
			)
		);

		if ( is_wp_error( $res ) || 200 !== (int) wp_remote_retrieve_response_code( $res ) ) {
			return new WP_Error( 'gemini_failed', __( 'Gemini API lỗi, chuyển sang bản nháp SEO chuẩn.', 'seo-web' ) );
		}

		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		$html = trim( (string) ( $body['candidates'][0]['content']['parts'][0]['text'] ?? '' ) );
		$html = preg_replace( '/^```html\s*|\s*```$/i', '', $html );
		if ( '' === trim( (string) $html ) ) {
			return new WP_Error( 'gemini_empty', __( 'Gemini trả về nội dung trống.', 'seo-web' ) );
		}

		$focus_kw = (string) ( $item['focus_keyword'] ?: $item['title'] );
		return array(
			'title'        => $item['title'],
			'content'      => $html,
			'excerpt'      => wp_trim_words( wp_strip_all_tags( $html ), 28 ),
			'status'       => $settings['publish_status'] ?? 'draft',
			'source_label' => 'Gemini (' . $model . ')',
			'seo_meta'     => array(
				'rank_math_title'         => $item['title'],
				'rank_math_description'   => wp_trim_words( wp_strip_all_tags( $html ), 24 ),
				'rank_math_focus_keyword' => $focus_kw,
			),
		);
	}

	/**
	 * Build System + User prompts from website settings + queue item using single source of truth.
	 *
	 * @param array $item     Queue item.
	 * @param array $settings Blog settings.
	 * @return array { system: string, user: string }
	 */
	public function build_prompts( array $item, array $settings ) {
		$audience        = SEO_Web_Blog_Settings::DEFAULT_TARGET_AUDIENCE . ' (International travelers preparing to visit Vietnam)';
		$editorial_rules = SEO_Web_Blog_Settings::get_default_editorial_rules();
		$language        = 'English';
		$focus_kw        = ! empty( $item['focus_keyword'] ) ? (string) $item['focus_keyword'] : (string) ( $item['title'] ?? '' );
		$lp_url          = trim( (string) ( $item['related_landing_page'] ?? '' ) );

		$system = sprintf(
			"You are an experienced travel content writer and SEO editor.\n"
			. "Write strictly in %s for: %s.\n\n"
			. "Mandatory SEO, GEO, E-E-A-T & Editorial Rules:\n%s\n\n"
			. "Mandatory HTML Structure:\n"
			. "- Opening paragraph: include the Focus Keyword naturally right at the start and address the reader's real travel need.\n"
			. "- Immediately below the opening paragraph, include <h2>Quick Facts</h2> as a concise <ul><li>...</li></ul> summary list using only verified facts (never fabricate numbers or sources).\n"
			. "- Number all main <h2> sections after Quick Facts as 1., 2., 3.... with detailed <h3> subsections inside.\n"
			. "- Do not mention external third-party website names in the body; include verified internal links when available and helpful outbound links (do not mark all outbound links nofollow).\n"
			. "- Keep Rank Math SEO title <= 60 characters / <= 580px and Meta description <= 920px.\n"
			. "- End with a Conclusion section and a natural CTA tailored to international travelers visiting Vietnam.\n"
			. '- Return clean semantic HTML only (<h2>, <h3>, <p>, <ul>, <li>, <a>) without <h1> or markdown code fences.',
			$language,
			$audience,
			$editorial_rules
		);

		$user = sprintf(
			"Write a complete SEO article in %s for the title: \"%s\".\n"
			. "Focus Keyword: %s.\n"
			. "Secondary Keywords: %s.\n"
			. "Search Intent: %s.\n"
			. "Topic Cluster: %s.\n"
			. "Content Type: %s.\n"
			. "Verified Related Landing Page (for internal link): %s.\n"
			. "Target Audience: %s.\n"
			. "Editorial Notes: %s.\n\n"
			. "Apply all SEO & Editorial Rules:\n%s",
			$language,
			(string) ( $item['title'] ?? '' ),
			$focus_kw,
			(string) ( $item['secondary_keywords'] ?? '' ),
			(string) ( $item['search_intent'] ?? 'Informational' ),
			(string) ( $item['topic_cluster'] ?? '' ),
			(string) ( $item['content_type'] ?? '' ),
			$lp_url,
			$audience,
			(string) ( $item['notes'] ?? '' ),
			$editorial_rules
		);

		return array(
			'system' => $system,
			'user'   => $user,
		);
	}

	/**
	 * AJAX handler: manually push a single Blog Queue item immediately.
	 *
	 * @return void
	 */
	public function ajax_push_item() {
		check_ajax_referer( 'seo_web_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Bạn không có đủ quyền thực hiện thao tác này.', 'seo-web' ) ), 403 );
		}

		$item_id  = isset( $_POST['item_id'] ) ? intval( $_POST['item_id'] ) : 0;
		$override = wp_unslash( $_POST );
		$res      = $this->process_queue_item( $item_id, 'manual', $override );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}

		wp_send_json_success( $res );
	}

	/**
	 * AJAX handler: run a test publish for 1 pending item from Blog Queue.
	 *
	 * @return void
	 */
	public function ajax_run_test() {
		check_ajax_referer( 'seo_web_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Bạn không có đủ quyền thực hiện thao tác này.', 'seo-web' ) ), 403 );
		}

		$web_id = isset( $_POST['web_id'] ) ? intval( $_POST['web_id'] ) : 0;
		if ( ! $web_id ) {
			wp_send_json_error( array( 'message' => __( 'Thiếu web_id hợp lệ.', 'seo-web' ) ) );
		}

		$items = $this->queue->get_items( $web_id, array( 'status' => 'idea', 'sort' => 'priority' ) );
		if ( empty( $items ) ) {
			$items = $this->queue->get_items( $web_id, array( 'status' => 'writing', 'sort' => 'priority' ) );
		}
		if ( empty( $items ) ) {
			wp_send_json_error( array( 'message' => __( 'Chưa có bài viết nào ở trạng thái "Ý tưởng" hoặc "Đang biên soạn" trong Blog Queue để chạy thử.', 'seo-web' ) ) );
		}

		$override = wp_unslash( $_POST );
		$res      = $this->process_queue_item( (int) $items[0]['id'], 'manual_test', $override );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}

		wp_send_json_success( $res );
	}
}
