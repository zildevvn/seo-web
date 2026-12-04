# SEO Web

Plugin WordPress quản lý danh sách website (`web` CPT) và kết nối dữ liệu **Google Search Console (GSC)** & **Google Analytics 4 (GA4)** thông qua **Google Service Account (JSON Key)**.

- **Version:** `1.0.0`
- **Author:** `zil`
- **Text Domain:** `seo-web`
- **Yêu cầu hệ thống:** PHP có bật extension `openssl` (dùng để ký JWT RS256 xác thực Google OAuth 2.0), WordPress 6.0+.

---

## Cấu trúc thư mục

```text
seo-web/
├── seo-web.php                 # Bootstrap plugin, constants, hooks & enqueue admin assets
├── README.md                   # Tài liệu cài đặt & kết nối GSC / GA4
├── includes/
│   ├── class-cpt-web.php       # Custom Post Type 'web', Meta Boxes & Row Actions
│   ├── class-settings.php      # Trang Settings (General, API Settings, Connection Test)
│   ├── class-analytics.php     # SEO Analytics Dashboard 9 phân hệ (GSC + GA4 + Crawler + Roadmap)
│   ├── class-crawler.php       # Crawler an toàn (Status, Redirect, Canonical, Headings, Broken Links)
│   ├── class-google-api.php    # Lưu JSON credentials, ký JWT OAuth2 & query/test GSC/GA4
│   ├── roadmap/                # Module 09: Lộ trình phát triển web độc lập
│   │   ├── class-growth-roadmap-repository.php
│   │   └── class-growth-roadmap.php
│   ├── blog/                   # Tab cấp 1 Tạo Blog độc lập (Settings, Queue, Gợi ý SEO, Auto-Blog prep)
│   │   ├── class-blog-settings.php
│   │   ├── class-blog-queue.php
│   │   └── class-blog-module.php
│   └── action-plan/            # Module Action Plan độc lập (Analyzers + Live Page Check + Repository + Engine)
│       ├── interface-seo-analyzer.php
│       ├── class-live-page-checker.php
│       ├── class-action-plan-repository.php
│       ├── class-impact-tracker.php
│       ├── class-action-plan-engine.php
│       └── analyzers/
│           ├── class-c01-low-ctr-analyzer.php
│           ├── class-c02-page2-push-analyzer.php
│           ├── class-c03-engagement-gap-analyzer.php
│           └── class-c04-traffic-drop-analyzer.php
└── assets/
    ├── css/
    │   └── admin.css           # Admin design tokens, card specs & responsive meta box
    └── js/
        └── admin.js            # WAI-ARIA tabs, upload JSON key & AJAX test kết nối
```

---

## Cơ chế xác thực & API trong code hiện tại

Plugin sử dụng **Google Service Account JSON** (không dùng OAuth Client ID cho người dùng cuối):

- Code ký JWT `RS256` bằng `openssl_sign()` và đổi lấy `access_token` tại `https://oauth2.googleapis.com/token` (cache bằng WordPress Transient).
- **Scopes sử dụng:**
  - GSC: `https://www.googleapis.com/auth/webmasters.readonly`
  - GA4: `https://www.googleapis.com/auth/analytics.readonly`
- **Endpoint kiểm tra kết nối thực tế:**
  - **GSC (`seo_web_test_gsc`):** `GET https://www.googleapis.com/webmasters/v3/sites`
  - **GA4 (`seo_web_test_ga4`):**
    - Nếu đã nhập **Default GA4 Property ID**: `POST https://analyticsdata.googleapis.com/v1beta/properties/{property_id}:runReport`
    - Nếu để trống **Default GA4 Property ID**: `GET https://analyticsadmin.googleapis.com/v1beta/accountSummaries`

---

## Cài đặt Plugin

1. Đảm bảo thư mục `seo-web` nằm trong `wp-content/plugins/seo-web/`.
2. Vào **WordPress Admin → Plugins**, tìm **SEO Web** và bấm **Activate**.
3. Sau khi kích hoạt, menu **SEO Web** sẽ xuất hiện trong thanh quản trị WordPress.

---

## Hướng dẫn kết nối Google Search Console & GA4 (từng bước)

### Bước 1: Tạo Project & Bật API trên Google Cloud Console

