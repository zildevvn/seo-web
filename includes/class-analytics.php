<?php
/**
 * SEO Analytics & Insights Dashboard (GSC + GA4 Combined).
 *
 * @package SEO_Web
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles Analytics admin page, Transient caching, Period-over-Period aggregation, and AJAX loading.
 */
class SEO_Web_Analytics {

	/**
	 * Admin page slug.
	 *
	 * @var string
	 */
	const PAGE_SLUG = 'seo-web-analytics';

	/**
	 * Google API service instance.
	 *
	 * @var SEO_Web_Google_API
	 */
	private $google_api;

	/**
	 * Action Plan engine instance.
	 *
	 * @var SEO_Web_Action_Plan_Engine|null
	 */
	private $action_plan;

	/**
	 * Safe website crawler instance.
	 *
	 * @var SEO_Web_Crawler
	 */
	private $crawler;

	/**
	 * Growth Roadmap module (Module 09).
	 *
	 * @var SEO_Web_Growth_Roadmap|null
	 */
	private $growth_roadmap;

	/**
	 * Blog module (Primary Tab 2: Tạo Blog).
	 *
	 * @var SEO_Web_Blog_Module|null
	 */
	private $blog_module;

	/**
	 * Constructor.
	 *
	 * @param SEO_Web_Google_API              $google_api     Google API handler.
	 * @param SEO_Web_Action_Plan_Engine|null $action_plan    Action Plan engine.
	 * @param SEO_Web_Crawler|null            $crawler        Website crawler.
	 * @param SEO_Web_Growth_Roadmap|null     $growth_roadmap Growth Roadmap module.
	 * @param SEO_Web_Blog_Module|null        $blog_module    Blog module.
	 */
	public function __construct( SEO_Web_Google_API $google_api, SEO_Web_Action_Plan_Engine $action_plan = null, SEO_Web_Crawler $crawler = null, SEO_Web_Growth_Roadmap $growth_roadmap = null, SEO_Web_Blog_Module $blog_module = null ) {
		$this->google_api     = $google_api;
		$this->action_plan    = $action_plan;
		$this->crawler        = $crawler ? $crawler : new SEO_Web_Crawler();
		$this->growth_roadmap = $growth_roadmap;
		$this->blog_module    = $blog_module;

		add_action( 'admin_menu', array( $this, 'register_menu_page' ) );
		add_action( 'wp_ajax_seo_web_get_analytics', array( $this, 'ajax_get_analytics' ) );
		add_action( 'wp_ajax_seo_web_run_crawl', array( $this, 'ajax_run_crawl' ) );
	}

