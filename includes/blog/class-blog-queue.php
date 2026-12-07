<?php
/**
 * Blog Queue Repository & AJAX CRUD (Independent Custom Table).
 *
 * @package SEO_Web
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages persistent Blog Queue items per web_id without creating WP posts automatically.
 */
class SEO_Web_Blog_Queue {

	/**
	 * Database schema version option key.
	 *
	 * @var string
	 */
	const DB_VERSION_OPTION = 'seo_web_blog_queue_db_version';
	const DB_VERSION        = '1.3.0';

	/**
	 * Allowed queue statuses.
	 *
	 * @var string[]
	 */
	const ALLOWED_STATUSES = array( 'idea', 'writing', 'wp_draft', 'published' );

	/**
	 * Allowed priorities.
	 *
	 * @var string[]
	 */
	const ALLOWED_PRIORITIES = array( 'high', 'medium', 'low' );

	/**
	 * Full table name.
	 *
	 * @return string
	 */
	public static function get_table_name() {
		global $wpdb;
		return $wpdb->prefix . 'seo_web_blog_queue';
	}

	/**
	 * Create or upgrade the blog queue table.
	 *
	 * @return void
	 */
	public static function create_table() {
		global $wpdb;

		$table_name      = self::get_table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			web_id bigint(20) unsigned NOT NULL,
			queue_key char(32) NOT NULL,
			title varchar(255) NOT NULL,
			focus_keyword varchar(255) NOT NULL DEFAULT '',
			secondary_keywords text NOT NULL,
			search_intent varchar(120) NOT NULL DEFAULT '',
			topic_cluster varchar(150) NOT NULL DEFAULT '',
			content_type varchar(80) NOT NULL DEFAULT '',
			blog_type varchar(64) NOT NULL DEFAULT 'auto',
			related_landing_page text NOT NULL,
			notes text NOT NULL,
			priority varchar(16) NOT NULL DEFAULT 'medium',
			status varchar(24) NOT NULL DEFAULT 'idea',
			scheduled_at varchar(32) NOT NULL DEFAULT '',
			wp_post_id bigint(20) unsigned NOT NULL DEFAULT 0,
			wp_post_url text NOT NULL,
			category_ids text NOT NULL,
			category_names text NOT NULL,
			meta_description text NOT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY queue_key (queue_key),
			KEY web_status (web_id, status),
			KEY web_priority (web_id, priority)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
	}

	/**
	 * Ensure table exists even without re-activating plugin.
	 *
	 * @return void
	 */
	public function maybe_install_table() {
		if ( self::DB_VERSION !== get_option( self::DB_VERSION_OPTION ) ) {
			self::create_table();
		}
	}

	/**
	 * Dual-mode publisher (used for destination slug checks).
	 *
	 * @var SEO_Web_Blog_Publisher|null
	 */
	private $publisher;

	/**
	 * Constructor.
	 *
	 * @param SEO_Web_Blog_Publisher|null $publisher Publisher instance.
	 */
	public function __construct( SEO_Web_Blog_Publisher $publisher = null ) {
		$this->publisher = $publisher;

		add_action( 'wp_ajax_seo_web_blog_queue_list', array( $this, 'ajax_list' ) );
		add_action( 'wp_ajax_seo_web_blog_queue_add', array( $this, 'ajax_add' ) );
		add_action( 'wp_ajax_seo_web_blog_queue_update', array( $this, 'ajax_update' ) );
		add_action( 'wp_ajax_seo_web_blog_queue_delete', array( $this, 'ajax_delete' ) );
	}

