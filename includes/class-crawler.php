<?php
/**
 * Safe Website Crawler for Technical SEO & Content Intelligence.
 *
 * @package SEO_Web
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Crawls a bounded list of site URLs with Transient caching and safe timeouts.
 */
class SEO_Web_Crawler {

	/**
	 * Transient cache TTL (12 hours).
	 *
	 * @var int
	 */
	const CACHE_TTL = 43200;

	/**
	 * Crawl up to $max_pages unique URLs and return structured Technical + Content signals.
	 *
	 * @param string[] $urls          List of URLs to crawl.
	 * @param int      $max_pages     Maximum URLs to crawl per run.
	 * @param bool     $force_refresh Bypass Transient cache.
	 * @return array
	 */
	public function crawl_pages( array $urls, $max_pages = 6, $force_refresh = false ) {
		$unique = array();
		foreach ( $urls as $raw_url ) {
			$url = esc_url_raw( trim( (string) $raw_url ) );
			if ( '' === $url || ! preg_match( '#^https?://#i', $url ) ) {
				continue;
			}
			if ( ! isset( $unique[ $url ] ) ) {
				$unique[ $url ] = true;
			}
			if ( count( $unique ) >= $max_pages ) {
				break;
			}
		}

		$pages   = array();
		$summary = array(
			'crawled_count' => 0,
			'ok_2xx'        => 0,
			'redirects'     => 0,
			'errors_4xx5xx' => 0,
			'missing_canon' => 0,
			'missing_h1'    => 0,
			'broken_links'  => 0,
		);

		foreach ( array_keys( $unique ) as $url ) {
			$item    = $this->crawl_single_page( $url, $force_refresh );
			$pages[] = $item;

			++$summary['crawled_count'];
			$code = (int) ( $item['status_code'] ?? 0 );
			if ( $code >= 200 && $code < 300 ) {
				++$summary['ok_2xx'];
			} elseif ( $code >= 400 || 0 === $code ) {
				++$summary['errors_4xx5xx'];
			}
			if ( ! empty( $item['is_redirect'] ) ) {
				++$summary['redirects'];
			}
			if ( ! empty( $item['fetched'] ) && 'missing' === ( $item['canonical_status'] ?? '' ) ) {
				++$summary['missing_canon'];
			}
			if ( ! empty( $item['fetched'] ) && 0 === (int) ( $item['h1_count'] ?? 0 ) ) {
				++$summary['missing_h1'];
			}
			$summary['broken_links'] += count( $item['broken_links'] ?? array() );
		}

		return array(
			'summary' => $summary,
			'pages'   => $pages,
		);
	}

