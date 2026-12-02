<?php
/**
 * Plugin Name: SEO Web
 * Description: SEO optimization for WordPress websites.
 * Version: 1.0.0
 * Author: zil
 * Text Domain: seo-web
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SEO_WEB_VERSION', '1.0.0' );
define( 'SEO_WEB_FILE', __FILE__ );
define( 'SEO_WEB_PATH', plugin_dir_path( __FILE__ ) );
define( 'SEO_WEB_URL', plugin_dir_url( __FILE__ ) );

require_once SEO_WEB_PATH . 'includes/class-google-api.php';
require_once SEO_WEB_PATH . 'includes/class-cpt-web.php';
require_once SEO_WEB_PATH . 'includes/class-settings.php';

/**
 * Main plugin bootstrap class.
 */
final class SEO_Web_Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var SEO_Web_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Google API handler.
	 *
	 * @var SEO_Web_Google_API
	 */
	public $google_api;

	/**
	 * CPT Web handler.
	 *
	 * @var SEO_Web_CPT_Web
	 */
	public $cpt_web;

	/**
	 * Settings page handler.
	 *
	 * @var SEO_Web_Settings
	 */
	public $settings;

	/**
	 * Retrieve singleton instance.
	 *
	 * @return SEO_Web_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		$this->google_api = new SEO_Web_Google_API();
		$this->cpt_web    = new SEO_Web_CPT_Web();
		$this->settings   = new SEO_Web_Settings( $this->google_api );

		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
	}

	/**
	 * Enqueue admin CSS and JS on plugin screens only.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 * @return void
	 */
	public function enqueue_admin_assets( $hook_suffix ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		$is_web_screen      = $screen && 'web' === $screen->post_type;
		$is_settings_screen = 'web_page_seo-web-settings' === $hook_suffix;

		if ( ! $is_web_screen && ! $is_settings_screen ) {
			return;
		}

		wp_enqueue_style(
			'seo-web-admin',
			SEO_WEB_URL . 'assets/css/admin.css',
			array(),
			SEO_WEB_VERSION
		);

		wp_enqueue_script(
			'seo-web-admin',
			SEO_WEB_URL . 'assets/js/admin.js',
			array(),
			SEO_WEB_VERSION,
			true
		);

		wp_localize_script(
			'seo-web-admin',
			'seoWebAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'seo_web_admin_nonce' ),
				'i18n'    => array(
					'testing'       => __( 'Testing connection...', 'seo-web' ),
					'uploading'     => __( 'Uploading & validating JSON key...', 'seo-web' ),
					'clearing'      => __( 'Removing credentials...', 'seo-web' ),
					'selectFile'    => __( 'Please select a valid .json service account file.', 'seo-web' ),
					'confirmClear'  => __( 'Are you sure you want to remove the stored Google Service Account credentials?', 'seo-web' ),
					'requestFailed' => __( 'Request failed. Please check your network or server logs.', 'seo-web' ),
				),
			)
		);
	}

	/**
	 * Plugin activation callback.
	 *
	 * @return void
	 */
	public static function activate() {
		$cpt = new SEO_Web_CPT_Web();
		$cpt->register_post_type();
		flush_rewrite_rules();
	}

	/**
	 * Plugin deactivation callback.
	 *
	 * @return void
	 */
	public static function deactivate() {
		flush_rewrite_rules();
	}
}

register_activation_hook( __FILE__, array( 'SEO_Web_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'SEO_Web_Plugin', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'SEO_Web_Plugin', 'instance' ) );