	/**
	 * Register SEO Analytics submenu under CPT 'web'.
	 *
	 * @return void
	 */
	public function register_menu_page() {
		add_submenu_page(
			'edit.php?post_type=' . SEO_Web_CPT_Web::POST_TYPE,
			__( 'Phân tích SEO', 'seo-web' ),
			__( 'Phân tích SEO', 'seo-web' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Retrieve active websites from CPT 'web'.
	 *
	 * @return WP_Post[]
	 */
	private function get_active_websites() {
		return get_posts(
			array(
				'post_type'      => SEO_Web_CPT_Web::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 100,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'meta_query'     => array(
					'relation' => 'OR',
					array(
						'key'   => '_seo_web_status',
						'value' => 'active',
					),
					array(
						'key'     => '_seo_web_status',
						'compare' => 'NOT EXISTS',
					),
				),
			)
		);
	}

	/**
	 * Calculate percentage delta between current and previous values.
	 *
	 * @param float $current  Current period value.
	 * @param float $previous Previous period value.
	 * @return float|null
	 */
	private function calc_delta( $current, $previous ) {
		$previous = (float) $previous;
		$current  = (float) $current;
		if ( 0.0 === $previous ) {
			return null;
		}
		return round( ( ( $current - $previous ) / $previous ) * 100, 1 );
	}

	/**
	 * Normalize a URL or path to a comparable lowercase path key.
	 *
	 * @param string $url_or_path Full URL or relative path.
	 * @return string
	 */
	private function normalize_path_key( $url_or_path ) {
		$raw  = trim( (string) $url_or_path );
		$path = wp_parse_url( $raw, PHP_URL_PATH );
		if ( null === $path || '' === $path ) {
			$path = '/';
		}
		$path = '/' . ltrim( $path, '/' );
		if ( '/' !== $path ) {
			$path = untrailingslashit( $path );
		}
		return strtolower( $path );
	}

	/**
	 * Format a GSC date string (YYYY-MM-DD) or GA4 YYYYMMDD into YYYY-MM-DD.
	 *
	 * @param string $raw Raw date string.
	 * @return string
	 */
	private function normalize_date( $raw ) {
		$clean = preg_replace( '/\D/', '', (string) $raw );
		if ( 8 === strlen( $clean ) ) {
			return substr( $clean, 0, 4 ) . '-' . substr( $clean, 4, 2 ) . '-' . substr( $clean, 6, 2 );
		}
		return (string) $raw;
	}

	/**
	 * Fetch and merge GSC & GA4 analytics data with Transient caching.
	 *
	 * @param int  $web_id        CPT 'web' post ID.
	 * @param int  $date_range    Number of days (7, 28, or 90).
	 * @param bool $force_refresh Bypass and purge existing transient cache.
	 * @return array
	 */
	public function get_analytics_data( $web_id, $date_range = 28, $force_refresh = false ) {
		$web_id     = intval( $web_id );
		$date_range = in_array( intval( $date_range ), array( 7, 28, 90 ), true ) ? intval( $date_range ) : 28;

		$cache_key = sprintf( 'seo_web_analytics_%d_%d', $web_id, $date_range );
		if ( $force_refresh ) {
			delete_transient( $cache_key );
		} else {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				$cached['from_cache'] = true;
				if ( $this->action_plan ) {
					$cached['action_plan'] = $this->action_plan->run( $web_id, $cached );
				}
				if ( $this->growth_roadmap ) {
					$cached['growth_roadmap'] = $this->growth_roadmap->build( $web_id, $cached );
				}
				return $cached;
			}
		}

		$gsc_property = trim( (string) get_post_meta( $web_id, '_seo_web_gsc_property', true ) );
		$ga4_property = preg_replace( '/\D/', '', (string) get_post_meta( $web_id, '_seo_web_ga4_property_id', true ) );

		$end_ts        = strtotime( 'yesterday' );
		$start_ts      = strtotime( '-' . ( $date_range - 1 ) . ' days', $end_ts );
		$prev_end_ts   = strtotime( '-1 day', $start_ts );
		$prev_start_ts = strtotime( '-' . ( $date_range - 1 ) . ' days', $prev_end_ts );

		$curr_start = gmdate( 'Y-m-d', $start_ts );
		$curr_end   = gmdate( 'Y-m-d', $end_ts );
		$prev_start = gmdate( 'Y-m-d', $prev_start_ts );
		$prev_end   = gmdate( 'Y-m-d', $prev_end_ts );

		$errors   = array();
		$has_cred = $this->google_api->has_credentials();

		$gsc_kpis = array(
			'clicks'            => 0,
			'impressions'       => 0,
			'ctr'               => 0.0,
			'position'          => 0.0,
			'clicks_delta'      => null,
			'impressions_delta' => null,
			'ctr_delta'         => null,
			'position_delta'    => null,
		);
		$ga4_kpis = array(
			'sessions'              => 0,
			'users'                 => 0,
			'engagement_rate'       => 0.0,
			'key_events'            => 0,
			'revenue'               => 0.0,
			'sessions_delta'        => null,
			'users_delta'           => null,
			'engagement_rate_delta' => null,
			'key_events_delta'      => null,
			'revenue_delta'         => null,
			'has_conversions'       => false,
		);

		$daily_gsc      = array();
		$daily_ga4      = array();
		$queries        = array();
		$prev_queries   = array();
		$query_pages    = array();
		$gsc_pages      = array();
		$prev_gsc_pages = array();
		$ga4_pages      = array();
		$ga4_events     = array();
		$devices        = array();
		$countries      = array();

		if ( ! $has_cred ) {
			$errors['credentials'] = __( 'Chưa cấu hình khóa JSON Google Service Account. Vào SEO Web → Cài đặt → Cấu hình API để tải khóa lên.', 'seo-web' );
		}

		// ------------------------------------------------------------------
		// 1. Google Search Console Queries
		// ------------------------------------------------------------------
		if ( $has_cred ) {
			if ( '' === $gsc_property ) {
				$errors['gsc'] = __( 'GSC Property is not set for this website. Edit the website record to add sc-domain:example.com or https://example.com/.', 'seo-web' );
			} else {
				$gsc_date_curr = $this->google_api->query_gsc_search_analytics(
					$gsc_property,
					array(
						'startDate'  => $curr_start,
						'endDate'    => $curr_end,
						'dimensions' => array( 'date' ),
						'rowLimit'   => 250,
					)
				);

				if ( is_wp_error( $gsc_date_curr ) ) {
					$errors['gsc'] = $gsc_date_curr->get_error_message();
				} else {
					$rows_curr = ! empty( $gsc_date_curr['rows'] ) && is_array( $gsc_date_curr['rows'] ) ? $gsc_date_curr['rows'] : array();
					$pos_sum   = 0.0;
					$imp_sum   = 0;
					$clk_sum   = 0;

					foreach ( $rows_curr as $row ) {
						$d   = ! empty( $row['keys'][0] ) ? $this->normalize_date( $row['keys'][0] ) : '';
						$clk = isset( $row['clicks'] ) ? (int) $row['clicks'] : 0;
						$imp = isset( $row['impressions'] ) ? (int) $row['impressions'] : 0;
						$pos = isset( $row['position'] ) ? (float) $row['position'] : 0.0;

						if ( $d ) {
							$daily_gsc[ $d ] = $clk;
						}
						$clk_sum += $clk;
						$imp_sum += $imp;
						$pos_sum += ( $pos * max( 1, $imp ) );
					}

					$gsc_kpis['clicks']      = $clk_sum;
					$gsc_kpis['impressions'] = $imp_sum;
					$gsc_kpis['ctr']         = $imp_sum > 0 ? round( ( $clk_sum / $imp_sum ) * 100, 2 ) : 0.0;
					$gsc_kpis['position']    = $imp_sum > 0 ? round( $pos_sum / $imp_sum, 1 ) : 0.0;

					// Previous period totals
					$gsc_date_prev = $this->google_api->query_gsc_search_analytics(
						$gsc_property,
						array(
							'startDate'  => $prev_start,
							'endDate'    => $prev_end,
							'dimensions' => array( 'date' ),
							'rowLimit'   => 250,
						)
					);

					if ( ! is_wp_error( $gsc_date_prev ) && ! empty( $gsc_date_prev['rows'] ) ) {
						$prev_clk = 0;
						$prev_imp = 0;
						$prev_pos = 0.0;
						foreach ( $gsc_date_prev['rows'] as $row ) {
							$c         = isset( $row['clicks'] ) ? (int) $row['clicks'] : 0;
							$i         = isset( $row['impressions'] ) ? (int) $row['impressions'] : 0;
							$p         = isset( $row['position'] ) ? (float) $row['position'] : 0.0;
							$prev_clk += $c;
							$prev_imp += $i;
							$prev_pos += ( $p * max( 1, $i ) );
						}
						$prev_ctr = $prev_imp > 0 ? ( $prev_clk / $prev_imp ) * 100 : 0.0;
						$prev_avg = $prev_imp > 0 ? ( $prev_pos / $prev_imp ) : 0.0;

						$gsc_kpis['clicks_delta']      = $this->calc_delta( $gsc_kpis['clicks'], $prev_clk );
						$gsc_kpis['impressions_delta'] = $this->calc_delta( $gsc_kpis['impressions'], $prev_imp );
						$gsc_kpis['ctr_delta']         = $this->calc_delta( $gsc_kpis['ctr'], $prev_ctr );
						$gsc_kpis['position_delta']    = $prev_avg > 0 ? round( $gsc_kpis['position'] - $prev_avg, 1 ) : null;
					}

					// Top Queries
					$gsc_query_res = $this->google_api->query_gsc_search_analytics(
						$gsc_property,
						array(
							'startDate'  => $curr_start,
							'endDate'    => $curr_end,
							'dimensions' => array( 'query' ),
							'rowLimit'   => 250,
						)
					);
					if ( ! is_wp_error( $gsc_query_res ) && ! empty( $gsc_query_res['rows'] ) ) {
						foreach ( $gsc_query_res['rows'] as $row ) {
							$queries[] = array(
								'query'       => sanitize_text_field( $row['keys'][0] ?? '' ),
								'clicks'      => (int) ( $row['clicks'] ?? 0 ),
								'impressions' => (int) ( $row['impressions'] ?? 0 ),
								'ctr'         => round( ( (float) ( $row['ctr'] ?? 0 ) ) * 100, 2 ),
								'position'    => round( (float) ( $row['position'] ?? 0 ), 1 ),
							);
						}
					}

					// Previous Period Queries (for Keyword Movement in Section 02 & 08)
					$gsc_prev_query_res = $this->google_api->query_gsc_search_analytics(
						$gsc_property,
						array(
							'startDate'  => $prev_start,
							'endDate'    => $prev_end,
							'dimensions' => array( 'query' ),
							'rowLimit'   => 250,
						)
					);
					if ( ! is_wp_error( $gsc_prev_query_res ) && ! empty( $gsc_prev_query_res['rows'] ) ) {
						foreach ( $gsc_prev_query_res['rows'] as $row ) {
							$kw = sanitize_text_field( $row['keys'][0] ?? '' );
							if ( '' !== $kw ) {
								$prev_queries[ mb_strtolower( $kw, 'UTF-8' ) ] = array(
									'clicks'      => (int) ( $row['clicks'] ?? 0 ),
									'impressions' => (int) ( $row['impressions'] ?? 0 ),
									'position'    => round( (float) ( $row['position'] ?? 0 ), 1 ),
								);
							}
						}
					}

					// Top Pages
					$gsc_page_res = $this->google_api->query_gsc_search_analytics(
						$gsc_property,
						array(
							'startDate'  => $curr_start,
							'endDate'    => $curr_end,
							'dimensions' => array( 'page' ),
							'rowLimit'   => 150,
						)
					);
					if ( ! is_wp_error( $gsc_page_res ) && ! empty( $gsc_page_res['rows'] ) ) {
						foreach ( $gsc_page_res['rows'] as $row ) {
							$raw_page = esc_url_raw( $row['keys'][0] ?? '' );
							$path_key = $this->normalize_path_key( $raw_page );
							if ( ! isset( $gsc_pages[ $path_key ] ) ) {
								$gsc_pages[ $path_key ] = array(
									'url'         => $raw_page,
									'path'        => $path_key,
									'clicks'      => 0,
									'impressions' => 0,
									'position'    => 0.0,
								);
							}
							$gsc_pages[ $path_key ]['clicks']      += (int) ( $row['clicks'] ?? 0 );
							$gsc_pages[ $path_key ]['impressions'] += (int) ( $row['impressions'] ?? 0 );
							$gsc_pages[ $path_key ]['position']     = round( (float) ( $row['position'] ?? 0 ), 1 );
						}
					}

					// Query + Page pairs (used by Action Plan analyzers)
					$gsc_qp_res = $this->google_api->query_gsc_search_analytics(
						$gsc_property,
						array(
							'startDate'  => $curr_start,
							'endDate'    => $curr_end,
							'dimensions' => array( 'query', 'page' ),
							'rowLimit'   => 250,
						)
					);
					if ( ! is_wp_error( $gsc_qp_res ) && ! empty( $gsc_qp_res['rows'] ) ) {
						foreach ( $gsc_qp_res['rows'] as $row ) {
							$query_pages[] = array(
								'query'       => sanitize_text_field( $row['keys'][0] ?? '' ),
								'page'        => esc_url_raw( $row['keys'][1] ?? '' ),
								'clicks'      => (int) ( $row['clicks'] ?? 0 ),
								'impressions' => (int) ( $row['impressions'] ?? 0 ),
								'ctr'         => round( ( (float) ( $row['ctr'] ?? 0 ) ) * 100, 2 ),
								'position'    => round( (float) ( $row['position'] ?? 0 ), 1 ),
							);
						}
					}

					// Previous Period Pages (used by Issue 04 Traffic Drop analyzer)
					$gsc_prev_page_res = $this->google_api->query_gsc_search_analytics(
						$gsc_property,
						array(
							'startDate'  => $prev_start,
							'endDate'    => $prev_end,
							'dimensions' => array( 'page' ),
							'rowLimit'   => 150,
						)
					);
					if ( ! is_wp_error( $gsc_prev_page_res ) && ! empty( $gsc_prev_page_res['rows'] ) ) {
						foreach ( $gsc_prev_page_res['rows'] as $row ) {
							$raw_page = esc_url_raw( $row['keys'][0] ?? '' );
							$path_key = $this->normalize_path_key( $raw_page );
							if ( ! isset( $prev_gsc_pages[ $path_key ] ) ) {
								$prev_gsc_pages[ $path_key ] = array(
									'url'         => $raw_page,
									'path'        => $path_key,
									'clicks'      => 0,
									'impressions' => 0,
									'position'    => 0.0,
								);
							}
							$prev_gsc_pages[ $path_key ]['clicks']      += (int) ( $row['clicks'] ?? 0 );
							$prev_gsc_pages[ $path_key ]['impressions'] += (int) ( $row['impressions'] ?? 0 );
							$prev_gsc_pages[ $path_key ]['position']     = round( (float) ( $row['position'] ?? 0 ), 1 );
						}
					}

					// Devices
					$gsc_dev_res = $this->google_api->query_gsc_search_analytics(
						$gsc_property,
						array(
							'startDate'  => $curr_start,
							'endDate'    => $curr_end,
							'dimensions' => array( 'device' ),
							'rowLimit'   => 10,
						)
					);
					if ( ! is_wp_error( $gsc_dev_res ) && ! empty( $gsc_dev_res['rows'] ) ) {
						foreach ( $gsc_dev_res['rows'] as $row ) {
							$devices[] = array(
								'device'      => sanitize_text_field( ucfirst( strtolower( $row['keys'][0] ?? '' ) ) ),
								'clicks'      => (int) ( $row['clicks'] ?? 0 ),
								'impressions' => (int) ( $row['impressions'] ?? 0 ),
								'ctr'         => round( ( (float) ( $row['ctr'] ?? 0 ) ) * 100, 2 ),
								'position'    => round( (float) ( $row['position'] ?? 0 ), 1 ),
							);
						}
					}

					// Top 5 Countries
					$gsc_country_res = $this->google_api->query_gsc_search_analytics(
						$gsc_property,
						array(
							'startDate'  => $curr_start,
							'endDate'    => $curr_end,
							'dimensions' => array( 'country' ),
							'rowLimit'   => 5,
						)
					);
					if ( ! is_wp_error( $gsc_country_res ) && ! empty( $gsc_country_res['rows'] ) ) {
						foreach ( $gsc_country_res['rows'] as $row ) {
							$countries[] = array(
								'country'     => strtoupper( sanitize_text_field( $row['keys'][0] ?? '' ) ),
								'clicks'      => (int) ( $row['clicks'] ?? 0 ),
								'impressions' => (int) ( $row['impressions'] ?? 0 ),
								'ctr'         => round( ( (float) ( $row['ctr'] ?? 0 ) ) * 100, 2 ),
								'position'    => round( (float) ( $row['position'] ?? 0 ), 1 ),
							);
						}
					}
				}
			}
		}

		// ------------------------------------------------------------------
		// 2. Google Analytics 4 (Organic Search)
		// ------------------------------------------------------------------
		if ( $has_cred ) {
			if ( '' === $ga4_property ) {
				$errors['ga4'] = __( 'GA4 Property ID is not set for this website. Edit the website record to add the numeric GA4 Property ID.', 'seo-web' );
			} else {
				$organic_filter = array(
					'filter' => array(
						'fieldName'    => 'sessionDefaultChannelGroup',
						'stringFilter' => array(
							'matchType' => 'EXACT',
							'value'     => 'Organic Search',
						),
					),
				);

				$ga4_date_res = $this->google_api->query_ga4_run_report(
					$ga4_property,
					array(
						'dateRanges'      => array(
							array( 'startDate' => $curr_start, 'endDate' => $curr_end ),
							array( 'startDate' => $prev_start, 'endDate' => $prev_end ),
						),
						'dimensions'      => array( array( 'name' => 'date' ) ),
						'metrics'         => array(
							array( 'name' => 'sessions' ),
							array( 'name' => 'engagedSessions' ),
							array( 'name' => 'totalUsers' ),
							array( 'name' => 'keyEvents' ),
							array( 'name' => 'totalRevenue' ),
						),
						'dimensionFilter' => $organic_filter,
						'orderBys'        => array(
							array(
								'dimension' => array( 'dimensionName' => 'date' ),
								'desc'      => false,
							),
						),
					)
				);

				$has_extended_metrics = true;
				if ( is_wp_error( $ga4_date_res ) ) {
					$has_extended_metrics = false;
					$ga4_date_res         = $this->google_api->query_ga4_run_report(
						$ga4_property,
						array(
							'dateRanges'      => array(
								array( 'startDate' => $curr_start, 'endDate' => $curr_end ),
								array( 'startDate' => $prev_start, 'endDate' => $prev_end ),
							),
							'dimensions'      => array( array( 'name' => 'date' ) ),
							'metrics'         => array(
								array( 'name' => 'sessions' ),
								array( 'name' => 'engagedSessions' ),
								array( 'name' => 'totalUsers' ),
							),
							'dimensionFilter' => $organic_filter,
							'orderBys'        => array(
								array(
									'dimension' => array( 'dimensionName' => 'date' ),
									'desc'      => false,
								),
							),
						)
					);
				}

				if ( is_wp_error( $ga4_date_res ) ) {
					$errors['ga4'] = $ga4_date_res->get_error_message();
				} else {
					$curr_sessions = 0;
					$curr_engaged  = 0;
					$curr_users    = 0;
					$curr_ke       = 0;
					$curr_rev      = 0.0;
					$prev_sessions = 0;
					$prev_engaged  = 0;
					$prev_users    = 0;
					$prev_ke       = 0;
					$prev_rev      = 0.0;

					$ga4_rows = ! empty( $ga4_date_res['rows'] ) && is_array( $ga4_date_res['rows'] ) ? $ga4_date_res['rows'] : array();
					foreach ( $ga4_rows as $row ) {
						$raw_date = $row['dimensionValues'][0]['value'] ?? '';
						$range_id = $row['dimensionValues'][1]['value'] ?? 'date_range_0';
						$sess     = (int) ( $row['metricValues'][0]['value'] ?? 0 );
						$eng      = (int) ( $row['metricValues'][1]['value'] ?? 0 );
						$usr      = (int) ( $row['metricValues'][2]['value'] ?? 0 );
						$ke       = $has_extended_metrics ? (int) ( $row['metricValues'][3]['value'] ?? 0 ) : 0;
						$rev      = $has_extended_metrics ? (float) ( $row['metricValues'][4]['value'] ?? 0 ) : 0.0;

						if ( 'date_range_1' === $range_id ) {
							$prev_sessions += $sess;
							$prev_engaged  += $eng;
							$prev_users    += $usr;
							$prev_ke       += $ke;
							$prev_rev      += $rev;
						} else {
							$norm_d = $this->normalize_date( $raw_date );
							if ( $norm_d ) {
								$daily_ga4[ $norm_d ] = $sess;
							}
							$curr_sessions += $sess;
							$curr_engaged  += $eng;
							$curr_users    += $usr;
							$curr_ke       += $ke;
							$curr_rev      += $rev;
						}
					}

					$curr_rate = $curr_sessions > 0 ? round( ( $curr_engaged / $curr_sessions ) * 100, 1 ) : 0.0;
					$prev_rate = $prev_sessions > 0 ? ( $prev_engaged / $prev_sessions ) * 100 : 0.0;

					$ga4_kpis['sessions']              = $curr_sessions;
					$ga4_kpis['users']                 = $curr_users;
					$ga4_kpis['engagement_rate']       = $curr_rate;
					$ga4_kpis['key_events']            = $curr_ke;
					$ga4_kpis['revenue']               = round( $curr_rev, 2 );
					$ga4_kpis['has_conversions']       = $has_extended_metrics && ( $curr_ke > 0 || $curr_rev > 0 );
					$ga4_kpis['sessions_delta']        = $this->calc_delta( $curr_sessions, $prev_sessions );
					$ga4_kpis['users_delta']           = $this->calc_delta( $curr_users, $prev_users );
					$ga4_kpis['engagement_rate_delta'] = $prev_rate > 0 ? round( $curr_rate - $prev_rate, 1 ) : null;
					$ga4_kpis['key_events_delta']      = $this->calc_delta( $curr_ke, $prev_ke );
					$ga4_kpis['revenue_delta']         = $this->calc_delta( $curr_rev, $prev_rev );

					// GA4 Landing Pages (Organic Search)
					$lp_metrics = array(
						array( 'name' => 'sessions' ),
						array( 'name' => 'engagedSessions' ),
						array( 'name' => 'totalUsers' ),
						array( 'name' => 'userEngagementDuration' ),
					);
					if ( $has_extended_metrics ) {
						$lp_metrics[] = array( 'name' => 'keyEvents' );
					}

					$ga4_pages_res = $this->google_api->query_ga4_run_report(
						$ga4_property,
						array(
							'dateRanges'      => array(
								array( 'startDate' => $curr_start, 'endDate' => $curr_end ),
							),
							'dimensions'      => array( array( 'name' => 'landingPagePlusQueryString' ) ),
							'metrics'         => $lp_metrics,
							'dimensionFilter' => $organic_filter,
							'limit'           => 150,
						)
					);

					if ( ! is_wp_error( $ga4_pages_res ) && ! empty( $ga4_pages_res['rows'] ) ) {
						foreach ( $ga4_pages_res['rows'] as $row ) {
							$raw_lp   = (string) ( $row['dimensionValues'][0]['value'] ?? '/' );
							$path_key = $this->normalize_path_key( $raw_lp );
							$sess     = (int) ( $row['metricValues'][0]['value'] ?? 0 );
							$eng_s    = (int) ( $row['metricValues'][1]['value'] ?? 0 );
							$usr      = (int) ( $row['metricValues'][2]['value'] ?? 0 );
							$dur      = (float) ( $row['metricValues'][3]['value'] ?? 0 );
							$ke       = $has_extended_metrics ? (int) ( $row['metricValues'][4]['value'] ?? 0 ) : 0;

							if ( ! isset( $ga4_pages[ $path_key ] ) ) {
								$ga4_pages[ $path_key ] = array(
									'sessions'         => 0,
									'engaged_sessions' => 0,
									'users'            => 0,
									'duration'         => 0.0,
									'key_events'       => 0,
								);
							}
							$ga4_pages[ $path_key ]['sessions']         += $sess;
							$ga4_pages[ $path_key ]['engaged_sessions'] += $eng_s;
							$ga4_pages[ $path_key ]['users']            += $usr;
							$ga4_pages[ $path_key ]['duration']         += $dur;
							$ga4_pages[ $path_key ]['key_events']       += $ke;
						}
					}

					// GA4 Events for Section 04 Conversion Analytics
					$ev_metrics = array( array( 'name' => 'eventCount' ) );
					if ( $has_extended_metrics ) {
						$ev_metrics[] = array( 'name' => 'keyEvents' );
						$ev_metrics[] = array( 'name' => 'totalRevenue' );
					}
					$ga4_events_res = $this->google_api->query_ga4_run_report(
						$ga4_property,
						array(
							'dateRanges'      => array(
								array( 'startDate' => $curr_start, 'endDate' => $curr_end ),
							),
							'dimensions'      => array( array( 'name' => 'eventName' ) ),
							'metrics'         => $ev_metrics,
							'dimensionFilter' => $organic_filter,
							'limit'           => 50,
						)
					);
					if ( ! is_wp_error( $ga4_events_res ) && ! empty( $ga4_events_res['rows'] ) ) {
						foreach ( $ga4_events_res['rows'] as $row ) {
							$ev_name = sanitize_text_field( $row['dimensionValues'][0]['value'] ?? '' );
							if ( '' === $ev_name ) {
								continue;
							}
							$ga4_events[] = array(
								'event_name'  => $ev_name,
								'event_count' => (int) ( $row['metricValues'][0]['value'] ?? 0 ),
								'key_events'  => $has_extended_metrics ? (int) ( $row['metricValues'][1]['value'] ?? 0 ) : 0,
								'revenue'     => $has_extended_metrics ? round( (float) ( $row['metricValues'][2]['value'] ?? 0 ), 2 ) : 0.0,
							);
						}
					}
				}
			}
		}

		// ------------------------------------------------------------------
		// 3. Build Trend Chart Series & Actionable SEO Buckets
		// ------------------------------------------------------------------
		$all_dates = array_unique( array_merge( array_keys( $daily_gsc ), array_keys( $daily_ga4 ) ) );
		sort( $all_dates );

		$trend = array();
		foreach ( $all_dates as $d ) {
			$trend[] = array(
				'date'     => $d,
				'clicks'   => isset( $daily_gsc[ $d ] ) ? (int) $daily_gsc[ $d ] : 0,
				'sessions' => isset( $daily_ga4[ $d ] ) ? (int) $daily_ga4[ $d ] : 0,
			);
		}

		// Optional lightweight GA4 AI/GEO referral signal (non-blocking).
		$ai_geo_signals = array(
			'available'     => false,
			'curr_sessions' => 0,
			'prev_sessions' => 0,
			'top_sources'   => array(),
		);
		if ( '' !== $ga4_property ) {
			$ai_res = $this->google_api->query_ga4_run_report(
				$ga4_property,
				array(
					'dateRanges'      => array(
						array( 'startDate' => $curr_start, 'endDate' => $curr_end ),
						array( 'startDate' => $prev_start, 'endDate' => $prev_end ),
					),
					'dimensions'      => array( array( 'name' => 'sessionSource' ) ),
					'metrics'         => array( array( 'name' => 'sessions' ) ),
					'dimensionFilter' => array(
						'filter' => array(
							'fieldName'    => 'sessionSource',
							'stringFilter' => array(
								'matchType'     => 'FULL_REGEXP',
								'value'         => '.*(chatgpt|openai|perplexity|gemini|claude|copilot).*',
								'caseSensitive' => false,
							),
						),
					),
					'limit'           => 20,
				)
			);
			if ( ! is_wp_error( $ai_res ) ) {
				$ai_geo_signals['available'] = true;
				$ai_rows                     = ! empty( $ai_res['rows'] ) && is_array( $ai_res['rows'] ) ? $ai_res['rows'] : array();
				$by_source                   = array();
				foreach ( $ai_rows as $arow ) {
					$src      = trim( (string) ( $arow['dimensionValues'][0]['value'] ?? '' ) );
					$range_id = (string) ( $arow['dimensionValues'][1]['value'] ?? 'date_range_0' );
					$sess     = (int) ( $arow['metricValues'][0]['value'] ?? 0 );
					if ( 'date_range_1' === $range_id ) {
						$ai_geo_signals['prev_sessions'] += $sess;
					} else {
						$ai_geo_signals['curr_sessions'] += $sess;
						if ( '' !== $src && $sess > 0 ) {
							$by_source[ $src ] = ( $by_source[ $src ] ?? 0 ) + $sess;
						}
					}
				}
				arsort( $by_source );
				foreach ( array_slice( $by_source, 0, 5, true ) as $src_name => $src_sess ) {
					$ai_geo_signals['top_sources'][] = array(
						'source'   => $src_name,
						'sessions' => $src_sess,
					);
				}
			}
		}

		// Striking Distance (Position 4.0 to 15.0, sorted by Impressions DESC)
		$striking_distance = array_values(
			array_filter(
				$queries,
				static function ( $q ) {
					return $q['position'] >= 4.0 && $q['position'] <= 15.0;
				}
			)
		);
		usort(
			$striking_distance,
			static function ( $a, $b ) {
				return $b['impressions'] <=> $a['impressions'];
			}
		);

		// Low CTR Opportunities (Position <= 5.0 and CTR < 3%)
		$low_ctr = array_values(
			array_filter(
				$queries,
				static function ( $q ) {
					return $q['position'] <= 5.0 && $q['ctr'] < 3.0;
				}
			)
		);
		usort(
			$low_ctr,
			static function ( $a, $b ) {
				return $b['impressions'] <=> $a['impressions'];
			}
		);

		// Merge Landing Pages (GSC + GA4)
		$merged_pages = array();
		$all_paths    = array_unique( array_merge( array_keys( $gsc_pages ), array_keys( $ga4_pages ) ) );
		foreach ( $all_paths as $path_key ) {
			$g = isset( $gsc_pages[ $path_key ] ) ? $gsc_pages[ $path_key ] : null;
			$a = isset( $ga4_pages[ $path_key ] ) ? $ga4_pages[ $path_key ] : null;

			$sess     = $a ? (int) $a['sessions'] : 0;
			$eng_sess = $a ? (int) $a['engaged_sessions'] : 0;
			$usr      = $a ? (int) ( $a['users'] ?? 0 ) : 0;
			$ke       = $a ? (int) ( $a['key_events'] ?? 0 ) : 0;
			$dur      = $a ? (float) $a['duration'] : 0.0;
			$eng_rate = $sess > 0 ? round( ( $eng_sess / $sess ) * 100, 1 ) : 0.0;
			$avg_sec  = $sess > 0 ? (int) round( $dur / $sess ) : 0;
			$g_clicks = $g ? (int) $g['clicks'] : 0;
			$g_impr   = $g ? (int) $g['impressions'] : 0;
			$g_ctr    = $g_impr > 0 ? round( ( $g_clicks / $g_impr ) * 100, 2 ) : 0.0;

			$merged_pages[] = array(
				'page'            => $g ? $g['path'] : $path_key,
				'full_url'        => $g ? $g['url'] : '',
				'clicks'          => $g_clicks,
				'impressions'     => $g_impr,
				'ctr'             => $g_ctr,
				'position'        => $g ? (float) $g['position'] : 0.0,
				'sessions'        => $sess,
				'users'           => $usr,
				'engagement_rate' => $eng_rate,
				'avg_time_sec'    => $avg_sec,
				'key_events'      => $ke,
			);
		}
		usort(
			$merged_pages,
			static function ( $a, $b ) {
				return ( $b['clicks'] <=> $a['clicks'] ) ?: ( $b['sessions'] <=> $a['sessions'] );
			}
		);

		// Declining Pages (Previous period vs Current period for Issue 04)
		$declining_pages = array();
		foreach ( $prev_gsc_pages as $path_key => $prev ) {
			$curr        = isset( $gsc_pages[ $path_key ] ) ? $gsc_pages[ $path_key ] : null;
			$prev_clicks = (int) $prev['clicks'];
			$prev_imp    = (int) $prev['impressions'];
			$curr_clicks = $curr ? (int) $curr['clicks'] : 0;
			$curr_imp    = $curr ? (int) $curr['impressions'] : 0;
			$curr_pos    = $curr ? (float) $curr['position'] : (float) $prev['position'];

			if ( $prev_clicks < 5 && $prev_imp < 50 ) {
				continue;
			}

			$clicks_diff = $curr_clicks - $prev_clicks;
			$imp_diff    = $curr_imp - $prev_imp;
			$clicks_pct  = $prev_clicks > 0 ? round( ( $clicks_diff / $prev_clicks ) * 100, 1 ) : 0.0;
			$imp_pct     = $prev_imp > 0 ? round( ( $imp_diff / $prev_imp ) * 100, 1 ) : 0.0;

			if ( ( $clicks_diff <= -2 && $clicks_pct <= -15.0 ) || ( $imp_diff <= -20 && $imp_pct <= -20.0 ) ) {
				$declining_pages[] = array(
					'url'              => $curr && ! empty( $curr['url'] ) ? $curr['url'] : $prev['url'],
					'path'             => $path_key,
					'clicks'           => $curr_clicks,
					'prev_clicks'      => $prev_clicks,
					'clicks_diff'      => $clicks_diff,
					'clicks_pct'       => $clicks_pct,
					'impressions'      => $curr_imp,
					'prev_impressions' => $prev_imp,
					'impressions_diff' => $imp_diff,
					'position'         => $curr_pos,
				);
			}
		}
		usort(
			$declining_pages,
			static function ( $a, $b ) {
				return ( $a['clicks_diff'] <=> $b['clicks_diff'] ) ?: ( $a['impressions_diff'] <=> $b['impressions_diff'] );
			}
		);

		// 02. Keyword Analytics: Position Buckets & Movement
		$prev_buckets = array(
			'top_1_3'  => 0,
			'top_4_10' => 0,
		);
		foreach ( $prev_queries as $pq_row ) {
			$pq_pos = (float) ( $pq_row['position'] ?? 0.0 );
			if ( $pq_pos > 0 && $pq_pos <= 3.0 ) {
				++$prev_buckets['top_1_3'];
			} elseif ( $pq_pos <= 10.0 ) {
				++$prev_buckets['top_4_10'];
			}
		}

		$buckets = array(
			'top_1_3'     => array( 'count' => 0, 'clicks' => 0, 'impressions' => 0 ),
			'top_4_10'    => array( 'count' => 0, 'clicks' => 0, 'impressions' => 0 ),
			'top_11_20'   => array( 'count' => 0, 'clicks' => 0, 'impressions' => 0 ),
			'pos_21_plus' => array( 'count' => 0, 'clicks' => 0, 'impressions' => 0 ),
		);
		$movers_up   = array();
		$movers_down = array();

		foreach ( $queries as $q ) {
			$pos = (float) $q['position'];
			if ( $pos > 0 && $pos <= 3.0 ) {
				$b = 'top_1_3';
			} elseif ( $pos <= 10.0 ) {
				$b = 'top_4_10';
			} elseif ( $pos <= 20.0 ) {
				$b = 'top_11_20';
			} else {
				$b = 'pos_21_plus';
			}
			++$buckets[ $b ]['count'];
			$buckets[ $b ]['clicks']      += (int) $q['clicks'];
			$buckets[ $b ]['impressions'] += (int) $q['impressions'];

			$kw_key = mb_strtolower( $q['query'], 'UTF-8' );
			if ( isset( $prev_queries[ $kw_key ] ) ) {
				$pq         = $prev_queries[ $kw_key ];
				$pos_change = round( (float) $pq['position'] - $pos, 1 ); // Positive = improved
				$clk_change = (int) $q['clicks'] - (int) $pq['clicks'];
				$item       = array(
					'query'         => $q['query'],
					'position'      => $pos,
					'prev_position' => $pq['position'],
					'pos_change'    => $pos_change,
					'clicks'        => $q['clicks'],
					'clicks_change' => $clk_change,
					'impressions'   => $q['impressions'],
				);
				if ( $pos_change >= 1.5 || $clk_change >= 3 ) {
					$movers_up[] = $item;
				} elseif ( $pos_change <= -1.5 || $clk_change <= -3 ) {
					$movers_down[] = $item;
				}
			}
		}
		usort( $movers_up, static function ( $a, $b ) { return $b['pos_change'] <=> $a['pos_change']; } );
		usort( $movers_down, static function ( $a, $b ) { return $a['pos_change'] <=> $b['pos_change']; } );

		// 04. Conversion Analytics (GA4)
		$leads_count   = 0;
		$booking_count = 0;
		$conv_revenue  = (float) $ga4_kpis['revenue'];
		foreach ( $ga4_events as $ev ) {
			$name_lc = strtolower( $ev['event_name'] );
			$ke      = (int) $ev['key_events'];
			$cnt     = (int) $ev['event_count'];
			if ( false !== strpos( $name_lc, 'book' ) || false !== strpos( $name_lc, 'purchase' ) || false !== strpos( $name_lc, 'checkout' ) ) {
				$booking_count += ( $ke > 0 ? $ke : $cnt );
			} elseif ( false !== strpos( $name_lc, 'lead' ) || false !== strpos( $name_lc, 'contact' ) || false !== strpos( $name_lc, 'form' ) || $ke > 0 ) {
				$leads_count += ( $ke > 0 ? $ke : $cnt );
			}
			if ( $ev['revenue'] > 0 && 0.0 === $conv_revenue ) {
				$conv_revenue += $ev['revenue'];
			}
		}
		$total_ke      = (int) $ga4_kpis['key_events'];
		$conv_rate     = $ga4_kpis['sessions'] > 0 ? round( ( $total_ke / $ga4_kpis['sessions'] ) * 100, 2 ) : 0.0;
		$has_conv      = $ga4_kpis['has_conversions'] || $leads_count > 0 || $booking_count > 0;
		$conversions   = array(
			'has_tracking'    => $has_conv,
			'leads_count'     => $leads_count,
			'booking_count'   => $booking_count,
			'key_events'      => $total_ke,
			'conversion_rate' => $conv_rate,
			'revenue'         => round( $conv_revenue, 2 ),
			'events'          => array_slice( $ga4_events, 0, 30 ),
			'funnel'          => array(
				array( 'step' => __( 'Organic Sessions', 'seo-web' ), 'value' => (int) $ga4_kpis['sessions'] ),
				array( 'step' => __( 'Phiên tương tác (Engaged)', 'seo-web' ), 'value' => isset( $curr_engaged ) ? (int) $curr_engaged : 0 ),
				array( 'step' => __( 'Key Events / Leads', 'seo-web' ), 'value' => $total_ke > 0 ? $total_ke : $leads_count ),
				array( 'step' => __( 'Booking / Purchase', 'seo-web' ), 'value' => $booking_count ),
			),
		);

		// 05 & 06. Crawl Top Pages for Technical SEO & Content Intelligence
		$crawl_urls = array();
		$site_home  = trim( (string) get_post_meta( $web_id, '_seo_web_url', true ) );
		if ( '' !== $site_home ) {
			$crawl_urls[] = $site_home;
		}
		foreach ( array_slice( $merged_pages, 0, 6 ) as $mp ) {
			if ( ! empty( $mp['full_url'] ) ) {
				$crawl_urls[] = $mp['full_url'];
			}
		}
		$crawl_result = $this->crawler->crawl_pages( $crawl_urls, 6, $force_refresh );

		// 06. Content Intelligence: Keyword Cannibalization + Low-Conversion High-Traffic + Content Audit
		$qp_by_query = array();
		foreach ( $query_pages as $qp ) {
			$kw = $qp['query'] ?? '';
			$pg = $qp['page'] ?? '';
			if ( '' === $kw || '' === $pg ) {
				continue;
			}
			$k = mb_strtolower( $kw, 'UTF-8' );
			if ( ! isset( $qp_by_query[ $k ] ) ) {
				$qp_by_query[ $k ] = array( 'query' => $kw, 'urls' => array() );
			}
			$qp_by_query[ $k ]['urls'][ $pg ] = array(
				'url'         => $pg,
				'clicks'      => (int) $qp['clicks'],
				'impressions' => (int) $qp['impressions'],
				'position'    => (float) $qp['position'],
			);
		}
		$cannibalization = array();
		foreach ( $qp_by_query as $item ) {
			if ( count( $item['urls'] ) >= 2 ) {
				$urls_arr = array_values( $item['urls'] );
				usort( $urls_arr, static function ( $a, $b ) { return $b['impressions'] <=> $a['impressions']; } );
				$total_i = array_sum( array_column( $urls_arr, 'impressions' ) );
				if ( $total_i >= 20 ) {
					$cannibalization[] = array(
						'query'             => $item['query'],
						'url_count'         => count( $urls_arr ),
						'total_impressions' => $total_i,
						'urls'              => array_slice( $urls_arr, 0, 4 ),
					);
				}
			}
		}
		usort( $cannibalization, static function ( $a, $b ) { return $b['total_impressions'] <=> $a['total_impressions']; } );

		$low_conv_pages = array_values(
			array_filter(
				$merged_pages,
				static function ( $p ) {
					return ( $p['sessions'] >= 15 || $p['clicks'] >= 10 ) && ( 0 === (int) $p['key_events'] || $p['engagement_rate'] < 45.0 );
				}
			)
		);

		$content_audit = array();
		foreach ( $crawl_result['pages'] as $cp ) {
			if ( empty( $cp['fetched'] ) ) {
				continue;
			}
			$gaps = array();
			if ( (int) $cp['word_count'] < 500 ) {
				$gaps[] = __( 'Nội dung còn mỏng (< 500 từ) — nên bổ sung chi tiết và FAQ.', 'seo-web' );
			}
			if ( (int) $cp['h2_count'] < 2 ) {
				$gaps[] = __( 'Thiếu cấu trúc H2 (< 2 thẻ H2) — nên chia rõ mục lục.', 'seo-web' );
			}
			if ( (int) $cp['h3_count'] < 1 ) {
				$gaps[] = __( 'Chưa có thẻ H3 phân tầng ý phụ.', 'seo-web' );
			}
			$content_audit[] = array(
				'url'        => $cp['url'],
				'title'      => $cp['title'],
				'word_count' => $cp['word_count'],
				'h2_count'   => $cp['h2_count'],
				'h3_count'   => $cp['h3_count'],
				'h2_list'    => $cp['h2_list'] ?? array(),
				'h3_list'    => $cp['h3_list'] ?? array(),
				'gaps'       => $gaps,
			);
		}

		$result = array(
			'web_id'               => $web_id,
			'date_range'           => $date_range,
			'period'               => array(
				'start' => $curr_start,
				'end'   => $curr_end,
			),
			'prev_period'          => array(
				'start' => $prev_start,
				'end'   => $prev_end,
			),
			'from_cache'           => false,
			'fetched_at'           => current_time( 'mysql' ),
			'errors'               => $errors,
			'kpis'                 => array(
				'gsc' => $gsc_kpis,
				'ga4' => $ga4_kpis,
			),
			'trend'                => $trend,
			'striking_distance'    => array_slice( $striking_distance, 0, 50 ),
			'low_ctr'              => array_slice( $low_ctr, 0, 50 ),
			'top_queries'          => array_slice( $queries, 0, 150 ),
			'query_pages'          => array_slice( $query_pages, 0, 150 ),
			'keyword_analytics'    => array(
				'buckets'      => $buckets,
				'prev_buckets' => $prev_buckets,
				'movers_up'    => array_slice( $movers_up, 0, 20 ),
				'movers_down'  => array_slice( $movers_down, 0, 20 ),
			),
			'geo_ai'               => $ai_geo_signals,
			'landing_pages'        => array_slice( $merged_pages, 0, 100 ),
			'declining_pages'      => array_slice( $declining_pages, 0, 30 ),
			'conversions'          => $conversions,
			'technical'            => array(
				'crawl' => $crawl_result,
			),
			'content_intelligence' => array(
				'cannibalization' => array_slice( $cannibalization, 0, 20 ),
				'low_conv_pages'  => array_slice( $low_conv_pages, 0, 20 ),
				'content_audit'   => $content_audit,
			),
			'devices'              => $devices,
			'countries'            => $countries,
		);

		if ( empty( $errors ) ) {
			$settings = get_option( SEO_Web_Settings::OPTION_NAME, array() );
			$ttl_min  = ! empty( $settings['cache_ttl_minutes'] ) ? max( 5, intval( $settings['cache_ttl_minutes'] ) ) : 60;
			set_transient( $cache_key, $result, $ttl_min * MINUTE_IN_SECONDS );
		}

		if ( $this->action_plan ) {
			$result['force_refresh'] = (bool) $force_refresh;
			$result['action_plan']   = $this->action_plan->run( $web_id, $result );
		}
		$result['period_highlights'] = $this->build_period_highlights( $result );
		if ( $this->growth_roadmap ) {
			$result['growth_roadmap'] = $this->growth_roadmap->build( $web_id, $result );
		}

		return $result;
	}

	/**
	 * Build dynamic "Điểm sáng mới nhất trong kỳ" summary from real GSC, GA4/GEO, and Action Plan data.
	 *
	 * @param array $result Aggregated analytics payload.
	 * @return array
	 */
	private function build_period_highlights( array $result ) {
		$gsc       = $result['kpis']['gsc'] ?? array();
		$ga4       = $result['kpis']['ga4'] ?? array();
		$kw_data   = $result['keyword_analytics'] ?? array();
		$buckets   = $kw_data['buckets'] ?? array();
		$prev_b    = $kw_data['prev_buckets'] ?? array();
		$movers_up = $kw_data['movers_up'] ?? array();
		$pages     = $result['landing_pages'] ?? array();
		$geo_ai    = $result['geo_ai'] ?? array();
		$tasks     = $result['action_plan']['tasks'] ?? array();

		$curr_top3  = (int) ( $buckets['top_1_3']['count'] ?? 0 );
		$curr_top10 = $curr_top3 + (int) ( $buckets['top_4_10']['count'] ?? 0 );
		$prev_top3  = (int) ( $prev_b['top_1_3'] ?? 0 );
		$prev_top10 = $prev_top3 + (int) ( $prev_b['top_4_10'] ?? 0 );

		$has_prev_gsc = ( (int) ( $gsc['prev_impressions'] ?? 0 ) > 0 || (int) ( $gsc['prev_clicks'] ?? 0 ) > 0 || $prev_top10 > 0 );
		$has_ga4      = ( (int) ( $ga4['sessions'] ?? 0 ) > 0 || (int) ( $ga4['prev_sessions'] ?? 0 ) > 0 || ! empty( $geo_ai['available'] ) );

		// Index completed Action Plan fixes by normalized URL/path and normalized keyword.
		$fixed_by_url = array();
		$fixed_by_kw  = array();
		$has_recent_fix = false;
		$now_ts         = time();

		foreach ( $tasks as $t ) {
			if ( ! is_array( $t ) || 'completed' !== ( $t['status'] ?? '' ) ) {
				continue;
			}
			$impact      = is_array( $t['impact_tracking'] ?? null ) ? $t['impact_tracking'] : array();
			$fixed_at    = trim( (string) ( $impact['completed_at'] ?? ( $t['updated_at'] ?? '' ) ) );
			$fixed_ts    = ! empty( $impact['completed_ts'] ) ? (int) $impact['completed_ts'] : ( '' !== $fixed_at ? (int) strtotime( $fixed_at ) : 0 );
			if ( $fixed_ts > 0 && ( $now_ts - $fixed_ts ) <= ( 3 * DAY_IN_SECONDS ) ) {
				$has_recent_fix = true;
			}

			$snaps = ! empty( $impact['url_snapshots'] ) && is_array( $impact['url_snapshots'] )
				? $impact['url_snapshots']
				: ( ! empty( $t['checklist']['targets'] ) && is_array( $t['checklist']['targets'] ) ? $t['checklist']['targets'] : array() );

			foreach ( $snaps as $sn ) {
				$u = untrailingslashit( strtolower( trim( (string) ( $sn['url'] ?? ( $sn['path'] ?? '' ) ) ) ) );
				if ( '' !== $u ) {
					$fixed_by_url[ $u ] = $fixed_at;
					$p                  = untrailingslashit( strtolower( (string) wp_parse_url( $u, PHP_URL_PATH ) ) );
					if ( '' !== $p ) {
						$fixed_by_url[ $p ] = $fixed_at;
					}
				}
				$k = mb_strtolower( trim( (string) ( $sn['focus_keyword'] ?? ( $sn['keyword'] ?? '' ) ) ), 'UTF-8' );
				if ( '' !== $k ) {
					$fixed_by_kw[ $k ] = $fixed_at;
				}
			}
		}

		$growing_pages_count = 0;
		$top_growing_page    = null;
		foreach ( $pages as $pg ) {
			$c_diff = (int) ( $pg['clicks'] ?? 0 ) - (int) ( $pg['prev_clicks'] ?? 0 );
			$s_diff = (int) ( $pg['sessions'] ?? 0 ) - (int) ( $pg['prev_sessions'] ?? 0 );
			if ( $c_diff > 0 || $s_diff > 0 ) {
				++$growing_pages_count;
				if ( null === $top_growing_page ) {
					$top_growing_page = $pg;
				}
			}
		}

		$top_movers = array();
		foreach ( array_slice( $movers_up, 0, 5 ) as $mv ) {
			$q_norm   = mb_strtolower( trim( (string) ( $mv['query'] ?? '' ) ), 'UTF-8' );
			$fixed_at = $fixed_by_kw[ $q_norm ] ?? '';
			$top_movers[] = array(
				'type'          => 'query',
				'label'         => (string) ( $mv['query'] ?? '' ),
				'prev_position' => round( floatval( $mv['prev_position'] ?? 0 ), 1 ),
				'position'      => round( floatval( $mv['position'] ?? 0 ), 1 ),
				'pos_change'    => round( floatval( $mv['pos_change'] ?? 0 ), 1 ),
				'clicks'        => (int) ( $mv['clicks'] ?? 0 ),
				'clicks_change' => (int) ( $mv['clicks_change'] ?? 0 ),
				'impressions'   => (int) ( $mv['impressions'] ?? 0 ),
				'fixed_at'      => $fixed_at,
			);
		}

		if ( empty( $top_movers ) && null !== $top_growing_page ) {
			$u_norm   = untrailingslashit( strtolower( (string) ( $top_growing_page['url'] ?? ( $top_growing_page['path'] ?? '' ) ) ) );
			$p_norm   = untrailingslashit( strtolower( (string) wp_parse_url( $u_norm, PHP_URL_PATH ) ) );
			$fixed_at = $fixed_by_url[ $u_norm ] ?? ( $fixed_by_url[ $p_norm ] ?? '' );
			$top_movers[] = array(
				'type'          => 'page',
				'label'         => (string) ( $top_growing_page['url'] ?? ( $top_growing_page['path'] ?? '' ) ),
				'prev_position' => round( floatval( $top_growing_page['prev_position'] ?? 0 ), 1 ),
				'position'      => round( floatval( $top_growing_page['position'] ?? 0 ), 1 ),
				'pos_change'    => round( floatval( $top_growing_page['prev_position'] ?? 0 ) - floatval( $top_growing_page['position'] ?? 0 ), 1 ),
				'clicks'        => (int) ( $top_growing_page['clicks'] ?? 0 ),
				'clicks_change' => (int) ( $top_growing_page['clicks'] ?? 0 ) - (int) ( $top_growing_page['prev_clicks'] ?? 0 ),
				'impressions'   => (int) ( $top_growing_page['impressions'] ?? 0 ),
				'fixed_at'      => $fixed_at,
			);
		}

		$gsc_lag_note = $has_recent_fix
			? __( 'Lưu ý: Có hạng mục vừa cập nhật/fix trong 3 ngày gần đây — dữ liệu GSC và tiến độ index thường cập nhật trễ 2-3 ngày.', 'seo-web' )
			: __( 'Lưu ý: Dữ liệu Google Search Console thường có độ trễ 2-3 ngày so với thời điểm hiện tại.', 'seo-web' );

		return array(
			'period'         => $result['period'] ?? array(),
			'prev_period'    => $result['prev_period'] ?? array(),
			'has_prev_gsc'   => $has_prev_gsc,
			'has_ga4'        => $has_ga4,
			'gsc_lag_note'   => $gsc_lag_note,
			'geo_ai'         => $geo_ai,
			'top_buckets'    => array(
				'top_1_3_curr' => $curr_top3,
				'top_1_3_prev' => $prev_top3,
				'top_1_3_diff' => $has_prev_gsc ? ( $curr_top3 - $prev_top3 ) : null,
				'top_10_curr'  => $curr_top10,
				'top_10_prev'  => $prev_top10,
				'top_10_diff'  => $has_prev_gsc ? ( $curr_top10 - $prev_top10 ) : null,
			),
			'growth_summary' => array(
				'movers_up_count'     => count( $movers_up ),
				'growing_pages_count' => $growing_pages_count,
				'clicks_diff'         => $has_prev_gsc ? ( (int) ( $gsc['clicks'] ?? 0 ) - (int) ( $gsc['prev_clicks'] ?? 0 ) ) : null,
				'sessions_diff'       => $has_ga4 ? ( (int) ( $ga4['sessions'] ?? 0 ) - (int) ( $ga4['prev_sessions'] ?? 0 ) ) : null,
			),
			'top_movers'     => $top_movers,
		);
	}

	/**
	 * AJAX handler: fetch or refresh analytics data for a website.
	 *
	 * @return void
	 */
	public function ajax_get_analytics() {
		check_ajax_referer( 'seo_web_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Bạn không có đủ quyền thực hiện thao tác này.', 'seo-web' ) ), 403 );
		}

