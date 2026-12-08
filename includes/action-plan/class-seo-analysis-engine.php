<?php
/**
 * Layer 1 SEO Analysis Engine (Shared Plugin-Wide Analysis Service).
 *
 * Provides normalized Technical SEO, Focus Keyword, GSC Query x Page grouping,
 * CTR & Position evaluation, Search Intent analysis, and Title/Meta verdict
 * for Issue analyzers (C01-C04+) and the AI Action Plan Auditor.
 *
 * @package SEO_Web
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared Layer 1 SEO Analysis Engine.
 */
class SEO_Web_SEO_Analysis_Engine {

	const MIN_IMPRESSIONS_PRIMARY = 30;
	const MIN_IMPRESSIONS_VARIANT = 50;
	const MAX_PAGE1_POSITION      = 10.0;

	const TITLE_MIN_LEN = 30;
	const TITLE_MAX_LEN = 60;
	const META_MIN_LEN  = 110;
	const META_MAX_LEN  = 160;

	const CTR_BENCHMARK_TOP3  = 5.0;
	const CTR_BENCHMARK_TOP5  = 3.5;
	const CTR_BENCHMARK_TOP10 = 2.0;

	/**
	 * Live page checker instance.
	 *
	 * @var SEO_Web_Live_Page_Checker
	 */
	private $checker;

	/**
	 * Constructor.
	 *
	 * @param SEO_Web_Live_Page_Checker|null $checker Optional live page checker.
	 */
	public function __construct( SEO_Web_Live_Page_Checker $checker = null ) {
		$this->checker = $checker ? $checker : new SEO_Web_Live_Page_Checker();
	}

	/**
	 * Return centralized analysis thresholds (filterable).
	 *
	 * @return array
	 */
	public static function get_thresholds() {
		$defaults = array(
			'min_impressions_primary' => self::MIN_IMPRESSIONS_PRIMARY,
			'min_impressions_variant' => self::MIN_IMPRESSIONS_VARIANT,
			'max_page1_position'      => self::MAX_PAGE1_POSITION,
			'title_min_len'           => self::TITLE_MIN_LEN,
			'title_max_len'           => self::TITLE_MAX_LEN,
			'meta_min_len'            => self::META_MIN_LEN,
			'meta_max_len'            => self::META_MAX_LEN,
			'ctr_benchmark_top3'      => self::CTR_BENCHMARK_TOP3,
			'ctr_benchmark_top5'      => self::CTR_BENCHMARK_TOP5,
			'ctr_benchmark_top10'     => self::CTR_BENCHMARK_TOP10,
		);

		return function_exists( 'apply_filters' )
			? (array) apply_filters( 'seo_web_analysis_thresholds', $defaults )
			: $defaults;
	}

	/**
	 * Run full Layer 1 SEO analysis for a single URL.
	 *
	 * @param string $url               Target URL.
	 * @param array  $analytics_context Combined GSC + GA4 context.
	 * @param array  $options           Optional { task, url_queries, live_check, skip_live_check, force_refresh, lookup_serp }.
	 * @return array
	 */
	public function analyze_url( $url, array $analytics_context = array(), array $options = array() ) {
		$url  = esc_url_raw( trim( (string) $url ) );
		$task = ! empty( $options['task'] ) && is_array( $options['task'] ) ? $options['task'] : array();

		$focus_info = $this->analyze_focus_keyword( $url, $task );
		$focus_kw   = $focus_info['keyword'];

		$url_queries = isset( $options['url_queries'] ) && is_array( $options['url_queries'] )
			? $options['url_queries']
			: self::extract_url_queries( $analytics_context['query_pages'] ?? array(), $url );

		$grouped_gsc  = self::group_url_gsc_queries( $url_queries, $focus_kw, $url );
		$ctr_position = self::analyze_ctr_and_position( $grouped_gsc );
		$intent_info  = self::analyze_search_intent( $focus_kw, $grouped_gsc, $url, ! empty( $options['lookup_serp'] ) );

		$technical = array();
		if ( isset( $options['live_check'] ) && is_array( $options['live_check'] ) ) {
			$technical = $options['live_check'];
		} elseif ( empty( $options['skip_live_check'] ) && '' !== $url ) {
			$inspected = $this->checker->inspect_urls(
				array( $url ),
				array( $url => $focus_kw ),
				1,
				! empty( $options['force_refresh'] ) || ! empty( $analytics_context['force_refresh'] )
			);
			$technical = $inspected[ $url ] ?? array();
		}

		$title_meta_eval = self::evaluate_title_meta( $technical, $focus_kw, $grouped_gsc, $intent_info );

		return array(
			'url'                   => $url,
			'technical'             => $technical,
			'focus_keyword'         => $focus_info,
			'gsc_queries'           => $grouped_gsc,
			'ctr_position'          => $ctr_position,
			'search_intent'         => $intent_info,
			'title_meta_evaluation' => $title_meta_eval,
		);
	}

