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
	 * Masked placeholder shown when AI API Key is saved.
	 *
	 * @var string
	 */
	const PASSWORD_MASK = '************';

	/**
	 * Allowed AI providers.
	 *
	 * @var string[]
	 */
	const ALLOWED_AI_PROVIDERS = array( 'fallback_seo_draft', 'openai', 'gemini' );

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
		add_action( 'wp_ajax_seo_web_test_ai_connection', array( $this, 'ajax_test_ai_connection' ) );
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
			'ai_provider'             => 'fallback_seo_draft',
			'ai_model'                => 'gpt-4o-mini',
			'ai_fallback_model'       => '',
			'ai_api_key_enc'          => '',
		);
	}

	/**
	 * Encrypt a secret string before storing in DB.
	 *
	 * @param string $plain Plaintext secret.
	 * @return string
	 */
	public static function encrypt_secret( $plain ) {
		$plain = (string) $plain;
		if ( '' === $plain ) {
			return '';
		}
		$key = hash( 'sha256', ( function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) : 'seo-web-salt' ), true );
		if ( function_exists( 'openssl_encrypt' ) ) {
			$iv_len = openssl_cipher_iv_length( 'AES-256-CBC' );
			$iv     = openssl_random_pseudo_bytes( $iv_len );
			$enc    = openssl_encrypt( $plain, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv );
			if ( false !== $enc ) {
				return 'enc1:' . base64_encode( $iv . $enc );
			}
		}
		return 'b64:' . base64_encode( $plain );
	}

	/**
	 * Decrypt a stored secret string.
	 *
	 * @param string $stored Stored ciphertext.
	 * @return string
	 */
	public static function decrypt_secret( $stored ) {
		$stored = (string) $stored;
		if ( '' === $stored ) {
			return '';
		}
		if ( 0 === strpos( $stored, 'enc1:' ) && function_exists( 'openssl_decrypt' ) ) {
			$raw    = base64_decode( substr( $stored, 5 ), true );
			$iv_len = openssl_cipher_iv_length( 'AES-256-CBC' );
			if ( false !== $raw && strlen( $raw ) > $iv_len ) {
				$iv  = substr( $raw, 0, $iv_len );
				$enc = substr( $raw, $iv_len );
				$key = hash( 'sha256', ( function_exists( 'wp_salt' ) ? wp_salt( 'auth' ) : 'seo-web-salt' ), true );
				$dec = openssl_decrypt( $enc, 'AES-256-CBC', $key, OPENSSL_RAW_DATA, $iv );
				return false !== $dec ? $dec : '';
			}
		}
		if ( 0 === strpos( $stored, 'b64:' ) ) {
			$dec = base64_decode( substr( $stored, 4 ), true );
			return false !== $dec ? $dec : '';
		}
		return $stored;
	}

	/**
	 * Retrieve global AI configuration (decrypted server-side only).
	 *
	 * @return array
	 */
	public static function get_ai_settings() {
		$opts = get_option( self::OPTION_NAME, array() );
		$opts = is_array( $opts ) ? $opts : array();

		$provider = isset( $opts['ai_provider'] ) ? sanitize_key( $opts['ai_provider'] ) : 'fallback_seo_draft';
		if ( ! in_array( $provider, self::ALLOWED_AI_PROVIDERS, true ) ) {
			$provider = 'fallback_seo_draft';
		}

		$model          = ! empty( $opts['ai_model'] ) ? sanitize_text_field( (string) $opts['ai_model'] ) : 'gpt-4o-mini';
		$fallback_model = ! empty( $opts['ai_fallback_model'] ) ? sanitize_text_field( (string) $opts['ai_fallback_model'] ) : '';
		$enc            = (string) ( $opts['ai_api_key_enc'] ?? '' );
		$ai_api_key     = self::decrypt_secret( $enc );

		return array(
			'ai_provider'       => $provider,
			'ai_model'          => $model,
			'ai_fallback_model' => $fallback_model,
			'ai_api_key'        => $ai_api_key,
			'has_ai_api_key'    => '' !== $ai_api_key,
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
		$existing = get_option( self::OPTION_NAME, array() );
		$existing = is_array( $existing ) ? $existing : array();
		$input    = is_array( $input ) ? $input : array();

		$allowed_ranges = array( 7, 28, 90 );
		$date_range     = isset( $input['date_range_days'] ) ? intval( $input['date_range_days'] ) : $defaults['date_range_days'];
		if ( ! in_array( $date_range, $allowed_ranges, true ) ) {
			$date_range = $defaults['date_range_days'];
		}

		$cache_ttl = isset( $input['cache_ttl_minutes'] ) ? max( 5, min( 1440, intval( $input['cache_ttl_minutes'] ) ) ) : $defaults['cache_ttl_minutes'];
		$ga4_id    = isset( $input['default_ga4_property_id'] ) ? preg_replace( '/\D/', '', sanitize_text_field( $input['default_ga4_property_id'] ) ) : '';
		$debug     = ! empty( $input['debug_logging'] ) ? 1 : 0;

		$ai_provider = isset( $input['ai_provider'] ) ? sanitize_key( $input['ai_provider'] ) : ( $existing['ai_provider'] ?? $defaults['ai_provider'] );
		if ( ! in_array( $ai_provider, self::ALLOWED_AI_PROVIDERS, true ) ) {
			$ai_provider = 'fallback_seo_draft';
		}

		$ai_model = isset( $input['ai_model'] ) && '' !== trim( (string) $input['ai_model'] )
			? sanitize_text_field( $input['ai_model'] )
			: ( ! empty( $existing['ai_model'] ) ? sanitize_text_field( (string) $existing['ai_model'] ) : $defaults['ai_model'] );

		$ai_fallback_model = isset( $input['ai_fallback_model'] )
			? sanitize_text_field( trim( (string) $input['ai_fallback_model'] ) )
			: ( ! empty( $existing['ai_fallback_model'] ) ? sanitize_text_field( (string) $existing['ai_fallback_model'] ) : '' );

		$new_ai_key  = isset( $input['ai_api_key'] ) ? trim( (string) $input['ai_api_key'] ) : '';
		$is_key_mask = ( '' === $new_ai_key || 1 === preg_match( '/^\*+$/', $new_ai_key ) );
		$ai_key_enc  = ! empty( $input['clear_ai_api_key'] )
			? ''
			: ( ! $is_key_mask ? self::encrypt_secret( $new_ai_key ) : (string) ( $existing['ai_api_key_enc'] ?? '' ) );

		return array(
			'date_range_days'         => $date_range,
			'cache_ttl_minutes'       => $cache_ttl,
			'default_ga4_property_id' => $ga4_id,
			'debug_logging'           => $debug,
			'ai_provider'             => $ai_provider,
			'ai_model'                => $ai_model,
			'ai_fallback_model'       => $ai_fallback_model,
			'ai_api_key_enc'          => $ai_key_enc,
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

		$settings   = wp_parse_args( get_option( self::OPTION_NAME, array() ), $this->get_defaults() );
		$has_ai_key = ! empty( $settings['ai_api_key_enc'] );
		$creds      = $this->google_api->get_credentials();
		$has_cred   = $this->google_api->has_credentials();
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
							<tr>
								<th scope="row">
									<label for="seo_web_settings_ai_provider"><?php esc_html_e( 'AI Provider sinh nội dung (Auto-Blog)', 'seo-web' ); ?></label>
								</th>
								<td>
									<select id="seo_web_settings_ai_provider" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[ai_provider]">
										<option value="fallback_seo_draft" <?php selected( $settings['ai_provider'], 'fallback_seo_draft' ); ?>><?php esc_html_e( 'Bản nháp SEO H2/H3 (Fallback không cần API Key)', 'seo-web' ); ?></option>
										<option value="openai" <?php selected( $settings['ai_provider'], 'openai' ); ?>>OpenAI (GPT)</option>
										<option value="gemini" <?php selected( $settings['ai_provider'], 'gemini' ); ?>>Google Gemini</option>
									</select>
								</td>
							</tr>
							<tr>
								<th scope="row">
									<label for="seo_web_settings_ai_model"><?php esc_html_e( 'AI Model (tùy chọn)', 'seo-web' ); ?></label>
								</th>
								<td>
									<input type="text" id="seo_web_settings_ai_model" class="regular-text" list="seo_web_ai_model_suggestions" placeholder="gemini-3.5-flash-lite / gpt-4o-mini"
										name="<?php echo esc_attr( self::OPTION_NAME ); ?>[ai_model]"
										value="<?php echo esc_attr( $settings['ai_model'] ); ?>" />
									<datalist id="seo_web_ai_model_suggestions">
										<option value="gemini-3.5-flash-lite"></option>
										<option value="gemini-3.8-flash"></option>
										<option value="gemini-4-hydrogen"></option>
										<option value="gemini-3.1-flash-lite"></option>
										<option value="gemini-2.5-flash"></option>
										<option value="gemini-2.5-pro"></option>
										<option value="gpt-4o-mini"></option>
										<option value="gpt-4.1-mini"></option>
										<option value="gpt-4o"></option>
									</datalist>
									<p class="description"><?php esc_html_e( 'Khuyên dùng: gemini-3.5-flash-lite (hoặc gemini-3.8-flash, gemini-4-hydrogen, gemini-3.1-flash-lite khi chọn Google Gemini) hoặc gpt-4o-mini (khi chọn OpenAI).', 'seo-web' ); ?></p>
								</td>
							</tr>
							<tr>
								<th scope="row">
									<label for="seo_web_settings_ai_fallback_model"><?php esc_html_e( 'Gemini Fallback Model (tùy chọn)', 'seo-web' ); ?></label>
								</th>
								<td>
									<input type="text" id="seo_web_settings_ai_fallback_model" class="regular-text" list="seo_web_ai_model_suggestions" placeholder="gemini-3.1-flash-lite"
										name="<?php echo esc_attr( self::OPTION_NAME ); ?>[ai_fallback_model]"
										value="<?php echo esc_attr( $settings['ai_fallback_model'] ?? '' ); ?>" />
									<p class="description"><?php esc_html_e( 'Nếu model Gemini chính gặp lỗi (503/429/404), tự thử 1 lần sang model dự phòng này trước khi dừng và báo lỗi (không dùng bài nháp tĩnh thay thế). Để trống nếu không muốn chuyển model.', 'seo-web' ); ?></p>
								</td>
							</tr>
							<tr>
								<th scope="row">
									<label for="seo_web_settings_ai_key">
										<?php esc_html_e( 'AI API Key', 'seo-web' ); ?>
										<?php if ( $has_ai_key ) : ?>
											<span class="seo-web-status-pill"><?php esc_html_e( 'Đã lưu (ẩn vì bảo mật)', 'seo-web' ); ?></span>
										<?php endif; ?>
									</label>
								</th>
								<td>
									<input type="password" id="seo_web_settings_ai_key" class="regular-text" autocomplete="new-password"
										placeholder="<?php esc_attr_e( 'Nhập AI API Key mới để cập nhật', 'seo-web' ); ?>"
										name="<?php echo esc_attr( self::OPTION_NAME ); ?>[ai_api_key]"
										value="<?php echo $has_ai_key ? esc_attr( self::PASSWORD_MASK ) : ''; ?>" />
									<?php if ( $has_ai_key ) : ?>
										<div style="margin-top:6px;">
											<label class="seo-web-inline-check" style="display:inline-flex;align-items:center;gap:6px;font-weight:400;">
												<input type="checkbox" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[clear_ai_api_key]" value="1" />
												<?php esc_html_e( 'Xóa AI API Key đã lưu', 'seo-web' ); ?>
											</label>
										</div>
									<?php endif; ?>
									<p class="description"><?php esc_html_e( 'Dùng chung cho Gợi ý Meta Title/Description và Auto-Blog trên tất cả website. Khóa được mã hóa trước khi lưu.', 'seo-web' ); ?></p>
									<div style="margin-top:10px;display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
										<button type="button" class="button button-secondary" id="seo-web-test-ai-btn">
											<?php esc_html_e( 'Kiểm tra kết nối AI', 'seo-web' ); ?>
										</button>
									</div>
									<div id="seo-web-ai-result" class="seo-web-notice" role="status" aria-live="polite" style="margin-top:8px;" hidden></div>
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

	/**
	 * AJAX handler: test configured or newly entered AI Provider connection (Gemini / OpenAI).
	 *
	 * @return void
	 */
	public function ajax_test_ai_connection() {
		check_ajax_referer( 'seo_web_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Bạn không có đủ quyền thực hiện thao tác này.', 'seo-web' ) ), 403 );
		}

		$saved    = self::get_ai_settings();
		$provider = isset( $_POST['ai_provider'] ) ? sanitize_key( wp_unslash( $_POST['ai_provider'] ) ) : $saved['ai_provider'];
		if ( ! in_array( $provider, self::ALLOWED_AI_PROVIDERS, true ) ) {
			$provider = 'fallback_seo_draft';
		}

		if ( 'fallback_seo_draft' === $provider ) {
			wp_send_json_success( array( 'message' => __( 'Đang dùng chế độ Bản nháp SEO chuẩn (không cần API Key).', 'seo-web' ) ) );
		}

		$raw_key = isset( $_POST['ai_api_key'] ) ? trim( (string) wp_unslash( $_POST['ai_api_key'] ) ) : '';
		$is_mask = ( '' === $raw_key || self::PASSWORD_MASK === $raw_key || 1 === preg_match( '/^\*+$/', $raw_key ) );
		$api_key = $is_mask ? $saved['ai_api_key'] : $raw_key;

		if ( '' === $api_key ) {
			wp_send_json_error( array( 'message' => __( 'Chưa có AI API Key để kiểm tra.', 'seo-web' ) ) );
		}

		$raw_model = isset( $_POST['ai_model'] ) ? sanitize_text_field( wp_unslash( $_POST['ai_model'] ) ) : $saved['ai_model'];

		if ( 'gemini' === $provider ) {
			$model = ( '' !== $raw_model && false !== stripos( $raw_model, 'gemini' ) ) ? $raw_model : 'gemini-3.5-flash-lite';
			$url   = sprintf( 'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent?key=%s', rawurlencode( $model ), rawurlencode( $api_key ) );
			$res   = wp_remote_post(
				$url,
				array(
					'timeout' => 20,
					'headers' => array( 'Content-Type' => 'application/json' ),
					'body'    => wp_json_encode(
						array(
							'contents'         => array(
								array( 'parts' => array( array( 'text' => 'Return JSON: {"ok":true}' ) ) ),
							),
							'generationConfig' => array(
								'responseMimeType' => 'application/json',
								'maxOutputTokens'  => 24,
							),
						)
					),
				)
			);

			if ( is_wp_error( $res ) ) {
				wp_send_json_error( array( 'message' => 'Gemini: ' . $res->get_error_message() ) );
			}
			$code = (int) wp_remote_retrieve_response_code( $res );
			$body = json_decode( wp_remote_retrieve_body( $res ), true );
			if ( 200 !== $code ) {
				$err = trim( (string) ( $body['error']['message'] ?? '' ) );
				wp_send_json_error(
					array(
						'message' => sprintf( __( 'Gemini lỗi HTTP %1$d%2$s', 'seo-web' ), $code, '' !== $err ? ': ' . $err : '.' ),
					)
				);
			}
			wp_send_json_success( array( 'message' => sprintf( __( 'Kết nối Google Gemini thành công (model: %s).', 'seo-web' ), $model ) ) );
		}

		$model = ( '' !== $raw_model && false === stripos( $raw_model, 'gemini' ) ) ? $raw_model : 'gpt-4o-mini';
		$res   = wp_remote_post(
			'https://api.openai.com/v1/chat/completions',
			array(
				'timeout' => 20,
				'headers' => array(
					'Authorization' => 'Bearer ' . $api_key,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'model'      => $model,
						'max_tokens' => 16,
						'messages'   => array(
							array( 'role' => 'user', 'content' => 'Reply OK' ),
						),
					)
				),
			)
		);
		if ( is_wp_error( $res ) ) {
			wp_send_json_error( array( 'message' => 'OpenAI: ' . $res->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== $code ) {
			$err = trim( (string) ( $body['error']['message'] ?? '' ) );
			wp_send_json_error(
				array(
					'message' => sprintf( __( 'OpenAI lỗi HTTP %1$d%2$s', 'seo-web' ), $code, '' !== $err ? ': ' . $err : '.' ),
				)
			);
		}
		wp_send_json_success( array( 'message' => sprintf( __( 'Kết nối OpenAI thành công (model: %s).', 'seo-web' ), $model ) ) );
	}
}
