<?php
/**
 * Blog Publisher (Dual-Mode: Local wp_insert_post + Remote WordPress REST API).
 *
 * @package SEO_Web
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Publishes posts either locally via wp_insert_post() or remotely via WP REST API.
 */
class SEO_Web_Blog_Publisher {

	/**
	 * Blog settings handler.
	 *
	 * @var SEO_Web_Blog_Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param SEO_Web_Blog_Settings|null $settings Blog settings.
	 */
	public function __construct( SEO_Web_Blog_Settings $settings = null ) {
		$this->settings = $settings ? $settings : new SEO_Web_Blog_Settings();
	}

	/**
	 * Fetch categories from the target site (local or rest_api) with Transient cache and Parent > Child hierarchy.
	 *
	 * @param int   $web_id        Website post ID.
	 * @param bool  $force_refresh Bypass Transient cache when true.
	 * @param array $override      Optional unsaved form overrides.
	 * @return array|WP_Error List of { id, name, slug, parent, count, depth, label_path }.
	 */
	public function get_site_categories( $web_id, $force_refresh = false, array $override = array() ) {
		$web_id   = intval( $web_id );
		$settings = $this->settings->get_settings( $web_id );
		$mode     = ! empty( $override['publish_mode'] ) ? sanitize_key( $override['publish_mode'] ) : ( $settings['publish_mode'] ?? 'local' );
		if ( ! in_array( $mode, SEO_Web_Blog_Settings::ALLOWED_MODES, true ) ) {
			$mode = 'local';
		}

		$cache_key        = 'seo_web_blog_cats_' . $web_id . '_' . $mode;
		$has_unsaved_auth = ! empty( $override['remote_username'] )
			|| ( ! empty( $override['remote_app_password'] ) && 1 !== preg_match( '/^\*+$/', trim( (string) $override['remote_app_password'] ) ) );

		if ( ! $force_refresh && ! $has_unsaved_auth ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$raw_cats = array();

		if ( 'rest_api' === $mode ) {
			$conn = $this->settings->resolve_connection_params( $web_id, $override );
			if ( is_wp_error( $conn ) ) {
				return $conn;
			}

			$site_url = $conn['site_url'];
			$username = trim( (string) ( $conn['remote_username'] ?? '' ) );
			$app_pw   = trim( (string) ( $conn['remote_app_password'] ?? '' ) );

			if ( '' === $username || '' === $app_pw ) {
				return new WP_Error( 'missing_rest_creds', __( 'Chưa cấu hình Username WordPress hoặc Application Password để tải danh mục.', 'seo-web' ) );
			}

			$headers     = $this->settings->build_rest_auth_headers( $username, $app_pw, false );
			$page        = 1;
			$total_pages = 1;

			while ( $page <= $total_pages && $page <= 5 ) {
				$endpoint = $site_url . '/wp-json/wp/v2/categories?per_page=100&hide_empty=false&page=' . $page;
				$response = wp_remote_get(
					$endpoint,
					array(
						'timeout' => 15,
						'headers' => $headers,
					)
				);

				if ( is_wp_error( $response ) ) {
					return $response;
				}

				$code = (int) wp_remote_retrieve_response_code( $response );
				$body = json_decode( wp_remote_retrieve_body( $response ), true );
				if ( 200 !== $code || ! is_array( $body ) ) {
					return new WP_Error( 'rest_categories_failed', $this->settings->format_rest_error( $code, $body ) );
				}

				foreach ( $body as $cat ) {
					if ( ! isset( $cat['id'], $cat['name'] ) ) {
						continue;
					}
					$raw_cats[] = array(
						'id'     => (int) $cat['id'],
						'name'   => sanitize_text_field( html_entity_decode( (string) $cat['name'], ENT_QUOTES, 'UTF-8' ) ),
						'slug'   => sanitize_title( (string) ( $cat['slug'] ?? $cat['name'] ) ),
						'parent' => (int) ( $cat['parent'] ?? 0 ),
						'count'  => (int) ( $cat['count'] ?? 0 ),
					);
				}

				if ( 1 === $page && function_exists( 'wp_remote_retrieve_header' ) ) {
					$hdr_pages = (int) wp_remote_retrieve_header( $response, 'x-wp-totalpages' );
					if ( $hdr_pages > 1 ) {
						$total_pages = min( 5, $hdr_pages );
					}
				}
				++$page;
			}
		} else {
			$terms = function_exists( 'get_categories' ) ? get_categories( array( 'hide_empty' => false ) ) : array();
			if ( is_array( $terms ) ) {
				foreach ( $terms as $term ) {
					$raw_cats[] = array(
						'id'     => (int) $term->term_id,
						'name'   => sanitize_text_field( (string) $term->name ),
						'slug'   => sanitize_title( (string) ( $term->slug ?? $term->name ) ),
						'parent' => (int) ( $term->parent ?? 0 ),
						'count'  => (int) ( $term->count ?? 0 ),
					);
				}
			}
		}

		$tree = $this->build_category_tree( $raw_cats );
		set_transient( $cache_key, $tree, 12 * HOUR_IN_SECONDS );
		return $tree;
	}

	/**
	 * Sort flat category list into depth-first hierarchy with Parent > Child label_path.
	 *
	 * @param array $raw_cats Flat category items.
	 * @return array
	 */
	private function build_category_tree( array $raw_cats ) {
		$by_id    = array();
		$children = array();

		foreach ( $raw_cats as $cat ) {
			$id           = (int) $cat['id'];
			$by_id[ $id ] = $cat;
		}

		foreach ( $raw_cats as $cat ) {
			$id     = (int) $cat['id'];
			$parent = (int) $cat['parent'];
			if ( $parent <= 0 || ! isset( $by_id[ $parent ] ) || $parent === $id ) {
				$parent = 0;
			}
			$children[ $parent ][] = $cat;
		}

		foreach ( $children as &$group ) {
			usort(
				$group,
				function ( $a, $b ) {
					return strcasecmp( $a['name'], $b['name'] );
				}
			);
		}
		unset( $group );

		$ordered = array();
		$visited = array();

		$walk = function ( $parent_id, $depth, $prefix ) use ( &$walk, &$children, &$ordered, &$visited ) {
			if ( empty( $children[ $parent_id ] ) || $depth > 8 ) {
				return;
			}
			foreach ( $children[ $parent_id ] as $cat ) {
				$cid = (int) $cat['id'];
				if ( isset( $visited[ $cid ] ) ) {
					continue;
				}
				$visited[ $cid ]   = true;
				$label_path        = '' !== $prefix ? $prefix . ' > ' . $cat['name'] : $cat['name'];
				$cat['depth']      = $depth;
				$cat['label_path'] = $label_path;
				$ordered[]         = $cat;
				$walk( $cid, $depth + 1, $label_path );
			}
		};

		$walk( 0, 0, '' );

		// Append any orphans just in case of circular parent references.
		foreach ( $raw_cats as $cat ) {
			$cid = (int) $cat['id'];
			if ( ! isset( $visited[ $cid ] ) ) {
				$cat['depth']      = 0;
				$cat['label_path'] = $cat['name'];
				$ordered[]         = $cat;
			}
		}

		return $ordered;
	}

	/**
	 * Check whether a post with the given slug (or title-derived slug) already exists on the target site.
	 * Supports both 'local' and 'rest_api' modes across publish, draft, pending, future, and private statuses.
	 *
	 * @param int    $web_id        Website post ID.
	 * @param string $slug_or_title Raw slug or post title.
	 * @param array  $override      Optional unsaved form overrides (mode/username/password).
	 * @return array|WP_Error { exists: bool, slug: string, mode: string, post_id?: int, title?: string, status?: string, permalink?: string, edit_link?: string }
	 */
	public function check_post_slug_exists( $web_id, $slug_or_title, array $override = array() ) {
		$slug = sanitize_title( (string) $slug_or_title );
		if ( '' === $slug ) {
			return array(
				'exists' => false,
				'slug'   => '',
				'mode'   => 'local',
			);
		}

		$settings = $this->settings->get_settings( $web_id );
		$mode     = ! empty( $override['publish_mode'] ) ? sanitize_key( $override['publish_mode'] ) : ( $settings['publish_mode'] ?? 'local' );
		if ( ! in_array( $mode, SEO_Web_Blog_Settings::ALLOWED_MODES, true ) ) {
			$mode = 'local';
		}

		if ( 'rest_api' === $mode ) {
			$conn = $this->settings->resolve_connection_params( $web_id, $override );
			if ( is_wp_error( $conn ) ) {
				return $conn;
			}

			$site_url = $conn['site_url'];
			$username = trim( (string) ( $conn['remote_username'] ?? '' ) );
			$app_pw   = trim( (string) ( $conn['remote_app_password'] ?? '' ) );

			if ( '' === $username || '' === $app_pw ) {
				return new WP_Error( 'missing_rest_creds', __( 'Thiếu Username WordPress hoặc Application Password để kiểm tra trùng bài qua REST API.', 'seo-web' ) );
			}

			$endpoint = $site_url . '/wp-json/wp/v2/posts?slug=' . rawurlencode( $slug ) . '&status=any&context=edit';
			$response = wp_remote_get(
				$endpoint,
				array(
					'timeout' => 15,
					'headers' => $this->settings->build_rest_auth_headers( $username, $app_pw, false ),
				)
			);

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			$body = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( 200 !== $code || ! is_array( $body ) ) {
				return new WP_Error( 'rest_slug_check_failed', $this->settings->format_rest_error( $code, $body ) );
			}

			if ( ! empty( $body[0]['id'] ) ) {
				$post      = $body[0];
				$post_id   = (int) $post['id'];
				$raw_title = $post['title']['raw'] ?? ( $post['title']['rendered'] ?? '' );
				return array(
					'exists'    => true,
					'mode'      => 'rest_api',
					'slug'      => $slug,
					'post_id'   => $post_id,
					'title'     => sanitize_text_field( wp_strip_all_tags( (string) $raw_title ) ),
					'status'    => sanitize_text_field( (string) ( $post['status'] ?? 'publish' ) ),
					'permalink' => ! empty( $post['link'] ) ? esc_url_raw( $post['link'] ) : '',
					'edit_link' => esc_url_raw( $conn['admin_url'] . '/post.php?post=' . $post_id . '&action=edit' ),
				);
			}

			return array(
				'exists' => false,
				'mode'   => 'rest_api',
				'slug'   => $slug,
			);
		}

		// Local mode: query WP posts by exact post_name excluding trash.
		$found = function_exists( 'get_posts' )
			? get_posts(
				array(
					'name'                => $slug,
					'post_type'           => 'post',
					'post_status'         => array( 'publish', 'draft', 'pending', 'future', 'private' ),
					'posts_per_page'      => 1,
					'no_found_rows'       => true,
					'ignore_sticky_posts' => true,
				)
			)
			: array();

		if ( ! empty( $found[0] ) ) {
			$p         = $found[0];
			$permalink = function_exists( 'get_permalink' ) ? get_permalink( $p->ID ) : '';
			$edit_link = function_exists( 'get_edit_post_link' ) ? get_edit_post_link( $p->ID, 'raw' ) : '';
			return array(
				'exists'    => true,
				'mode'      => 'local',
				'slug'      => $slug,
				'post_id'   => (int) $p->ID,
				'title'     => sanitize_text_field( (string) $p->post_title ),
				'status'    => sanitize_text_field( (string) $p->post_status ),
				'permalink' => $permalink ? esc_url_raw( $permalink ) : '',
				'edit_link' => $edit_link ? esc_url_raw( $edit_link ) : '',
			);
		}

		return array(
			'exists' => false,
			'mode'   => 'local',
			'slug'   => $slug,
		);
	}

	/**
	 * Publish or create draft post according to the website's configured mode.
	 *
	 * @param int   $web_id    Website post ID.
	 * @param array $post_data Post payload (title, content, slug, status, categories, excerpt, seo_meta).
	 * @return array|WP_Error Normalized result (mode, post_id, status, permalink, edit_link).
	 */
	public function publish( $web_id, array $post_data, array $override = array() ) {
		$settings = $this->settings->get_settings( $web_id );
		$mode     = ! empty( $override['publish_mode'] ) ? sanitize_key( $override['publish_mode'] ) : ( $settings['publish_mode'] ?? 'local' );
		if ( ! in_array( $mode, SEO_Web_Blog_Settings::ALLOWED_MODES, true ) ) {
			$mode = 'local';
		}

		$clean_text = function ( $val ) {
			return trim( sanitize_text_field( html_entity_decode( wp_strip_all_tags( (string) $val ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		};

		$title    = $clean_text( $post_data['title'] ?? '' );
		$content  = $this->sanitize_gutenberg_content( (string) ( $post_data['content'] ?? '' ) );
		$seo_meta = ! empty( $post_data['seo_meta'] ) && is_array( $post_data['seo_meta'] ) ? $post_data['seo_meta'] : array();
		$focus_kw = $clean_text( $seo_meta['rank_math_focus_keyword'] ?? '' );
		$rm_title = $clean_text( $seo_meta['rank_math_title'] ?? '' );
		$rm_desc  = $clean_text( $seo_meta['rank_math_description'] ?? '' );

		if ( '' === $rm_title ) {
			$rm_title = $title;
		}

		$seo_meta_clean = array();
		if ( '' !== $rm_title ) {
			$seo_meta_clean['rank_math_title'] = $rm_title;
		}
		if ( '' !== $rm_desc ) {
			$seo_meta_clean['rank_math_description'] = $rm_desc;
		}
		if ( '' !== $focus_kw ) {
			$seo_meta_clean['rank_math_focus_keyword'] = $focus_kw;
		}
		$seo_meta = $seo_meta_clean;

		$slug_source = ! empty( $post_data['slug'] ) ? (string) $post_data['slug'] : ( '' !== $focus_kw ? $focus_kw : $title );
		$slug        = sanitize_title( $clean_text( $slug_source ) );
		$status      = in_array( $post_data['status'] ?? '', SEO_Web_Blog_Settings::ALLOWED_PUBLISH_STATUSES, true )
			? $post_data['status']
			: ( $settings['publish_status'] ?? 'draft' );
		$excerpt     = trim( sanitize_textarea_field( html_entity_decode( wp_strip_all_tags( (string) ( $post_data['excerpt'] ?? '' ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		$categories        = ! empty( $post_data['categories'] ) && is_array( $post_data['categories'] )
			? array_values( array_unique( array_filter( array_map( 'intval', $post_data['categories'] ) ) ) )
			: array();
		$category_warnings = array();

		if ( ! empty( $categories ) ) {
			$site_cats = $this->get_site_categories( $web_id, false, $override );
			if ( ! is_wp_error( $site_cats ) && is_array( $site_cats ) ) {
				$valid_ids = array();
				foreach ( $site_cats as $sc ) {
					$valid_ids[ (int) $sc['id'] ] = true;
				}
				$missing = array();
				$kept    = array();
				foreach ( $categories as $cid ) {
					if ( isset( $valid_ids[ $cid ] ) ) {
						$kept[] = $cid;
					} else {
						$missing[] = $cid;
					}
				}
				if ( ! empty( $missing ) ) {
					$category_warnings[] = sprintf(
						__( 'Cảnh báo: Chuyên mục ID [%s] không còn tồn tại trên site đích nên đã được bỏ qua (WordPress sẽ dùng chuyên mục mặc định nếu không còn chuyên mục hợp lệ nào).', 'seo-web' ),
						implode( ', ', $missing )
					);
				}
				$categories = $kept;
			}
		}

		$featured_media = max( 0, intval( $post_data['featured_media'] ?? 0 ) );

		if ( '' === $title || '' === trim( $content ) ) {
			return new WP_Error( 'empty_post', __( 'Tiêu đề hoặc nội dung bài viết đang trống.', 'seo-web' ) );
		}

		if ( 'rest_api' === $mode ) {
			$res = $this->publish_remote_rest( $web_id, $settings, compact( 'title', 'content', 'slug', 'status', 'excerpt', 'categories', 'seo_meta', 'featured_media' ), $override );
		} else {
			$res = $this->publish_local( compact( 'title', 'content', 'slug', 'status', 'excerpt', 'categories', 'seo_meta', 'featured_media' ) );
		}

		if ( is_wp_error( $res ) ) {
			return $res;
		}

		$res['category_warnings'] = $category_warnings;
		return $res;
	}

	/**
	 * Sanitize post HTML via wp_kses_post while preserving valid Gutenberg block delimiters & JSON attributes.
	 *
	 * Ensures dynamic/custom blocks such as wp:rank-math/faq-block keep valid titleWrapper/questions/visible
	 * attributes safely in both WP-Admin AJAX and unauthenticated WP-Cron / headless flows.
	 *
	 * @param string $raw_content Raw post HTML or Gutenberg block content.
	 * @return string
	 */
	public function sanitize_gutenberg_content( $raw_content ) {
		$raw_content = (string) $raw_content;
		if ( '' === trim( $raw_content ) ) {
			return '';
		}

		$tokens = array();
		$index  = 0;

		$tokenized = preg_replace_callback(
			'#<!--\s*(/?wp:[a-z0-9_-]+(?:/[a-z0-9_-]+)?)(?:\s+(\{.*?\}))?\s*(/?)-->#s',
			function ( $match ) use ( &$tokens, &$index ) {
				$block_tag   = (string) $match[1];
				$raw_json    = isset( $match[2] ) ? trim( (string) $match[2] ) : '';
				$self_close  = ! empty( $match[3] ) ? ' /' : '';
				$is_closing  = ( 0 === strpos( $block_tag, '/wp:' ) );
				$placeholder = '[[[SEO_WEB_WP_BLOCK_' . $index . ']]]';
				++$index;

				if ( $is_closing ) {
					$tokens[ $placeholder ] = '<!-- ' . $block_tag . ' -->';
					return $placeholder;
				}

				$attrs_part = '';
				if ( '' !== $raw_json ) {
					$decoded = json_decode( $raw_json, true );
					if ( is_array( $decoded ) ) {
						$clean_attrs = $this->sanitize_block_attr_values( $decoded );
						if ( function_exists( 'serialize_block_attributes' ) ) {
							$encoded = serialize_block_attributes( $clean_attrs );
						} else {
							$encoded = strtr(
								(string) wp_json_encode( $clean_attrs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
								array(
									'\\\\' => '\\u005c',
									'--'   => '\\u002d\\u002d',
									'<'    => '\\u003c',
									'>'    => '\\u003e',
									'&'    => '\\u0026',
									'\\"'  => '\\u0022',
								)
							);
						}
						$attrs_part = ' ' . $encoded;
					}
				}

				$tokens[ $placeholder ] = '<!-- ' . $block_tag . $attrs_part . $self_close . ' -->';
				return $placeholder;
			},
			$raw_content
		);

		$sanitized = wp_kses_post( (string) $tokenized );
		if ( ! empty( $tokens ) ) {
			$sanitized = strtr( $sanitized, $tokens );
		}

		return $sanitized;
	}

	/**
	 * Recursively sanitize Gutenberg attribute values while keeping booleans and integers intact.
	 *
	 * @param mixed $value Block attribute value or nested array.
	 * @return mixed
	 */
	private function sanitize_block_attr_values( $value ) {
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $k => $v ) {
				$clean_key         = is_string( $k ) ? sanitize_text_field( $k ) : $k;
				$out[ $clean_key ] = $this->sanitize_block_attr_values( $v );
			}
			return $out;
		}
		if ( is_string( $value ) ) {
			return wp_kses_post( $value );
		}
		return $value;
	}

	/**
	 * Build Rank Math Article (BlogPosting) Schema data matching Rank Math DB & REST format.
	 *
	 * @param string $headline      Clean decoded headline.
	 * @param string $description   Clean decoded meta description.
	 * @param string $focus_keyword Focus keyword.
	 * @param string $shortcode     Optional unique shortcode suffix.
	 * @return array
	 */
	public function build_blogposting_schema_payload( $headline, $description, $focus_keyword, $shortcode = '' ) {
		$shortcode = '' !== $shortcode ? $shortcode : 's-' . substr( md5( $headline . uniqid( '', true ) ), 0, 12 );
		return array(
			'@type'       => 'BlogPosting',
			'metadata'    => array(
				'title'       => 'Article',
				'type'        => 'template',
				'shortcode'   => $shortcode,
				'isPrimary'   => true,
				'name'        => $headline,
				'description' => $description,
			),
			'headline'    => $headline,
			'description' => $description,
			'keywords'    => $focus_keyword,
			'author'      => array(
				'@type' => 'Person',
				'name'  => '%name%',
			),
		);
	}

	/**
	 * Publish directly on the current WordPress site using wp_insert_post().
	 *
	 * @param array $data Normalized post data.
	 * @return array|WP_Error
	 */
	private function publish_local( array $data ) {
		$post_arr = array(
			'post_type'    => 'post',
			'post_title'   => $data['title'],
			'post_name'    => $data['slug'],
			'post_content' => $data['content'],
			'post_excerpt' => $data['excerpt'],
			'post_status'  => $data['status'],
		);

		$post_id = wp_insert_post( $post_arr, true );
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		if ( ! empty( $data['categories'] ) ) {
			wp_set_post_categories( $post_id, $data['categories'], false );
		}

		if ( ! empty( $data['featured_media'] ) && function_exists( 'set_post_thumbnail' ) ) {
			set_post_thumbnail( $post_id, intval( $data['featured_media'] ) );
		}

		foreach ( array( 'rank_math_title', 'rank_math_description', 'rank_math_focus_keyword' ) as $meta_key ) {
			if ( ! empty( $data['seo_meta'][ $meta_key ] ) ) {
				update_post_meta( $post_id, $meta_key, $data['seo_meta'][ $meta_key ] );
			}
		}

		$rm_headline = ! empty( $data['seo_meta']['rank_math_title'] ) ? $data['seo_meta']['rank_math_title'] : $data['title'];
		$rm_desc     = ! empty( $data['seo_meta']['rank_math_description'] ) ? $data['seo_meta']['rank_math_description'] : $data['excerpt'];
		$rm_kw       = ! empty( $data['seo_meta']['rank_math_focus_keyword'] ) ? $data['seo_meta']['rank_math_focus_keyword'] : '';
		$schema_data = $this->build_blogposting_schema_payload( $rm_headline, $rm_desc, $rm_kw );

		if ( function_exists( 'add_post_meta' ) ) {
			$schema_meta_id = add_post_meta( $post_id, 'rank_math_schema_BlogPosting', $schema_data );
			if ( $schema_meta_id && ! empty( $schema_data['metadata']['shortcode'] ) ) {
				update_post_meta( $post_id, 'rank_math_shortcode_schema_' . $schema_data['metadata']['shortcode'], (int) $schema_meta_id );
			}
		} else {
			update_post_meta( $post_id, 'rank_math_schema_BlogPosting', $schema_data );
		}

		$permalink = get_permalink( $post_id );
		$edit_link = get_edit_post_link( $post_id, 'raw' );

		return array(
			'mode'         => 'local',
			'post_id'      => (int) $post_id,
			'status'       => $data['status'],
			'permalink'    => $permalink ? esc_url_raw( $permalink ) : '',
			'edit_link'    => $edit_link ? esc_url_raw( $edit_link ) : '',
			'seo_warnings' => array(),
		);
	}

	/**
	 * Publish to a remote WordPress site via /wp-json/wp/v2/posts using Application Password.
	 *
	 * @param int   $web_id   Website ID.
	 * @param array $settings Website blog settings.
	 * @param array $data     Normalized post data.
	 * @return array|WP_Error
	 */
	private function publish_remote_rest( $web_id, array $settings, array $data, array $override = array() ) {
		$conn = $this->settings->resolve_connection_params( $web_id, $override );
		if ( is_wp_error( $conn ) ) {
			return $conn;
		}

		$site_url = $conn['site_url'];
		$username = trim( (string) ( $conn['remote_username'] ?? '' ) );
		$app_pw   = trim( (string) ( $conn['remote_app_password'] ?? '' ) );

		if ( '' === $username || '' === $app_pw ) {
			return new WP_Error( 'missing_rest_creds', __( 'Thiếu Username WordPress hoặc Application Password cho chế độ REST API.', 'seo-web' ) );
		}

		$payload = array(
			'title'   => $data['title'],
			'slug'    => $data['slug'],
			'content' => $data['content'],
			'excerpt' => $data['excerpt'],
			'status'  => $data['status'],
		);

		if ( ! empty( $data['categories'] ) ) {
			$payload['categories'] = $data['categories'];
		}

		if ( ! empty( $data['featured_media'] ) ) {
			$payload['featured_media'] = intval( $data['featured_media'] );
		}

		if ( ! empty( $data['seo_meta'] ) ) {
			$meta_clean = array();
			foreach ( array( 'rank_math_title', 'rank_math_description', 'rank_math_focus_keyword' ) as $mk ) {
				if ( ! empty( $data['seo_meta'][ $mk ] ) ) {
					$meta_clean[ $mk ] = sanitize_text_field( $data['seo_meta'][ $mk ] );
				}
			}
			if ( ! empty( $meta_clean ) ) {
				$payload['meta'] = $meta_clean;
			}
		}

		$response = wp_remote_post(
			$site_url . '/wp-json/wp/v2/posts',
			array(
				'timeout' => 20,
				'headers' => $this->settings->build_rest_auth_headers( $username, $app_pw, true ),
				'body'    => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( $code < 200 || $code >= 300 || empty( $body['id'] ) ) {
			return new WP_Error( 'rest_publish_failed', $this->settings->format_rest_error( $code, $body ) );
		}

		$post_id      = (int) $body['id'];
		$permalink    = ! empty( $body['link'] ) ? esc_url_raw( $body['link'] ) : '';
		$edit_link    = $conn['admin_url'] . '/post.php?post=' . $post_id . '&action=edit';
		$seo_warnings = array();
		$json_headers = $this->settings->build_rest_auth_headers( $username, $app_pw, true );

		// Push Rank Math Snippet Meta & Focus Keyword via /wp-json/rankmath/v1/updateMeta.
		$rm_meta_payload = array();
		foreach ( array( 'rank_math_title', 'rank_math_description', 'rank_math_focus_keyword' ) as $mk ) {
			if ( ! empty( $data['seo_meta'][ $mk ] ) ) {
				$rm_meta_payload[ $mk ] = $data['seo_meta'][ $mk ];
			}
		}
		if ( ! empty( $rm_meta_payload ) ) {
			$rm_meta_res = wp_remote_post(
				$site_url . '/wp-json/rankmath/v1/updateMeta',
				array(
					'timeout' => 15,
					'headers' => $json_headers,
					'body'    => wp_json_encode(
						array(
							'objectType' => 'post',
							'objectID'   => $post_id,
							'meta'       => $rm_meta_payload,
						)
					),
				)
			);
			if ( is_wp_error( $rm_meta_res ) ) {
				$seo_warnings[] = __( 'Rank Math updateMeta lỗi kết nối: ', 'seo-web' ) . $rm_meta_res->get_error_message();
			} else {
				$rm_code = (int) wp_remote_retrieve_response_code( $rm_meta_res );
				if ( $rm_code < 200 || $rm_code >= 300 ) {
					$rm_body        = json_decode( wp_remote_retrieve_body( $rm_meta_res ), true );
					$seo_warnings[] = __( 'Rank Math updateMeta chưa cập nhật được Snippet: ', 'seo-web' ) . $this->settings->format_rest_error( $rm_code, $rm_body );
				}
			}
		}

		// Push Rank Math Schema Article (BlogPosting) via /wp-json/rankmath/v1/updateSchemas.
		$rm_headline = ! empty( $rm_meta_payload['rank_math_title'] ) ? $rm_meta_payload['rank_math_title'] : $data['title'];
		$rm_desc     = ! empty( $rm_meta_payload['rank_math_description'] ) ? $rm_meta_payload['rank_math_description'] : $data['excerpt'];
		$rm_kw       = ! empty( $rm_meta_payload['rank_math_focus_keyword'] ) ? $rm_meta_payload['rank_math_focus_keyword'] : '';
		$schema_data = $this->build_blogposting_schema_payload( $rm_headline, $rm_desc, $rm_kw );

		$rm_schema_res = wp_remote_post(
			$site_url . '/wp-json/rankmath/v1/updateSchemas',
			array(
				'timeout' => 15,
				'headers' => $json_headers,
				'body'    => wp_json_encode(
					array(
						'objectType' => 'post',
						'objectID'   => $post_id,
						'schemas'    => array(
							'new-1' => $schema_data,
						),
					)
				),
			)
		);
		if ( is_wp_error( $rm_schema_res ) ) {
			$seo_warnings[] = __( 'Rank Math updateSchemas lỗi kết nối: ', 'seo-web' ) . $rm_schema_res->get_error_message();
		} else {
			$sc_code = (int) wp_remote_retrieve_response_code( $rm_schema_res );
			if ( $sc_code < 200 || $sc_code >= 300 ) {
				$sc_body        = json_decode( wp_remote_retrieve_body( $rm_schema_res ), true );
				$seo_warnings[] = __( 'Rank Math updateSchemas chưa gắn được Schema BlogPosting (kiểm tra module Schema & quyền onpage_snippet trên site đích): ', 'seo-web' ) . $this->settings->format_rest_error( $sc_code, $sc_body );
			}
		}

		return array(
			'mode'         => 'rest_api',
			'post_id'      => $post_id,
			'status'       => (string) ( $body['status'] ?? $data['status'] ),
			'permalink'    => $permalink,
			'edit_link'    => esc_url_raw( $edit_link ),
			'seo_warnings' => $seo_warnings,
		);
	}

	/**
	 * Upload an image file to the target site (local media library or remote WP REST API /wp/v2/media).
	 *
	 * @param int    $web_id    Website ID.
	 * @param string $file_path Local temporary file path.
	 * @param string $filename  Desired SEO filename.
	 * @param string $mime_type MIME type (image/jpeg, image/png, image/webp).
	 * @param string $alt_text  SEO alt text.
	 * @param array  $override  Optional unsaved form overrides.
	 * @return array|WP_Error { id: int, url: string }
	 */
	public function upload_media( $web_id, $file_path, $filename, $mime_type, $alt_text = '', array $override = array() ) {
		if ( ! file_exists( $file_path ) ) {
			return new WP_Error( 'missing_temp_file', __( 'Không tìm thấy file ảnh tạm để upload.', 'seo-web' ) );
		}

		$settings = $this->settings->get_settings( $web_id );
		$mode     = ! empty( $override['publish_mode'] ) ? sanitize_key( $override['publish_mode'] ) : ( $settings['publish_mode'] ?? 'local' );
		if ( ! in_array( $mode, SEO_Web_Blog_Settings::ALLOWED_MODES, true ) ) {
			$mode = 'local';
		}

		$clean_alt  = sanitize_text_field( (string) $alt_text );
		$clean_name = sanitize_file_name( (string) $filename );
		if ( '' === $clean_name ) {
			$clean_name = 'seo-image.jpg';
		}

		if ( 'rest_api' === $mode ) {
			$conn = $this->settings->resolve_connection_params( $web_id, $override );
			if ( is_wp_error( $conn ) ) {
				return $conn;
			}
			$site_url = $conn['site_url'];
			$username = trim( (string) ( $conn['remote_username'] ?? '' ) );
			$app_pw   = trim( (string) ( $conn['remote_app_password'] ?? '' ) );
			if ( '' === $username || '' === $app_pw ) {
				return new WP_Error( 'missing_rest_creds', __( 'Thiếu credentials REST API để upload ảnh.', 'seo-web' ) );
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$binary = file_get_contents( $file_path );
			if ( false === $binary || '' === $binary ) {
				return new WP_Error( 'read_image_failed', __( 'Không đọc được dữ liệu file ảnh tạm.', 'seo-web' ) );
			}

			$headers                        = $this->settings->build_rest_auth_headers( $username, $app_pw, false );
			$headers['Content-Type']        = $mime_type;
			$headers['Content-Disposition'] = 'attachment; filename="' . $clean_name . '"';

			$res = wp_remote_post(
				$site_url . '/wp-json/wp/v2/media',
				array(
					'timeout' => 45,
					'headers' => $headers,
					'body'    => $binary,
				)
			);

			if ( is_wp_error( $res ) ) {
				return $res;
			}

			$code = (int) wp_remote_retrieve_response_code( $res );
			$body = json_decode( wp_remote_retrieve_body( $res ), true );
			if ( $code < 200 || $code >= 300 || empty( $body['id'] ) ) {
				return new WP_Error( 'rest_media_failed', $this->settings->format_rest_error( $code, $body ) );
			}

			$media_id   = (int) $body['id'];
			$source_url = ! empty( $body['source_url'] ) ? esc_url_raw( (string) $body['source_url'] ) : '';

			if ( '' !== $clean_alt ) {
				wp_remote_post(
					$site_url . '/wp-json/wp/v2/media/' . $media_id,
					array(
						'timeout' => 15,
						'headers' => $this->settings->build_rest_auth_headers( $username, $app_pw, true ),
						'body'    => wp_json_encode(
							array(
								'alt_text' => $clean_alt,
								'title'    => $clean_alt,
							)
						),
					)
				);
			}

			return array(
				'id'  => $media_id,
				'url' => $source_url,
			);
		}

		// Local mode via media_handle_sideload.
		if ( ! function_exists( 'media_handle_sideload' ) && defined( 'ABSPATH' ) ) {
			if ( file_exists( ABSPATH . 'wp-admin/includes/file.php' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			if ( file_exists( ABSPATH . 'wp-admin/includes/media.php' ) ) {
				require_once ABSPATH . 'wp-admin/includes/media.php';
			}
			if ( file_exists( ABSPATH . 'wp-admin/includes/image.php' ) ) {
				require_once ABSPATH . 'wp-admin/includes/image.php';
			}
		}

		if ( ! function_exists( 'media_handle_sideload' ) ) {
			return new WP_Error( 'missing_media_sideload', __( 'Hàm media_handle_sideload() không khả dụng.', 'seo-web' ) );
		}

		$att_id = media_handle_sideload(
			array(
				'name'     => $clean_name,
				'tmp_name' => $file_path,
			),
			0,
			$clean_alt
		);

		if ( is_wp_error( $att_id ) ) {
			return $att_id;
		}

		if ( '' !== $clean_alt ) {
			update_post_meta( $att_id, '_wp_attachment_image_alt', $clean_alt );
		}

		$url = function_exists( 'wp_get_attachment_url' ) ? wp_get_attachment_url( $att_id ) : '';
		return array(
			'id'  => (int) $att_id,
			'url' => $url ? esc_url_raw( $url ) : '',
		);
	}
}