	/**
	 * Decode HTML entities cleanly to plain text (e.g. &amp; -> &) while sanitizing unsafe tags.
	 *
	 * @param string $text Raw input text.
	 * @return string
	 */
	public static function clean_plain_text( $text ) {
		$stripped = wp_strip_all_tags( (string) $text );
		$decoded  = html_entity_decode( $stripped, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( sanitize_text_field( $decoded ) );
	}

	/**
	 * Check if an item with the same normalized slug (100% by Focus Keyword, fallback Title) already exists in Blog Queue.
	 *
	 * @param int    $web_id         Website ID.
	 * @param string $slug_or_source Raw slug or keyword/title source.
	 * @return array|null Matching row summary (id, title, focus_keyword, status, slug) or null.
	 */
	public function find_duplicate_slug_in_queue( $web_id, $slug_or_source ) {
		global $wpdb;

		$target_slug = sanitize_title( (string) $slug_or_source );
		if ( '' === $target_slug ) {
			return null;
		}

		$this->maybe_install_table();
		$table = self::get_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT id, title, focus_keyword, status FROM {$table} WHERE web_id = %d", intval( $web_id ) ),
			ARRAY_A
		);

		if ( ! is_array( $rows ) ) {
			return null;
		}

		foreach ( $rows as $row ) {
			$src = '' !== trim( (string) ( $row['focus_keyword'] ?? '' ) ) ? (string) $row['focus_keyword'] : (string) ( $row['title'] ?? '' );
			if ( sanitize_title( $src ) === $target_slug ) {
				$row['slug'] = $target_slug;
				return $row;
			}
		}

		return null;
	}

	/**
	 * Build deterministic queue_key to prevent duplicate ideas/keywords per website.
	 *
	 * @param int    $web_id        Website ID.
	 * @param string $focus_keyword Focus keyword.
	 * @param string $title         Fallback title if keyword is empty.
	 * @return string
	 */
	public function build_queue_key( $web_id, $focus_keyword, $title = '' ) {
		$basis = '' !== trim( (string) $focus_keyword ) ? $focus_keyword : $title;
		$norm  = function_exists( 'mb_strtolower' ) ? mb_strtolower( trim( (string) $basis ), 'UTF-8' ) : strtolower( trim( (string) $basis ) );
		return md5( intval( $web_id ) . '|' . $norm );
	}

	/**
	 * List queue items for a website with optional filters.
	 *
	 * @param int   $web_id  Website post ID.
	 * @param array $filters Optional status, search, sort.
	 * @return array[]
	 */
	public function get_items( $web_id, array $filters = array() ) {
		global $wpdb;

		$this->maybe_install_table();
		$table  = self::get_table_name();
		$web_id = intval( $web_id );

		$where  = array( 'web_id = %d' );
		$params = array( $web_id );

		if ( ! empty( $filters['status'] ) && 'all' !== $filters['status'] && in_array( $filters['status'], self::ALLOWED_STATUSES, true ) ) {
			$where[]  = 'status = %s';
			$params[] = $filters['status'];
		}

		if ( ! empty( $filters['search'] ) ) {
			$like     = '%' . $wpdb->esc_like( sanitize_text_field( $filters['search'] ) ) . '%';
			$where[]  = '(title LIKE %s OR focus_keyword LIKE %s OR topic_cluster LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		$order_by = "FIELD(priority, 'high', 'medium', 'low'), id DESC";
		if ( ! empty( $filters['sort'] ) && 'scheduled' === $filters['sort'] ) {
			$order_by = "CASE WHEN scheduled_at = '' THEN 1 ELSE 0 END, scheduled_at ASC, id DESC";
		}

		$sql = "SELECT * FROM {$table} WHERE " . implode( ' AND ', $where ) . " ORDER BY {$order_by}";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A );

		if ( empty( $rows ) ) {
			return array();
		}

		$formatted = array();
		foreach ( $rows as $row ) {
			$formatted[] = $this->format_row( $row );
		}
		return $formatted;
	}

	/**
	 * Fetch a single queue item by ID.
	 *
	 * @param int $item_id Row ID.
	 * @return array|null
	 */
	public function get_item( $item_id ) {
		global $wpdb;

		$this->maybe_install_table();
		$table = self::get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", intval( $item_id ) ), ARRAY_A );
		return $row ? $this->format_row( $row ) : null;
	}