	/**
	 * Index all GSC query_pages rows by normalized URL.
	 *
	 * @param array $query_pages GSC query_pages rows.
	 * @return array<string,array{url:string,queries:array[]}>
	 */
	public static function index_queries_by_url( array $query_pages ) {
		$indexed = array();
		foreach ( $query_pages as $row ) {
			$url = ! empty( $row['page'] ) ? esc_url_raw( $row['page'] ) : ( ! empty( $row['url'] ) ? esc_url_raw( $row['url'] ) : '' );
			if ( '' === $url || empty( $row['query'] ) ) {
				continue;
			}
			$norm = untrailingslashit( strtolower( $url ) );
			if ( ! isset( $indexed[ $norm ] ) ) {
				$indexed[ $norm ] = array(
					'url'     => $url,
					'queries' => array(),
				);
			}
			$indexed[ $norm ]['queries'][] = $row;
		}
		foreach ( $indexed as $norm => $bucket ) {
			usort(
				$indexed[ $norm ]['queries'],
				static function ( $a, $b ) {
					return intval( $b['impressions'] ?? 0 ) <=> intval( $a['impressions'] ?? 0 );
				}
			);
		}
		return $indexed;
	}

	/**
	 * Extract all GSC queries belonging to a single URL, sorted by impressions DESC.
	 *
	 * @param array  $query_pages GSC query_pages rows.
	 * @param string $url         Target URL.
	 * @return array[]
	 */
	public static function extract_url_queries( array $query_pages, $url ) {
		$norm = untrailingslashit( strtolower( trim( (string) $url ) ) );
		$out  = array();
		foreach ( $query_pages as $qp ) {
			$p_url = untrailingslashit( strtolower( trim( (string) ( $qp['page'] ?? ( $qp['url'] ?? '' ) ) ) ) );
			if ( '' !== $p_url && $p_url === $norm && ! empty( $qp['query'] ) ) {
				$out[] = $qp;
			}
		}
		usort(
			$out,
			static function ( $a, $b ) {
				return intval( $b['impressions'] ?? 0 ) <=> intval( $a['impressions'] ?? 0 );
			}
		);
		return $out;
	}

	/**
	 * Resolve Focus Keyword and its provenance without picking an arbitrary GSC query.
	 *
	 * @param string $url  Target URL.
	 * @param array  $task Optional task context.
	 * @return array{keyword:string,source:string}
	 */
	public function analyze_focus_keyword( $url, array $task = array() ) {
		$explicit = trim( (string) ( $task['focus_keyword'] ?? ( $task['target_keyword'] ?? '' ) ) );
		if ( '' !== $explicit ) {
			return array(
				'keyword' => sanitize_text_field( $explicit ),
				'source'  => 'explicit',
			);
		}

		if ( function_exists( 'url_to_postid' ) && function_exists( 'get_post_meta' ) ) {
			$post_id = url_to_postid( $url );
			if ( $post_id > 0 ) {
				$rm_kw = trim( (string) get_post_meta( $post_id, 'rank_math_focus_keyword', true ) );
				if ( '' !== $rm_kw ) {
					$parts = array_filter( array_map( 'trim', explode( ',', $rm_kw ) ) );
					if ( ! empty( $parts[0] ) ) {
						return array(
							'keyword' => sanitize_text_field( $parts[0] ),
							'source'  => 'post_meta',
						);
					}
				}
				$yoast_kw = trim( (string) get_post_meta( $post_id, '_yoast_wpseo_focuskw', true ) );
				if ( '' !== $yoast_kw ) {
					return array(
						'keyword' => sanitize_text_field( $yoast_kw ),
						'source'  => 'post_meta',
					);
				}
			}
		}

		$slug_part = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		$base      = '' !== $slug_part ? basename( $slug_part ) : '';
		$from_slug = trim( str_replace( array( '-', '_' ), ' ', $base ) );

		return array(
			'keyword' => sanitize_text_field( $from_slug ),
			'source'  => 'slug',
		);
	}

