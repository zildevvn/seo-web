<?php
/**
 * Module 09: Growth Roadmap (Lộ trình phát triển web 30-60-90 ngày).
 *
 * @package SEO_Web
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Synthesizes GSC, GA4, Crawl, Content Intelligence, Conversions, and Action Plan into a phased roadmap.
 */
class SEO_Web_Growth_Roadmap {

	/**
	 * Persistence repository.
	 *
	 * @var SEO_Web_Growth_Roadmap_Repository
	 */
	private $repository;

	/**
	 * Constructor.
	 *
	 * @param SEO_Web_Growth_Roadmap_Repository|null $repository Optional repository.
	 */
	public function __construct( SEO_Web_Growth_Roadmap_Repository $repository = null ) {
		$this->repository = $repository ? $repository : new SEO_Web_Growth_Roadmap_Repository();

		add_action( 'wp_ajax_seo_web_roadmap_update_item', array( $this, 'ajax_update_item' ) );
	}

	/**
	 * Retrieve repository instance.
	 *
	 * @return SEO_Web_Growth_Roadmap_Repository
	 */
	public function get_repository() {
		return $this->repository;
	}

	/**
	 * Build data-driven 30-60-90 day roadmap from existing analytics_context (zero duplicate API calls).
	 *
	 * @param int   $web_id            Website post ID.
	 * @param array $analytics_context Combined analytics payload.
	 * @return array
	 */
	public function build( $web_id, array $analytics_context ) {
		$web_id     = intval( $web_id );
		$site_title = get_the_title( $web_id );
		$period     = $analytics_context['period'] ?? array( 'start' => '', 'end' => '' );
		$period_str = ( ! empty( $period['start'] ) && ! empty( $period['end'] ) )
			? $period['start'] . ' → ' . $period['end']
			: __( 'Chưa xác định khoảng thời gian', 'seo-web' );

		$kpis        = $analytics_context['kpis'] ?? array();
		$gsc         = $kpis['gsc'] ?? array();
		$ga4         = $kpis['ga4'] ?? array();
		$conversions = $analytics_context['conversions'] ?? array();
		$crawl       = $analytics_context['technical']['crawl'] ?? array();
		$crawl_sum   = $crawl['summary'] ?? array();
		$crawl_pages = $crawl['pages'] ?? array();
		$ci          = $analytics_context['content_intelligence'] ?? array();
		$ap_tasks    = $analytics_context['action_plan']['tasks'] ?? array();

		$declining   = $analytics_context['declining_pages'] ?? array();
		$striking    = $analytics_context['striking_distance'] ?? array();
		$low_ctr     = $analytics_context['low_ctr'] ?? array();
		$landing     = $analytics_context['landing_pages'] ?? array();
		$cannib      = $ci['cannibalization'] ?? array();
		$low_conv    = $ci['low_conv_pages'] ?? array();
		$audit       = $ci['content_audit'] ?? array();

		$ap_by_rule = array();
		foreach ( $ap_tasks as $task ) {
			if ( ! empty( $task['rule_type'] ) ) {
				$ap_by_rule[ $task['rule_type'] ] = $task;
			}
		}

		// Identify missing data & site condition for adaptive roadmap ordering.
		$missing_data = array();
		if ( empty( $analytics_context['top_queries'] ) && empty( $landing ) ) {
			$missing_data[] = __( 'Chưa có dữ liệu từ khóa/trang từ Google Search Console.', 'seo-web' );
		}
		if ( empty( $ga4['sessions'] ) && empty( $ga4['users'] ) ) {
			$missing_data[] = __( 'Chưa có dữ liệu Organic Sessions / Users từ GA4.', 'seo-web' );
		}
		if ( empty( $conversions['has_tracking'] ) ) {
			$missing_data[] = __( 'GA4 chưa ghi nhận Key Events (Leads/Booking) hoặc Doanh thu cho kênh Organic Search.', 'seo-web' );
		}

		$has_severe_tech = ( (int) ( $crawl_sum['errors_4xx5xx'] ?? 0 ) > 0 )
			|| ( (int) ( $crawl_sum['broken_links'] ?? 0 ) > 0 )
			|| ( (int) ( $crawl_sum['missing_canon'] ?? 0 ) > 0 )
			|| ( (int) ( $crawl_sum['missing_h1'] ?? 0 ) > 0 );

		$items = array();

		// =====================================================================
		// GIAI ĐOẠN 1: ỔN ĐỊNH VÀ THU HOẠCH NHANH (0–30 NGÀY)
		// =====================================================================
		if ( $has_severe_tech ) {
			$tech_urls = array();
			foreach ( $crawl_pages as $cp ) {
				$code = (int) ( $cp['status_code'] ?? 0 );
				if ( $code >= 400 || 0 === $code || 'missing' === ( $cp['canonical_status'] ?? '' ) || 0 === (int) ( $cp['h1_count'] ?? 1 ) || ! empty( $cp['broken_links'] ) ) {
					$tech_urls[] = $cp['url'];
				}
			}

			$items[] = array(
				'slug'                   => 'p1_technical_stability',
				'phase'                  => '30d',
				'title'                  => __( 'Khắc phục lỗi Technical SEO ảnh hưởng Indexability & truy cập', 'seo-web' ),
				'problem_or_opportunity' => sprintf(
					__( 'Phát hiện lỗi kỹ thuật khi crawl %1$d trang: %2$d trang lỗi HTTP 4xx/5xx, %3$d trang thiếu Canonical, %4$d trang thiếu H1, %5$d Broken Links.', 'seo-web' ),
					(int) ( $crawl_sum['crawled_count'] ?? 0 ),
					(int) ( $crawl_sum['errors_4xx5xx'] ?? 0 ),
					(int) ( $crawl_sum['missing_canon'] ?? 0 ),
					(int) ( $crawl_sum['missing_h1'] ?? 0 ),
					(int) ( $crawl_sum['broken_links'] ?? 0 )
				),
				'evidence_type'          => __( 'Đã xác minh bằng dữ liệu', 'seo-web' ),
				'evidence'               => __( 'Dữ liệu crawl trực tiếp HTML & HTTP status trong Tab 05. Technical SEO.', 'seo-web' ),
				'related_targets'        => array_slice( $tech_urls, 0, 5 ),
				'action_plan_ref'        => '',
				'goal'                   => __( 'Đưa toàn bộ trang quan trọng về HTTP 200 OK, đủ Canonical, 1 thẻ H1 và 0 Broken Links.', 'seo-web' ),
				'steps'                  => array(
					__( 'Kiểm tra danh sách URL lỗi tại Tab 05. Technical SEO.', 'seo-web' ),
					__( 'Sửa các trang trả về HTTP 4xx/5xx hoặc chuỗi redirect dài.', 'seo-web' ),
					__( 'Bổ sung thẻ Canonical chuẩn và đúng 1 thẻ H1 cho các trang còn thiếu; thay thế các liên kết nội bộ bị gãy.', 'seo-web' ),
				),
				'kpi'                    => array(
					'group'           => 'Technical',
					'metric'          => 'HTTP Status / Canonical / Broken Links',
					'baseline'        => sprintf( __( '4xx/5xx: %1$d | Thiếu Canonical: %2$d | Broken Links: %3$d', 'seo-web' ), (int) ( $crawl_sum['errors_4xx5xx'] ?? 0 ), (int) ( $crawl_sum['missing_canon'] ?? 0 ), (int) ( $crawl_sum['broken_links'] ?? 0 ) ),
					'baseline_period' => $period_str,
					'target'          => __( '0 lỗi HTTP 4xx/5xx, 0 thiếu Canonical, 0 Broken Links', 'seo-web' ),
					'eval_window'     => __( '7–14 ngày sau sửa', 'seo-web' ),
					'source'          => 'SEO_Web_Crawler',
				),
				'priority'               => 'high',
				'status'                 => 'pending',
			);
		}

		if ( isset( $ap_by_rule['c04_traffic_drop'] ) || ! empty( $declining ) ) {
			$issue4    = $ap_by_rule['c04_traffic_drop'] ?? null;
			$drop_urls = array_map( static function ( $d ) { return $d['url'] ?? $d['path'] ?? ''; }, array_slice( $declining, 0, 5 ) );
			$items[]   = array(
				'slug'                   => 'p1_rescue_traffic_drop',
				'phase'                  => '30d',
				'title'                  => __( 'Cứu các trang giảm Click & Impressions so với kỳ trước (Issue 04)', 'seo-web' ),
				'problem_or_opportunity' => $issue4 ? $issue4['diagnosis'] : sprintf( __( 'Có %d trang suy giảm Click/Impressions so với kỳ trước.', 'seo-web' ), count( $declining ) ),
				'evidence_type'          => __( 'Đã xác minh bằng dữ liệu', 'seo-web' ),
				'evidence'               => __( 'So sánh GSC Page kỳ hiện tại vs kỳ trước + phân loại Nhóm A–E theo từng Query.', 'seo-web' ),
				'related_targets'        => array_filter( $drop_urls ),
				'action_plan_ref'        => 'Issue 04',
				'goal'                   => __( 'Chặn đứng đà giảm và phục hồi lượng Click trên các trang trọng điểm.', 'seo-web' ),
				'steps'                  => array(
					__( 'Mở Tab 07. Kế hoạch hành động → Issue 04 để xem hướng dẫn riêng theo từng URL (Nhóm A–E).', 'seo-web' ),
					__( 'Dùng nút Tra cứu Top Google trên từng Query để đối chiếu Search Intent và đối thủ.', 'seo-web' ),
					__( 'Cập nhật nội dung/Title/Meta theo đúng bằng chứng và đánh dấu Đã hoàn tất để bật đo lường 14–28 ngày.', 'seo-web' ),
				),
				'kpi'                    => array(
					'group'           => 'Organic Traffic',
					'metric'          => 'Clicks & Impressions (GSC)',
					'baseline'        => $issue4 && isset( $issue4['current_metrics']['total_clicks'] )
						? sprintf( __( '%1$s Clicks (kỳ trước: %2$s)', 'seo-web' ), number_format_i18n( (int) $issue4['current_metrics']['total_clicks'] ), number_format_i18n( (int) ( $issue4['current_metrics']['prev_clicks'] ?? 0 ) ) )
						: sprintf( __( '%d trang suy giảm', 'seo-web' ), count( $declining ) ),
					'baseline_period' => $period_str,
					'target'          => __( 'Clicks kỳ sau ≥ kỳ mốc (chặn đứng đà giảm)', 'seo-web' ),
					'eval_window'     => __( '14–28 ngày sau hoàn tất', 'seo-web' ),
					'source'          => 'GSC + Action Plan Issue 04',
				),
				'priority'               => 'high',
				'status'                 => 'pending',
			);
		}

		if ( isset( $ap_by_rule['c01_low_ctr'] ) || ! empty( $low_ctr ) ) {
			$issue1  = $ap_by_rule['c01_low_ctr'] ?? null;
			$t_list  = $issue1['checklist']['targets'] ?? array_slice( $low_ctr, 0, 5 );
			$refs    = array();
			foreach ( array_slice( $t_list, 0, 5 ) as $t ) {
				$refs[] = trim( ( $t['keyword'] ?? $t['query'] ?? '' ) . ( ! empty( $t['url'] ) ? ' (' . $t['url'] . ')' : '' ) );
			}
			$items[] = array(
				'slug'                   => 'p1_optimize_low_ctr',
				'phase'                  => '30d',
				'title'                  => __( 'Viết lại Title & Meta Description cho nhóm từ khóa hiển thị cao nhưng CTR thấp (Issue 01)', 'seo-web' ),
				'problem_or_opportunity' => $issue1 ? $issue1['diagnosis'] : sprintf( __( 'Có %d từ khóa Top đầu đang có CTR < 3%%.', 'seo-web' ), count( $low_ctr ) ),
				'evidence_type'          => __( 'Đã xác minh bằng dữ liệu', 'seo-web' ),
				'evidence'               => __( 'Dữ liệu GSC Query×Page kết hợp kiểm tra độ dài Title/Meta từ Live Page Check.', 'seo-web' ),
				'related_targets'        => array_filter( $refs ),
				'action_plan_ref'        => 'Issue 01',
				'goal'                   => __( 'Tăng tỷ lệ nhấp (CTR) mà không làm tụt thứ hạng hiện tại.', 'seo-web' ),
				'steps'                  => array(
					__( 'Mở Issue 01 trong Tab 07, đối chiếu kết quả Live Page Check (<title> và Meta Description).', 'seo-web' ),
					__( 'Đưa từ khóa chính lên đầu Title (50–60 ký tự) kèm giá trị khác biệt thực tế.', 'seo-web' ),
					__( 'Cập nhật Meta Description rõ lợi ích & CTA, sau đó Request Indexing trên GSC.', 'seo-web' ),
				),
				'kpi'                    => array(
					'group'           => 'CTR',
					'metric'          => 'CTR trung bình (%)',
					'baseline'        => $issue1 && isset( $issue1['current_metrics']['avg_ctr'] )
						? sprintf( __( '%s%% (Vị trí TB %s)', 'seo-web' ), $issue1['current_metrics']['avg_ctr'], $issue1['current_metrics']['avg_position'] ?? '—' )
						: sprintf( __( 'CTR toàn site: %s%%', 'seo-web' ), $gsc['ctr'] ?? 0 ),
					'baseline_period' => $period_str,
					'target'          => __( 'Tăng CTR ≥ +0.5% hoặc ≥ +15% tương đối, giữ vững vị trí', 'seo-web' ),
					'eval_window'     => __( '14–28 ngày sau hoàn tất', 'seo-web' ),
					'source'          => 'GSC + Live Page Check',
				),
				'priority'               => 'high',
				'status'                 => 'pending',
			);
		}

		if ( ! empty( $striking ) ) {
			$kw_refs = array_map( static function ( $q ) { return sprintf( '%s (Pos %s, %s impr)', $q['query'], $q['position'], $q['impressions'] ); }, array_slice( $striking, 0, 5 ) );
			$items[] = array(
				'slug'                   => 'p1_quick_win_keywords',
				'phase'                  => '30d',
				'title'                  => __( 'Thu hoạch nhanh nhóm từ khóa tiềm năng (Vị trí 4–15)', 'seo-web' ),
				'problem_or_opportunity' => sprintf( __( 'Có %d từ khóa đang đứng ở vị trí 4–15 với lượng hiển thị tốt, có khả năng đẩy lên Top 3 trong ngắn hạn.', 'seo-web' ), count( $striking ) ),
				'evidence_type'          => __( 'Đã xác minh bằng dữ liệu', 'seo-web' ),
				'evidence'               => __( 'Dữ liệu GSC Search Analytics lọc vị trí 4.0–15.0 sắp xếp theo Impressions.', 'seo-web' ),
				'related_targets'        => $kw_refs,
				'action_plan_ref'        => '',
				'goal'                   => __( 'Cải thiện thứ hạng nhóm từ khóa sát Top 3 để tăng Clicks tự nhiên.', 'seo-web' ),
				'steps'                  => array(
					__( 'Kiểm tra trang đích tương ứng của từng từ khóa ở Tab 02 (Bảng Query × Page).', 'seo-web' ),
					__( 'Đảm bảo từ khóa xuất hiện tự nhiên trong H1/H2 và đoạn mở đầu.', 'seo-web' ),
					__( 'Bổ sung thông tin giải đáp ý định tìm kiếm phụ còn thiếu so với Top 3.', 'seo-web' ),
				),
				'kpi'                    => array(
					'group'           => 'Visibility',
					'metric'          => 'Average Position & Clicks (GSC)',
					'baseline'        => sprintf( __( 'Vị trí TB toàn site: %s | %d từ khóa trong nhóm 4–15', 'seo-web' ), $gsc['position'] ?? 0, count( $striking ) ),
					'baseline_period' => $period_str,
					'target'          => __( 'Đẩy nhóm từ khóa trọng điểm tiến gần hoặc vào Top 3', 'seo-web' ),
					'eval_window'     => __( '30 ngày', 'seo-web' ),
					'source'          => 'GSC',
				),
				'priority'               => 'medium',
				'status'                 => 'pending',
			);
		}

		if ( empty( $conversions['has_tracking'] ) ) {
			$items[] = array(
				'slug'                   => 'p1_setup_conversion_tracking',
				'phase'                  => '30d',
				'title'                  => __( 'Kiểm tra và cấu hình Conversion Tracking (Key Events & Doanh thu) trên GA4', 'seo-web' ),
				'problem_or_opportunity' => __( 'GA4 Property hiện tại chưa ghi nhận Key Events (Leads/Booking) hoặc Doanh thu cho kênh Organic Search.', 'seo-web' ),
				'evidence_type'          => __( 'Nhận định cần kiểm tra thêm', 'seo-web' ),
				'evidence'               => __( 'Truy vấn GA4 Data API (keyEvents, totalRevenue, eventName) cho kênh Organic Search chưa có dữ liệu chuyển đổi.', 'seo-web' ),
				'related_targets'        => array( get_post_meta( $web_id, '_seo_web_url', true ) ?: $site_title ),
				'action_plan_ref'        => '',
				'goal'                   => __( 'Đo lường chính xác số lượng Leads, Booking và Doanh thu đến từ SEO.', 'seo-web' ),
				'steps'                  => array(
					__( 'Kiểm tra GA4 Admin → Events và bật đánh dấu Key Event cho sự kiện gửi form, click hotline/Zalo, đặt tour/mua hàng.', 'seo-web' ),
					__( 'Nếu có đặt hàng/booking trực tuyến, cấu hình sự kiện purchase kèm tham số value & currency.', 'seo-web' ),
					__( 'Bấm Làm mới dữ liệu sau khi có phát sinh sự kiện để đồng bộ Tab 04. Chuyển đổi.', 'seo-web' ),
				),
				'kpi'                    => array(
					'group'           => 'Conversion',
					'metric'          => 'Key Events & Total Revenue (GA4)',
					'baseline'        => __( 'Chưa có dữ liệu tracking', 'seo-web' ),
					'baseline_period' => $period_str,
					'target'          => __( 'Ghi nhận đầy đủ Key Events & giá trị chuyển đổi trên GA4', 'seo-web' ),
					'eval_window'     => __( '14–30 ngày', 'seo-web' ),
					'source'          => 'GA4',
				),
				'priority'               => 'high',
				'status'                 => 'needs_data',
			);
		}

		// =====================================================================
		// GIAI ĐOẠN 2: MỞ RỘNG VÀ LÀM SÂU NỘI DUNG (30–60 NGÀY)
		// =====================================================================
		$gap_pages = array_values( array_filter( $audit, static function ( $a ) { return ! empty( $a['gaps'] ); } ) );
		if ( ! empty( $gap_pages ) ) {
			$gap_refs = array_map( static function ( $a ) { return $a['url'] . ' (' . implode( '; ', $a['gaps'] ) . ')'; }, array_slice( $gap_pages, 0, 5 ) );
			$items[]  = array(
				'slug'                   => 'p2_content_gap_depth',
				'phase'                  => '60d',
				'title'                  => __( 'Bổ sung chiều sâu nội dung & cấu trúc H2/H3 cho các trang có Content Gap', 'seo-web' ),
				'problem_or_opportunity' => sprintf( __( 'Phát hiện %d trang đã crawl có khoảng trống cấu trúc (nội dung mỏng hoặc thiếu phân tầng H2/H3).', 'seo-web' ), count( $gap_pages ) ),
				'evidence_type'          => __( 'Đã xác minh bằng dữ liệu', 'seo-web' ),
				'evidence'               => __( 'Kết quả crawl HTML thực tế tại Tab 06. Content Intelligence.', 'seo-web' ),
				'related_targets'        => $gap_refs,
				'action_plan_ref'        => '',
				'goal'                   => __( 'Hoàn thiện cấu trúc thông tin theo đúng Search Intent của từng trang.', 'seo-web' ),
				'steps'                  => array(
					__( 'Đối chiếu các trang có cảnh báo tại Tab 06 → Kiểm tra cấu trúc nội dung thực tế.', 'seo-web' ),
					__( 'Tra cứu Top 3–10 đối thủ cho từ khóa chính của trang để xác định chủ đề thực tế còn thiếu.', 'seo-web' ),
					__( 'Bổ sung các mục H2/H3 rõ ràng (lịch trình, bảng giá, so sánh, FAQ thực tế nếu phù hợp).', 'seo-web' ),
				),
				'kpi'                    => array(
					'group'           => 'Content',
					'metric'          => 'Hiệu suất Query & Engagement trang mục tiêu',
					'baseline'        => sprintf( __( '%d trang có Content Gap được phát hiện', 'seo-web' ), count( $gap_pages ) ),
					'baseline_period' => $period_str,
					'target'          => __( 'Xử lý dứt điểm các khoảng trống chủ đề thực tế trên từng URL', 'seo-web' ),
					'eval_window'     => __( '30–60 ngày', 'seo-web' ),
					'source'          => 'SEO_Web_Crawler + GSC',
				),
				'priority'               => 'medium',
				'status'                 => 'pending',
			);
		}

		if ( ! empty( $cannib ) ) {
			$can_refs = array_map( static function ( $c ) { return sprintf( '"%s" (%d URLs, %s impr)', $c['query'], $c['url_count'], $c['total_impressions'] ); }, array_slice( $cannib, 0, 5 ) );
			$items[]  = array(
				'slug'                   => 'p2_resolve_cannibalization',
				'phase'                  => '60d',
				'title'                  => __( 'Xử lý Keyword Cannibalization & phân định lại vai trò các URL trùng từ khóa', 'seo-web' ),
				'problem_or_opportunity' => sprintf( __( 'Phát hiện %d từ khóa đang có từ 2 URL trở lên cùng cạnh tranh hiển thị trên Google.', 'seo-web' ), count( $cannib ) ),
				'evidence_type'          => __( 'Đã xác minh bằng dữ liệu', 'seo-web' ),
				'evidence'               => __( 'Dữ liệu GSC Query × Page tại Tab 06. Content Intelligence.', 'seo-web' ),
				'related_targets'        => $can_refs,
				'action_plan_ref'        => isset( $ap_by_rule['c04_traffic_drop'] ) ? 'Issue 04' : '',
				'goal'                   => __( 'Tập trung tín hiệu xếp hạng vào 1 URL chính cho mỗi Search Intent.', 'seo-web' ),
				'steps'                  => array(
					__( 'Kiểm tra bảng Keyword Cannibalization ở Tab 06 để so sánh Click, Impression và Position từng URL.', 'seo-web' ),
					__( 'Xác định 1 URL chính cho từ khóa mục tiêu; điều chỉnh Title/H1/nội dung URL phụ sang góc tiếp cận khác.', 'seo-web' ),
					__( 'Điều chỉnh Internal Link từ URL phụ trỏ về URL chính bằng anchor text tự nhiên.', 'seo-web' ),
				),
				'kpi'                    => array(
					'group'           => 'Visibility',
					'metric'          => 'Average Position & Clicks của URL chính',
					'baseline'        => sprintf( __( '%d cụm từ khóa bị cạnh tranh nội bộ', 'seo-web' ), count( $cannib ) ),
					'baseline_period' => $period_str,
					'target'          => __( 'Giảm trùng lặp hiển thị và ổn định thứ hạng URL chính', 'seo-web' ),
					'eval_window'     => __( '30–60 ngày', 'seo-web' ),
					'source'          => 'GSC Query × Page',
				),
				'priority'               => 'medium',
				'status'                 => 'pending',
			);
		}

		if ( isset( $ap_by_rule['c02_page2_push'] ) ) {
			$issue2 = $ap_by_rule['c02_page2_push'];
			$t_list = $issue2['checklist']['targets'] ?? array();
			$refs   = array();
			foreach ( array_slice( $t_list, 0, 5 ) as $t ) {
				$refs[] = trim( ( $t['keyword'] ?? '' ) . ' (Pos ' . ( $t['position'] ?? '—' ) . ')' );
			}
			$items[] = array(
				'slug'                   => 'p2_push_page2_keywords',
				'phase'                  => '60d',
				'title'                  => __( 'Đẩy Top từ khóa/trang đang nằm Trang 2 vào Trang 1 (Issue 02)', 'seo-web' ),
				'problem_or_opportunity' => $issue2['diagnosis'],
				'evidence_type'          => __( 'Đã xác minh bằng dữ liệu', 'seo-web' ),
				'evidence'               => __( 'Dữ liệu GSC Query × Page + Live Page Check trong Action Plan Issue 02.', 'seo-web' ),
				'related_targets'        => array_filter( $refs ),
				'action_plan_ref'        => 'Issue 02',
				'goal'                   => __( 'Đưa các từ khóa Trang 2 vào Top 10 (hoặc cải thiện ≥ 2.0 bậc).', 'seo-web' ),
				'steps'                  => array(
					__( 'Mở Issue 02 tại Tab 07, bổ sung từ khóa tự nhiên vào H1/mở bài nếu Live Page Check báo thiếu.', 'seo-web' ),
					__( 'Mở rộng các mục H2/FAQ đáp ứng đúng Search Intent mà Top 10 đang có.', 'seo-web' ),
					__( 'Xây dựng Internal Link có ngữ cảnh từ các bài viết cùng chủ đề có nhiều lượt xem.', 'seo-web' ),
				),
				'kpi'                    => array(
					'group'           => 'Visibility',
					'metric'          => 'Average Position (GSC)',
					'baseline'        => isset( $issue2['current_metrics']['avg_position'] )
						? sprintf( __( 'Vị trí TB: %s', 'seo-web' ), $issue2['current_metrics']['avg_position'] )
						: __( 'Trang 2', 'seo-web' ),
					'baseline_period' => $period_str,
					'target'          => __( 'Cải thiện ≥ 2.0 bậc hoặc lọt Top 10', 'seo-web' ),
					'eval_window'     => __( '14–28 ngày sau hoàn tất', 'seo-web' ),
					'source'          => 'GSC + Action Plan Issue 02',
				),
				'priority'               => 'medium',
				'status'                 => 'pending',
			);
		}

		// High-impression / low-CTR Landing Pages & Internal Linking structure.
		$high_imp_low_click_pages = array_values(
			array_filter(
				$landing,
				static function ( $p ) {
					return (int) ( $p['impressions'] ?? 0 ) >= 100 && (float) ( $p['ctr'] ?? 0.0 ) < 2.0;
				}
			)
		);
		if ( ! empty( $high_imp_low_click_pages ) ) {
			$lp_refs = array_map( static function ( $p ) { return sprintf( '%s (%s impr, CTR %s%%)', $p['page'], $p['impressions'], $p['ctr'] ); }, array_slice( $high_imp_low_click_pages, 0, 5 ) );
			$items[] = array(
				'slug'                   => 'p2_expand_topic_clusters',
				'phase'                  => '60d',
				'title'                  => __( 'Mở rộng cụm chủ đề & cải thiện Internal Linking cho Landing Page nhiều Impressions', 'seo-web' ),
				'problem_or_opportunity' => sprintf( __( 'Có %d Landing Page đang nhận ≥ 100 Impressions nhưng CTR < 2%%.', 'seo-web' ), count( $high_imp_low_click_pages ) ),
				'evidence_type'          => __( 'Đề xuất chiến lược', 'seo-web' ),
				'evidence'               => __( 'Tổng hợp Landing Pages GSC có Impressions cao nhưng tỷ lệ chuyển thành Click còn thấp.', 'seo-web' ),
				'related_targets'        => $lp_refs,
				'action_plan_ref'        => '',
				'goal'                   => __( 'Tăng độ phủ cụm chủ đề (Topic Cluster) và dòng chảy liên kết nội bộ về các trang dịch vụ/trụ cột.', 'seo-web' ),
				'steps'                  => array(
					__( 'Kiểm tra danh sách Landing Page nhiều Impressions ở Tab 03 và các Query đi kèm ở Tab 02.', 'seo-web' ),
					__( 'Tạo bài viết vệ tinh trả lời các truy vấn phụ và liên kết nội bộ về Landing Page chính.', 'seo-web' ),
					__( 'Rà soát lại sự khớp nhau giữa Search Intent của từ khóa và nội dung Landing Page.', 'seo-web' ),
				),
				'kpi'                    => array(
					'group'           => 'CTR',
					'metric'          => 'Landing Page CTR & Clicks',
					'baseline'        => sprintf( __( '%d Landing Page có CTR < 2%%', 'seo-web' ), count( $high_imp_low_click_pages ) ),
					'baseline_period' => $period_str,
					'target'          => __( 'Cải thiện CTR và lượng Clicks về nhóm trang trụ cột', 'seo-web' ),
					'eval_window'     => __( '30–60 ngày', 'seo-web' ),
					'source'          => 'GSC + GA4 Landing Pages',
				),
				'priority'               => 'medium',
				'status'                 => 'pending',
			);
		}

		// =====================================================================
		// GIAI ĐOẠN 3: TỐI ƯU CHUYỂN ĐỔI VÀ NHÂN RỘNG TĂNG TRƯỞNG (60–90 NGÀY)
		// =====================================================================
		if ( ! empty( $low_conv ) || isset( $ap_by_rule['c03_engagement_gap'] ) ) {
			$issue3   = $ap_by_rule['c03_engagement_gap'] ?? null;
			$lc_refs  = array_map( static function ( $p ) { return sprintf( '%s (%s sessions, Eng %s%%)', $p['page'], $p['sessions'], $p['engagement_rate'] ); }, array_slice( $low_conv, 0, 5 ) );
			$items[]  = array(
				'slug'                   => 'p3_optimize_conversion_engagement',
				'phase'                  => '90d',
				'title'                  => __( 'Cải thiện giữ chân & tỷ lệ chuyển đổi cho Landing Page có Organic Traffic cao (Issue 03)', 'seo-web' ),
				'problem_or_opportunity' => $issue3 ? $issue3['diagnosis'] : sprintf( __( 'Phát hiện %d trang có Organic Traffic đáng kể nhưng Engagement Rate < 45%% hoặc chưa phát sinh Key Events.', 'seo-web' ), count( $low_conv ) ),
				'evidence_type'          => __( 'Đã xác minh bằng dữ liệu', 'seo-web' ),
				'evidence'               => __( 'Dữ liệu GA4 Organic Sessions, Engagement Rate và Key Events theo Landing Page.', 'seo-web' ),
				'related_targets'        => $lc_refs,
				'action_plan_ref'        => $issue3 ? 'Issue 03' : '',
				'goal'                   => __( 'Tăng Engagement Rate và biến lượng truy cập tự nhiên thành Leads/Booking.', 'seo-web' ),
				'steps'                  => array(
					__( 'Kiểm tra phần mở đầu màn hình (above-the-fold) và nút CTA/Form đặt dịch vụ trên các trang có traffic cao.', 'seo-web' ),
					__( 'Bổ sung bằng chứng tin cậy (đánh giá khách hàng, bảng giá minh bạch, lịch trình rõ ràng).', 'seo-web' ),
					__( 'Theo dõi lại Engagement Rate và Key Events sau 14–28 ngày.', 'seo-web' ),
				),
				'kpi'                    => array(
					'group'           => 'Engagement',
					'metric'          => 'Engagement Rate & Conversion Rate (GA4)',
					'baseline'        => sprintf( __( 'Engagement Rate TB: %s%% | CR: %s%%', 'seo-web' ), $ga4['engagement_rate'] ?? 0, $conversions['conversion_rate'] ?? 0 ),
					'baseline_period' => $period_str,
					'target'          => __( 'Engagement Rate tăng ≥ +5% và phát sinh Key Events ổn định', 'seo-web' ),
					'eval_window'     => __( '14–28 ngày sau tối ưu', 'seo-web' ),
					'source'          => 'GA4',
				),
				'priority'               => 'medium',
				'status'                 => 'pending',
			);
		}

		if ( ! empty( $conversions['has_tracking'] ) ) {
			$conv_pages = array_values( array_filter( $landing, static function ( $p ) { return (int) ( $p['key_events'] ?? 0 ) > 0; } ) );
			$conv_refs  = array_map( static function ( $p ) { return sprintf( '%s (%d Key Events, %s sessions)', $p['page'], $p['key_events'], $p['sessions'] ); }, array_slice( $conv_pages, 0, 5 ) );
			$items[]    = array(
				'slug'                   => 'p3_scale_converting_pages',
				'phase'                  => '90d',
				'title'                  => __( 'Tối ưu và nhân rộng các trang đang tạo Key Events / Doanh thu', 'seo-web' ),
				'problem_or_opportunity' => sprintf( __( 'Đã ghi nhận %1$d Key Events (CR %2$s%%, Doanh thu GA4: %3$s) từ kênh Organic Search.', 'seo-web' ), (int) ( $conversions['key_events'] ?? 0 ), $conversions['conversion_rate'] ?? 0, number_format_i18n( (float) ( $conversions['revenue'] ?? 0 ) ) ),
				'evidence_type'          => __( 'Đã xác minh bằng dữ liệu', 'seo-web' ),
				'evidence'               => __( 'Dữ liệu GA4 Key Events, Total Revenue và Landing Pages.', 'seo-web' ),
				'related_targets'        => $conv_refs,
				'action_plan_ref'        => '',
				'goal'                   => __( 'Nhân rộng cấu trúc nội dung & luồng chuyển đổi hiệu quả sang các trang dịch vụ/sản phẩm tương tự.', 'seo-web' ),
				'steps'                  => array(
					__( 'Phân tích cấu trúc nội dung, vị trí CTA và từ khóa đầu vào của các trang đang tạo chuyển đổi tốt nhất.', 'seo-web' ),
					__( 'Áp dụng mẫu bố cục và luồng điều hướng tương tự cho các trang sản phẩm/tour tiềm năng khác.', 'seo-web' ),
					__( 'Theo dõi kết quả Key Events và Doanh thu hàng tháng tại Tab 04 & Tab 08.', 'seo-web' ),
				),
				'kpi'                    => array(
					'group'           => 'Revenue',
					'metric'          => 'Key Events & Total Revenue (GA4)',
					'baseline'        => sprintf( __( 'Key Events: %1$d | Doanh thu: %2$s', 'seo-web' ), (int) ( $conversions['key_events'] ?? 0 ), number_format_i18n( (float) ( $conversions['revenue'] ?? 0 ) ) ),
					'baseline_period' => $period_str,
					'target'          => __( 'Mở rộng số lượng trang tạo chuyển đổi từ SEO', 'seo-web' ),
					'eval_window'     => __( '60–90 ngày', 'seo-web' ),
					'source'          => 'GA4',
				),
				'priority'               => 'medium',
				'status'                 => 'pending',
			);
		}

		// Impact review & scaling winning pages if any Action Plan tasks are completed or movers_up exist.
		$completed_ap = array_values( array_filter( $ap_tasks, static function ( $t ) { return 'completed' === ( $t['status'] ?? '' ); } ) );
		$movers_up    = $analytics_context['keyword_analytics']['movers_up'] ?? array();
		if ( ! empty( $completed_ap ) || ! empty( $movers_up ) ) {
			$scale_refs = array();
			foreach ( array_slice( $movers_up, 0, 4 ) as $m ) {
				$scale_refs[] = sprintf( '%s (+%s bậc, %d clicks)', $m['query'], $m['pos_change'], $m['clicks'] );
			}
			foreach ( $completed_ap as $cap ) {
				$scale_refs[] = $cap['title'];
			}
			$items[] = array(
				'slug'                   => 'p3_evaluate_impact_and_scale',
				'phase'                  => '90d',
				'title'                  => __( 'Đánh giá Impact Tracking 14–28 ngày & nhân rộng mô hình tăng trưởng', 'seo-web' ),
				'problem_or_opportunity' => sprintf( __( 'Có %1$d Issue đã đánh dấu hoàn tất cần đối chiếu hiệu quả và %2$d từ khóa đang tăng hạng tốt.', 'seo-web' ), count( $completed_ap ), count( $movers_up ) ),
				'evidence_type'          => __( 'Đề xuất chiến lược', 'seo-web' ),
				'evidence'               => __( 'Tổng hợp từ Action Plan Impact Tracking và biến động từ khóa tăng hạng (Tab 02).', 'seo-web' ),
				'related_targets'        => array_slice( $scale_refs, 0, 5 ),
				'action_plan_ref'        => '',
				'goal'                   => __( 'Xác nhận hiệu quả các thay đổi SEO trước đó và mở rộng sang nhóm cơ hội tiếp theo.', 'seo-web' ),
				'steps'                  => array(
					__( 'Kiểm tra kết quả đo lường 14 & 28 ngày trên các Issue Đã hoàn tất ở Tab 07.', 'seo-web' ),
					__( 'Nếu có Issue "Chưa đạt kỳ vọng", bấm Mở lại & Tối ưu lần 2 với góc tiếp cận mới.', 'seo-web' ),
					__( 'Nhân rộng mô hình nội dung của các nhóm từ khóa đang tăng trưởng sang bộ từ khóa kế tiếp.', 'seo-web' ),
				),
				'kpi'                    => array(
					'group'           => 'Organic Traffic',
					'metric'          => 'Clicks & Organic Sessions toàn site',
					'baseline'        => sprintf( __( 'Clicks: %1$s | Organic Sessions: %2$s', 'seo-web' ), number_format_i18n( (int) ( $gsc['clicks'] ?? 0 ) ), number_format_i18n( (int) ( $ga4['sessions'] ?? 0 ) ) ),
					'baseline_period' => $period_str,
					'target'          => __( 'Duy trì đà tăng trưởng Organic Traffic & mở rộng nhóm từ khóa Top', 'seo-web' ),
					'eval_window'     => __( '60–90 ngày', 'seo-web' ),
					'source'          => 'GSC + GA4 + Impact Tracker',
				),
				'priority'               => 'low',
				'status'                 => 'pending',
			);
		}

		// Persist & merge user statuses/notes cleanly without overwriting user edits.
		$synced_items = $this->repository->sync_items( $web_id, $items );

		$summary = array(
			'total'       => count( $synced_items ),
			'high'        => 0,
			'medium'      => 0,
			'low'         => 0,
			'pending'     => 0,
			'in_progress' => 0,
			'completed'   => 0,
			'needs_data'  => 0,
		);
		foreach ( $synced_items as $it ) {
			if ( isset( $summary[ $it['priority'] ] ) ) {
				++$summary[ $it['priority'] ];
			}
			if ( isset( $summary[ $it['status'] ] ) ) {
				++$summary[ $it['status'] ];
			}
		}

		$condition_note = $has_severe_tech
			? __( 'Phát hiện vấn đề Technical SEO ưu tiên xử lý ngay ở Giai đoạn 1 (0–30 ngày) trước khi mở rộng nội dung.', 'seo-web' )
			: ( empty( $conversions['has_tracking'] )
				? __( 'Nền tảng kỹ thuật cơ bản ổn định nhưng thiếu dữ liệu Conversion Tracking trên GA4 — ưu tiên hoàn thiện đo lường ở Giai đoạn 1.', 'seo-web' )
				: __( 'Dữ liệu kỹ thuật và chuyển đổi sẵn sàng — lộ trình tập trung tối ưu CTR, phục hồi trang giảm traffic và nhân rộng chuyển đổi.', 'seo-web' ) );

		return array(
			'web_id'            => $web_id,
			'site_name'         => $site_title,
			'period'            => $period,
			'period_label'      => $period_str,
			'condition_summary' => $condition_note,
			'missing_data'      => $missing_data,
			'summary'           => $summary,
			'phases'            => array(
				'30d' => __( 'Giai đoạn 1: Ổn định và thu hoạch nhanh (0–30 ngày)', 'seo-web' ),
				'60d' => __( 'Giai đoạn 2: Mở rộng và làm sâu nội dung (30–60 ngày)', 'seo-web' ),
				'90d' => __( 'Giai đoạn 3: Tối ưu chuyển đổi và nhân rộng tăng trưởng (60–90 ngày)', 'seo-web' ),
			),
			'items'             => $synced_items,
		);
	}

	/**
	 * AJAX handler: update status, priority, or user note on a Growth Roadmap item.
	 *
	 * @return void
	 */
	public function ajax_update_item() {
		check_ajax_referer( 'seo_web_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Bạn không có đủ quyền thực hiện thao tác này.', 'seo-web' ) ), 403 );
		}

		$item_id  = isset( $_POST['item_id'] ) ? intval( $_POST['item_id'] ) : 0;
		$status   = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : null;
		$priority = isset( $_POST['priority'] ) ? sanitize_key( wp_unslash( $_POST['priority'] ) ) : null;
		$note     = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : null;

		$result = $this->repository->update_item( $item_id, $status, $priority, $note );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( array( 'item' => $result ) );
	}
}