	/**
	 * Add a new item to Blog Queue (does NOT create a WordPress post).
	 *
	 * @param int   $web_id Website post ID.
	 * @param array $data   Sanitized input data.
	 * @return array|WP_Error
	 */
	public function add_item( $web_id, array $data ) {
		global $wpdb;

		$this->maybe_install_table();
		$web_id        = intval( $web_id );
		$title         = self::clean_plain_text( $data['title'] ?? '' );
		$focus_keyword = self::clean_plain_text( $data['focus_keyword'] ?? '' );

		if ( '' === $title && '' === $focus_keyword ) {
			return new WP_Error( 'missing_title', __( 'Vui lòng nhập Tiêu đề dự kiến hoặc Focus Keyword.', 'seo-web' ) );
		}
		if ( '' === $title ) {
			$title = $focus_keyword;
		}

		$queue_key = $this->build_queue_key( $web_id, $focus_keyword, $title );
		$table     = self::get_table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$existing_id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE queue_key = %s LIMIT 1", $queue_key ) );
		if ( $existing_id ) {
			return new WP_Error( 'duplicate_queue_item', __( 'Chủ đề / Focus Keyword này đã tồn tại trong Blog Queue của website.', 'seo-web' ) );
		}

		$slug_source = ! empty( $data['slug'] ) ? $data['slug'] : ( '' !== $focus_keyword ? $focus_keyword : $title );
		$dup_slug    = $this->find_duplicate_slug_in_queue( $web_id, $slug_source );
		if ( $dup_slug ) {
			return new WP_Error(
				'duplicate_queue_slug',
				sprintf(
					__( 'Bài viết có slug "%1$s" đã tồn tại trong Blog Queue ("%2$s" — trạng thái: %3$s).', 'seo-web' ),
					$dup_slug['slug'],
					$dup_slug['title'],
					$dup_slug['status']
				)
			);
		}

		$priority  = in_array( $data['priority'] ?? '', self::ALLOWED_PRIORITIES, true ) ? $data['priority'] : 'medium';
		$status    = in_array( $data['status'] ?? '', self::ALLOWED_STATUSES, true ) ? $data['status'] : 'idea';
		$blog_type = self::sanitize_blog_type( $data['blog_type'] ?? 'auto' );
		$now       = current_time( 'mysql' );

		$cat_ids = array();
		if ( ! empty( $data['category_ids'] ) && is_array( $data['category_ids'] ) ) {
			$cat_ids = array_values( array_unique( array_filter( array_map( 'intval', $data['category_ids'] ) ) ) );
		}
		$cat_names = array();
		if ( ! empty( $data['category_names'] ) && is_array( $data['category_names'] ) ) {
			$cat_names = array_values( array_filter( array_map( 'sanitize_text_field', $data['category_names'] ) ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			$table,
			array(
				'web_id'               => $web_id,
				'queue_key'            => $queue_key,
				'title'                => $title,
				'focus_keyword'        => $focus_keyword,
				'secondary_keywords'   => sanitize_textarea_field( $data['secondary_keywords'] ?? '' ),
				'search_intent'        => sanitize_text_field( $data['search_intent'] ?? '' ),
				'topic_cluster'        => sanitize_text_field( $data['topic_cluster'] ?? '' ),
				'content_type'         => ! empty( $data['content_type'] ) ? sanitize_text_field( $data['content_type'] ) : 'blog',
				'blog_type'            => $blog_type,
				'related_landing_page' => esc_url_raw( $data['related_landing_page'] ?? '' ),
				'notes'                => sanitize_textarea_field( $data['notes'] ?? '' ),
				'priority'             => $priority,
				'status'               => $status,
				'scheduled_at'         => sanitize_text_field( $data['scheduled_at'] ?? '' ),
				'wp_post_id'           => max( 0, intval( $data['wp_post_id'] ?? 0 ) ),
				'wp_post_url'          => esc_url_raw( $data['wp_post_url'] ?? '' ),
				'category_ids'         => wp_json_encode( $cat_ids ),
				'category_names'       => wp_json_encode( $cat_names ),
				'meta_description'     => self::clean_plain_text( $data['meta_description'] ?? '' ),
				'created_at'           => $now,
				'updated_at'           => $now,
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", intval( $wpdb->insert_id ) ), ARRAY_A );
		return $this->format_row( $row );
	}

	/**
	 * Update an existing Blog Queue item.
	 *
	 * @param int   $item_id Row ID.
	 * @param array $data    Updated fields.
	 * @return array|WP_Error
	 */
	public function update_item( $item_id, array $data ) {
		global $wpdb;

		$this->maybe_install_table();
		$table   = self::get_table_name();
		$item_id = intval( $item_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", $item_id ), ARRAY_A );
		if ( ! $row ) {
			return new WP_Error( 'not_found', __( 'Không tìm thấy bài viết trong Blog Queue.', 'seo-web' ) );
		}

		$update  = array( 'updated_at' => current_time( 'mysql' ) );
		$formats = array( '%s' );

		$text_fields = array( 'title', 'focus_keyword', 'search_intent', 'topic_cluster', 'content_type', 'scheduled_at' );
		foreach ( $text_fields as $f ) {
			if ( array_key_exists( $f, $data ) ) {
				$update[ $f ] = sanitize_text_field( (string) $data[ $f ] );
				$formats[]    = '%s';
			}
		}

		if ( array_key_exists( 'secondary_keywords', $data ) ) {
			$update['secondary_keywords'] = sanitize_textarea_field( (string) $data['secondary_keywords'] );
			$formats[]                    = '%s';
		}
		if ( array_key_exists( 'notes', $data ) ) {
			$update['notes'] = sanitize_textarea_field( (string) $data['notes'] );
			$formats[]       = '%s';
		}
		if ( array_key_exists( 'related_landing_page', $data ) ) {
			$update['related_landing_page'] = esc_url_raw( (string) $data['related_landing_page'] );
			$formats[]                      = '%s';
		}
		if ( array_key_exists( 'priority', $data ) && in_array( $data['priority'], self::ALLOWED_PRIORITIES, true ) ) {
			$update['priority'] = $data['priority'];
			$formats[]          = '%s';
		}
		if ( array_key_exists( 'status', $data ) && in_array( $data['status'], self::ALLOWED_STATUSES, true ) ) {
			$update['status'] = $data['status'];
			$formats[]        = '%s';
		}
		if ( array_key_exists( 'wp_post_id', $data ) ) {
			$pid                  = max( 0, intval( $data['wp_post_id'] ) );
			$update['wp_post_id'] = $pid;
			$formats[]            = '%d';
			if ( $pid > 0 && empty( $data['wp_post_url'] ) ) {
				$permalink             = get_permalink( $pid );
				$update['wp_post_url'] = $permalink ? esc_url_raw( $permalink ) : '';
				$formats[]             = '%s';
			}
		}
		if ( array_key_exists( 'wp_post_url', $data ) ) {
			$update['wp_post_url'] = esc_url_raw( (string) $data['wp_post_url'] );
			$formats[]             = '%s';
		}
		if ( array_key_exists( 'category_ids', $data ) && is_array( $data['category_ids'] ) ) {
			$cids                   = array_values( array_unique( array_filter( array_map( 'intval', $data['category_ids'] ) ) ) );
			$update['category_ids'] = wp_json_encode( $cids );
			$formats[]              = '%s';
		}
		if ( array_key_exists( 'category_names', $data ) && is_array( $data['category_names'] ) ) {
			$cnames                   = array_values( array_filter( array_map( 'sanitize_text_field', $data['category_names'] ) ) );
			$update['category_names'] = wp_json_encode( $cnames );
			$formats[]                = '%s';
		}
		if ( array_key_exists( 'meta_description', $data ) ) {
			$update['meta_description'] = self::clean_plain_text( $data['meta_description'] );
			$formats[]                  = '%s';
		}
		if ( array_key_exists( 'blog_type', $data ) ) {
			$update['blog_type'] = self::sanitize_blog_type( $data['blog_type'] );
			$formats[]           = '%s';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update( $table, $update, array( 'id' => $item_id ), $formats, array( '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", $item_id ), ARRAY_A );
		return $this->format_row( $updated );
	}

	/**
	 * Delete an item from Blog Queue.
	 *
	 * @param int $item_id Row ID.
	 * @return bool|WP_Error
	 */
	public function delete_item( $item_id ) {
		global $wpdb;

		$this->maybe_install_table();
		$table = self::get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$deleted = $wpdb->delete( $table, array( 'id' => intval( $item_id ) ), array( '%d' ) );
		if ( false === $deleted || 0 === $deleted ) {
			return new WP_Error( 'delete_failed', __( 'Không tìm thấy hoặc không thể xóa mục này.', 'seo-web' ) );
		}
		return true;
	}

	/**
	 * Format DB row for JSON/UI consumption.
	 *
	 * @param array $row Raw DB row.
	 * @return array
	 */
	private function format_row( array $row ) {
		$wp_post_id = (int) ( $row['wp_post_id'] ?? 0 );
		$edit_url   = ( $wp_post_id > 0 && function_exists( 'get_edit_post_link' ) ) ? (string) get_edit_post_link( $wp_post_id, 'raw' ) : '';
		$cat_ids    = ! empty( $row['category_ids'] ) ? json_decode( (string) $row['category_ids'], true ) : array();
		$cat_names  = ! empty( $row['category_names'] ) ? json_decode( (string) $row['category_names'], true ) : array();
		$blog_type  = self::sanitize_blog_type( $row['blog_type'] ?? 'auto' );
		$bt_def     = class_exists( 'SEO_Web_Blog_Settings' ) && method_exists( 'SEO_Web_Blog_Settings', 'get_skill_blog_type_definition' )
			? SEO_Web_Blog_Settings::get_skill_blog_type_definition( $blog_type )
			: array( 'label' => $blog_type );

		return array(
			'id'                   => (int) $row['id'],
			'web_id'               => (int) $row['web_id'],
			'queue_key'            => (string) $row['queue_key'],
			'title'                => self::clean_plain_text( $row['title'] ),
			'focus_keyword'        => self::clean_plain_text( $row['focus_keyword'] ),
			'secondary_keywords'   => (string) $row['secondary_keywords'],
			'search_intent'        => (string) $row['search_intent'],
			'topic_cluster'        => (string) $row['topic_cluster'],
			'content_type'         => (string) $row['content_type'],
			'blog_type'            => $blog_type,
			'blog_type_label'      => (string) ( $bt_def['label'] ?? $blog_type ),
			'related_landing_page' => (string) $row['related_landing_page'],
			'notes'                => (string) $row['notes'],
			'priority'             => (string) $row['priority'],
			'status'               => (string) $row['status'],
			'scheduled_at'         => (string) $row['scheduled_at'],
			'wp_post_id'           => $wp_post_id,
			'wp_post_url'          => (string) $row['wp_post_url'],
			'wp_edit_url'          => $edit_url,
			'category_ids'         => is_array( $cat_ids ) ? array_values( array_map( 'intval', $cat_ids ) ) : array(),
			'category_names'       => is_array( $cat_names ) ? array_values( array_map( 'sanitize_text_field', $cat_names ) ) : array(),
			'meta_description'     => self::clean_plain_text( $row['meta_description'] ?? '' ),
			'created_at'           => (string) $row['created_at'],
			'updated_at'           => (string) $row['updated_at'],
		);
	}

	/**
	 * Validate and sanitize blog_type against SKILL.md Section 7 types.
	 *
	 * @param string $blog_type Raw blog type slug.
	 * @return string
	 */
	public static function sanitize_blog_type( $blog_type ) {
		$slug = sanitize_key( (string) $blog_type );
		if ( '' === $slug ) {
			return 'auto';
		}
		if ( class_exists( 'SEO_Web_Blog_Settings' ) && method_exists( 'SEO_Web_Blog_Settings', 'get_skill_blog_types' ) ) {
			$allowed = SEO_Web_Blog_Settings::get_skill_blog_types();
			return isset( $allowed[ $slug ] ) ? $slug : 'auto';
		}
		return $slug;
	}

	/**
	 * Verify AJAX nonce and manage_options capability.
	 *
	 * @return void
	 */
	private function authorize_ajax() {
		check_ajax_referer( 'seo_web_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Bạn không có đủ quyền thực hiện thao tác này.', 'seo-web' ) ), 403 );
		}
	}

	public function ajax_list() {
		$this->authorize_ajax();
		$web_id = isset( $_POST['web_id'] ) ? intval( $_POST['web_id'] ) : 0;
		if ( ! $web_id ) {
			wp_send_json_error( array( 'message' => __( 'Thiếu web_id hợp lệ.', 'seo-web' ) ) );
		}
		$filters = array(
			'status' => isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : 'all',
			'search' => isset( $_POST['search'] ) ? sanitize_text_field( wp_unslash( $_POST['search'] ) ) : '',
			'sort'   => isset( $_POST['sort'] ) ? sanitize_key( wp_unslash( $_POST['sort'] ) ) : 'priority',
		);
		wp_send_json_success( array( 'items' => $this->get_items( $web_id, $filters ) ) );
	}

	public function ajax_add() {
		$this->authorize_ajax();
		$web_id = isset( $_POST['web_id'] ) ? intval( $_POST['web_id'] ) : 0;
		if ( ! $web_id || SEO_Web_CPT_Web::POST_TYPE !== get_post_type( $web_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Website được chọn không hợp lệ.', 'seo-web' ) ) );
		}

		$raw_data      = wp_unslash( $_POST );
		$title         = self::clean_plain_text( $raw_data['title'] ?? '' );
		$focus_keyword = self::clean_plain_text( $raw_data['focus_keyword'] ?? '' );
		$slug_source   = ! empty( $raw_data['slug'] ) ? (string) $raw_data['slug'] : ( '' !== $focus_keyword ? $focus_keyword : $title );

		$dup_queue = $this->find_duplicate_slug_in_queue( $web_id, $slug_source );
		if ( $dup_queue ) {
			wp_send_json_error(
				array(
					'message' => sprintf(
						__( 'Cảnh báo trùng lặp: Slug "%1$s" đã có trong Blog Queue ("%2$s" — trạng thái: %3$s).', 'seo-web' ),
						$dup_queue['slug'],
						$dup_queue['title'],
						$dup_queue['status']
					),
				)
			);
		}

		$publisher  = $this->publisher ? $this->publisher : new SEO_Web_Blog_Publisher();
		$slug_check = $publisher->check_post_slug_exists( $web_id, $slug_source, $raw_data );
		if ( is_wp_error( $slug_check ) ) {
			wp_send_json_error( array( 'message' => $slug_check->get_error_message() ) );
		}
		if ( ! empty( $slug_check['exists'] ) ) {
			$ref_link = ! empty( $slug_check['edit_link'] ) ? $slug_check['edit_link'] : ( $slug_check['permalink'] ?? '' );
			wp_send_json_error(
				array(
					'existing' => $slug_check,
					'message'  => sprintf(
						__( 'Cảnh báo trùng lặp: Bài viết có slug "%1$s" đã tồn tại trên website đích (Post #%2$d — trạng thái: %3$s%4$s).', 'seo-web' ),
						$slug_check['slug'],
						intval( $slug_check['post_id'] ?? 0 ),
						$slug_check['status'] ?? 'publish',
						'' !== $ref_link ? ' — Link: ' . $ref_link : ''
					),
				)
			);
		}

		if ( ! empty( $raw_data['category_ids'] ) && is_array( $raw_data['category_ids'] ) && empty( $raw_data['category_names'] ) ) {
			$selected_ids = array_values( array_unique( array_filter( array_map( 'intval', $raw_data['category_ids'] ) ) ) );
			$site_cats    = $publisher->get_site_categories( $web_id, false, $raw_data );
			if ( ! is_wp_error( $site_cats ) && is_array( $site_cats ) ) {
				$name_map = array();
				foreach ( $site_cats as $sc ) {
					$name_map[ (int) $sc['id'] ] = (string) ( $sc['label_path'] ?? $sc['name'] );
				}
				$resolved_names = array();
				foreach ( $selected_ids as $sid ) {
					if ( isset( $name_map[ $sid ] ) ) {
						$resolved_names[] = $name_map[ $sid ];
					}
				}
				$raw_data['category_names'] = $resolved_names;
			}
		}

		$result = $this->add_item( $web_id, $raw_data );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		wp_send_json_success( array( 'item' => $result, 'message' => __( 'Đã thêm bài viết vào Blog Queue.', 'seo-web' ) ) );
	}

	public function ajax_update() {
		$this->authorize_ajax();
		$item_id = isset( $_POST['item_id'] ) ? intval( $_POST['item_id'] ) : 0;
		$result  = $this->update_item( $item_id, wp_unslash( $_POST ) );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		wp_send_json_success( array( 'item' => $result, 'message' => __( 'Đã cập nhật mục trong Blog Queue.', 'seo-web' ) ) );
	}

	public function ajax_delete() {
		$this->authorize_ajax();
		$item_id = isset( $_POST['item_id'] ) ? intval( $_POST['item_id'] ) : 0;
		$result  = $this->delete_item( $item_id );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
		wp_send_json_success( array( 'message' => __( 'Đã xóa bài viết khỏi Blog Queue.', 'seo-web' ) ) );
	}
}
