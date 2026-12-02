<?php
/**
 * Google API Credentials & Connection Testing (GSC & GA4).
 *
 * @package SEO_Web
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles Google Service Account storage, OAuth2 JWT token exchange, and API tests.
 */
class SEO_Web_Google_API {

	/**
	 * Option name for stored Service Account credentials.
	 *
	 * @var string
	 */
	const CREDENTIALS_OPTION = 'seo_web_google_credentials';

	/**
	 * Google OAuth2 scopes.
	 */
	const SCOPE_GSC = 'https://www.googleapis.com/auth/webmasters.readonly';
	const SCOPE_GA4 = 'https://www.googleapis.com/auth/analytics.readonly';

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'wp_ajax_seo_web_upload_json', array( $this, 'ajax_upload_json' ) );
		add_action( 'wp_ajax_seo_web_clear_credentials', array( $this, 'ajax_clear_credentials' ) );
		add_action( 'wp_ajax_seo_web_test_gsc', array( $this, 'ajax_test_gsc' ) );
		add_action( 'wp_ajax_seo_web_test_ga4', array( $this, 'ajax_test_ga4' ) );
	}

	/**
	 * Retrieve stored credentials array.
	 *
	 * @return array
	 */
	public function get_credentials() {
		$creds = get_option( self::CREDENTIALS_OPTION, array() );
		return is_array( $creds ) ? $creds : array();
	}

	/**
	 * Check whether valid credentials are stored.
	 *
	 * @return bool
	 */
	public function has_credentials() {
		$creds = $this->get_credentials();
		return ! empty( $creds['client_email'] ) && ! empty( $creds['private_key'] );
	}

	/**
	 * Validate and store Service Account JSON data.
	 *
	 * @param string $raw_json Raw JSON string.
	 * @return array|WP_Error Sanitized summary on success or WP_Error on failure.
	 */
	public function save_credentials_from_json( $raw_json ) {
		$decoded = json_decode( $raw_json, true );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) ) {
			return new WP_Error( 'invalid_json', __( 'Invalid JSON format.', 'seo-web' ) );
		}

		if ( empty( $decoded['type'] ) || 'service_account' !== $decoded['type'] ) {
			return new WP_Error( 'invalid_type', __( 'JSON must be a Google Cloud Service Account key.', 'seo-web' ) );
		}

		$client_email = isset( $decoded['client_email'] ) ? sanitize_email( $decoded['client_email'] ) : '';
		$private_key  = isset( $decoded['private_key'] ) ? trim( (string) $decoded['private_key'] ) : '';
		$project_id   = isset( $decoded['project_id'] ) ? sanitize_text_field( $decoded['project_id'] ) : '';
		$token_uri    = isset( $decoded['token_uri'] ) ? esc_url_raw( $decoded['token_uri'] ) : 'https://oauth2.googleapis.com/token';

		if ( empty( $client_email ) || ! is_email( $client_email ) || empty( $private_key ) ) {
			return new WP_Error( 'missing_fields', __( 'Service account JSON is missing client_email or private_key.', 'seo-web' ) );
		}

		if ( ! function_exists( 'openssl_pkey_get_private' ) || false === openssl_pkey_get_private( $private_key ) ) {
			return new WP_Error( 'invalid_key', __( 'Unable to parse RSA private key with OpenSSL.', 'seo-web' ) );
		}

		$payload = array(
			'project_id'   => $project_id,
			'client_email' => $client_email,
			'private_key'  => $private_key,
			'token_uri'    => ! empty( $token_uri ) ? $token_uri : 'https://oauth2.googleapis.com/token',
			'updated_at'   => current_time( 'mysql' ),
		);

		update_option( self::CREDENTIALS_OPTION, $payload, false );
		$this->clear_cached_tokens();

		return array(
			'project_id'   => $project_id,
			'client_email' => $client_email,
			'updated_at'   => $payload['updated_at'],
		);
	}

	/**
	 * Remove stored credentials and cached tokens.
	 *
	 * @return void
	 */
	public function clear_credentials() {
		delete_option( self::CREDENTIALS_OPTION );
		$this->clear_cached_tokens();
	}

	/**
	 * Clear cached OAuth access tokens.
	 *
	 * @return void
	 */
	private function clear_cached_tokens() {
		delete_transient( 'seo_web_token_' . md5( self::SCOPE_GSC ) );
		delete_transient( 'seo_web_token_' . md5( self::SCOPE_GA4 ) );
	}

	/**
	 * Base64URL encode helper for JWT.
	 *
	 * @param string $data Input bytes.
	 * @return string
	 */
	private function base64url_encode( $data ) {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
	}

	/**
	 * Obtain an OAuth2 access token for a given Google API scope.
	 *
	 * @param string $scope Google API scope URI.
	 * @return string|WP_Error Access token or WP_Error.
	 */
	public function get_access_token( $scope ) {
		if ( ! $this->has_credentials() ) {
			return new WP_Error( 'no_credentials', __( 'Google Service Account credentials are not configured.', 'seo-web' ) );
		}

		$cache_key    = 'seo_web_token_' . md5( $scope );
		$cached_token = get_transient( $cache_key );
		if ( is_string( $cached_token ) && '' !== $cached_token ) {
			return $cached_token;
		}

		if ( ! function_exists( 'openssl_sign' ) ) {
			return new WP_Error( 'missing_openssl', __( 'PHP OpenSSL extension is required for Google Service Account authentication.', 'seo-web' ) );
		}

		$creds     = $this->get_credentials();
		$now       = time();
		$token_uri = ! empty( $creds['token_uri'] ) ? $creds['token_uri'] : 'https://oauth2.googleapis.com/token';

		$header = $this->base64url_encode( wp_json_encode( array(
			'alg' => 'RS256',
			'typ' => 'JWT',
		) ) );

		$claims = $this->base64url_encode( wp_json_encode( array(
			'iss'   => $creds['client_email'],
			'scope' => $scope,
			'aud'   => $token_uri,
			'exp'   => $now + 3600,
			'iat'   => $now,
		) ) );

		$signing_input = $header . '.' . $claims;
		$signature     = '';

		$signed = openssl_sign( $signing_input, $signature, $creds['private_key'], OPENSSL_ALGO_SHA256 );
		if ( ! $signed ) {
			return new WP_Error( 'sign_failed', __( 'Failed to sign OAuth2 JWT assertion.', 'seo-web' ) );
		}

		$jwt = $signing_input . '.' . $this->base64url_encode( $signature );

		$response = wp_remote_post(
			$token_uri,
			array(
				'timeout' => 15,
				'body'    => array(
					'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
					'assertion'  => $jwt,
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $code || empty( $body['access_token'] ) ) {
			$err_msg = ! empty( $body['error_description'] )
				? $body['error_description']
				: ( ! empty( $body['error'] ) ? $body['error'] : __( 'OAuth2 token request failed.', 'seo-web' ) );
			return new WP_Error( 'oauth_error', sanitize_text_field( $err_msg ) );
		}

		$ttl = ! empty( $body['expires_in'] ) ? max( 60, intval( $body['expires_in'] ) - 120 ) : 3000;
		set_transient( $cache_key, $body['access_token'], $ttl );

		return $body['access_token'];
	}

	/**
	 * Test Google Search Console API connectivity.
	 *
	 * @return array|WP_Error
	 */
	public function test_gsc_connection() {
		$token = $this->get_access_token( self::SCOPE_GSC );
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$response = wp_remote_get(
			'https://www.googleapis.com/webmasters/v3/sites',
			array(
				'timeout' => 15,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Accept'        => 'application/json',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $code ) {
			$message = ! empty( $body['error']['message'] )
				? $body['error']['message']
				: sprintf( __( 'GSC API returned HTTP %d.', 'seo-web' ), $code );
			return new WP_Error( 'gsc_api_error', sanitize_text_field( $message ) );
		}

		$sites = ! empty( $body['siteEntry'] ) && is_array( $body['siteEntry'] ) ? $body['siteEntry'] : array();
		return array(
			'message'    => sprintf(
				/* translators: %d: number of verified GSC properties */
				_n(
					'Connected to Google Search Console (%d property accessible).',
					'Connected to Google Search Console (%d properties accessible).',
					count( $sites ),
					'seo-web'
				),
				count( $sites )
			),
			'site_count' => count( $sites ),
		);
	}

	/**
	 * Test Google Analytics 4 API connectivity.
	 *
	 * @param string $property_id Optional numeric GA4 property ID.
	 * @return array|WP_Error
	 */
	public function test_ga4_connection( $property_id = '' ) {
		$token = $this->get_access_token( self::SCOPE_GA4 );
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$property_id = preg_replace( '/\D/', '', (string) $property_id );

		if ( ! empty( $property_id ) ) {
			$endpoint = sprintf( 'https://analyticsdata.googleapis.com/v1beta/properties/%s:runReport', $property_id );
			$response = wp_remote_post(
				$endpoint,
				array(
					'timeout' => 15,
					'headers' => array(
						'Authorization' => 'Bearer ' . $token,
						'Content-Type'  => 'application/json',
					),
					'body'    => wp_json_encode( array(
						'dateRanges' => array(
							array(
								'startDate' => '7daysAgo',
								'endDate'   => 'today',
							),
						),
						'metrics'    => array(
							array( 'name' => 'sessions' ),
						),
						'limit'      => 1,
					) ),
				)
			);
		} else {
			$response = wp_remote_get(
				'https://analyticsadmin.googleapis.com/v1beta/accountSummaries',
				array(
					'timeout' => 15,
					'headers' => array(
						'Authorization' => 'Bearer ' . $token,
						'Accept'        => 'application/json',
					),
				)
			);
		}

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $code ) {
			$message = ! empty( $body['error']['message'] )
				? $body['error']['message']
				: sprintf( __( 'GA4 API returned HTTP %d.', 'seo-web' ), $code );
			return new WP_Error( 'ga4_api_error', sanitize_text_field( $message ) );
		}

		return array(
			'message' => ! empty( $property_id )
				? sprintf( __( 'Connected to GA4 Property %s successfully.', 'seo-web' ), $property_id )
				: __( 'Connected to Google Analytics 4 Admin API successfully.', 'seo-web' ),
		);
	}

	/**
	 * Verify AJAX nonce and administrator capability.
	 *
	 * @return void
	 */
	private function authorize_ajax() {
		check_ajax_referer( 'seo_web_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error(
				array( 'message' => __( 'Insufficient permissions.', 'seo-web' ) ),
				403
			);
		}
	}

	/**
	 * AJAX handler: upload and store Service Account JSON key.
	 *
	 * @return void
	 */
	public function ajax_upload_json() {
		$this->authorize_ajax();

		$raw_json = '';
		if ( ! empty( $_FILES['json_file']['tmp_name'] ) && is_uploaded_file( $_FILES['json_file']['tmp_name'] ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$raw_json = (string) file_get_contents( $_FILES['json_file']['tmp_name'] );
		} elseif ( isset( $_POST['json_content'] ) ) {
			$raw_json = (string) wp_unslash( $_POST['json_content'] );
		}

		if ( '' === trim( $raw_json ) ) {
			wp_send_json_error( array( 'message' => __( 'No JSON key data provided.', 'seo-web' ) ) );
		}

		$result = $this->save_credentials_from_json( $raw_json );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success(
			array(
				'message'     => __( 'Google Service Account credentials saved.', 'seo-web' ),
				'credentials' => $result,
			)
		);
	}

	/**
	 * AJAX handler: clear stored credentials.
	 *
	 * @return void
	 */
	public function ajax_clear_credentials() {
		$this->authorize_ajax();
		$this->clear_credentials();

		wp_send_json_success(
			array( 'message' => __( 'Credentials removed.', 'seo-web' ) )
		);
	}

	/**
	 * AJAX handler: test GSC connection.
	 *
	 * @return void
	 */
	public function ajax_test_gsc() {
		$this->authorize_ajax();

		$result = $this->test_gsc_connection();
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( $result );
	}

	/**
	 * AJAX handler: test GA4 connection.
	 *
	 * @return void
	 */
	public function ajax_test_ga4() {
		$this->authorize_ajax();

		$property_id = isset( $_POST['property_id'] )
			? sanitize_text_field( wp_unslash( $_POST['property_id'] ) )
			: '';

		if ( empty( $property_id ) ) {
			$settings    = get_option( SEO_Web_Settings::OPTION_NAME, array() );
			$property_id = isset( $settings['default_ga4_property_id'] ) ? $settings['default_ga4_property_id'] : '';
		}

		$result = $this->test_ga4_connection( $property_id );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( $result );
	}
}