	/**
	 * Classify all GSC queries of a URL into primary, variant_related, other, and irrelevant.
	 * Irrelevant queries (zero token overlap with Focus Keyword and URL slug) are isolated
	 * so they never distort Focus Keyword CTR/position metrics.
	 *
	 * @param array  $url_queries   GSC query rows belonging to the URL.
	 * @param string $focus_keyword Resolved Focus Keyword.
	 * @param string $url           Optional URL for slug token context.
	 * @return array
	 */
	public static function group_url_gsc_queries( array $url_queries, $focus_keyword, $url = '' ) {
		$empty_group = static function () {
			return array(
				'queries'           => array(),
				'impressions'       => 0,
				'clicks'            => 0,
				'ctr'               => 0.0,
				'weighted_position' => 0.0,
				'_pos_weight'       => 0.0,
			);
		};

		$groups = array(
			'primary'         => $empty_group(),
			'variant_related' => $empty_group(),
			'other'           => $empty_group(),
			'irrelevant'      => $empty_group(),
		);

		$norm_kw   = strtolower( trim( (string) preg_replace( '/\s+/u', ' ', (string) $focus_keyword ) ) );
		$kw_tokens = array_values(
			array_filter(
				preg_split( '/\s+/u', $norm_kw ),
				static function ( $t ) {
					return strlen( $t ) >= 3;
				}
			)
		);

		$slug_path   = trim( (string) wp_parse_url( (string) $url, PHP_URL_PATH ), '/' );
		$slug_tokens = '' !== $slug_path
			? array_values(
				array_filter(
					preg_split( '/[\s\-_\/]+/u', strtolower( $slug_path ) ),
					static function ( $t ) {
						return strlen( $t ) >= 3;
					}
				)
			)
			: array();

		foreach ( $url_queries as $row ) {
			$q_raw = trim( (string) ( $row['query'] ?? '' ) );
			if ( '' === $q_raw ) {
				continue;
			}
			$q_norm   = strtolower( trim( (string) preg_replace( '/\s+/u', ' ', $q_raw ) ) );
			$q_tokens = array_values(
				array_filter(
					preg_split( '/\s+/u', $q_norm ),
					static function ( $t ) {
						return strlen( $t ) >= 3;
					}
				)
			);

			$bucket = 'irrelevant';
			if ( '' !== $norm_kw ) {
				if ( $q_norm === $norm_kw ) {
					$bucket = 'primary';
				} elseif ( false !== strpos( $q_norm, $norm_kw ) && abs( count( $q_tokens ) - count( $kw_tokens ) ) <= 1 ) {
					$bucket = 'primary';
				} elseif ( ! empty( $kw_tokens ) ) {
					$overlap = count( array_intersect( $kw_tokens, $q_tokens ) );
					$ratio   = $overlap / max( 1, count( $kw_tokens ) );
					if ( $overlap >= 2 || $ratio >= 0.5 ) {
						$bucket = 'variant_related';
					} elseif ( $overlap >= 1 || ( ! empty( $slug_tokens ) && count( array_intersect( $slug_tokens, $q_tokens ) ) >= 1 ) ) {
						$bucket = 'other';
					}
				}
			} else {
				$bucket = 'other';
			}

			$imp   = max( 0, intval( $row['impressions'] ?? 0 ) );
			$clk   = max( 0, intval( $row['clicks'] ?? 0 ) );
			$pos   = max( 0.0, floatval( $row['position'] ?? 0.0 ) );
			$ctr   = isset( $row['ctr'] ) ? floatval( $row['ctr'] ) : ( $imp > 0 ? round( ( $clk / $imp ) * 100, 2 ) : 0.0 );
			$entry = array(
				'query'       => $q_raw,
				'group'       => $bucket,
				'impressions' => $imp,
				'clicks'      => $clk,
				'ctr'         => round( $ctr, 2 ),
				'position'    => round( $pos, 1 ),
			);

			$groups[ $bucket ]['queries'][]    = $entry;
			$groups[ $bucket ]['impressions'] += $imp;
			$groups[ $bucket ]['clicks']      += $clk;
			$groups[ $bucket ]['_pos_weight'] += ( $pos * $imp );
		}

		foreach ( $groups as $k => $g ) {
			$imp = $g['impressions'];
			$clk = $g['clicks'];
			$groups[ $k ]['ctr']               = $imp > 0 ? round( ( $clk / $imp ) * 100, 2 ) : 0.0;
			$groups[ $k ]['weighted_position'] = $imp > 0 ? round( $g['_pos_weight'] / $imp, 1 ) : 0.0;
			unset( $groups[ $k ]['_pos_weight'] );
		}

		return $groups;
	}

