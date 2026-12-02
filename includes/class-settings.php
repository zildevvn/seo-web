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
			__( 'SEO Web Settings', 'seo-web' ),
			__( 'Settings', 'seo-web' ),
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
			<h1><?php esc_html_e( 'SEO Web — Settings & Google API', 'seo-web' ); ?></h1>

			<h2 class="nav-tab-wrapper seo-web-tabs" role="tablist">
				<a href="#tab-general" class="nav-tab nav-tab-active" data-tab="general" role="tab" aria-selected="true">
					<?php esc_html_e( 'General', 'seo-web' ); ?>
				</a>
				<a href="#tab-google-api" class="nav-tab" data-tab="google-api" role="tab" aria-selected="false">
					<?php esc_html_e( 'Google API Credentials', 'seo-web' ); ?>
				</a>
				<a href="#tab-connection-test" class="nav-tab" data-tab="connection-test" role="tab" aria-selected="false">
					<?php esc_html_e( 'Connection Test', 'seo-web' ); ?>
				</a>
			</h2>

			<!-- Tab 1: General Settings -->
			<div id="tab-general" class="seo-web-tab-panel is-active" role="tabpanel">
				<form method="post" action="options.php" class="seo-web-card">
					<?php settings_fields( self::OPTION_GROUP ); ?>
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row">
								<label for="seo_web_date_range"><?php esc_html_e( 'Default Date Range', 'seo-web' ); ?></label>
							</th>
							<td>
								<select id="seo_web_date_range" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[date_range_days]">
									<option value="7" <?php selected( (int) $settings['date_range_days'], 7 ); ?>><?php esc_html_e( 'Last 7 days', 'seo-web' ); ?></option>
									<option value="28" <?php selected( (int) $settings['date_range_days'], 28 ); ?>><?php esc_html_e( 'Last 28 days', 'seo-web' ); ?></option>
									<option value="90" <?php selected( (int) $settings['date_range_days'], 90 ); ?>><?php esc_html_e( 'Last 90 days', 'seo-web' ); ?></option>
								</select>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="seo_web_cache_ttl"><?php esc_html_e( 'API Cache TTL (minutes)', 'seo-web' ); ?></label>
							</th>
							<td>
								<input type="number" id="seo_web_cache_ttl" min="5" max="1440" class="small-text"
									name="<?php echo esc_attr( self::OPTION_NAME ); ?>[cache_ttl_minutes]"
									value="<?php echo esc_attr( $settings['cache_ttl_minutes'] ); ?>" />
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="seo_web_default_ga4"><?php esc_html_e( 'Default GA4 Property ID', 'seo-web' ); ?></label>
							</th>
							<td>
								<input type="text" id="seo_web_default_ga4" class="regular-text" placeholder="123456789"
									name="<?php echo esc_attr( self::OPTION_NAME ); ?>[default_ga4_property_id]"
									value="<?php echo esc_attr( $settings['default_ga4_property_id'] ); ?>" />
								<p class="description"><?php esc_html_e( 'Optional numeric GA4 Property ID used when running GA4 report tests.', 'seo-web' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Debug Logging', 'seo-web' ); ?></th>
							<td>
								<label>
									<input type="checkbox" name="<?php echo esc_attr( self::OPTION_NAME ); ?>[debug_logging]" value="1"
										<?php checked( (int) $settings['debug_logging'], 1 ); ?> />
									<?php esc_html_e( 'Enable diagnostic logging when WP_DEBUG is active.', 'seo-web' ); ?>
								</label>
							</td>
						</tr>
					</table>
					<?php submit_button( __( 'Save Settings', 'seo-web' ) ); ?>
				</form>
			</div>

			<!-- Tab 2: Google API Credentials -->
			<div id="tab-google-api" class="seo-web-tab-panel" role="tabpanel" hidden>
				<div class="seo-web-card">
					<div class="seo-web-status-bar">
						<strong><?php esc_html_e( 'Credential Status:', 'seo-web' ); ?></strong>
						<span id="seo-web-cred-badge" class="seo-web-badge <?php echo $has_cred ? 'seo-web-badge--active' : 'seo-web-badge--paused'; ?>">
							<?php echo $has_cred ? esc_html__( 'Configured', 'seo-web' ) : esc_html__( 'Not Configured', 'seo-web' ); ?>
						</span>
					</div>

					<div id="seo-web-cred-summary" class="seo-web-cred-summary" <?php echo $has_cred ? '' : 'hidden'; ?>>
						<p>
							<strong><?php esc_html_e( 'Project ID:', 'seo-web' ); ?></strong>
							<span id="seo-web-cred-project"><?php echo esc_html( $creds['project_id'] ?? '' ); ?></span>
						</p>
						<p>
							<strong><?php esc_html_e( 'Service Account Email:', 'seo-web' ); ?></strong>
							<code id="seo-web-cred-email"><?php echo esc_html( $creds['client_email'] ?? '' ); ?></code>
						</p>
						<p>
							<strong><?php esc_html_e( 'Last Updated:', 'seo-web' ); ?></strong>
							<span id="seo-web-cred-updated"><?php echo esc_html( $creds['updated_at'] ?? '' ); ?></span>
						</p>
					</div>

					<div class="seo-web-upload-box">
						<label for="seo-web-json-file"><?php esc_html_e( 'Upload Google Service Account JSON Key', 'seo-web' ); ?></label>
						<input type="file" id="seo-web-json-file" accept=".json,application/json" />
						<p class="description">
							<?php esc_html_e( 'Grant the service account email Read access in Google Search Console and Viewer access in GA4.', 'seo-web' ); ?>
						</p>
						<div class="seo-web-actions">
							<button type="button" class="button button-primary" id="seo-web-upload-btn">
								<?php esc_html_e( 'Upload & Save Key', 'seo-web' ); ?>
							</button>
							<button type="button" class="button button-link-delete" id="seo-web-clear-btn" <?php echo $has_cred ? '' : 'hidden'; ?>>
								<?php esc_html_e( 'Remove Credentials', 'seo-web' ); ?>
							</button>
						</div>
					</div>

					<div id="seo-web-upload-notice" class="seo-web-notice" hidden></div>
				</div>
			</div>

			<!-- Tab 3: Connection Test -->
			<div id="tab-connection-test" class="seo-web-tab-panel" role="tabpanel" hidden>
				<div class="seo-web-card">
					<p><?php esc_html_e( 'Verify that your stored Google Service Account key can authenticate and query Google Search Console and GA4.', 'seo-web' ); ?></p>

					<div class="seo-web-test-grid">
						<div class="seo-web-test-box">
							<h3><?php esc_html_e( 'Google Search Console (GSC)', 'seo-web' ); ?></h3>
							<p class="description"><?php esc_html_e( 'Tests OAuth2 token exchange and lists accessible GSC sites.', 'seo-web' ); ?></p>
							<button type="button" class="button button-secondary" id="seo-web-test-gsc-btn">
								<?php esc_html_e( 'Test GSC Connection', 'seo-web' ); ?>
							</button>
							<div id="seo-web-gsc-result" class="seo-web-notice" hidden></div>
						</div>

						<div class="seo-web-test-box">
							<h3><?php esc_html_e( 'Google Analytics 4 (GA4)', 'seo-web' ); ?></h3>
							<p class="description"><?php esc_html_e( 'Tests OAuth2 token exchange and queries your configured GA4 Property ID (or Admin account summaries).', 'seo-web' ); ?></p>
							<button type="button" class="button button-secondary" id="seo-web-test-ga4-btn">
								<?php esc_html_e( 'Test GA4 Connection', 'seo-web' ); ?>
							</button>
							<div id="seo-web-ga4-result" class="seo-web-notice" hidden></div>
						</div>
					</div>
				</div>
			</div>
		</div>
		<?php
	}
}
