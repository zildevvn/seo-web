<?php
/**
 * Live Page Checker: fetches and inspects real HTML SEO elements of target URLs.
 *
 * @package SEO_Web
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fetches target URLs with Transient caching and extracts on-page SEO signals.
 */
class SEO_Web_Live_Page_Checker {

	/**
	 * Transient TTL for live page checks (12 hours).
	 *
	 * @var int
	 */
	const CACHE_TTL = 43200;

	/**
	 * Inspect a list of unique URLs (capped to prevent slow AJAX responses).
	 *
	 * @param string[] $urls            List of target URLs.
	 * @param array    $keywords_by_url Optional map of URL => primary keyword.
	 * @param int      $max_urls        Maximum unique URLs to inspect per call.
	 * @param bool     $force_refresh   Whether to bypass transient cache.
	 * @return array Keyed by URL.
	 */
	public function inspect_urls( array $urls, array $keywords_by_url = array(), $max_urls = 5, $force_refresh = false ) {
		$results = array();
		$unique  = array();

		foreach ( $urls as $raw_url ) {
			$url = esc_url_raw( trim( (string) $raw_url ) );
			if ( '' === $url || ! preg_match( '#^https?://#i', $url ) ) {
				continue;
			}
			if ( ! isset( $unique[ $url ] ) ) {
				$unique[ $url ] = true;
			}
			if ( count( $unique ) >= $max_urls ) {
				break;
			}
		}

		foreach ( array_keys( $unique ) as $url ) {
			$keyword         = isset( $keywords_by_url[ $url ] ) ? (string) $keywords_by_url[ $url ] : '';
			$results[ $url ] = $this->inspect_single_url( $url, $keyword, $force_refresh );
		}

		return $results;
	}