	/**
	 * Return expected CTR benchmark for a given average SERP position.
	 *
	 * @param float $position Average position.
	 * @return float
	 */
	public static function get_expected_ctr_for_position( $position ) {
		$t   = self::get_thresholds();
		$pos = (float) $position;
		if ( $pos <= 0 ) {
			return 0.0;
		}
		if ( $pos <= 3.0 ) {
			return (float) $t['ctr_benchmark_top3'];
		}
		if ( $pos <= 5.0 ) {
			return (float) $t['ctr_benchmark_top5'];
		}
		return (float) $t['ctr_benchmark_top10'];
	}

	/**
	 * Summarize CTR and position benchmarks for primary and variant_related groups.
	 *
	 * @param array $grouped_gsc Output of group_url_gsc_queries().
	 * @return array
	 */
	public static function analyze_ctr_and_position( array $grouped_gsc ) {
		$t      = self::get_thresholds();
		$p      = $grouped_gsc['primary'] ?? array();
		$v      = $grouped_gsc['variant_related'] ?? array();
		$p_pos  = floatval( $p['weighted_position'] ?? 0.0 );
		$v_pos  = floatval( $v['weighted_position'] ?? 0.0 );
		$p_exp  = self::get_expected_ctr_for_position( $p_pos );
		$v_exp  = self::get_expected_ctr_for_position( $v_pos );

		return array(
			'primary' => array(
				'impressions'       => intval( $p['impressions'] ?? 0 ),
				'clicks'            => intval( $p['clicks'] ?? 0 ),
				'ctr'               => floatval( $p['ctr'] ?? 0.0 ),
				'weighted_position' => $p_pos,
				'expected_ctr'      => $p_exp,
				'has_enough_data'   => intval( $p['impressions'] ?? 0 ) >= intval( $t['min_impressions_primary'] ),
				'is_page1'          => ( $p_pos > 0 && $p_pos <= floatval( $t['max_page1_position'] ) ),
			),
			'variant_related' => array(
				'impressions'       => intval( $v['impressions'] ?? 0 ),
				'clicks'            => intval( $v['clicks'] ?? 0 ),
				'ctr'               => floatval( $v['ctr'] ?? 0.0 ),
				'weighted_position' => $v_pos,
				'expected_ctr'      => $v_exp,
				'has_enough_data'   => intval( $v['impressions'] ?? 0 ) >= intval( $t['min_impressions_variant'] ),
				'is_page1'          => ( $v_pos > 0 && $v_pos <= floatval( $t['max_page1_position'] ) ),
			),
		);
	}

