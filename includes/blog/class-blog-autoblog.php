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
		add_action( 'wp_ajax_seo_web_blog_suggest_meta', array( $this, 'ajax_suggest_meta' ) );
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

		// Pre-flight duplicate slug check BEFORE calling AI (saves tokens/quota and avoids WP-Cron loops).
		$slug_check = $this->publisher->check_post_slug_exists( $web_id, $item['title'] ?? '', $override );
		if ( is_wp_error( $slug_check ) ) {
			delete_transient( $lock_key );
			$this->append_log(
				$web_id,
				array(
					'time'    => current_time( 'mysql' ),
					'trigger' => $trigger,
					'title'   => $item['title'] ?? '',
					'status'  => 'error',
					'message' => $slug_check->get_error_message(),
				)
			);
			return $slug_check;
		}

		if ( ! empty( $slug_check['exists'] ) ) {
			delete_transient( $lock_key );
			$post_status_remote = (string) ( $slug_check['status'] ?? 'publish' );
			$synced_q_status    = ( 'publish' === $post_status_remote ) ? 'published' : 'wp_draft';
			$ref_link           = ! empty( $slug_check['permalink'] ) ? $slug_check['permalink'] : ( $slug_check['edit_link'] ?? '' );
			$dup_msg            = sprintf(
				__( 'Trùng lặp: Bài viết có slug "%1$s" đã tồn tại trên website (Post #%2$d — trạng thái: %3$s%4$s). Đã dừng để không gọi AI hoặc tạo trùng.', 'seo-web' ),
				$slug_check['slug'],
				intval( $slug_check['post_id'] ?? 0 ),
				$post_status_remote,
				'' !== $ref_link ? ' — Link: ' . $ref_link : ''
			);

			$dup_note = trim(
				( ! empty( $item['notes'] ) ? $item['notes'] . "\n" : '' )
				. sprintf( __( '[%1$s] %2$s', 'seo-web' ), current_time( 'mysql' ), $dup_msg )
			);

			$this->queue->update_item(
				$item_id,
				array(
					'status'      => $synced_q_status,
					'wp_post_id'  => intval( $slug_check['post_id'] ?? 0 ),
					'wp_post_url' => esc_url_raw( $ref_link ),
					'notes'       => $dup_note,
				)
			);

			$this->append_log(
				$web_id,
				array(
					'time'      => current_time( 'mysql' ),
					'trigger'   => $trigger,
					'title'     => $item['title'] ?? '',
					'status'    => 'error',
					'post_id'   => intval( $slug_check['post_id'] ?? 0 ),
					'post_url'  => $ref_link,
					'edit_link' => $slug_check['edit_link'] ?? '',
					'message'   => $dup_msg,
				)
			);

			return new WP_Error( 'duplicate_post_slug', $dup_msg );
		}

		$settings = $this->settings->get_settings( $web_id );
		$ai_cfg   = $this->settings->get_effective_ai_config( $web_id );

		$intent_info           = $this->detect_search_intent_from_serp( $item, $settings['target_site_url'] ?? '' );
		$item['search_intent'] = $intent_info['intent'];
		$item['serp_context']  = $intent_info['serp_context'];
		$item['content_type']  = 'blog';

		$generated = $this->generate_post_payload( $item, $settings, $ai_cfg );
		if ( ! empty( $item['category_ids'] ) && is_array( $item['category_ids'] ) ) {
			$generated['categories'] = array_values( array_filter( array_map( 'intval', $item['category_ids'] ) ) );
		}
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
		$cat_warnings = ! empty( $published['category_warnings'] ) && is_array( $published['category_warnings'] )
			? implode( ' ', $published['category_warnings'] )
			: '';
		$exec_note    = trim(
			( ! empty( $item['notes'] ) ? $item['notes'] . "\n" : '' )
			. sprintf(
				__( '[%1$s] Đã đẩy bài (%2$s | %3$s) → Post ID #%4$d (%5$s).%6$s', 'seo-web' ),
				current_time( 'mysql' ),
				$mode_label,
				$gen_source,
				$published['post_id'],
				$published['status'],
				'' !== $cat_warnings ? ' ' . $cat_warnings : ''
			)
		);

		$updated_item = $this->queue->update_item(
			$item_id,
			array(
				'status'        => $new_q_status,
				'search_intent' => $intent_info['intent'],
				'wp_post_id'    => $published['post_id'],
				'wp_post_url'   => $published['permalink'],
				'notes'         => $exec_note,
			)
		);

		$log_msg = sprintf( __( 'Tạo bài #%1$d thành công (%2$s).', 'seo-web' ), $published['post_id'], $gen_source );
		if ( '' !== $cat_warnings ) {
			$log_msg .= ' ' . $cat_warnings;
		}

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
				'message'   => $log_msg,
			)
		);

		$ret_msg = sprintf( __( 'Đã tạo & đẩy bài #%1$d (%2$s) thành công!', 'seo-web' ), $published['post_id'], $mode_label );
		if ( '' !== $cat_warnings ) {
			$ret_msg .= ' ' . $cat_warnings;
		}

		return array(
			'item'      => $updated_item,
			'published' => $published,
			'logs'      => $this->get_logs( $web_id ),
			'message'   => $ret_msg,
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
	public function generate_post_payload( array $item, array $settings, array $ai_cfg ) {
		$title    = (string) ( $item['title'] ?? '' );
		$focus_kw = (string) ( ! empty( $item['focus_keyword'] ) ? $item['focus_keyword'] : $title );
		$provider = $ai_cfg['ai_provider'] ?? ( $settings['ai_provider'] ?? 'fallback_seo_draft' );
		$api_key  = trim( (string) ( $ai_cfg['ai_api_key'] ?? '' ) );
		if ( 1 === preg_match( '/^\*+$/', $api_key ) ) {
			$api_key = '';
		}
		if ( ! empty( $ai_cfg['ai_model'] ) ) {
			$settings['ai_model'] = $ai_cfg['ai_model'];
		}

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

		$custom_meta_desc = trim( (string) ( $item['meta_description'] ?? '' ) );
		$fallback_desc    = '' !== $custom_meta_desc
			? $custom_meta_desc
			: sprintf( 'Essential %s guide for Vietnam travelers: Quick Facts, practical tips, and FAQs.', $focus_kw );

		return array(
			'title'        => $title,
			'content'      => $content,
			'excerpt'      => '' !== $custom_meta_desc ? $custom_meta_desc : sprintf( 'Practical English guide on %s for international travelers visiting Vietnam, including Quick Facts and FAQs.', $focus_kw ),
			'status'       => $settings['publish_status'] ?? 'draft',
			'source_label' => __( 'Bản nháp SEO H2/H3 chuẩn (English)', 'seo-web' ),
			'seo_meta'     => array(
				'rank_math_title'         => $title,
				'rank_math_description'   => $fallback_desc,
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

		$focus_kw         = (string) ( $item['focus_keyword'] ?: $item['title'] );
		$custom_meta_desc = trim( (string) ( $item['meta_description'] ?? '' ) );
		$auto_desc        = wp_trim_words( wp_strip_all_tags( $html ), 24 );
		return array(
			'title'        => $item['title'],
			'content'      => $html,
			'excerpt'      => '' !== $custom_meta_desc ? $custom_meta_desc : wp_trim_words( wp_strip_all_tags( $html ), 28 ),
			'status'       => $settings['publish_status'] ?? 'draft',
			'source_label' => 'OpenAI (' . $model . ')',
			'seo_meta'     => array(
				'rank_math_title'         => $item['title'],
				'rank_math_description'   => '' !== $custom_meta_desc ? $custom_meta_desc : $auto_desc,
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

		$focus_kw         = (string) ( $item['focus_keyword'] ?: $item['title'] );
		$custom_meta_desc = trim( (string) ( $item['meta_description'] ?? '' ) );
		$auto_desc        = wp_trim_words( wp_strip_all_tags( $html ), 24 );
		return array(
			'title'        => $item['title'],
			'content'      => $html,
			'excerpt'      => '' !== $custom_meta_desc ? $custom_meta_desc : wp_trim_words( wp_strip_all_tags( $html ), 28 ),
			'status'       => $settings['publish_status'] ?? 'draft',
			'source_label' => 'Gemini (' . $model . ')',
			'seo_meta'     => array(
				'rank_math_title'         => $item['title'],
				'rank_math_description'   => '' !== $custom_meta_desc ? $custom_meta_desc : $auto_desc,
				'rank_math_focus_keyword' => $focus_kw,
			),
		);
	}

	/**
	 * Automatically detect Search Intent from top SERP results (via SEO_Web_SERP_Lookup) or keyword signals.
	 *
	 * @param array  $item       Queue item.
	 * @param string $target_url Target website URL.
	 * @return array { intent: string, source: string, serp_context: string }
	 */
	public function detect_search_intent_from_serp( array $item, $target_url = '' ) {
		$focus_kw = trim( (string) ( ! empty( $item['focus_keyword'] ) ? $item['focus_keyword'] : ( $item['title'] ?? '' ) ) );
		$sec_kws  = trim( (string) ( $item['secondary_keywords'] ?? '' ) );
		$title    = trim( (string) ( $item['title'] ?? '' ) );

		$serp_texts   = array();
		$serp_context = '';
		$source       = 'keyword_signals';

		if ( '' !== $focus_kw && class_exists( 'SEO_Web_SERP_Lookup' ) ) {
			$serp = SEO_Web_SERP_Lookup::lookup( $focus_kw, $target_url );
			if ( is_array( $serp ) && 'fetched' === ( $serp['status'] ?? '' ) && ! empty( $serp['results'] ) ) {
				$source = 'serp';
				$angles = array();
				foreach ( array_slice( $serp['results'], 0, 5 ) as $res ) {
					$r_title   = sanitize_text_field( (string) ( $res['title'] ?? '' ) );
					$r_snippet = sanitize_text_field( (string) ( $res['snippet'] ?? '' ) );
					if ( '' !== $r_title ) {
						$serp_texts[] = $r_title . ' ' . $r_snippet;
						$angles[]     = '- ' . $r_title;
					}
				}
				if ( ! empty( $angles ) ) {
					$serp_context = "Top SERP topic angles (for intent reference only, do NOT mention external website names):\n" . implode( "\n", $angles );
				}
			}
		}

		$corpus = mb_strtolower( trim( implode( ' ', $serp_texts ) . ' ' . $focus_kw . ' ' . $sec_kws . ' ' . $title ), 'UTF-8' );
		$intent = 'Informational';

		if ( preg_match( '/\b(book|booking|ticket|tickets|buy|order|reserve|reservation|package|deal|discount|price|prices|cost|fee|tour)\b/u', $corpus ) ) {
			$intent = 'Transactional';
		} elseif ( preg_match( '/\b(best|top|review|reviews|compare|comparison|vs|worth it|alternative|alternatives|recommended)\b/u', $corpus ) ) {
			$intent = 'Commercial';
		} elseif ( preg_match( '/\b(official|login|website|address|contact|map|hours)\b/u', $corpus ) ) {
			$intent = 'Navigational';
		}

		return array(
			'intent'       => $intent,
			'source'       => $source,
			'serp_context' => $serp_context,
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
			. "Search Intent (auto-detected): %s.\n"
			. "Topic Cluster: %s.\n"
			. "Content Type: %s.\n"
			. "Verified Related Landing Page (for internal link): %s.\n"
			. "Target Audience: %s.\n"
			. "Editorial Notes: %s.\n"
			. "%s\n"
			. "Apply all SEO & Editorial Rules:\n%s",
			$language,
			(string) ( $item['title'] ?? '' ),
			$focus_kw,
			(string) ( $item['secondary_keywords'] ?? '' ),
			(string) ( $item['search_intent'] ?? 'Informational' ),
			(string) ( $item['topic_cluster'] ?? '' ),
			(string) ( ! empty( $item['content_type'] ) ? $item['content_type'] : 'blog' ),
			$lp_url,
			$audience,
			(string) ( $item['notes'] ?? '' ),
			! empty( $item['serp_context'] ) ? "\n" . $item['serp_context'] . "\n" : '',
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

	/**
	 * Suggest 3 SEO Meta Title & Meta Description pairs from Focus Keyword, Cluster, SERP, GSC/GA4, and Google Trends.
	 *
	 * @param int   $web_id Website post ID.
	 * @param array $input  Input fields (focus_keyword, secondary_keywords, topic_cluster).
	 * @return array|WP_Error
	 */
	public function suggest_seo_meta( $web_id, array $input ) {
		$focus_kw = sanitize_text_field( trim( (string) ( $input['focus_keyword'] ?? '' ) ) );
		$sec_kws  = sanitize_text_field( trim( (string) ( $input['secondary_keywords'] ?? '' ) ) );
		$cluster  = sanitize_text_field( trim( (string) ( $input['topic_cluster'] ?? '' ) ) );

		if ( '' === $focus_kw ) {
			return new WP_Error( 'missing_focus_keyword', __( 'Vui lòng nhập Focus Keyword trước khi tạo gợi ý Meta Title & Description.', 'seo-web' ) );
		}

		$settings   = $this->settings->get_settings( $web_id );
		$target_url = (string) ( $settings['target_site_url'] ?? '' );

		// 1. Top SERP + Intent.
		$intent_info = $this->detect_search_intent_from_serp(
			array(
				'focus_keyword'      => $focus_kw,
				'secondary_keywords' => $sec_kws,
				'title'              => $cluster,
			),
			$target_url
		);
		$serp_status = ( 'serp' === $intent_info['source'] )
			? sprintf( __( 'SERP API: Đã phân tích Top SERP (Intent: %s)', 'seo-web' ), $intent_info['intent'] )
			: sprintf( __( 'SERP API: Chưa cấu hình provider (suy luận Intent từ từ khóa: %s)', 'seo-web' ), $intent_info['intent'] );

		// 2. GSC + GA4 cache.
		$gsc_ga      = $this->collect_gsc_ga_signals( $web_id, $focus_kw, $cluster );
		$gsc_status  = $gsc_ga['has_data']
			? sprintf( __( 'GSC/GA4: Đã đọc %d tín hiệu liên quan từ cache (%d ngày)', 'seo-web' ), count( $gsc_ga['related_queries'] ) + count( $gsc_ga['related_pages'] ), $gsc_ga['days'] )
			: __( 'GSC/GA4: Chưa có dữ liệu cache (hãy mở Tab SEO để đồng bộ)', 'seo-web' );

		// 3. Google Trends hook + GSC movers_up fallback.
		$trends_data   = apply_filters( 'seo_web_google_trends_lookup', null, $focus_kw, $cluster );
		$trends_status = '';
		$trends_notes  = '';
		if ( ! empty( $trends_data ) && ! is_wp_error( $trends_data ) ) {
			$trends_status = __( 'Google Trends: Đã lấy dữ liệu xu hướng từ provider', 'seo-web' );
			$trends_notes  = is_string( $trends_data ) ? sanitize_text_field( $trends_data ) : wp_json_encode( $trends_data );
		} else {
			if ( ! empty( $gsc_ga['movers_up'] ) ) {
				$trends_status = __( 'Google Trends: Chưa gắn provider ngoài — đang kết hợp tín hiệu tăng trưởng GSC', 'seo-web' );
				$trends_notes  = 'Trending GSC queries: ' . implode( ', ', array_slice( $gsc_ga['movers_up'], 0, 4 ) );
			} else {
				$trends_status = __( 'Google Trends: Chưa gắn provider ngoài (hook seo_web_google_trends_lookup)', 'seo-web' );
			}
		}

		// 4. Option 1: Try AI if configured in Global Plugin Settings, else multi-angle deterministic fallback.
		$ai_cfg      = $this->settings->get_effective_ai_config( $web_id );
		$ai_provider = (string) ( $ai_cfg['ai_provider'] ?? 'fallback_seo_draft' );
		$ai_key      = trim( (string) ( $ai_cfg['ai_api_key'] ?? '' ) );
		$suggestions = array();
		$mode        = 'fallback';

		if ( in_array( $ai_provider, array( 'openai', 'gemini' ), true ) && '' !== $ai_key && 1 !== preg_match( '/^\*+$/', $ai_key ) ) {
			$ai_res = $this->call_ai_for_meta_suggestions(
				$ai_cfg,
				array(
					'focus_keyword'      => $focus_kw,
					'secondary_keywords' => $sec_kws,
					'topic_cluster'      => $cluster,
					'intent'             => $intent_info['intent'],
					'serp_context'       => $intent_info['serp_context'],
					'gsc_ga'             => $gsc_ga,
					'trends_notes'       => $trends_notes,
				)
			);
			if ( ! is_wp_error( $ai_res ) && ! empty( $ai_res ) ) {
				$suggestions = $ai_res;
				$mode        = 'ai';
			}
		}

		if ( empty( $suggestions ) ) {
			$suggestions = $this->build_fallback_meta_suggestions(
				$focus_kw,
				$sec_kws,
				$cluster,
				$intent_info['intent'],
				$gsc_ga,
				$trends_notes
			);
		}

		return array(
			'mode'        => $mode,
			'intent'      => $intent_info['intent'],
			'suggestions' => $suggestions,
			'sources'     => array(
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
	private function collect_gsc_ga_signals( $web_id, $focus_kw, $cluster ) {
		$analytics = null;
		$used_days = 28;
		foreach ( array( 28, 7, 90 ) as $d ) {
			$cached = get_transient( sprintf( 'seo_web_analytics_%d_%d', intval( $web_id ), $d ) );
			if ( is_array( $cached ) ) {
				$analytics = $cached;
				$used_days = $d;
				break;
			}
		}

		if ( ! is_array( $analytics ) ) {
			return array(
				'has_data'        => false,
				'days'            => 0,
				'related_queries' => array(),
				'related_pages'   => array(),
				'movers_up'       => array(),
			);
		}

		$needle_parts = array_filter(
			preg_split( '/\s+/', mb_strtolower( trim( $focus_kw . ' ' . $cluster ), 'UTF-8' ) ),
			function ( $w ) {
				return mb_strlen( $w, 'UTF-8' ) >= 3;
			}
		);

		$related_queries = array();
		foreach ( ( $analytics['query_pages'] ?? array() ) as $qp ) {
			$q = (string) ( $qp['query'] ?? '' );
			if ( '' === $q ) {
				continue;
			}
			$qlc = mb_strtolower( $q, 'UTF-8' );
			foreach ( $needle_parts as $np ) {
				if ( false !== mb_strpos( $qlc, $np, 0, 'UTF-8' ) ) {
					$related_queries[] = sprintf( '%s (imp:%d, clk:%d, pos:%.1f)', $q, (int) ( $qp['impressions'] ?? 0 ), (int) ( $qp['clicks'] ?? 0 ), (float) ( $qp['position'] ?? 0 ) );
					break;
				}
			}
			if ( count( $related_queries ) >= 5 ) {
				break;
			}
		}

		$movers_up = array();
		foreach ( ( $analytics['keyword_analytics']['movers_up'] ?? array() ) as $m ) {
			$mq = trim( (string) ( $m['query'] ?? '' ) );
			if ( '' !== $mq ) {
				$movers_up[] = $mq;
			}
			if ( count( $movers_up ) >= 6 ) {
				break;
			}
		}

		$related_pages = array();
		foreach ( ( $analytics['pages'] ?? array() ) as $pg ) {
			$url = (string) ( $pg['page'] ?? '' );
			if ( '' === $url ) {
				continue;
			}
			$ulc = mb_strtolower( $url, 'UTF-8' );
			foreach ( $needle_parts as $np ) {
				if ( false !== mb_strpos( $ulc, $np, 0, 'UTF-8' ) ) {
					$related_pages[] = sprintf( '%s (sessions:%d, eng:%.0f%%)', $url, (int) ( $pg['sessions'] ?? 0 ), (float) ( ( $pg['engagementRate'] ?? 0 ) * 100 ) );
					break;
				}
			}
			if ( count( $related_pages ) >= 3 ) {
				break;
			}
		}

		return array(
			'has_data'        => true,
			'days'            => $used_days,
			'related_queries' => $related_queries,
			'related_pages'   => $related_pages,
			'movers_up'       => $movers_up,
		);
	}

	/**
	 * Call configured AI provider to generate 3 Meta Title + Meta Description pairs.
	 *
	 * @param array $ai_cfg  AI config.
	 * @param array $context Collected SEO signals.
	 * @return array|WP_Error
	 */
	private function call_ai_for_meta_suggestions( array $ai_cfg, array $context ) {
		$provider = $ai_cfg['ai_provider'];
		$api_key  = $ai_cfg['ai_api_key'];
		$model    = ! empty( $ai_cfg['ai_model'] ) ? $ai_cfg['ai_model'] : ( 'gemini' === $provider ? 'gemini-1.5-flash' : 'gpt-4o-mini' );

		$sys = 'You are an expert English SEO copywriter for international travelers visiting Vietnam. '
			. 'Return ONLY valid JSON array of 3 objects: [{"angle":"...","title":"...","meta_description":"..."}]. '
			. 'Strict limits: each "title" MUST be <= 60 characters (concise, compelling, includes Focus Keyword naturally, no clickbait); '
			. 'each "meta_description" MUST be between 115 and 158 characters (includes Focus Keyword naturally, clear value + natural CTA). No markdown fences.';

		$usr = sprintf(
			"Focus Keyword: %s\nSecondary Keywords: %s\nContent Cluster: %s\nDetected Search Intent: %s\nSERP Context: %s\nGSC Related Queries: %s\nGA4 Related Pages: %s\nTrends: %s",
			$context['focus_keyword'],
			$context['secondary_keywords'],
			$context['topic_cluster'],
			$context['intent'],
			$context['serp_context'] ?: 'None',
			! empty( $context['gsc_ga']['related_queries'] ) ? implode( '; ', $context['gsc_ga']['related_queries'] ) : 'None',
			! empty( $context['gsc_ga']['related_pages'] ) ? implode( '; ', $context['gsc_ga']['related_pages'] ) : 'None',
			$context['trends_notes'] ?: 'None'
		);

		$raw_text = '';
		if ( 'openai' === $provider ) {
			$res = wp_remote_post(
				'https://api.openai.com/v1/chat/completions',
				array(
					'timeout' => 30,
					'headers' => array(
						'Authorization' => 'Bearer ' . $api_key,
						'Content-Type'  => 'application/json',
					),
					'body'    => wp_json_encode(
						array(
							'model'    => $model,
							'messages' => array(
								array( 'role' => 'system', 'content' => $sys ),
								array( 'role' => 'user', 'content' => $usr ),
							),
						)
					),
				)
			);
			if ( ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res ) ) {
				$body     = json_decode( wp_remote_retrieve_body( $res ), true );
				$raw_text = (string) ( $body['choices'][0]['message']['content'] ?? '' );
			}
		} elseif ( 'gemini' === $provider ) {
			$g_model = false !== stripos( $model, 'gemini' ) ? $model : 'gemini-1.5-flash';
			$url     = sprintf( 'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent?key=%s', rawurlencode( $g_model ), rawurlencode( $api_key ) );
			$res     = wp_remote_post(
				$url,
				array(
					'timeout' => 30,
					'headers' => array( 'Content-Type' => 'application/json' ),
					'body'    => wp_json_encode(
						array(
							'systemInstruction' => array( 'parts' => array( array( 'text' => $sys ) ) ),
							'contents'          => array( array( 'parts' => array( array( 'text' => $usr ) ) ) ),
						)
					),
				)
			);
			if ( ! is_wp_error( $res ) && 200 === (int) wp_remote_retrieve_response_code( $res ) ) {
				$body     = json_decode( wp_remote_retrieve_body( $res ), true );
				$raw_text = (string) ( $body['candidates'][0]['content']['parts'][0]['text'] ?? '' );
			}
		}

		$raw_text = trim( (string) preg_replace( '/^```json\s*|\s*```$/i', '', trim( $raw_text ) ) );
		$decoded  = json_decode( $raw_text, true );
		if ( ! is_array( $decoded ) ) {
			return new WP_Error( 'ai_meta_parse_failed', __( 'AI không trả về JSON hợp lệ.', 'seo-web' ) );
		}

		$out = array();
		foreach ( array_slice( $decoded, 0, 3 ) as $row ) {
			$t = sanitize_text_field( trim( (string) ( $row['title'] ?? '' ) ) );
			$d = sanitize_text_field( trim( (string) ( $row['meta_description'] ?? '' ) ) );
			if ( '' === $t || '' === $d ) {
				continue;
			}
			if ( mb_strlen( $t, 'UTF-8' ) > 60 ) {
				$t = mb_substr( $t, 0, 57, 'UTF-8' ) . '...';
			}
			if ( mb_strlen( $d, 'UTF-8' ) > 160 ) {
				$d = mb_substr( $d, 0, 157, 'UTF-8' ) . '...';
			}
			$out[] = array(
				'angle'            => sanitize_text_field( (string) ( $row['angle'] ?? 'SEO' ) ),
				'title'            => $t,
				'meta_description' => $d,
			);
		}

		return $out;
	}

	/**
	 * Multi-angle deterministic Meta Title & Description fallback tailored to Keyword, Cluster, Intent & Year.
	 *
	 * @param string $focus_kw     Focus keyword.
	 * @param string $sec_kws      Secondary keywords.
	 * @param string $cluster      Content cluster.
	 * @param string $intent       Search intent.
	 * @param array  $gsc_ga       GSC/GA4 signals.
	 * @param string $trends_notes Trends notes.
	 * @return array[]
	 */
	private function build_fallback_meta_suggestions( $focus_kw, $sec_kws, $cluster, $intent, array $gsc_ga, $trends_notes ) {
		$kw_title   = ucwords( $focus_kw );
		$year       = gmdate( 'Y' );
		$sec_first  = '';
		if ( '' !== $sec_kws ) {
			$parts     = array_filter( array_map( 'trim', explode( ',', $sec_kws ) ) );
			$sec_first = ! empty( $parts[0] ) ? $parts[0] : '';
		}

		$cluster_tag = '' !== $cluster ? $cluster : 'Vietnam';

		$raw_candidates = array(
			array(
				'angle' => sprintf( __( 'Thực tế & Kinh nghiệm (%s)', 'seo-web' ), $intent ),
				'title' => array(
					sprintf( '%s: Practical Guide (%s)', $kw_title, $year ),
					sprintf( '%s: Complete %s Guide', $kw_title, $cluster_tag ),
					sprintf( '%s: Essential Tips', $kw_title ),
					$kw_title,
				),
				'desc'  => sprintf(
					'Planning %s? Discover practical %s tips, local insights, and honest advice for international travelers in Vietnam. Read the full guide now.',
					$focus_kw,
					'' !== $sec_first ? $sec_first : strtolower( $cluster_tag )
				),
			),
			array(
				'angle' => __( 'Hỏi đáp & Chuẩn bị nhanh', 'seo-web' ),
				'title' => array(
					sprintf( '%s: What to Know Before You Go', $kw_title ),
					sprintf( '%s Tips for Travelers (%s)', $kw_title, $year ),
					sprintf( '%s Travel Tips', $kw_title ),
					$kw_title,
				),
				'desc'  => sprintf(
					'Get quick facts on %s before your Vietnam trip. Learn timing, what to prepare, and common mistakes to avoid. Explore our step-by-step checklist.',
					$focus_kw
				),
			),
			array(
				'angle' => ( 'Commercial' === $intent || 'Transactional' === $intent )
					? __( 'So sánh & Lựa chọn tối ưu', 'seo-web' )
					: __( 'Xu hướng & Gợi ý nổi bật', 'seo-web' ),
				'title' => array(
					sprintf( '%s: Best Options & Tips (%s)', $kw_title, $year ),
					sprintf( 'How to Plan %s in %s', $kw_title, $year ),
					sprintf( 'Best %s Guide', $kw_title ),
					$kw_title,
				),
				'desc'  => sprintf(
					'Compare the best ways to experience %s in %s. Clear tips, realistic expectations, and FAQs tailored for Vietnam visitors. Plan smarter today.',
					$focus_kw,
					$year
				),
			),
		);

		$results = array();
		foreach ( $raw_candidates as $cand ) {
			$picked_title = $cand['title'][ count( $cand['title'] ) - 1 ];
			foreach ( $cand['title'] as $t_opt ) {
				if ( mb_strlen( $t_opt, 'UTF-8' ) <= 60 ) {
					$picked_title = $t_opt;
					break;
				}
			}
			if ( mb_strlen( $picked_title, 'UTF-8' ) > 60 ) {
				$picked_title = mb_substr( $picked_title, 0, 57, 'UTF-8' ) . '...';
			}

			$desc = trim( $cand['desc'] );
			if ( mb_strlen( $desc, 'UTF-8' ) > 160 ) {
				$desc = mb_substr( $desc, 0, 157, 'UTF-8' ) . '...';
			}

			$results[] = array(
				'angle'            => $cand['angle'],
				'title'            => $picked_title,
				'meta_description' => $desc,
			);
		}

		return $results;
	}

	/**
	 * AJAX handler: generate SEO Meta Title & Meta Description suggestions.
	 *
	 * @return void
	 */
	public function ajax_suggest_meta() {
		check_ajax_referer( 'seo_web_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Bạn không có đủ quyền thực hiện thao tác này.', 'seo-web' ) ), 403 );
		}

		$web_id = isset( $_POST['web_id'] ) ? intval( $_POST['web_id'] ) : 0;
		if ( ! $web_id || SEO_Web_CPT_Web::POST_TYPE !== get_post_type( $web_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Website được chọn không hợp lệ.', 'seo-web' ) ) );
		}

		$res = $this->suggest_seo_meta( $web_id, wp_unslash( $_POST ) );
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => $res->get_error_message() ) );
		}

		wp_send_json_success( $res );
	}
}