		$web_id        = isset( $_POST['web_id'] ) ? intval( $_POST['web_id'] ) : 0;
		$date_range    = isset( $_POST['date_range'] ) ? intval( $_POST['date_range'] ) : 28;
		$force_refresh = ! empty( $_POST['force_refresh'] );

		if ( ! $web_id || SEO_Web_CPT_Web::POST_TYPE !== get_post_type( $web_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Website được chọn không hợp lệ.', 'seo-web' ) ) );
		}

		$data = $this->get_analytics_data( $web_id, $date_range, $force_refresh );
		wp_send_json_success( $data );
	}

	/**
	 * AJAX handler: force re-run Technical SEO & Content Crawler on top site URLs.
	 *
	 * @return void
	 */
	public function ajax_run_crawl() {
		check_ajax_referer( 'seo_web_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Bạn không có đủ quyền thực hiện thao tác này.', 'seo-web' ) ), 403 );
		}

		$web_id = isset( $_POST['web_id'] ) ? intval( $_POST['web_id'] ) : 0;
		if ( ! $web_id || SEO_Web_CPT_Web::POST_TYPE !== get_post_type( $web_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Website được chọn không hợp lệ.', 'seo-web' ) ) );
		}

		$urls      = array();
		$site_home = trim( (string) get_post_meta( $web_id, '_seo_web_url', true ) );
		if ( '' !== $site_home ) {
			$urls[] = $site_home;
		}
		$raw_urls = isset( $_POST['urls'] ) && is_array( $_POST['urls'] ) ? wp_unslash( $_POST['urls'] ) : array();
		foreach ( $raw_urls as $u ) {
			$clean = esc_url_raw( trim( (string) $u ) );
			if ( '' !== $clean ) {
				$urls[] = $clean;
			}
		}

		$crawl = $this->crawler->crawl_pages( $urls, 6, true );
		wp_send_json_success( array( 'crawl' => $crawl ) );
	}

	/**
	 * Render SEO Analytics Dashboard page.
	 *
	 * @return void
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$websites     = $this->get_active_websites();
		$settings     = get_option( SEO_Web_Settings::OPTION_NAME, array() );
		$default_days = ! empty( $settings['date_range_days'] ) ? intval( $settings['date_range_days'] ) : 28;

		$requested_id = isset( $_GET['web_id'] ) ? intval( wp_unslash( $_GET['web_id'] ) ) : 0;
		$current_web  = null;

		if ( $requested_id > 0 && SEO_Web_CPT_Web::POST_TYPE === get_post_type( $requested_id ) ) {
			$current_web = get_post( $requested_id );
		} elseif ( ! empty( $websites ) ) {
			$current_web = $websites[0];
		}

		$web_id       = $current_web ? (int) $current_web->ID : 0;
		$site_url     = $web_id ? get_post_meta( $web_id, '_seo_web_url', true ) : '';
		$gsc_property = $web_id ? get_post_meta( $web_id, '_seo_web_gsc_property', true ) : '';
		$ga4_property = $web_id ? get_post_meta( $web_id, '_seo_web_ga4_property_id', true ) : '';
		?>
		<div class="wrap seo-web-analytics" id="seo-web-analytics-app"
			data-web-id="<?php echo esc_attr( $web_id ); ?>"
			data-date-range="<?php echo esc_attr( $default_days ); ?>">

			<!-- 1. Top Control Bar -->
			<header class="seo-web-analytics-topbar seo-web-card">
				<div class="seo-web-analytics-topbar__left">
					<div class="seo-web-page-header__title-wrap">
						<h1><?php echo $current_web ? esc_html( $current_web->post_title ) : esc_html__( 'Phân tích SEO', 'seo-web' ); ?></h1>
						<?php if ( $web_id ) : ?>
							<span class="seo-web-badge <?php echo ! empty( $gsc_property ) ? 'seo-web-badge--active' : 'seo-web-badge--paused'; ?>">
								<?php echo ! empty( $gsc_property ) ? esc_html__( 'Đã nối GSC', 'seo-web' ) : esc_html__( 'Thiếu GSC', 'seo-web' ); ?>
							</span>
							<span class="seo-web-badge <?php echo ! empty( $ga4_property ) ? 'seo-web-badge--active' : 'seo-web-badge--paused'; ?>">
								<?php echo ! empty( $ga4_property ) ? esc_html__( 'Đã nối GA4', 'seo-web' ) : esc_html__( 'Thiếu GA4', 'seo-web' ); ?>
							</span>
						<?php endif; ?>
					</div>
					<?php if ( ! empty( $site_url ) ) : ?>
						<p class="seo-web-analytics-topbar__url">
							<a href="<?php echo esc_url( $site_url ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $site_url ); ?></a>
						</p>
					<?php endif; ?>
				</div>

				<div class="seo-web-analytics-topbar__controls">
					<?php if ( ! empty( $websites ) ) : ?>
						<label class="screen-reader-text" for="seo-web-switcher"><?php esc_html_e( 'Chọn Website', 'seo-web' ); ?></label>
						<select id="seo-web-switcher">
							<?php foreach ( $websites as $site ) : ?>
								<option value="<?php echo esc_attr( $site->ID ); ?>" <?php selected( $web_id, (int) $site->ID ); ?>>
									<?php echo esc_html( $site->post_title ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					<?php endif; ?>

					<label class="screen-reader-text" for="seo-web-date-range"><?php esc_html_e( 'Khoảng thời gian', 'seo-web' ); ?></label>
					<select id="seo-web-date-range">
						<option value="7" <?php selected( $default_days, 7 ); ?>><?php esc_html_e( '7 ngày qua', 'seo-web' ); ?></option>
						<option value="28" <?php selected( $default_days, 28 ); ?>><?php esc_html_e( '28 ngày qua', 'seo-web' ); ?></option>
						<option value="90" <?php selected( $default_days, 90 ); ?>><?php esc_html_e( '90 ngày qua', 'seo-web' ); ?></option>
					</select>

					<button type="button" class="button button-primary" id="seo-web-refresh-btn" <?php echo $web_id ? '' : 'disabled'; ?>>
						<?php esc_html_e( 'Làm mới dữ liệu', 'seo-web' ); ?>
					</button>
				</div>
			</header>

			<?php if ( ! $web_id ) : ?>
				<div class="seo-web-card seo-web-empty-card">
					<h3><?php esc_html_e( 'Chưa có Website nào đang hoạt động', 'seo-web' ); ?></h3>
					<p><?php esc_html_e( 'Hãy thêm website tại SEO Web → Thêm Website mới và cấu hình GSC Property & GA4 Property ID để xem báo cáo phân tích.', 'seo-web' ); ?></p>
					<a href="<?php echo esc_url( admin_url( 'post-new.php?post_type=' . SEO_Web_CPT_Web::POST_TYPE ) ); ?>" class="button button-primary">
						<?php esc_html_e( 'Thêm Website mới', 'seo-web' ); ?>
					</a>
				</div>
			<?php else : ?>
				<!-- Primary Level-1 Navigation: SEO vs Tạo Blog -->
				<nav class="seo-web-primary-tabs" aria-label="<?php esc_attr_e( 'Điều hướng cấp 1', 'seo-web' ); ?>">
					<button type="button" class="seo-web-primary-tab is-active" data-primary-tab="seo">
						<?php esc_html_e( 'SEO', 'seo-web' ); ?>
						<span class="seo-web-count-badge">9</span>
					</button>
					<button type="button" class="seo-web-primary-tab" data-primary-tab="blog">
						<?php esc_html_e( 'Tạo Blog', 'seo-web' ); ?>
					</button>
				</nav>

				<div id="seo-web-primary-panel-seo" class="seo-web-primary-panel is-active">
				<!-- Inline API / Configuration Notices -->
				<div id="seo-web-analytics-alerts" class="seo-web-analytics-alerts" hidden></div>

				<!-- Dashboard Primary 9-Section Sub-navigation -->
				<nav class="nav-tab-wrapper seo-web-nav-tabs seo-web-dashboard-tabs" aria-label="<?php esc_attr_e( '8 phân hệ phân tích SEO', 'seo-web' ); ?>">
					<button type="button" class="nav-tab nav-tab-active" data-dashboard-tab="overview">
						<?php esc_html_e( '01. Tổng quan', 'seo-web' ); ?>
					</button>
					<button type="button" class="nav-tab" data-dashboard-tab="keywords">
						<?php esc_html_e( '02. Từ khóa', 'seo-web' ); ?>
					</button>
					<button type="button" class="nav-tab" data-dashboard-tab="pages">
						<?php esc_html_e( '03. Trang đích', 'seo-web' ); ?>
					</button>
					<button type="button" class="nav-tab" data-dashboard-tab="conversions">
						<?php esc_html_e( '04. Chuyển đổi', 'seo-web' ); ?>
					</button>
					<button type="button" class="nav-tab" data-dashboard-tab="technical">
						<?php esc_html_e( '05. Technical SEO', 'seo-web' ); ?>
					</button>
					<button type="button" class="nav-tab" data-dashboard-tab="content">
						<?php esc_html_e( '06. Content Intelligence', 'seo-web' ); ?>
					</button>
					<button type="button" class="nav-tab" data-dashboard-tab="action-plan">
						<?php esc_html_e( '07. Kế hoạch hành động', 'seo-web' ); ?>
						<span id="seo-web-action-plan-tab-count" class="seo-web-count-badge">0</span>
					</button>
					<button type="button" class="nav-tab" data-dashboard-tab="reports">
						<?php esc_html_e( '08. Báo cáo SEO', 'seo-web' ); ?>
					</button>
					<button type="button" class="nav-tab" data-dashboard-tab="roadmap">
						<?php esc_html_e( '09. Lộ trình phát triển web', 'seo-web' ); ?>
					</button>
				</nav>

				<!-- 01. OVERVIEW -->
				<div id="seo-web-dashboard-panel-overview" class="seo-web-dashboard-panel is-active">
					<section class="seo-web-kpi-grid seo-web-kpi-grid--8" aria-label="<?php esc_attr_e( 'Các chỉ số tổng quan', 'seo-web' ); ?>">
						<article class="seo-web-kpi-card seo-web-card" data-kpi="clicks">
							<span class="seo-web-kpi-card__label"><?php esc_html_e( 'Organic Clicks (GSC)', 'seo-web' ); ?></span>
							<div class="seo-web-kpi-card__value-row">
								<strong class="seo-web-kpi-card__value">&mdash;</strong>
								<span class="seo-web-kpi-card__delta"></span>
							</div>
						</article>

						<article class="seo-web-kpi-card seo-web-card" data-kpi="impressions">
							<span class="seo-web-kpi-card__label"><?php esc_html_e( 'Impressions (GSC)', 'seo-web' ); ?></span>
							<div class="seo-web-kpi-card__value-row">
								<strong class="seo-web-kpi-card__value">&mdash;</strong>
								<span class="seo-web-kpi-card__delta"></span>
							</div>
						</article>

						<article class="seo-web-kpi-card seo-web-card" data-kpi="ctr">
							<span class="seo-web-kpi-card__label"><?php esc_html_e( 'CTR trung bình (GSC)', 'seo-web' ); ?></span>
							<div class="seo-web-kpi-card__value-row">
								<strong class="seo-web-kpi-card__value">&mdash;</strong>
								<span class="seo-web-kpi-card__delta"></span>
							</div>
						</article>

						<article class="seo-web-kpi-card seo-web-card" data-kpi="position">
							<span class="seo-web-kpi-card__label"><?php esc_html_e( 'Vị trí trung bình (GSC)', 'seo-web' ); ?></span>
							<div class="seo-web-kpi-card__value-row">
								<strong class="seo-web-kpi-card__value">&mdash;</strong>
								<span class="seo-web-kpi-card__delta"></span>
							</div>
						</article>

						<article class="seo-web-kpi-card seo-web-card" data-kpi="sessions">
							<span class="seo-web-kpi-card__label"><?php esc_html_e( 'Organic Sessions (GA4)', 'seo-web' ); ?></span>
							<div class="seo-web-kpi-card__value-row">
								<strong class="seo-web-kpi-card__value">&mdash;</strong>
								<span class="seo-web-kpi-card__delta"></span>
							</div>
						</article>

						<article class="seo-web-kpi-card seo-web-card" data-kpi="users">
							<span class="seo-web-kpi-card__label"><?php esc_html_e( 'Users (GA4 Organic)', 'seo-web' ); ?></span>
							<div class="seo-web-kpi-card__value-row">
								<strong class="seo-web-kpi-card__value">&mdash;</strong>
								<span class="seo-web-kpi-card__delta"></span>
							</div>
						</article>

						<article class="seo-web-kpi-card seo-web-card" data-kpi="engagement_rate">
							<span class="seo-web-kpi-card__label"><?php esc_html_e( 'Engagement Rate (GA4)', 'seo-web' ); ?></span>
							<div class="seo-web-kpi-card__value-row">
								<strong class="seo-web-kpi-card__value">&mdash;</strong>
								<span class="seo-web-kpi-card__delta"></span>
							</div>
						</article>

						<article class="seo-web-kpi-card seo-web-card" data-kpi="key_events">
							<span class="seo-web-kpi-card__label"><?php esc_html_e( 'Key Events & Doanh thu (GA4)', 'seo-web' ); ?></span>
							<div class="seo-web-kpi-card__value-row">
								<strong class="seo-web-kpi-card__value">&mdash;</strong>
								<span class="seo-web-kpi-card__delta"></span>
							</div>
						</article>
					</section>

					<section class="seo-web-card seo-web-highlights-card" id="seo-web-period-highlights" style="margin-bottom:20px;">
						<div class="seo-web-card__header seo-web-card__header--split">
							<div>
								<h3><?php esc_html_e( 'Điểm sáng mới nhất trong kỳ', 'seo-web' ); ?></h3>
								<p id="seo-web-highlights-period"><?php esc_html_e( 'Đang tổng hợp tín hiệu tăng trưởng từ dữ liệu thực tế...', 'seo-web' ); ?></p>
							</div>
						</div>
						<div class="seo-web-card__body" id="seo-web-highlights-body">
							<p class="description"><?php esc_html_e( 'Đang tải dữ liệu...', 'seo-web' ); ?></p>
						</div>
					</section>

					<section class="seo-web-card seo-web-chart-card">
						<div class="seo-web-card__header seo-web-card__header--split">
							<div>
								<h3><?php esc_html_e( 'Xu hướng hiệu suất: Clicks (GSC) vs. Organic Sessions (GA4)', 'seo-web' ); ?></h3>
								<p id="seo-web-period-label"><?php esc_html_e( 'Đang tải khoảng thời gian...', 'seo-web' ); ?></p>
							</div>
							<span id="seo-web-cache-badge" class="seo-web-version-pill"></span>
						</div>
						<div class="seo-web-card__body">
							<div class="seo-web-chart-wrap">
								<canvas id="seo-web-trend-chart" height="90"></canvas>
							</div>
						</div>
					</section>

					<section class="seo-web-breakdown-grid">
						<div class="seo-web-card">
							<div class="seo-web-card__header">
								<h3><?php esc_html_e( 'Hiệu suất theo thiết bị (GSC)', 'seo-web' ); ?></h3>
								<p><?php esc_html_e( 'So sánh hiển thị tìm kiếm giữa Mobile, Desktop và Tablet.', 'seo-web' ); ?></p>
							</div>
							<div class="seo-web-card__body">
								<table class="widefat striped seo-web-data-table" id="seo-web-devices-table">
									<thead>
										<tr>
											<th><?php esc_html_e( 'Thiết bị', 'seo-web' ); ?></th>
											<th class="num"><?php esc_html_e( 'Clicks', 'seo-web' ); ?></th>
											<th class="num"><?php esc_html_e( 'Impressions', 'seo-web' ); ?></th>
											<th class="num"><?php esc_html_e( 'CTR', 'seo-web' ); ?></th>
											<th class="num"><?php esc_html_e( 'Vị trí', 'seo-web' ); ?></th>
										</tr>
									</thead>
									<tbody>
										<tr><td colspan="5"><?php esc_html_e( 'Đang tải dữ liệu...', 'seo-web' ); ?></td></tr>
									</tbody>
								</table>
							</div>
						</div>

						<div class="seo-web-card">
							<div class="seo-web-card__header">
								<h3><?php esc_html_e( 'Top 5 quốc gia (GSC)', 'seo-web' ); ?></h3>
								<p><?php esc_html_e( 'Các thị trường mang lại lượng truy cập tìm kiếm tự nhiên cao nhất.', 'seo-web' ); ?></p>
							</div>
							<div class="seo-web-card__body">
								<table class="widefat striped seo-web-data-table" id="seo-web-countries-table">
									<thead>
										<tr>
											<th><?php esc_html_e( 'Quốc gia', 'seo-web' ); ?></th>
											<th class="num"><?php esc_html_e( 'Clicks', 'seo-web' ); ?></th>
											<th class="num"><?php esc_html_e( 'Impressions', 'seo-web' ); ?></th>
											<th class="num"><?php esc_html_e( 'CTR', 'seo-web' ); ?></th>
											<th class="num"><?php esc_html_e( 'Vị trí', 'seo-web' ); ?></th>
										</tr>
									</thead>
									<tbody>
										<tr><td colspan="5"><?php esc_html_e( 'Đang tải dữ liệu...', 'seo-web' ); ?></td></tr>
									</tbody>
								</table>
							</div>
						</div>
					</section>
				</div><!-- #seo-web-dashboard-panel-overview -->

				<!-- 02. KEYWORD ANALYTICS (GSC) -->
				<div id="seo-web-dashboard-panel-keywords" class="seo-web-dashboard-panel" hidden>
					<div class="seo-web-info-banner">
						<strong><?php esc_html_e( 'Lưu ý nguồn dữ liệu từ khóa:', 'seo-web' ); ?></strong>
						<?php esc_html_e( 'Dữ liệu từ khóa tìm kiếm tự nhiên (organic queries) được lấy trực tiếp từ Google Search Console (GSC) vì GA4 giới hạn hiển thị chi tiết truy vấn tìm kiếm.', 'seo-web' ); ?>
					</div>

					<section class="seo-web-kpi-grid seo-web-kpi-grid--4" id="seo-web-kw-buckets"></section>

					<section class="seo-web-breakdown-grid">
						<div class="seo-web-card">
							<div class="seo-web-card__header">
								<h3><?php esc_html_e( 'Từ khóa tăng hạng so với kỳ trước', 'seo-web' ); ?></h3>
								<p><?php esc_html_e( 'Các truy vấn cải thiện vị trí hoặc tăng Clicks rõ rệt.', 'seo-web' ); ?></p>
							</div>
							<div class="seo-web-card__body">
								<div class="seo-web-table-wrap">
									<table class="widefat striped seo-web-data-table" id="seo-web-kw-up-table">
										<thead><tr><th><?php esc_html_e( 'Từ khóa', 'seo-web' ); ?></th><th class="num"><?php esc_html_e( 'Kỳ trước → Nay', 'seo-web' ); ?></th><th class="num"><?php esc_html_e( 'Tăng/Giảm', 'seo-web' ); ?></th><th class="num"><?php esc_html_e( 'Clicks', 'seo-web' ); ?></th></tr></thead>
										<tbody><tr><td colspan="4"><?php esc_html_e( 'Đang tải dữ liệu...', 'seo-web' ); ?></td></tr></tbody>
									</table>
								</div>
							</div>
						</div>

						<div class="seo-web-card">
							<div class="seo-web-card__header">
								<h3><?php esc_html_e( 'Từ khóa giảm hạng so với kỳ trước', 'seo-web' ); ?></h3>
								<p><?php esc_html_e( 'Các truy vấn cần theo dõi vì có dấu hiệu rớt hạng hoặc mất Clicks.', 'seo-web' ); ?></p>
							</div>
							<div class="seo-web-card__body">
								<div class="seo-web-table-wrap">
									<table class="widefat striped seo-web-data-table" id="seo-web-kw-down-table">
										<thead><tr><th><?php esc_html_e( 'Từ khóa', 'seo-web' ); ?></th><th class="num"><?php esc_html_e( 'Kỳ trước → Nay', 'seo-web' ); ?></th><th class="num"><?php esc_html_e( 'Tăng/Giảm', 'seo-web' ); ?></th><th class="num"><?php esc_html_e( 'Clicks', 'seo-web' ); ?></th></tr></thead>
										<tbody><tr><td colspan="4"><?php esc_html_e( 'Đang tải dữ liệu...', 'seo-web' ); ?></td></tr></tbody>
									</table>
								</div>
							</div>
						</div>
					</section>

					<section class="seo-web-card seo-web-opportunities-card">
						<div class="seo-web-card__header seo-web-card__header--split">
							<div>
								<h3><?php esc_html_e( 'Chi tiết từ khóa & Bảng Query × Page', 'seo-web' ); ?></h3>
								<p><?php esc_html_e( 'Phân tích từ khóa tiềm năng, Impressions cao nhưng CTR thấp, và URL đang nhận từ khóa.', 'seo-web' ); ?></p>
							</div>
							<div class="seo-web-opp-search-wrap">
								<input type="search" id="seo-web-query-search" class="regular-text"
									placeholder="<?php esc_attr_e( 'Lọc từ khóa hoặc URL...', 'seo-web' ); ?>" />
							</div>
						</div>

						<div class="seo-web-card__body">
							<div class="nav-tab-wrapper seo-web-opp-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Nhóm phân tích từ khóa', 'seo-web' ); ?>">
								<button type="button" class="nav-tab nav-tab-active" data-opp-tab="striking" role="tab" aria-selected="true" tabindex="0">
									<?php esc_html_e( 'Từ khóa tiềm năng (Vị trí 4–15)', 'seo-web' ); ?>
								</button>
								<button type="button" class="nav-tab" data-opp-tab="low-ctr" role="tab" aria-selected="false" tabindex="-1">
									<?php esc_html_e( 'Impressions cao, CTR thấp', 'seo-web' ); ?>
								</button>
								<button type="button" class="nav-tab" data-opp-tab="top-queries" role="tab" aria-selected="false" tabindex="-1">
									<?php esc_html_e( 'Top Keywords', 'seo-web' ); ?>
								</button>
								<button type="button" class="nav-tab" data-opp-tab="query-page" role="tab" aria-selected="false" tabindex="-1">
									<?php esc_html_e( 'Bảng Query × Page', 'seo-web' ); ?>
								</button>
							</div>

							<div class="seo-web-table-wrap">
								<table class="widefat striped seo-web-data-table" id="seo-web-queries-table">
									<thead>
										<tr>
											<th><?php esc_html_e( 'Từ khóa (Query)', 'seo-web' ); ?></th>
											<th class="num"><?php esc_html_e( 'Clicks', 'seo-web' ); ?></th>
											<th class="num"><?php esc_html_e( 'Impressions', 'seo-web' ); ?></th>
											<th class="num"><?php esc_html_e( 'CTR', 'seo-web' ); ?></th>
											<th class="num"><?php esc_html_e( 'Vị trí TB', 'seo-web' ); ?></th>
										</tr>
									</thead>
									<tbody>
										<tr><td colspan="5"><?php esc_html_e( 'Đang tải dữ liệu...', 'seo-web' ); ?></td></tr>
									</tbody>
								</table>
							</div>
						</div>
					</section>
				</div><!-- #seo-web-dashboard-panel-keywords -->

				<!-- 03. PAGE ANALYTICS (GSC + GA4) -->
				<div id="seo-web-dashboard-panel-pages" class="seo-web-dashboard-panel" hidden>
					<section class="seo-web-card seo-web-pages-card">
						<div class="seo-web-card__header seo-web-card__header--split">
							<div>
								<h3><?php esc_html_e( 'Phân tích Trang đích (GSC + GA4 Organic)', 'seo-web' ); ?></h3>
								<p><?php esc_html_e( 'Gộp dữ liệu GSC (Clicks, Impressions, CTR, Vị trí) và GA4 (Sessions, Users, Engagement Rate, Key Events).', 'seo-web' ); ?></p>
							</div>
							<div class="seo-web-ap-filters">
								<input type="search" id="seo-web-page-search" class="regular-text" placeholder="<?php esc_attr_e( 'Tìm kiếm URL...', 'seo-web' ); ?>" />
								<select id="seo-web-page-sort">
									<option value="clicks"><?php esc_html_e( 'Sắp xếp: Clicks (GSC)', 'seo-web' ); ?></option>
									<option value="sessions"><?php esc_html_e( 'Sắp xếp: Sessions (GA4)', 'seo-web' ); ?></option>
									<option value="impressions"><?php esc_html_e( 'Sắp xếp: Impressions', 'seo-web' ); ?></option>
									<option value="engagement_rate"><?php esc_html_e( 'Sắp xếp: Engagement Rate', 'seo-web' ); ?></option>
								</select>
							</div>
						</div>
						<div class="seo-web-card__body">
							<div class="seo-web-table-wrap">
								<table class="widefat striped seo-web-data-table" id="seo-web-pages-table">
									<thead>
										<tr>
											<th><?php esc_html_e( 'Landing Page (URL)', 'seo-web' ); ?></th>
											<th class="num"><?php esc_html_e( 'Clicks', 'seo-web' ); ?></th>
											<th class="num"><?php esc_html_e( 'Impressions', 'seo-web' ); ?></th>
											<th class="num"><?php esc_html_e( 'CTR', 'seo-web' ); ?></th>
											<th class="num"><?php esc_html_e( 'Vị trí', 'seo-web' ); ?></th>
											<th class="num"><?php esc_html_e( 'Sessions', 'seo-web' ); ?></th>
											<th class="num"><?php esc_html_e( 'Users', 'seo-web' ); ?></th>
											<th class="num"><?php esc_html_e( 'Engagement', 'seo-web' ); ?></th>
											<th class="num"><?php esc_html_e( 'Key Events', 'seo-web' ); ?></th>
										</tr>
									</thead>
									<tbody>
										<tr><td colspan="9"><?php esc_html_e( 'Đang tải dữ liệu...', 'seo-web' ); ?></td></tr>
									</tbody>
								</table>
							</div>
						</div>
					</section>
				</div><!-- #seo-web-dashboard-panel-pages -->

				<!-- 04. CONVERSION ANALYTICS (GA4) -->
				<div id="seo-web-dashboard-panel-conversions" class="seo-web-dashboard-panel" hidden>
					<div class="seo-web-info-banner">
						<strong><?php esc_html_e( 'Lưu ý về doanh thu & chuyển đổi:', 'seo-web' ); ?></strong>
						<?php esc_html_e( 'Doanh thu booking thực tế cần được gắn tracking chính xác trên GA4 (ecommerce / purchase / generate_lead) hoặc đồng bộ trực tiếp từ hệ thống booking.', 'seo-web' ); ?>
					</div>
					<div id="seo-web-conversions-content">
						<div class="seo-web-card"><div class="seo-web-card__body"><p><?php esc_html_e( 'Đang tải dữ liệu chuyển đổi...', 'seo-web' ); ?></p></div></div>
					</div>
				</div><!-- #seo-web-dashboard-panel-conversions -->

				<!-- 05. TECHNICAL SEO (GSC + GA4 + CRAWL) -->
				<div id="seo-web-dashboard-panel-technical" class="seo-web-dashboard-panel" hidden>
					<section class="seo-web-card">
						<div class="seo-web-card__header seo-web-card__header--split">
							<div>
								<h3><?php esc_html_e( 'Kiểm tra Technical SEO (GSC + GA4 + Crawler)', 'seo-web' ); ?></h3>
								<p><?php esc_html_e( 'Quét trực tiếp tối đa 6 trang quan trọng (cache 12 giờ): Status Code, Redirects, Canonical, Title, H1 và Broken Links.', 'seo-web' ); ?></p>
							</div>
							<button type="button" class="button button-secondary" id="seo-web-run-crawl-btn">
								<?php esc_html_e( 'Quét lại kỹ thuật (Crawl)', 'seo-web' ); ?>
							</button>
						</div>
						<div class="seo-web-card__body" id="seo-web-technical-content">
							<p><?php esc_html_e( 'Đang tải dữ liệu kiểm tra kỹ thuật...', 'seo-web' ); ?></p>
						</div>
					</section>
				</div><!-- #seo-web-dashboard-panel-technical -->

				<!-- 06. CONTENT INTELLIGENCE (GSC + GA4 + CRAWL) -->
				<div id="seo-web-dashboard-panel-content" class="seo-web-dashboard-panel" hidden>
					<div id="seo-web-content-intelligence">
						<div class="seo-web-card"><div class="seo-web-card__body"><p><?php esc_html_e( 'Đang tải dữ liệu phân tích nội dung...', 'seo-web' ); ?></p></div></div>
					</div>
				</div><!-- #seo-web-dashboard-panel-content -->

				<!-- 07. ACTION PLAN -->
				<div id="seo-web-dashboard-panel-action-plan" class="seo-web-dashboard-panel" hidden>
					<section class="seo-web-card seo-web-action-plan-header-card">
						<div class="seo-web-card__header seo-web-card__header--split">
							<div>
								<h3><?php esc_html_e( '07. Kế hoạch hành động SEO (Action Plan)', 'seo-web' ); ?></h3>
								<p><?php esc_html_e( 'Nhóm cơ hội thực chiến Issue 01 – Issue 04 kết hợp Live Page Check, lưu trạng thái bền vững và tự động đo hiệu quả 14–28 ngày.', 'seo-web' ); ?></p>
							</div>
							<div id="seo-web-action-plan-summary" class="seo-web-ap-summary"></div>
						</div>
						<div class="seo-web-card__body seo-web-ap-toolbar">
							<div class="seo-web-ap-filters">
								<label for="seo-web-ap-filter-rule" class="screen-reader-text"><?php esc_html_e( 'Lọc theo bộ phân tích', 'seo-web' ); ?></label>
								<select id="seo-web-ap-filter-rule">
									<option value="all"><?php esc_html_e( 'Tất cả bộ phân tích', 'seo-web' ); ?></option>
								</select>

								<label for="seo-web-ap-filter-status" class="screen-reader-text"><?php esc_html_e( 'Lọc theo trạng thái', 'seo-web' ); ?></label>
								<select id="seo-web-ap-filter-status">
									<option value="all"><?php esc_html_e( 'Tất cả trạng thái', 'seo-web' ); ?></option>
									<option value="pending"><?php esc_html_e( 'Chưa làm', 'seo-web' ); ?></option>
									<option value="in_progress"><?php esc_html_e( 'Đang làm', 'seo-web' ); ?></option>
									<option value="completed"><?php esc_html_e( 'Đã hoàn tất', 'seo-web' ); ?></option>
									<option value="dismissed"><?php esc_html_e( 'Bỏ qua', 'seo-web' ); ?></option>
								</select>
							</div>
						</div>
					</section>

					<div id="seo-web-action-plan-list" class="seo-web-action-plan-list">
						<div class="seo-web-card">
							<div class="seo-web-card__body">
								<p><?php esc_html_e( 'Đang tải danh sách công việc...', 'seo-web' ); ?></p>
							</div>
						</div>
					</div>
				</div><!-- #seo-web-dashboard-panel-action-plan -->

				<!-- 08. SEO REPORTS (WEEKLY / MONTHLY) -->
				<div id="seo-web-dashboard-panel-reports" class="seo-web-dashboard-panel" hidden>
					<section class="seo-web-card">
						<div class="seo-web-card__header seo-web-card__header--split">
							<div>
								<h3><?php esc_html_e( '08. Báo cáo SEO tổng hợp (Weekly / Monthly)', 'seo-web' ); ?></h3>
								<p><?php esc_html_e( 'Tổng hợp tăng trưởng Traffic, biến động từ khóa, trang đích, chuyển đổi và tiến độ Issue 01 – Issue 04.', 'seo-web' ); ?></p>
							</div>
							<div class="seo-web-ap-filters">
								<button type="button" class="button button-secondary seo-web-report-mode-btn is-active" data-report-days="7"><?php esc_html_e( 'Báo cáo Tuần (7 ngày)', 'seo-web' ); ?></button>
								<button type="button" class="button button-secondary seo-web-report-mode-btn" data-report-days="28"><?php esc_html_e( 'Báo cáo Tháng (28 ngày)', 'seo-web' ); ?></button>
								<button type="button" class="button button-primary" id="seo-web-copy-report-btn"><?php esc_html_e( 'Sao chép báo cáo', 'seo-web' ); ?></button>
							</div>
						</div>
						<div class="seo-web-card__body" id="seo-web-reports-content">
							<p><?php esc_html_e( 'Đang tải báo cáo tổng hợp...', 'seo-web' ); ?></p>
						</div>
					</section>
				</div><!-- #seo-web-dashboard-panel-reports -->

				<!-- 09. GROWTH ROADMAP (30-60-90 DAYS) -->
				<div id="seo-web-dashboard-panel-roadmap" class="seo-web-dashboard-panel" hidden>
					<section class="seo-web-card">
						<div class="seo-web-card__header seo-web-card__header--split">
							<div>
								<h3><?php esc_html_e( '09. Lộ trình phát triển web (Growth Roadmap)', 'seo-web' ); ?></h3>
								<p id="seo-web-roadmap-subtitle"><?php esc_html_e( 'Lộ trình 30–60–90 ngày tổng hợp từ dữ liệu thực tế GSC, GA4, Crawl, Content, Conversion và Action Plan.', 'seo-web' ); ?></p>
							</div>
							<div class="seo-web-ap-filters">
								<label for="seo-web-roadmap-phase-filter" class="screen-reader-text"><?php esc_html_e( 'Lọc theo giai đoạn', 'seo-web' ); ?></label>
								<select id="seo-web-roadmap-phase-filter">
									<option value="all"><?php esc_html_e( 'Tất cả (30–60–90 ngày)', 'seo-web' ); ?></option>
									<option value="30d"><?php esc_html_e( '30 ngày (Giai đoạn 1)', 'seo-web' ); ?></option>
									<option value="60d"><?php esc_html_e( '60 ngày (Giai đoạn 2)', 'seo-web' ); ?></option>
									<option value="90d"><?php esc_html_e( '90 ngày (Giai đoạn 3)', 'seo-web' ); ?></option>
								</select>
								<button type="button" class="button button-primary" id="seo-web-copy-roadmap-btn">
									<?php esc_html_e( 'Sao chép tóm tắt lộ trình', 'seo-web' ); ?>
								</button>
							</div>
						</div>
						<div class="seo-web-card__body" id="seo-web-roadmap-overview"></div>
					</section>

					<div id="seo-web-roadmap-phases" class="seo-web-roadmap-phases">
						<div class="seo-web-card"><div class="seo-web-card__body"><p><?php esc_html_e( 'Đang tải lộ trình phát triển...', 'seo-web' ); ?></p></div></div>
					</div>
				</div><!-- #seo-web-dashboard-panel-roadmap -->
				</div><!-- #seo-web-primary-panel-seo -->

				<?php
				if ( $this->blog_module ) {
					$this->blog_module->render_panel( $web_id );
				}
				?>
			<?php endif; ?>
		</div>
		<?php
	}
}