	/**
	 * Analyze Search Intent from Focus Keyword, grouped queries, and optional SERP lookup.
	 *
	 * @param string $focus_keyword Focus keyword.
	 * @param array  $grouped_gsc   Grouped GSC queries.
	 * @param string $url           Target URL.
	 * @param bool   $lookup_serp   Whether to call SEO_Web_SERP_Lookup::lookup().
	 * @return array{intent:string,signals:string[],serp:array|null}
	 */
	public static function analyze_search_intent( $focus_keyword, array $grouped_gsc = array(), $url = '', $lookup_serp = false ) {
		$sample_texts = array( strtolower( (string) $focus_keyword ) );
		foreach ( array( 'primary', 'variant_related' ) as $grp_key ) {
			foreach ( ( $grouped_gsc[ $grp_key ]['queries'] ?? array() ) as $q_row ) {
				$sample_texts[] = strtolower( (string) ( $q_row['query'] ?? '' ) );
			}
		}
		$corpus = implode( ' ', $sample_texts );

		$intent  = 'Informational';
		$signals = array();

		if ( 1 === preg_match( '/\b(book|booking|reserve|buy|ticket|tickets|hire|rent|rental|tour|tours|transfer|taxi|private car)\b/i', $corpus ) ) {
			$intent    = 'Transactional';
			$signals[] = 'booking/service';
		} elseif ( 1 === preg_match( '/\b(price|prices|cost|fee|entrance fee|best|top|compare|vs|review|worth|recommended|packages)\b/i', $corpus ) ) {
			$intent    = 'Commercial';
			$signals[] = 'comparison/pricing';
		} elseif ( 1 === preg_match( '/\b(how|what|when|where|why|weather|guide|tips|history|hours|map|rainy season)\b/i', $corpus ) ) {
			$intent    = 'Informational';
			$signals[] = 'guide/informational';
		}

		$serp = null;
		if ( $lookup_serp && '' !== trim( (string) $focus_keyword ) && class_exists( 'SEO_Web_SERP_Lookup' ) ) {
			$serp = SEO_Web_SERP_Lookup::lookup( $focus_keyword, $url );
		}

		return array(
			'intent'  => $intent,
			'signals' => $signals,
			'serp'    => $serp,
		);
	}