	/**
	 * Inspect a single URL and return structured on-page SEO findings.
	 *
	 * @param string $url           Target URL.
	 * @param string $keyword       Optional target keyword for intro/title checks.
	 * @param bool   $force_refresh Bypass transient cache.
	 * @return array
	 */
	public function inspect_single_url( $url, $keyword = '', $force_refresh = false ) {
		$cache_key = 'seo_web_live_check_' . md5( $url );
		if ( $force_refresh ) {
			delete_transient( $cache_key );
		} else {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return $this->evaluate_keyword_presence( $cached, $keyword );
			}
		}

		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 5,
				'redirection' => 3,
				'user-agent'  => 'SEO-Web-Inspector/1.0 (+WordPress)',
				'headers'     => array(
					'Accept' => 'text/html,application/xhtml+xml',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'url'           => $url,
				'fetched'       => false,
				'http_code'     => 0,
				'error'         => $response->get_error_message(),
				'overall'       => 'error',
				'overall_label' => __( 'Không thể truy cập', 'seo-web' ),
			);
		}

		$http_code = (int) wp_remote_retrieve_response_code( $response );
		$html      = (string) wp_remote_retrieve_body( $response );

		if ( $http_code < 200 || $http_code >= 400 || '' === trim( $html ) ) {
			return array(
				'url'           => $url,
				'fetched'       => false,
				'http_code'     => $http_code,
				'error'         => sprintf( __( 'Trang trả về mã HTTP %d.', 'seo-web' ), $http_code ),
				'overall'       => 'error',
				'overall_label' => __( 'Lỗi HTTP', 'seo-web' ),
			);
		}

		$parsed = $this->parse_html_signals( $url, $http_code, $html );
		set_transient( $cache_key, $parsed, self::CACHE_TTL );

		return $this->evaluate_keyword_presence( $parsed, $keyword );
	}

	/**
	 * Parse Title, Meta Description, H1, H2, intro paragraph, and word count from HTML.
	 *
	 * @param string $url       Target URL.
	 * @param int    $http_code HTTP status code.
	 * @param string $html      Raw HTML string.
	 * @return array
	 */
	private function parse_html_signals( $url, $http_code, $html ) {
		$title            = '';
		$meta_description = '';
		$h1_list          = array();
		$h2_list          = array();
		$first_p          = '';
		$word_count       = 0;

		if ( class_exists( 'DOMDocument' ) ) {
			$prev_errors = libxml_use_internal_errors( true );
			$dom         = new DOMDocument();
			$encoded     = function_exists( 'mb_encode_numericentity' )
				? mb_encode_numericentity( $html, array( 0x80, 0x10FFFF, 0, ~0 ), 'UTF-8' )
				: $html;

			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			@$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $encoded );
			libxml_clear_errors();
			libxml_use_internal_errors( $prev_errors );

			$titles = $dom->getElementsByTagName( 'title' );
			if ( $titles->length > 0 ) {
				$title = $this->clean_text( $titles->item( 0 )->textContent );
			}

			$metas = $dom->getElementsByTagName( 'meta' );
			foreach ( $metas as $meta ) {
				$name = strtolower( trim( (string) $meta->getAttribute( 'name' ) ) );
				if ( 'description' === $name ) {
					$meta_description = $this->clean_text( $meta->getAttribute( 'content' ) );
					break;
				}
			}

			foreach ( $dom->getElementsByTagName( 'h1' ) as $node ) {
				$text = $this->clean_text( $node->textContent );
				if ( '' !== $text ) {
					$h1_list[] = $text;
				}
			}

			foreach ( $dom->getElementsByTagName( 'h2' ) as $node ) {
				$text = $this->clean_text( $node->textContent );
				if ( '' !== $text ) {
					$h2_list[] = $text;
				}
			}

			foreach ( $dom->getElementsByTagName( 'p' ) as $node ) {
				$text = $this->clean_text( $node->textContent );
				if ( $this->str_len( $text ) >= 30 ) {
					$first_p = $text;
					break;
				}
			}

			$bodies = $dom->getElementsByTagName( 'body' );
			if ( $bodies->length > 0 ) {
				$body_clone = $bodies->item( 0 )->cloneNode( true );
				$xpath      = new DOMXPath( $dom );
				foreach ( array( 'script', 'style', 'noscript', 'nav', 'footer' ) as $tag ) {
					$nodes = $body_clone->getElementsByTagName( $tag );
					for ( $i = $nodes->length - 1; $i >= 0; $i-- ) {
						$n = $nodes->item( $i );
						if ( $n && $n->parentNode ) {
							$n->parentNode->removeChild( $n );
						}
					}
				}
				unset( $xpath );
				$body_text  = $this->clean_text( $body_clone->textContent );
				$words      = preg_split( '/\s+/u', $body_text, -1, PREG_SPLIT_NO_EMPTY );
				$word_count = is_array( $words ) ? count( $words ) : 0;
			}
		}

		$title_len = $this->str_len( $title );
		$meta_len  = $this->str_len( $meta_description );
		$h1_count  = count( $h1_list );
		$h2_count  = count( $h2_list );

		$title_status = 'ok';
		$title_note   = __( 'Đạt chuẩn (30–60 ký tự)', 'seo-web' );
		if ( 0 === $title_len ) {
			$title_status = 'missing';
			$title_note   = __( 'Thiếu thẻ <title>', 'seo-web' );
		} elseif ( $title_len < 30 ) {
			$title_status = 'warn';
			$title_note   = __( 'Quá ngắn (< 30 ký tự)', 'seo-web' );
		} elseif ( $title_len > 65 ) {
			$title_status = 'warn';
			$title_note   = __( 'Quá dài (> 65 ký tự, dễ bị cắt)', 'seo-web' );
		}

		$meta_status = 'ok';
		$meta_note   = __( 'Đạt chuẩn (110–160 ký tự)', 'seo-web' );
		if ( 0 === $meta_len ) {
			$meta_status = 'missing';
			$meta_note   = __( 'Thiếu Meta Description', 'seo-web' );
		} elseif ( $meta_len < 100 ) {
			$meta_status = 'warn';
			$meta_note   = __( 'Hơi ngắn (< 100 ký tự)', 'seo-web' );
		} elseif ( $meta_len > 165 ) {
			$meta_status = 'warn';
			$meta_note   = __( 'Quá dài (> 165 ký tự, dễ bị cắt)', 'seo-web' );
		}

		$h1_status = 'ok';
		$h1_note   = __( 'Có 1 thẻ H1 chuẩn', 'seo-web' );
		if ( 0 === $h1_count ) {
			$h1_status = 'missing';
			$h1_note   = __( 'Thiếu thẻ H1', 'seo-web' );
		} elseif ( $h1_count > 1 ) {
			$h1_status = 'warn';
			$h1_note   = sprintf( __( 'Có %d thẻ H1 (nên giữ 1)', 'seo-web' ), $h1_count );
		}

		$issues = 0;
		if ( 'ok' !== $title_status ) {
			++$issues;
		}
		if ( 'ok' !== $meta_status ) {
			++$issues;
		}
		if ( 'ok' !== $h1_status ) {
			++$issues;
		}
		if ( $h2_count < 2 ) {
			++$issues;
		}

		return array(
			'url'              => $url,
			'fetched'          => true,
			'http_code'        => $http_code,
			'checked_at'       => current_time( 'mysql' ),
			'title'            => $title,
			'title_len'        => $title_len,
			'title_status'     => $title_status,
			'title_note'       => $title_note,
			'meta_description' => $meta_description,
			'meta_len'         => $meta_len,
			'meta_status'      => $meta_status,
			'meta_note'        => $meta_note,
			'h1_count'         => $h1_count,
			'h1_text'          => ! empty( $h1_list[0] ) ? $h1_list[0] : '',
			'h1_status'        => $h1_status,
			'h1_note'          => $h1_note,
			'h2_count'         => $h2_count,
			'h2_sample'        => array_slice( $h2_list, 0, 5 ),
			'first_paragraph'  => function_exists( 'mb_substr' ) ? mb_substr( $first_p, 0, 220, 'UTF-8' ) : substr( $first_p, 0, 220 ),
			'word_count'       => $word_count,
			'overall'          => $issues > 0 ? 'needs_fix' : 'good',
			'overall_label'    => $issues > 0 ? __( 'Cần tối ưu', 'seo-web' ) : __( 'Đạt chuẩn cơ bản', 'seo-web' ),
		);
	}

	/**
	 * Evaluate whether target keyword appears in Title, H1, and opening paragraph.
	 *
	 * @param array  $signals Parsed signals array.
	 * @param string $keyword Target keyword.
	 * @return array
	 */
	private function evaluate_keyword_presence( array $signals, $keyword ) {
		$keyword = trim( (string) $keyword );
		if ( '' === $keyword || empty( $signals['fetched'] ) ) {
			$signals['keyword_checked']  = '';
			$signals['keyword_in_title'] = null;
			$signals['keyword_in_h1']    = null;
			$signals['keyword_in_intro'] = null;
			return $signals;
		}

		$signals['keyword_checked']  = $keyword;
		$signals['keyword_in_title'] = $this->contains_ci( $signals['title'] ?? '', $keyword );
		$signals['keyword_in_h1']    = $this->contains_ci( $signals['h1_text'] ?? '', $keyword );
		$signals['keyword_in_intro'] = $this->contains_ci( $signals['first_paragraph'] ?? '', $keyword );

		return $signals;
	}

	/**
	 * Deep-inspect a single URL on demand for Module 07 Micro-Audit (headings, images/captions, clean content, technical signals).
	 *
	 * @param string $url           Target URL.
	 * @param bool   $force_refresh Bypass transient cache.
	 * @return array
	 */
	public function inspect_url_deep( $url, $force_refresh = false ) {
		$url = esc_url_raw( trim( (string) $url ) );
		if ( '' === $url || ! preg_match( '#^https?://#i', $url ) ) {
			return array( 'fetched' => false, 'error' => __( 'URL không hợp lệ.', 'seo-web' ) );
		}

		$cache_key = 'seo_web_deep_check_' . md5( $url );
		if ( ! $force_refresh ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 10,
				'redirection' => 3,
				'user-agent'  => 'SEO-Web-Inspector/1.0 (+WordPress)',
				'headers'     => array( 'Accept' => 'text/html,application/xhtml+xml' ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array( 'url' => $url, 'fetched' => false, 'error' => $response->get_error_message() );
		}

		$http_code = (int) wp_remote_retrieve_response_code( $response );
		$html      = (string) wp_remote_retrieve_body( $response );
		if ( $http_code < 200 || $http_code >= 400 || '' === trim( $html ) ) {
			return array(
				'url'       => $url,
				'fetched'   => false,
				'http_code' => $http_code,
				'error'     => sprintf( __( 'Trang trả về mã HTTP %d.', 'seo-web' ), $http_code ),
			);
		}

		$deep = $this->extract_deep_audit_signals( $url, $html );
		set_transient( $cache_key, $deep, 6 * HOUR_IN_SECONDS );
		return $deep;
	}

	/**
	 * Extract headings, images with alt/caption audit flags, clean post content, and technical signals.
	 *
	 * @param string $url  Target URL.
	 * @param string $html Raw HTML.
	 * @return array
	 */
	public function extract_deep_audit_signals( $url, $html ) {
		$base              = $this->parse_html_signals( $url, 200, $html );
		$headings_list     = array();
		$widget_h2_list    = array();
		$images_audit_list = array();
		$post_content      = '';
		$canonical         = '';
		$html_lang         = '';

		if ( class_exists( 'DOMDocument' ) ) {
			$prev_errors = libxml_use_internal_errors( true );
			$dom         = new DOMDocument();
			$encoded     = function_exists( 'mb_encode_numericentity' )
				? mb_encode_numericentity( $html, array( 0x80, 0x10FFFF, 0, ~0 ), 'UTF-8' )
				: $html;

			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			@$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $encoded );
			libxml_clear_errors();
			libxml_use_internal_errors( $prev_errors );

			$xpath     = new DOMXPath( $dom );
			$html_node = $dom->getElementsByTagName( 'html' )->item( 0 );
			if ( $html_node instanceof DOMElement ) {
				$html_lang = trim( (string) $html_node->getAttribute( 'lang' ) );
			}

			foreach ( $xpath->query( '//link[@rel="canonical"]' ) as $link ) {
				if ( $link instanceof DOMElement ) {
					$canonical = trim( (string) $link->getAttribute( 'href' ) );
					break;
				}
			}

			// Locate primary content container; fallback to <body>.
			$content_root = null;
			foreach ( array( '//article[1]', '//*[contains(concat(" ", normalize-space(@class), " "), " entry-content ")][1]', '//*[contains(concat(" ", normalize-space(@class), " "), " post-content ")][1]', '//main[1]', '//body[1]' ) as $q ) {
				$found = $xpath->query( $q );
				if ( $found && $found->length > 0 ) {
					$content_root = $found->item( 0 );
					break;
				}
			}

			// Collect H1 and H2 inside primary content vs H2 outside (theme/widget noise).
			foreach ( $dom->getElementsByTagName( 'h1' ) as $h1 ) {
				$txt = $this->clean_text( $h1->textContent );
				if ( '' !== $txt ) {
					$headings_list[] = 'H1: ' . $txt;
				}
			}

			$main_h2_texts = array();
			if ( $content_root ) {
				foreach ( $xpath->query( './/h2', $content_root ) as $h2 ) {
					$txt = $this->clean_text( $h2->textContent );
					if ( '' !== $txt ) {
						$headings_list[]   = 'H2: ' . $txt;
						$main_h2_texts[]   = $txt;
					}
				}
				foreach ( $dom->getElementsByTagName( 'h2' ) as $all_h2 ) {
					$txt = $this->clean_text( $all_h2->textContent );
					if ( '' !== $txt && ! in_array( $txt, $main_h2_texts, true ) ) {
						$widget_h2_list[] = $txt;
					}
				}

				// Audit images inside primary content only.
				$img_idx = 0;
				foreach ( $xpath->query( './/img', $content_root ) as $img ) {
					if ( ! ( $img instanceof DOMElement ) ) {
						continue;
					}
					$src = trim( (string) ( $img->getAttribute( 'src' ) ?: $img->getAttribute( 'data-src' ) ) );
					if ( '' === $src || 0 === strpos( $src, 'data:image/' ) ) {
						continue;
					}
					++$img_idx;
					$alt     = $this->clean_text( $img->getAttribute( 'alt' ) );
					$caption = '';
					$parent  = $img->parentNode;
					for ( $up = 0; $up < 3 && $parent; $up++ ) {
						if ( 'figure' === strtolower( $parent->nodeName ) ) {
							$caps = $xpath->query( './/figcaption', $parent );
							if ( $caps && $caps->length > 0 ) {
								$caption = $this->clean_text( $caps->item( 0 )->textContent );
							}
							break;
						}
						$parent = $parent->parentNode;
					}

					$flags = array();
					if ( '' === $alt ) {
						$flags[] = 'Thiếu Alt';
					} elseif ( $alt === mb_strtolower( $alt, 'UTF-8' ) && str_word_count( $alt ) <= 4 ) {
						$flags[] = 'Alt viết thường/từ khóa thô';
					}
					if ( '' !== $caption && $caption === mb_strtolower( $caption, 'UTF-8' ) && str_word_count( $caption ) <= 4 ) {
						$flags[] = 'Caption viết thường/từ khóa thô';
					}

					$images_audit_list[] = sprintf(
						'Ảnh #%d (%s) | Alt: "%s" | Caption: "%s"%s',
						$img_idx,
						basename( (string) wp_parse_url( $src, PHP_URL_PATH ) ) ?: $src,
						'' !== $alt ? $alt : '[TRỐNG]',
						'' !== $caption ? $caption : '[KHÔNG CÓ]',
						! empty( $flags ) ? ' [LỖI: ' . implode( ', ', $flags ) . ']' : ''
					);
					if ( $img_idx >= 20 ) {
						break;
					}
				}

				// Extract clean main text (trim to ~2,200 words for LLM prompt).
				$clone = $content_root->cloneNode( true );
				foreach ( array( 'script', 'style', 'noscript', 'nav', 'footer', 'aside', 'form' ) as $tag ) {
					$rm_nodes = $clone->getElementsByTagName( $tag );
					for ( $i = $rm_nodes->length - 1; $i >= 0; $i-- ) {
						$rm = $rm_nodes->item( $i );
						if ( $rm && $rm->parentNode ) {
							$rm->parentNode->removeChild( $rm );
						}
					}
				}
				$plain_words  = preg_split( '/\s+/u', $this->clean_text( $clone->textContent ), -1, PREG_SPLIT_NO_EMPTY );
				$post_content = is_array( $plain_words ) ? implode( ' ', array_slice( $plain_words, 0, 2200 ) ) : '';
			}
		}

		return array_merge(
			$base,
			array(
				'fetched'           => true,
				'headings_list'     => $headings_list,
				'widget_h2_list'    => $widget_h2_list,
				'images_audit_list' => $images_audit_list,
				'post_content'      => $post_content,
				'canonical'         => $canonical,
				'html_lang'         => $html_lang,
			)
		);
	}

	/**
	 * Clean whitespace from extracted DOM text.
	 *
	 * @param string $text Raw text.
	 * @return string
	 */
	private function clean_text( $text ) {
		return trim( preg_replace( '/\s+/u', ' ', (string) $text ) );
	}

	/**
	 * UTF-8 safe string length.
	 *
	 * @param string $text Input text.
	 * @return int
	 */
	private function str_len( $text ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );
	}

	/**
	 * Case-insensitive UTF-8 substring check.
	 *
	 * @param string $haystack Haystack.
	 * @param string $needle   Needle.
	 * @return bool
	 */
	private function contains_ci( $haystack, $needle ) {
		if ( '' === $needle || '' === $haystack ) {
			return false;
		}
		if ( function_exists( 'mb_stripos' ) ) {
			return false !== mb_stripos( $haystack, $needle, 0, 'UTF-8' );
		}
		return false !== stripos( $haystack, $needle );
	}
}