1. Truy cập [Google Cloud Console](https://console.cloud.google.com/).
2. Chọn hoặc tạo mới một Project (ví dụ: `SEO Web Tracking`).
3. Vào **APIs & Services → Library**, tìm và bấm **Enable** cho các API sau:
   - **Google Search Console API** (bắt buộc)
   - **Google Analytics Data API** (bắt buộc để chạy report GA4 theo Property ID)
   - **Google Analytics Admin API** *(khuyến nghị bật thêm nếu muốn test GA4 khi chưa điền Default GA4 Property ID)*

### Bước 2: Tạo Service Account & Tải JSON Key

1. Vào **IAM & Admin → Service Accounts** (hoặc **APIs & Services → Credentials → Create Credentials → Service Account**).
2. Nhập tên Service Account (ví dụ `seo-web-reader`) → bấm **Create and Continue** → **Done**.
3. Click vào Service Account vừa tạo → chuyển sang tab **Keys** → **Add Key → Create new key** → chọn **JSON** → **Create**.
4. Trình duyệt sẽ tải về file `.json` chứa `project_id`, `client_email`, `private_key`. Hãy lưu file này an toàn.

### Bước 3: Upload JSON Key vào Plugin `SEO Web`

1. Trong WordPress Admin, vào **SEO Web → Cài đặt**.
2. Chuyển sang tab **Cấu hình API**.
3. Tại mục **Tệp khóa Service Account JSON**, chọn file `.json` vừa tải ở Bước 2 → bấm **Tải lên & Lưu khóa**.
4. Khi thành công:
   - Badge trạng thái chuyển sang **Đã cấu hình**.
   - Sao chép địa chỉ email hiển thị tại dòng **Email Service Account** (`client_email`, dạng `ten-service@project-id.iam.gserviceaccount.com`).

### Bước 4: Cấp quyền trên Google Search Console (GSC)

1. Mở [Google Search Console](https://search.google.com/search-console/) và chọn Property muốn theo dõi.
2. Vào **Settings → Users and permissions → Add user**.
3. Dán `client_email` đã sao chép ở Bước 3.
4. Chọn quyền tối thiểu là **Restricted** (chỉ đọc) hoặc **Full** → bấm **Add**.

### Bước 5: Cấp quyền trên Google Analytics 4 (GA4)

1. Mở [Google Analytics](https://analytics.google.com/) → vào **Admin** (biểu tượng bánh răng).
2. Tại cột **Property**, chọn **Property Access Management** (hoặc *Account Access Management* nếu muốn cấp cho nhiều property).
3. Bấm dấu **+** → **Add users** → dán `client_email` vào.
4. Chọn vai trò tối thiểu là **Viewer** (Người xem) → bấm **Add**.
5. Vào **Admin → Property → Property details** để lấy **Property ID** (chỉ lấy dãy số, ví dụ `123456789`, không lấy tiền tố `properties/`).

### Bước 6: Cấu hình GA4 Property ID mặc định & Kiểm tra kết nối

1. Quay lại **SEO Web → Cài đặt → Cài đặt chung**:
   - **Khoảng thời gian mặc định:** Chọn `7 ngày qua`, `28 ngày qua` hoặc `90 ngày qua`.
   - **Thời gian lưu Cache API (phút):** Thời gian cache (từ `5` đến `1440` phút).
   - **GA4 Property ID mặc định:** Nhập dãy số Property ID (ví dụ `123456789`).
   - Bấm **Lưu cài đặt**.
2. Chuyển sang tab **Kiểm tra kết nối**:
   - Bấm **Kiểm tra kết nối GSC** → thông báo xanh hiển thị số property GSC truy cập được.
   - Bấm **Kiểm tra kết nối GA4** → thông báo xanh xác nhận kết nối GA4 thành công.

---

## Cách thêm Website vào CPT `web`

1. Vào **SEO Web → Thêm Website mới**.
2. Nhập **Tên Website** (tiêu đề bài viết).
3. Trong hộp **Cấu hình SEO & Thuộc tính Website**, điền:
   - **URL Website:** URL chính của website (ví dụ `https://example.com`).
   - **Google Search Console Property:**
     - Domain property: `sc-domain:example.com`
     - URL-prefix property: `https://example.com/` (có dấu `/` ở cuối nếu khai báo trên GSC có `/`).
   - **GA4 Property ID:** Dãy số ID của GA4 (ví dụ `123456789`).
   - **Trạng thái theo dõi:** `Đang hoạt động` hoặc `Tạm dừng`.
   - **Ghi chú SEO:** Ghi chú nội bộ (nếu có).
4. Bấm **Đăng / Cập nhật** để lưu.

---

## Phân tích SEO (SEO Analytics & Insights Dashboard)

Sau khi đã cấu hình Service Account JSON và điền `GSC Property` + `GA4 Property ID` cho website:

1. **Cách truy cập:**
   - Bấm **Xem Phân tích** ngay tại hàng của website trong **SEO Web → Tất cả Website**, hoặc ở header của Meta Box trong trang chỉnh sửa website.
   - Hoặc vào trực tiếp **SEO Web → Phân tích SEO** (`admin.php?page=seo-web-analytics&web_id={post_id}`) và dùng dropdown chuyển nhanh giữa các website đang hoạt động.
2. **Kiến trúc 2 Tab cấp 1 trên màn hình quản lý Website (`seo-web-analytics`):**
   - **Tab 1: SEO (9 phân hệ):**
     - **01. Overview:** 8 chỉ số KPI (GSC Clicks, Impressions, CTR, Position; GA4 Organic Sessions, Users, Engagement Rate, Key Events & Doanh thu) + biểu đồ xu hướng + Thiết bị & Top 5 quốc gia.
     - **02. Keyword Analytics (GSC):** Phân nhóm vị trí (`Top 1–3`, `4–10`, `11–20`, `21+`), từ khóa tăng/giảm hạng, Impressions cao CTR thấp và bảng `Query × Page`.
     - **03. Page Analytics (GSC + GA4):** Bảng gộp theo URL có tìm kiếm & sắp xếp nhanh.
     - **04. Conversion Analytics (GA4):** Leads, Booking events, Conversion Rate, Doanh thu, phễu chuyển đổi (Funnel) và chi tiết sự kiện GA4 Organic.
     - **05. Technical SEO (GSC + GA4 + Crawler):** Quét trực tiếp tối đa 6 URL quan trọng (cache 12 giờ): Status code, Redirects, Canonical, Title, H1 và Broken Links.
     - **06. Content Intelligence (GSC + GA4 + Crawler):** Phát hiện Keyword Cannibalization, URL giảm traffic, trang tương tác/chuyển đổi thấp, cấu trúc H2/H3, độ dài nội dung, Content Gap.
     - **07. Action Plan:** `Issue 01 - Issue 04` + Live Page Check + **Micro-Audit AI 4 khối** (`SEO_Web_Action_Plan_Auditor` quét sâu ảnh/caption/H2 rác/nội dung thực tế + 18 biến GSC/GA4/Internal Link qua `wp_ajax_seo_web_action_plan_ai_audit`) + theo dõi hiệu quả 14-28 ngày (`persistent`).
     - **08. SEO Reports:** Tạo & sao chép báo cáo **Weekly (7 ngày) / Monthly (28 ngày)**.
     - **09. Lộ trình phát triển web:** Lộ trình 30–60–90 ngày từ dữ liệu thật (bảng riêng `{$wpdb->prefix}seo_web_growth_roadmap`).
   - **Tab 2: Tạo Blog (Module độc lập):**
     - **Tổng quan:** Thống kê nhanh Blog Queue, gợi ý chủ đề SEO, Website đích & WordPress Admin tự nhận diện, chế độ xuất bản (`local` / `rest_api`) và trạng thái WP-Cron của `web_id`.
     - **Cấu hình xuất bản & Dual-Mode Publishing:** Lưu riêng theo từng `web_id` (`seo_web_blog_settings_{web_id}`): tự động nhận diện **Site URL** và **WordPress Admin URL** (`{site_url}/wp-admin`) từ bản ghi website (`_seo_web_url`), hỗ trợ 2 chế độ **Nội bộ (`local`)** qua `wp_insert_post()` và **WordPress REST API (`rest_api`)** qua `/wp-json/wp/v2/posts` (Basic Auth bằng Application Password được mã hóa AES-256-CBC trước khi lưu; sau khi lưu hiển thị mặt nạ `************` khi reload và không ghi đè mật khẩu cũ nếu người dùng không sửa), kèm nút **Kiểm tra kết nối xuất bản**, cấu hình AI (`fallback_seo_draft`, `openai`, `gemini`) và lịch **WP-Cron**. Ngôn ngữ xuất bản cố định là **English**, đối tượng độc giả mặc định là khách quốc tế chuẩn bị đến Việt Nam du lịch, và toàn bộ quy chuẩn văn phong / SEO / GEO / E-E-A-T / AI Overview / Rank Math được áp dụng tự động ở backend (`SEO_Web_Blog_Settings::get_default_editorial_rules()`).
     - **Blog Queue:** Form tinh giản sắp xếp từ khóa trước tiêu đề (`Focus Keyword` → `Từ khóa phụ` → `Content Cluster` → `Tiêu đề chuẩn Meta Title SEO` → `Meta Description chuẩn SEO` → `Chuyên mục (Categories)` → `Ghi chú`); tích hợp bộ đếm real-time (`60 ký tự / 580px` cho Title và `160 ký tự / 920px` cho Description), nút **Gợi ý Meta Title & Description** tổng hợp từ Focus Keyword + Cluster + Top SERP + cache GSC/GA4 + Google Trends (`seo_web_google_trends_lookup`), dùng AI khi đã cấu hình key ở Cài đặt chung hoặc fallback đa góc độ; bảng `{$wpdb->prefix}seo_web_blog_queue` hiển thị cột Chuyên mục, lọc theo trạng thái/chuyên mục/tìm kiếm, kiểm tra trùng slug và cảnh báo nếu chuyên mục đã bị xóa trên site đích.
     - **Gợi ý chủ đề từ dữ liệu SEO:** Lọc cơ hội từ cache GSC (loại trừ từ khóa đã có trong Queue hoặc Cannibalization), hỗ trợ 1-click thêm vào Queue.
     - **Auto-Blog Engine (`SEO_Web_Blog_Autoblog`, `SEO_Web_Blog_Publisher` & `SEO_Web_Google_Drive`):** Kết nối `seo_web_autoblog_engine` và `seo_web_autoblog_schedule_hook` với khóa chống trùng lặp Transient (`seo_web_autoblog_lock_{web_id}`), sinh `slug` (`post_name`) và kiểm tra trùng bài 100% theo **Focus Keyword**, hỗ trợ **Google Gemini (`gemini-3.5-flash-lite` mặc định; gợi ý kèm `gemini-3.8-flash`, `gemini-4-hydrogen`, `gemini-3.1-flash-lite`; tùy chọn `Gemini Fallback Model`; JSON mode; nút Kiểm tra kết nối AI tại Cài đặt chung)** & OpenAI cho cả **Gợi ý Meta Title/Description** lẫn viết bài (giọng văn tự nhiên, tránh sáo rỗng AI, bám sát tâm lý khách quốc tế du lịch Việt Nam, lồng ghép có chọn lọc nhóm **Từ khóa phụ** phân tách bởi dấu phẩy `,`, ưu tiên **Ghi chú biên tập** nếu có hoặc tự tổng hợp kiến thức kiểm chứng khi trống, tự khai thác **Internal Links thực tế** từ `related_landing_page` / cache GSC-GA4 / bài viết cùng domain qua `collect_verified_internal_links()`; khi gọi AI (Gemini/OpenAI) lỗi HTTP `503`/`429`/timeout sẽ thử lại ngắn 1 lần và thử qua `Gemini Fallback Model` nếu có cấu hình - nếu vẫn thất bại sẽ **dừng ngay, giải phóng lock, ghi log lỗi và không sinh bài nháp tĩnh thay thế**), tự động phân tích **Search Intent từ Top SERP** (qua `SEO_Web_SERP_Lookup`, fallback sang tín hiệu từ khóa nếu chưa cấu hình SERP provider), tự động lấy **1 ảnh đại diện (`featured_media`) + 1 ảnh sau Overview + 1 ảnh ngay dưới đoạn tóm tắt AI của mỗi thẻ `<h2>` phần nội dung chính** (tổng slot = `1 + 1 + số H2 chính`, loại trừ `N. Frequently Asked Questions` và `(N+1). Conclusion`) từ thư mục **Google Drive** (dùng chung Service Account JSON ở tab *Cấu hình API*, để trống ảnh đại diện nếu không tìm thấy/lỗi mà vẫn xuất bản bài đầy đủ), sinh bài chuẩn **Gutenberg Blocks** đạt **tối thiểu 1.000 từ thực tế, đẹp nhất 1.000 - 1.200 từ (cho phép > 1.200 từ nếu nội dung có thêm bảng/ví dụ giá trị)** (tính trên chữ hiển thị, loại trừ comment block, JSON FAQ và `[vm_table_of_content]`) và áp dụng **4 tiêu chuẩn content** (Overview **3 câu đầu** trực diện bám Focus Keyword & dữ kiện từ Ghi chú biên tập, cấm câu mở sáo rỗng -> 1 Ảnh Drive -> `[vm_table_of_content]` -> `<h4>Quick Facts</h4>` -> Quick Facts List -> các mục `<h2>` chính đánh số `1.`, `2.`, ... gồm **đoạn trích dẫn AI/GEO 40-60 từ** -> ảnh Drive -> các đoạn văn ngắn **3-4 dòng/đoạn** + tối thiểu **1 bảng biểu `<!-- wp:table -->`** nhất quán đơn vị `VND` & không bịa số liệu -> `<h2>N. Frequently Asked Questions</h2>` -> `wp:rank-math/faq-block` với `"titleWrapper":"p"` và 5 FAQs -> `<h2>(N+1). Conclusion</h2>`), kèm hậu xử lý mở rộng khi thiếu từ (tối đa 1 lượt AI) & kiểm định chất lượng non-blocking trong `audit_content_quality()` (mật độ Focus Keyword, internal link, outbound link không toàn bộ `nofollow`, quét cụm sáo rỗng AI), bảo toàn comment & JSON block qua `wp_kses_post`, đồng bộ đầy đủ **Rank Math SEO Snippet** (`rank_math_title` đã decode sạch entity `&`, `rank_math_description`, `rank_math_focus_keyword`) + **Schema Article = Blog Post (`BlogPosting`)** (`headline`, `description`, `keywords`) ở cả chế độ `local` và `rest_api` (qua `/wp-json/rankmath/v1/updateMeta` & `/wp-json/rankmath/v1/updateSchemas` - yêu cầu user REST có quyền sửa Schema và site đích đang bật module Schema của Rank Math), nút **Chạy thử 1 bài ngay** và nhật ký thực thi (`seo_web_autoblog_logs_{web_id}`).

---

## Module 09: Lộ trình phát triển web (Growth Roadmap)

- **Kiến trúc & Luồng dữ liệu:** `SEO_Web_Growth_Roadmap::build()` chỉ đọc từ `$analytics_context` đã có sẵn (GSC, GA4, Crawl, Content Intelligence, Conversions, Action Plan Issue 01–04 + Impact Tracking) mà không phát sinh thêm request Google API.
- **Lưu tiến độ độc lập:** `SEO_Web_Growth_Roadmap_Repository` lưu trạng thái (`Chưa làm`, `Đang làm`, `Đã hoàn tất`, `Cần thêm dữ liệu`), mức ưu tiên (`Cao`, `Trung bình`, `Thấp`) và ghi chú người dùng vào bảng riêng `{$wpdb->prefix}seo_web_growth_roadmap` theo `item_key` ổn định — không chạm vào bảng `seo_web_action_plans` và không ghi đè ghi chú/trạng thái người dùng khi đồng bộ lại Analytics.
- **Bộ lọc & Sao chép tóm tắt:** Hỗ trợ lọc theo `Tất cả / 30 ngày / 60 ngày / 90 ngày` và nút **Sao chép tóm tắt lộ trình** xuất đầy đủ tình trạng hiện tại, dữ liệu còn thiếu, KPI baseline và tiến độ mới nhất.
- **Giới hạn dữ liệu:** Nếu website chưa cấu hình Key Events / Revenue trên GA4 hoặc thiếu dữ liệu GSC/Crawl, lộ trình tự điều chỉnh và gắn trạng thái `Cần thêm dữ liệu` thay vì tự suy diễn mục tiêu tăng trưởng.
3. **Caching & Làm mới dữ liệu:**
   - Dữ liệu được cache bằng WordPress Transient theo `web_id` và `date_range` dựa trên `Thời gian lưu Cache API (phút)` trong Cài đặt.
   - Bấm **Làm mới dữ liệu** để xóa cache và lấy dữ liệu mới trực tiếp từ Google API.

---

## Action Plan Module (Kiến trúc & Mở rộng)

Tab **Action Plan** trên Dashboard hoạt động như một module độc lập trong `includes/action-plan/`, tách biệt hoàn toàn giữa **Backend Analyzers**, **Persistence (`{$wpdb->prefix}seo_web_action_plans`)** và **Frontend UI**.

### 1. Luồng xử lý, Live Page Check & Lưu trữ
- Khi Dashboard tải dữ liệu GSC + GA4 (kèm cặp `query` + `page` và dữ liệu kỳ trước), `SEO_Web_Action_Plan_Engine::run()` chạy toàn bộ các Analyzer đã đăng ký.
- `SEO_Web_Live_Page_Checker` tự động fetch HTML thực tế của các URL mục tiêu (cache Transient 12 giờ, timeout 5 giây) để đối chiếu `<title>`, `Meta Description`, `<h1>`, từ khóa trong đoạn mở đầu, cấu trúc `<h2>` và độ dài nội dung.
- `SEO_Web_Action_Plan_Repository` lưu/cập nhật từng nhóm kế hoạch theo `task_key` ổn định:
  - Giữ nguyên `baseline_metrics`, `status`, `user_note` và `history_log` qua các lần đồng bộ sau.
  - Tự động cập nhật `current_metrics`, danh sách mục tiêu thực tế và kết quả kiểm tra trang.
- Giao diện hỗ trợ lọc theo **Bộ phân tích / Trạng thái**, đổi trạng thái (`Chưa làm`, `Đang làm`, `Đã hoàn tất`, `Bỏ qua`), lưu ghi chú, xem lịch sử thay đổi và bấm **Sao chép tóm tắt / Prompt tối ưu** chứa đầy đủ số liệu + kết quả kiểm tra trang.

### 2. Các nhóm kế hoạch mặc định (`Issue 01` – `Issue 04`)
- **`Issue 01` (`c01_low_ctr`):** Viết lại Title & Meta Description cho các trang/từ khóa hiển thị cao nhưng CTR thấp.
- **`Issue 02` (`c02_page2_push`):** Đẩy Top cho từ khóa/trang đang nằm trang 2 (Vị trí 11–20, kèm dự phòng cận trang 1).
- **`Issue 03` (`c03_engagement_gap`):** Cải thiện giữ chân & nội dung cho trang traffic cao nhưng Engagement Rate thấp.
- **`Issue 04` (`c04_traffic_drop`):** Cứu trang giảm Click/Lượt xem so với kỳ trước.

### 3. Tự động đo lường hiệu quả sau tối ưu (Impact Tracking 14–28 ngày)
- Khi chuyển trạng thái của một Issue sang **Đã hoàn tất**, `SEO_Web_Action_Plan_Repository` tự động chụp lại bộ chỉ số gốc (`baseline`: Clicks, Impressions, CTR, Position, Sessions, Engagement Rate) và khởi tạo 2 mốc đối chiếu **14 ngày** (từ `completed_at + 17 ngày`) và **28 ngày** (từ `completed_at + 31 ngày`, đã tính độ trễ 3 ngày của GSC).
- `SEO_Web_Impact_Tracker` chạy kiểm tra tự động hàng ngày qua **WP-Cron** (`seo_web_daily_impact_check`) hoặc khi bấm **Kiểm tra hiệu quả ngay** trên Card, so sánh công bằng khung thời gian trước vs sau ngày hoàn tất (có cache Transient 6 giờ) và đánh giá:
  - **Issue 01:** `CTR` tăng ($\ge +0.5\%$ hoặc $\ge +15\%$ tương đối) và vị trí không tụt sâu.
  - **Issue 02:** Vị trí cải thiện $\ge 2.0$ bậc hoặc lọt vào Top 10 ($\le 10.0$).
  - **Issue 03:** `Engagement Rate` (GA4) tăng $\ge +5\%$.
  - **Issue 04:** Chặn đứng đà giảm (`Clicks` hoặc `Sessions` kỳ sau $\ge$ kỳ mốc).
- Nếu kết quả là **Chưa đạt kỳ vọng**, nút **Mở lại & Tối ưu lần 2** cho phép chuyển về `Đang làm`, giữ nguyên toàn bộ `history_log` và tự động đính kèm số liệu đo lường lần 1 vào nút **Sao chép tóm tắt / Prompt tối ưu**.

### 4. Cách tích hợp thêm Analyzer mới
1. Tạo class implement `SEO_Web_Analyzer_Interface` (`get_id()`, `get_label()`, `analyze( array $analytics_context )`).
2. Đăng ký qua filter `seo_web_action_plan_analyzers`:

```php
add_filter( 'seo_web_action_plan_analyzers', function ( $analyzers ) {
    $analyzers[] = new My_Custom_SEO_Analyzer();
    return $analyzers;
} );
```