	/**
	 * Evaluate Title & Meta using technical checks, Focus Keyword presence, Search Intent, and grouped GSC evidence.
	 *
	 * @param array  $technical     Live technical inspection result.
	 * @param string $focus_keyword Resolved Focus Keyword.
	 * @param array  $grouped_gsc   Grouped GSC queries.
	 * @param array  $intent_info   Search intent info.
	 * @return array{action:string,reason:string}
	 */
	public static function evaluate_title_meta( array $technical, $focus_keyword, array $grouped_gsc, array $intent_info = array() ) {
		$t = self::get_thresholds();

		// Step 1: Technical blockers take precedence over Title/Meta CTR diagnosis.
		$http_code = intval( $technical['http_code'] ?? 200 );
		$noindex   = ! empty( $technical['noindex'] );
		if ( ! empty( $technical['error'] ) || ( $http_code >= 400 ) || $noindex ) {
			return array(
				'action' => 'fix_technical_first',
				'reason' => $noindex
					? 'Trang đang gắn thẻ noindex — cần xử lý kỹ thuật index trước khi tối ưu Title/Meta.'
					: sprintf( 'Lỗi kỹ thuật khi kiểm tra trang (HTTP %d) — cần khắc phục kỹ thuật trước.', $http_code ),
			);
		}

		$title            = trim( (string) ( $technical['title'] ?? '' ) );
		$meta_description = trim( (string) ( $technical['meta_description'] ?? '' ) );
		$t_len            = function_exists( 'mb_strlen' ) ? mb_strlen( $title, 'UTF-8' ) : strlen( $title );
		$m_len            = function_exists( 'mb_strlen' ) ? mb_strlen( $meta_description, 'UTF-8' ) : strlen( $meta_description );

		$low_title = strtolower( $title );
		$low_kw    = strtolower( trim( (string) $focus_keyword ) );
		$has_kw    = '' === $low_kw || false !== strpos( $low_title, $low_kw );
		if ( ! $has_kw && '' !== $low_kw ) {
			$kw_parts = array_filter( preg_split( '/\s+/u', $low_kw ), static function ( $w ) { return strlen( $w ) >= 3; } );
			$matched  = 0;
			foreach ( $kw_parts as $kp ) {
				if ( false !== strpos( $low_title, $kp ) ) {
					++$matched;
				}
			}
			$has_kw = ! empty( $kw_parts ) && $matched === count( $kw_parts );
		}

		if ( '' !== $title && ( ! $has_kw || $t_len < intval( $t['title_min_len'] ) || $t_len > intval( $t['title_max_len'] ) || ( '' !== $meta_description && ( $m_len < intval( $t['meta_min_len'] ) || $m_len > intval( $t['meta_max_len'] ) ) ) || '' === $meta_description ) ) {
			return array(
				'action' => 'optimize',
				'reason' => sprintf(
					'Cần tối ưu Title/Meta: %s (Title: %d ký tự, Meta: %d ký tự).',
					! $has_kw ? 'Title chưa chứa đầy đủ Focus Keyword "' . $focus_keyword . '"' : 'Độ dài Title/Meta chưa đạt chuẩn ' . $t['title_min_len'] . '-' . $t['title_max_len'] . ' / ' . $t['meta_min_len'] . '-' . $t['meta_max_len'] . ' ký tự',
					$t_len,
					$m_len
				),
			);
		}

		$ctr_pos = self::analyze_ctr_and_position( $grouped_gsc );
		$p       = $ctr_pos['primary'];
		$v       = $ctr_pos['variant_related'];

		if ( $p['has_enough_data'] && $p['is_page1'] ) {
			if ( $p['ctr'] < $p['expected_ctr'] ) {
				return array(
					'action' => 'optimize',
					'reason' => sprintf(
						'Có bằng chứng rõ từ nhóm primary ("%s"): %d impressions, vị trí TB %.1f nhưng CTR chỉ %.2f%% (ngưỡng kỳ vọng >= %.1f%%). Nên tối ưu Title/Meta theo intent %s.',
						$focus_keyword,
						$p['impressions'],
						$p['weighted_position'],
						$p['ctr'],
						$p['expected_ctr'],
						(string) ( $intent_info['intent'] ?? 'thực tế' )
					),
				);
			}
			return array(
				'action' => 'keep',
				'reason' => sprintf(
					'GIỮ NGUYÊN Title/Meta: Title đã chứa Focus Keyword "%s", đạt chuẩn kỹ thuật và CTR nhóm primary đạt %.2f%% (%d imp, vị trí %.1f).',
					$focus_keyword,
					$p['ctr'],
					$p['impressions'],
					$p['weighted_position']
				),
			);
		}

		if ( $p['has_enough_data'] && ! $p['is_page1'] ) {
			return array(
				'action' => 'improve_ranking_intent',
				'reason' => sprintf(
					'Nhóm primary ("%s") đang ở vị trí TB %.1f (ngoài Trang 1, %d imp) — ưu tiên cải thiện thứ hạng & mức độ khớp Search Intent trước khi đánh giá lại CTR.',
					$focus_keyword,
					$p['weighted_position'],
					$p['impressions']
				),
			);
		}

		if ( $v['has_enough_data'] && $v['is_page1'] && ! $p['has_enough_data'] ) {
			return array(
				'action' => 'needs_more_gsc_data',
				'reason' => sprintf(
					'Nhóm primary ("%s") mới có %d impressions (chưa đủ kết luận); chỉ có nhóm biến thể variant_related (%d imp, pos %.1f, CTR %.2f%%). Cần thu thập/đối chiếu thêm dữ liệu GSC của URL thay vì ép đổi Title/Meta.',
					$focus_keyword,
					$p['impressions'],
					$v['impressions'],
					$v['weighted_position'],
					$v['ctr']
				),
			);
		}

		return array(
			'action' => 'needs_more_gsc_data',
			'reason' => sprintf(
				'Title/Meta đã chứa Focus Keyword "%s" và đạt chuẩn cơ bản, nhưng dữ liệu GSC cho nhóm primary (%d imp) và variant_related (%d imp) chưa đủ lớn. Cần thu thập/đối chiếu thêm dữ liệu GSC của URL thay vì ép đổi Title.',
				$focus_keyword,
				$p['impressions'],
				$v['impressions']
			),
		);
	}
}