	/**
	 * Crawl a single URL: detect redirects, status code, canonical, headings, content length, and sample broken links.
	 *
	 * @param string $url           Target URL.
	 * @param bool   $force_refresh Bypass Transient cache.
	 * @return array
	 */
	public function crawl_single_page( $url, $force_refresh = false ) {
		$cache_key = 'seo_web_crawl_' . md5( $url );
		if ( ! $force_refresh ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		// First probe with redirection=0 to detect 301/302 redirects cleanly.
		$probe = wp_remote_get(
			$url,
			array(
				'timeout'     => 4,
				'redirection' => 0,
				'user-agent'  => 'SEO-Web-Crawler/1.0 (+WordPress)',
				'headers'     => array( 'Accept' => 'text/html,application/xhtml+xml' ),
			)
		);

		if ( is_wp_error( $probe ) ) {
			return array(
				'url'           => $url,
				'fetched'       => false,
				'status_code'   => 0,
				'is_redirect'   => false,
				'redirect_to'   => '',
				'error'         => $probe->get_error_message(),
				'broken_links'  => array(),
			);
		}

		$first_code  = (int) wp_remote_retrieve_response_code( $probe );
		$location    = (string) wp_remote_retrieve_header( $probe, 'location' );
		$is_redirect = $first_code >= 300 && $first_code < 400 && '' !== $location;
		$final_url   = $url;
		$response    = $probe;
		$final_code  = $first_code;

		if ( $is_redirect ) {
			$resolved = wp_remote_get(
				$url,
				array(
					'timeout'     => 4,
					'redirection' => 3,
					'user-agent'  => 'SEO-Web-Crawler/1.0 (+WordPress)',
					'headers'     => array( 'Accept' => 'text/html,application/xhtml+xml' ),
				)
			);
			if ( ! is_wp_error( $resolved ) ) {
				$response   = $resolved;
				$final_code = (int) wp_remote_retrieve_response_code( $resolved );
				$final_url  = $location;
			}
		}

		$html = (string) wp_remote_retrieve_body( $response );
		if ( $final_code < 200 || $final_code >= 400 || '' === trim( $html ) ) {
			$err_item = array(
				'url'          => $url,
				'fetched'      => false,
				'status_code'  => $is_redirect ? $first_code : $final_code,
				'final_code'   => $final_code,
				'is_redirect'  => $is_redirect,
				'redirect_to'  => $is_redirect ? $final_url : '',
				'error'        => sprintf( __( 'Trang trả về mã HTTP %d.', 'seo-web' ), $final_code ),
				'broken_links' => array(),
			);
			set_transient( $cache_key, $err_item, HOUR_IN_SECONDS );
			return $err_item;
		}

		$parsed = $this->parse_crawl_html( $url, $final_url, $first_code, $final_code, $is_redirect, $html );
		set_transient( $cache_key, $parsed, self::CACHE_TTL );
		return $parsed;
	}

	/**
	 * Parse Technical & Content SEO signals from HTML.
	 *
	 * @param string $url         Requested URL.
	 * @param string $final_url   Final URL after redirect.
	 * @param int    $first_code  Initial HTTP code.
	 * @param int    $final_code  Final HTTP code.
	 * @param bool   $is_redirect Redirect flag.
	 * @param string $html        HTML body.
	 * @return array
	 */
	private function parse_crawl_html( $url, $final_url, $first_code, $final_code, $is_redirect, $html ) {
		$title      = '';
		$canonical  = '';
		$h1_list    = array();
		$h2_list    = array();
		$h3_list    = array();
		$word_count = 0;
		$links      = array();

		if ( class_exists( 'DOMDocument' ) ) {
			$prev_errors = libxml_use_internal_errors( true );
			$dom         = new DOMDocument();
			$encoded     = function_exists( 'mb_convert_encoding' )
				? mb_convert_encoding( $html, 'HTML-ENTITIES', 'UTF-8' )
				: $html;

			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			@$dom->loadHTML( '<?xml encoding="utf-8" ?>' . $encoded );
			libxml_clear_errors();
			libxml_use_internal_errors( $prev_errors );

			$titles = $dom->getElementsByTagName( 'title' );
			if ( $titles->length > 0 ) {
				$title = $this->clean_text( $titles->item( 0 )->textContent );
			}

			foreach ( $dom->getElementsByTagName( 'link' ) as $link ) {
				$rel = strtolower( trim( (string) $link->getAttribute( 'rel' ) ) );
				if ( 'canonical' === $rel ) {
					$canonical = esc_url_raw( trim( (string) $link->getAttribute( 'href' ) ) );
					break;
				}
			}

			foreach ( $dom->getElementsByTagName( 'h1' ) as $node ) {
				$t = $this->clean_text( $node->textContent );
				if ( '' !== $t ) {
					$h1_list[] = $t;
				}
			}
			foreach ( $dom->getElementsByTagName( 'h2' ) as $node ) {
				$t = $this->clean_text( $node->textContent );
				if ( '' !== $t ) {
					$h2_list[] = $t;
				}
			}
			foreach ( $dom->getElementsByTagName( 'h3' ) as $node ) {
				$t = $this->clean_text( $node->textContent );
				if ( '' !== $t ) {
					$h3_list[] = $t;
				}
			}

			$host = wp_parse_url( $url, PHP_URL_HOST );
			foreach ( $dom->getElementsByTagName( 'a' ) as $a ) {
				$href = trim( (string) $a->getAttribute( 'href' ) );
				if ( '' === $href || 0 === strpos( $href, '#' ) || 0 === strpos( $href, 'mailto:' ) || 0 === strpos( $href, 'tel:' ) || 0 === strpos( $href, 'javascript:' ) ) {
					continue;
				}
				if ( 0 === strpos( $href, '/' ) && $host ) {
					$scheme = wp_parse_url( $url, PHP_URL_SCHEME ) ?: 'https';
					$href   = $scheme . '://' . $host . $href;
				}
				if ( preg_match( '#^https?://#i', $href ) ) {
					$link_host = wp_parse_url( $href, PHP_URL_HOST );
					if ( $host && $link_host && strtolower( $host ) === strtolower( $link_host ) ) {
						$links[ $href ] = true;
						if ( count( $links ) >= 5 ) {
							break;
						}
					}
				}
			}

			$bodies = $dom->getElementsByTagName( 'body' );
			if ( $bodies->length > 0 ) {
				$body_clone = $bodies->item( 0 )->cloneNode( true );
				foreach ( array( 'script', 'style', 'noscript', 'nav', 'footer' ) as $tag ) {
					$nodes = $body_clone->getElementsByTagName( $tag );
					for ( $i = $nodes->length - 1; $i >= 0; $i-- ) {
						$n = $nodes->item( $i );
						if ( $n && $n->parentNode ) {
							$n->parentNode->removeChild( $n );
						}
					}
				}
				$body_text  = $this->clean_text( $body_clone->textContent );
				$words      = preg_split( '/\s+/u', $body_text, -1, PREG_SPLIT_NO_EMPTY );
				$word_count = is_array( $words ) ? count( $words ) : 0;
			}
		}

		$broken_links = array();
		foreach ( array_keys( $links ) as $target_link ) {
			$link_code = $this->check_link_status( $target_link );
			if ( 0 === $link_code || $link_code >= 400 ) {
				$broken_links[] = array(
					'url'         => $target_link,
					'status_code' => $link_code,
				);
			}
		}

		$canon_status = 'missing';
		if ( '' !== $canonical ) {
			$norm_req   = untrailingslashit( strtolower( $url ) );
			$norm_canon = untrailingslashit( strtolower( $canonical ) );
			$canon_status = ( $norm_req === $norm_canon ) ? 'match' : 'mismatch';
		}

		return array(
			'url'              => $url,
			'fetched'          => true,
			'status_code'      => $is_redirect ? $first_code : $final_code,
			'final_code'       => $final_code,
			'is_redirect'      => $is_redirect,
			'redirect_to'      => $is_redirect ? $final_url : '',
			'canonical'        => $canonical,
			'canonical_status' => $canon_status,
			'title'            => $title,
			'title_len'        => function_exists( 'mb_strlen' ) ? mb_strlen( $title, 'UTF-8' ) : strlen( $title ),
			'h1_count'         => count( $h1_list ),
			'h1_text'          => $h1_list[0] ?? '',
			'h2_count'         => count( $h2_list ),
			'h2_list'          => array_slice( $h2_list, 0, 5 ),
			'h3_count'         => count( $h3_list ),
			'h3_list'          => array_slice( $h3_list, 0, 5 ),
			'word_count'       => $word_count,
			'broken_links'     => $broken_links,
			'checked_at'       => current_time( 'mysql' ),
		);
	}

	/**
	 * Lightweight HEAD check for internal links with Transient cache.
	 *
	 * @param string $link_url Link URL.
	 * @return int HTTP status code (0 on network failure).
	 */
	private function check_link_status( $link_url ) {
		$cache_key = 'seo_web_link_chk_' . md5( $link_url );
		$cached    = get_transient( $cache_key );
		if ( false !== $cached ) {
			return (int) $cached;
		}

		$res = wp_remote_head(
			$link_url,
			array(
				'timeout'     => 2,
				'redirection' => 2,
				'user-agent'  => 'SEO-Web-LinkCheck/1.0',
			)
		);
		$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
		set_transient( $cache_key, $code, 6 * HOUR_IN_SECONDS );
		return $code;
	}

	/**
	 * Normalize whitespace.
	 *
	 * @param string $text Input text.
	 * @return string
	 */
	private function clean_text( $text ) {
		return trim( preg_replace( '/\s+/u', ' ', (string) $text ) );
	}
}
