<?php
/**
 * Admin Settings Page & Google API Connection UI.
 *
 * @package SEO_Web
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers and renders the SEO Web Settings admin page.
 */
class SEO_Web_Settings {

	/**
	 * Option name for general plugin settings.
	 *
	 * @var string
	 */
	const OPTION_NAME  = 'seo_web_settings';
	const OPTION_GROUP = 'seo_web_settings_group';
	const PAGE_SLUG    = 'seo-web-settings';

	/**
	 * Google API service instance.
	 *
	 * @var SEO_Web_Google_API
	 */
	private $google_api;

	/**
	 * Constructor.
	 *
	 * @param SEO_Web_Google_API $google_api Google API handler.
	 */
	public function __construct( SEO_Web_Google_API $google_api ) {
		$this->google_api = $google_api;

		add_action( 'admin_menu', array( $this, 'register_menu_page' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
	}

	/**
	 * Register Settings submenu under 'SEO Web' ('web' CPT).
	 *
	 * @return void
	 */
	public function register_menu_page() {
		add_submenu_page(
			'edit.php?post_type=' . SEO_Web_CPT_Web::POST_TYPE,
			__( 'Cài đặt SEO Web', 'seo-web' ),
			__( 'Cài đặt', 'seo-web' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Register WordPress settings.
	 *
	 * @return void
	 */
	public function register_settings() {
		register_setting(
			self::OPTION_GROUP,
			self::OPTION_NAME,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
				'default'           => $this->get_defaults(),
			)
		);
	}

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public function get_defaults() {
		return array(
			'date_range_days'         => 28,
			'cache_ttl_minutes'       => 60,
			'default_ga4_property_id' => '',
			'debug_logging'           => 0,
		);
	}

	/**
	 * Sanitize saved settings.
	 *
	 * @param array $input Raw submitted settings.
	 * @return array
	 */
	public function sanitize_settings( $input ) {
		$defaults = $this->get_defaults();
		$input    = is_array( $input ) ? $input : array();

		$allowed_ranges = array( 7, 28, 90 );
		$date_range     = isset( $input['date_range_days'] ) ? intval( $input['date_range_days'] ) : $defaults['date_range_days'];
		if ( ! in_array( $date_range, $allowed_ranges, true ) ) {
			$date_range = $defaults['date_range_days'];
		}

		$cache_ttl = isset( $input['cache_ttl_minutes'] ) ? max( 5, min( 1440, intval( $input['cache_ttl_minutes'] ) ) ) : $defaults['cache_ttl_minutes'];
		$ga4_id    = isset( $input['default_ga4_property_id'] ) ? preg_replace( '/\D/', '', sanitize_text_field( $input['default_ga4_property_id'] ) ) : '';
		$debug     = ! empty( $input['debug_logging'] ) ? 1 : 0;

		return array(
			'date_range_days'         => $date_range,
			'cache_ttl_minutes'       => $cache_ttl,
			'default_ga4_property_id' => $ga4_id,
			'debug_logging'           => $debug,
		);
	}

	/**
	 * Render Settings admin page.
	 *
	 * @return void
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings = wp_parse_args( get_option( self::OPTION_NAME, array() ), $this->get_defaults() );
		$creds    = $this->google_api->get_credentials();
		$has_cred = $this->google_api->has_credentials();
		?>
		<div class="wrap seo-web-settings">
			<header class="seo-web-page-header">
				<div class="seo-web-page-header__title-wrap">
					<h1><?php esc_html_e( 'SEO Web', 'seo-web' ); ?></h1>
					<span class="seo-web-version-pill">v<?php echo esc_html( SEO_WEB_VERSION ); ?></span>
				</div>
				<p class="seo-web-page-header__subtitle">
					<?php esc_html_e( 'Quản lý cấu hình theo dõi mặc định, thông tin Google Service Account và kết nối API GSC / GA4.', 'seo-web' ); ?>
				</p>
			</header>

			<h2 class="nav-tab-wrapper seo-web-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Các mục cài đặt SEO Web', 'seo-web' ); ?>">
				<a href="#tab-general" id="seo-web-tab-btn-general" class="nav-tab nav-tab-active" data-tab="general" role="tab" aria-selected="true" aria-controls="tab-general" tabindex="0">
					<?php esc_html_e( 'Cài đặt chung', 'seo-web' ); ?>
				</a>
				<a href="#tab-google-api" id="seo-web-tab-btn-google-api" class="nav-tab" data-tab="google-api" role="tab" aria-selected="false" aria-controls="tab-google-api" tabindex="-1">
					<?php esc_html_e( 'Cấu hình API', 'seo-web' ); ?>
				</a>
				<a href="#tab-connection-test" id="seo-web-tab-btn-connection-test" class="nav-tab" data-tab="connection-test" role="tab" aria-selected="false" aria-controls="tab-connection-test" tabindex="-1">
					<?php esc_html_e( 'Kiểm tra kết nối', 'seo-web' ); ?>
				</a>
			</h2>

			<!-- Tab 1: General Settings -->
			<div id="tab-general" class="seo-web-tab-panel is-active" role="tabpanel" aria-labelledby="seo-web-tab-btn-general" tabindex="0">
				<form method="post" action="options.php" class="seo-web-card">
					<div class="seo-web-card__header">
						<h3><?php esc_html_e( 'Thiết lập theo dõi mặc định', 'seo-web' ); ?></h3>
						<p><?php esc_html_e( 'Cấu hình khoảng thời gian báo cáo mặc định, thời gian lưu đệm (cache) và nhật ký chẩn đoán.', 'seo-web' ); ?></p>
					</div>
					<div class="seo-web-card__body">
						<?php settings_fields( self::OPTION_GROUP ); ?>
						<table class="form-table" role="presentation">
							<tr>
								<th scope="row">
									<label for="seo_web_date_range"><?php esc_html_e( 'Khoảng thời gian mặc định', 'seo-web' ); ?></label>
								</th>
								<td>
									<select id="seo_web_date_range" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[date_range_days]">
										<option value="7" <?php selected( (int) $settings['date_range_days'], 7 ); ?>><?php esc_html_e( '7 ngày qua', 'seo-web' ); ?></option>
										<option value="28" <?php selected( (int) $settings['date_range_days'], 28 ); ?>><?php esc_html_e( '28 ngày qua', 'seo-web' ); ?></option>
										<option value="90" <?php selected( (int) $settings['date_range_days'], 90 ); ?>><?php esc_html_e( '90 ngày qua', 'seo-web' ); ?></option>
									</select>
								</td>
							</tr>
							<tr>
								<th scope="row">
									<label for="seo_web_cache_ttl"><?php esc_html_e( 'Thời gian lưu Cache API (phút)', 'seo-web' ); ?></label>
								</th>
								<td>
									<input type="number" id="seo_web_cache_ttl" min="5" max="1440" class="small-text"
										name="<?php echo esc_attr( self::OPTION_NAME ); ?>[cache_ttl_minutes]"
										value="<?php echo esc_attr( $settings['cache_ttl_minutes'] ); ?>" />
								</td>
							</tr>
							<tr>
								<th scope="row">
									<label for="seo_web_default_ga4"><?php esc_html_e( 'GA4 Property ID mặc định', 'seo-web' ); ?></label>
								</th>
								<td>
									<input type="text" id="seo_web_default_ga4" class="regular-text" placeholder="123456789"
										name="<?php echo esc_attr( self::OPTION_NAME ); ?>[default_ga4_property_id]"
										value="<?php echo esc_attr( $settings['default_ga4_property_id'] ); ?>" />
									<p class="description"><?php esc_html_e( 'Mã số GA4 Property ID (tùy chọn) dùng khi chạy kiểm tra báo cáo GA4.', 'seo-web' ); ?></p>
								</td>
							</tr>
							<tr>
								<th scope="row"><?php esc_html_e( 'Ghi nhật ký gỡ lỗi (Debug)', 'seo-web' ); ?></th>
								<td>
									<label>
										<input type="checkbox" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[debug_logging]" value="1"
											<?php checked( (int) $settings['debug_logging'], 1 ); ?> />
										<?php esc_html_e( 'Bật ghi nhật ký chẩn đoán khi WP_DEBUG đang kích hoạt.', 'seo-web' ); ?>
									</label>
								</td>
							</tr>
						</table>
					</div>
					<div class="seo-web-card__footer">
						<?php submit_button( __( 'Lưu cài đặt', 'seo-web' ), 'primary', 'submit', false ); ?>
					</div>
				</form>
			</div>

			<!-- Tab 2: Google API Credentials -->
			<div id="tab-google-api" class="seo-web-tab-panel" role="tabpanel" aria-labelledby="seo-web-tab-btn-google-api" tabindex="0" hidden>
				<div class="seo-web-card">
					<div class="seo-web-card__header seo-web-card__header--split">
						<div>
							<h3><?php esc_html_e( 'Google Service Account', 'seo-web' ); ?></h3>
							<p><?php esc_html_e( 'Tải lên tệp khóa JSON (Service Account JSON Key) từ Google Cloud để truy cập Google Search Console và GA4.', 'seo-web' ); ?></p>
						</div>
						<span id="seo-web-cred-badge" class="seo-web-badge <?php echo $has_cred ? 'seo-web-badge--active' : 'seo-web-badge--paused'; ?>">
							<?php echo $has_cred ? esc_html__( 'Đã cấu hình', 'seo-web' ) : esc_html__( 'Chưa cấu hình', 'seo-web' ); ?>
						</span>
					</div>

					<div class="seo-web-card__body">
						<div id="seo-web-cred-summary" class="seo-web-cred-summary" <?php echo $has_cred ? '' : 'hidden'; ?>>
							<p>
								<strong><?php esc_html_e( 'Project ID:', 'seo-web' ); ?></strong>
								<span id="seo-web-cred-project"><?php echo esc_html( $creds['project_id'] ?? '' ); ?></span>
							</p>
							<p>
								<strong><?php esc_html_e( 'Email Service Account:', 'seo-web' ); ?></strong>
								<code id="seo-web-cred-email"><?php echo esc_html( $creds['client_email'] ?? '' ); ?></code>
							</p>
							<p>
								<strong><?php esc_html_e( 'Cập nhật lần cuối:', 'seo-web' ); ?></strong>
								<span id="seo-web-cred-updated"><?php echo esc_html( $creds['updated_at'] ?? '' ); ?></span>
							</p>
						</div>

						<div class="seo-web-upload-box">
							<label for="seo-web-json-file"><?php esc_html_e( 'Tệp khóa Service Account JSON', 'seo-web' ); ?></label>
							<input type="file" id="seo-web-json-file" accept=".json,application/json" />
							<p class="description">
								<?php esc_html_e( 'Hãy cấp quyền Đọc (Restricted/Full) cho email Service Account trong Google Search Console và quyền Người xem (Viewer) trong GA4.', 'seo-web' ); ?>
							</p>
						</div>

						<div id="seo-web-upload-notice" class="seo-web-notice" role="status" aria-live="polite" hidden></div>
					</div>

					<div class="seo-web-card__footer">
						<button type="button" class="button button-primary" id="seo-web-upload-btn">
							<?php esc_html_e( 'Tải lên & Lưu khóa', 'seo-web' ); ?>
						</button>
						<button type="button" class="button button-link-delete" id="seo-web-clear-btn" <?php echo $has_cred ? '' : 'hidden'; ?>>
							<?php esc_html_e( 'Xóa thông tin xác thực', 'seo-web' ); ?>
						</button>
					</div>
				</div>
			</div>

			<!-- Tab 3: Connection Test -->
			<div id="tab-connection-test" class="seo-web-tab-panel" role="tabpanel" aria-labelledby="seo-web-tab-btn-connection-test" tabindex="0" hidden>
				<div class="seo-web-card">
					<div class="seo-web-card__header">
						<h3><?php esc_html_e( 'Kiểm tra kết nối API', 'seo-web' ); ?></h3>
						<p><?php esc_html_e( 'Kiểm tra xem khóa Google Service Account đã lưu có xác thực và truy vấn được Google Search Console và GA4 hay không.', 'seo-web' ); ?></p>
					</div>

					<div class="seo-web-card__body">
						<div class="seo-web-test-grid">
							<div class="seo-web-test-box">
								<div class="seo-web-test-box__head">
									<span class="seo-web-test-box__icon" aria-hidden="true">
										<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
									</span>
									<h4><?php esc_html_e( 'Google Search Console (GSC)', 'seo-web' ); ?></h4>
								</div>
								<p class="description"><?php esc_html_e( 'Kiểm tra trao đổi token OAuth2 và liệt kê các GSC Property có quyền truy cập.', 'seo-web' ); ?></p>
								<button type="button" class="button button-secondary" id="seo-web-test-gsc-btn">
									<?php esc_html_e( 'Kiểm tra kết nối GSC', 'seo-web' ); ?>
								</button>
								<div id="seo-web-gsc-result" class="seo-web-notice" role="status" aria-live="polite" hidden></div>
							</div>

							<div class="seo-web-test-box">
								<div class="seo-web-test-box__head">
									<span class="seo-web-test-box__icon" aria-hidden="true">
										<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3v18h18"/><path d="m19 9-5 5-4-4-3 3"/></svg>
									</span>
									<h4><?php esc_html_e( 'Google Analytics 4 (GA4)', 'seo-web' ); ?></h4>
								</div>
								<p class="description"><?php esc_html_e( 'Kiểm tra trao đổi token OAuth2 và truy vấn GA4 Property ID đã cấu hình (hoặc danh sách tài khoản GA4 Admin).', 'seo-web' ); ?></p>
								<button type="button" class="button button-secondary" id="seo-web-test-ga4-btn">
									<?php esc_html_e( 'Kiểm tra kết nối GA4', 'seo-web' ); ?>
								</button>
								<div id="seo-web-ga4-result" class="seo-web-notice" role="status" aria-live="polite" hidden></div>
							</div>
						</div>
					</div>
				</div>
			</div>
		</div>
		<?php
	}
}
