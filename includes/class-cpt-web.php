<?php
/**
 * Custom Post Type 'web' and its Meta Boxes.
 *
 * @package SEO_Web
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the 'web' CPT, meta boxes, and admin columns.
 */
class SEO_Web_CPT_Web {

	/**
	 * Post type slug.
	 *
	 * @var string
	 */
	const POST_TYPE = 'web';

	/**
	 * Meta box nonce action and field name.
	 *
	 * @var string
	 */
	const NONCE_ACTION = 'seo_web_save_meta';
	const NONCE_NAME   = 'seo_web_meta_nonce';

	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'init', array( $this, 'register_post_type' ) );
		add_action( 'add_meta_boxes', array( $this, 'register_meta_boxes' ) );
		add_action( 'save_post_' . self::POST_TYPE, array( $this, 'save_meta_boxes' ) );
		add_filter( 'manage_' . self::POST_TYPE . '_posts_columns', array( $this, 'define_columns' ) );
		add_action( 'manage_' . self::POST_TYPE . '_posts_custom_column', array( $this, 'render_column' ), 10, 2 );
		add_filter( 'post_row_actions', array( $this, 'add_row_actions' ), 10, 2 );
	}

	/**
	 * Register the 'web' custom post type.
	 *
	 * @return void
	 */
	public function register_post_type() {
		$labels = array(
			'name'               => _x( 'Danh sách Website', 'post type general name', 'seo-web' ),
			'singular_name'      => _x( 'Website', 'post type singular name', 'seo-web' ),
			'menu_name'          => _x( 'SEO Web', 'admin menu', 'seo-web' ),
			'name_admin_bar'     => _x( 'Website', 'add new on admin bar', 'seo-web' ),
			'add_new'            => _x( 'Thêm mới', 'website', 'seo-web' ),
			'add_new_item'       => __( 'Thêm Website mới', 'seo-web' ),
			'new_item'           => __( 'Website mới', 'seo-web' ),
			'edit_item'          => __( 'Chỉnh sửa Website', 'seo-web' ),
			'view_item'          => __( 'Xem Website', 'seo-web' ),
			'all_items'          => __( 'Tất cả Website', 'seo-web' ),
			'search_items'       => __( 'Tìm kiếm Website', 'seo-web' ),
			'not_found'          => __( 'Không tìm thấy website nào.', 'seo-web' ),
			'not_found_in_trash' => __( 'Không có website nào trong Thùng rác.', 'seo-web' ),
		);

		$args = array(
			'labels'              => $labels,
			'public'              => false,
			'exclude_from_search' => true,
			'publicly_queryable'  => false,
			'show_ui'             => true,
			'show_in_menu'        => true,
			'menu_position'       => 26,
			'menu_icon'           => 'dashicons-analytics',
			'capability_type'     => 'post',
			'map_meta_cap'        => true,
			'hierarchical'        => false,
			'supports'            => array( 'title' ),
			'has_archive'         => false,
			'rewrite'             => false,
			'show_in_rest'        => false,
		);

		register_post_type( self::POST_TYPE, $args );
	}

	/**
	 * Register meta boxes for the 'web' post type.
	 *
	 * @return void
	 */
	public function register_meta_boxes() {
		add_meta_box(
			'seo_web_details',
			__( 'Cấu hình SEO & Thuộc tính Website', 'seo-web' ),
			array( $this, 'render_meta_box' ),
			self::POST_TYPE,
			'normal',
			'high'
		);
	}

	/**
	 * Render meta box fields.
	 *
	 * @param WP_Post $post Current post object.
	 * @return void
	 */
	public function render_meta_box( $post ) {
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME );

		$site_url        = get_post_meta( $post->ID, '_seo_web_url', true );
		$gsc_property    = get_post_meta( $post->ID, '_seo_web_gsc_property', true );
		$ga4_property_id = get_post_meta( $post->ID, '_seo_web_ga4_property_id', true );
		$status          = get_post_meta( $post->ID, '_seo_web_status', true );
		$notes           = get_post_meta( $post->ID, '_seo_web_notes', true );

		if ( empty( $status ) ) {
			$status = 'active';
		}

		$analytics_url = admin_url( 'admin.php?page=seo-web-analytics&web_id=' . intval( $post->ID ) );
		?>
		<div class="seo-web-metabox-wrap">
			<?php if ( 'auto-draft' !== $post->post_status && current_user_can( 'manage_options' ) ) : ?>
				<div class="seo-web-metabox-header">
					<span class="seo-web-metabox-header__label">
						<?php esc_html_e( 'Chi tiết SEO & Theo dõi Website', 'seo-web' ); ?>
					</span>
					<a href="<?php echo esc_url( $analytics_url ); ?>" class="button button-secondary">
						<?php esc_html_e( 'Xem Phân tích', 'seo-web' ); ?>
					</a>
				</div>
			<?php endif; ?>

			<div class="seo-web-metabox">
			<div class="seo-web-field-row">
				<label for="seo_web_url"><?php esc_html_e( 'URL Website', 'seo-web' ); ?></label>
				<input type="url" id="seo_web_url" name="seo_web_url" class="regular-text"
					value="<?php echo esc_attr( $site_url ); ?>"
					placeholder="https://example.com" />
				<p class="description"><?php esc_html_e( 'Địa chỉ URL chính thức (canonical) của website.', 'seo-web' ); ?></p>
			</div>

			<div class="seo-web-field-row">
				<label for="seo_web_gsc_property"><?php esc_html_e( 'Google Search Console Property', 'seo-web' ); ?></label>
				<input type="text" id="seo_web_gsc_property" name="seo_web_gsc_property" class="regular-text"
					value="<?php echo esc_attr( $gsc_property ); ?>"
					placeholder="sc-domain:example.com" />
				<p class="description"><?php esc_html_e( 'Nhập sc-domain:example.com hoặc tiền tố URL đầy đủ (https://example.com/).', 'seo-web' ); ?></p>
			</div>

			<div class="seo-web-field-row">
				<label for="seo_web_ga4_property_id"><?php esc_html_e( 'GA4 Property ID', 'seo-web' ); ?></label>
				<input type="text" id="seo_web_ga4_property_id" name="seo_web_ga4_property_id" class="regular-text"
					value="<?php echo esc_attr( $ga4_property_id ); ?>"
					placeholder="123456789" />
				<p class="description"><?php esc_html_e( 'Mã số Property ID của Google Analytics 4 (không nhập tiền tố "properties/").', 'seo-web' ); ?></p>
			</div>

			<div class="seo-web-field-row">
				<label for="seo_web_status"><?php esc_html_e( 'Trạng thái theo dõi', 'seo-web' ); ?></label>
				<select id="seo_web_status" name="seo_web_status">
					<option value="active" <?php selected( $status, 'active' ); ?>><?php esc_html_e( 'Đang hoạt động', 'seo-web' ); ?></option>
					<option value="paused" <?php selected( $status, 'paused' ); ?>><?php esc_html_e( 'Tạm dừng', 'seo-web' ); ?></option>
				</select>
			</div>

			<div class="seo-web-field-row seo-web-field-row--full">
				<label for="seo_web_notes"><?php esc_html_e( 'Ghi chú SEO', 'seo-web' ); ?></label>
				<textarea id="seo_web_notes" name="seo_web_notes" rows="4" class="large-text"><?php echo esc_textarea( $notes ); ?></textarea>
			</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Add "View Analytics" action to All Websites row actions.
	 *
	 * @param array   $actions Existing row actions.
	 * @param WP_Post $post    Current post object.
	 * @return array
	 */
	public function add_row_actions( $actions, $post ) {
		if ( self::POST_TYPE === $post->post_type && current_user_can( 'manage_options' ) && 'trash' !== $post->post_status ) {
			$url = admin_url( 'admin.php?page=seo-web-analytics&web_id=' . intval( $post->ID ) );
			$actions['seo_web_analytics'] = sprintf(
				'<a href="%s">%s</a>',
				esc_url( $url ),
				esc_html__( 'Xem Phân tích', 'seo-web' )
			);
		}
		return $actions;
	}

	/**
	 * Persist meta box data securely.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function save_meta_boxes( $post_id ) {
		if ( ! isset( $_POST[ self::NONCE_NAME ] ) ) {
			return;
		}

		$nonce = sanitize_text_field( wp_unslash( $_POST[ self::NONCE_NAME ] ) );
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return;
		}

		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		if ( wp_is_post_revision( $post_id ) ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$site_url = isset( $_POST['seo_web_url'] )
			? esc_url_raw( trim( wp_unslash( $_POST['seo_web_url'] ) ) )
			: '';

		$gsc_property = isset( $_POST['seo_web_gsc_property'] )
			? sanitize_text_field( wp_unslash( $_POST['seo_web_gsc_property'] ) )
			: '';

		$ga4_raw         = isset( $_POST['seo_web_ga4_property_id'] )
			? sanitize_text_field( wp_unslash( $_POST['seo_web_ga4_property_id'] ) )
			: '';
		$ga4_property_id = preg_replace( '/\D/', '', $ga4_raw );

		$raw_status = isset( $_POST['seo_web_status'] )
			? sanitize_key( wp_unslash( $_POST['seo_web_status'] ) )
			: 'active';
		$status     = in_array( $raw_status, array( 'active', 'paused' ), true ) ? $raw_status : 'active';

		$notes = isset( $_POST['seo_web_notes'] )
			? sanitize_textarea_field( wp_unslash( $_POST['seo_web_notes'] ) )
			: '';

		update_post_meta( $post_id, '_seo_web_url', $site_url );
		update_post_meta( $post_id, '_seo_web_gsc_property', $gsc_property );
		update_post_meta( $post_id, '_seo_web_ga4_property_id', $ga4_property_id );
		update_post_meta( $post_id, '_seo_web_status', $status );
		update_post_meta( $post_id, '_seo_web_notes', $notes );
	}

	/**
	 * Customize admin list table columns.
	 *
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public function define_columns( $columns ) {
		$new_columns = array();
		if ( isset( $columns['cb'] ) ) {
			$new_columns['cb'] = $columns['cb'];
		}
		$new_columns['title']           = __( 'Tên Website', 'seo-web' );
		$new_columns['seo_web_url']     = __( 'URL', 'seo-web' );
		$new_columns['seo_web_gsc']     = __( 'GSC Property', 'seo-web' );
		$new_columns['seo_web_ga4']     = __( 'GA4 ID', 'seo-web' );
		$new_columns['seo_web_status']  = __( 'Trạng thái', 'seo-web' );
		if ( isset( $columns['date'] ) ) {
			$new_columns['date'] = $columns['date'];
		}
		return $new_columns;
	}

	/**
	 * Render custom admin column values.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Post ID.
	 * @return void
	 */
	public function render_column( $column, $post_id ) {
		switch ( $column ) {
			case 'seo_web_url':
				$url = get_post_meta( $post_id, '_seo_web_url', true );
				if ( ! empty( $url ) ) {
					printf(
						'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
						esc_url( $url ),
						esc_html( $url )
					);
				} else {
					echo '&mdash;';
				}
				break;

			case 'seo_web_gsc':
				$gsc = get_post_meta( $post_id, '_seo_web_gsc_property', true );
				echo ! empty( $gsc ) ? esc_html( $gsc ) : '&mdash;';
				break;

			case 'seo_web_ga4':
				$ga4 = get_post_meta( $post_id, '_seo_web_ga4_property_id', true );
				echo ! empty( $ga4 ) ? esc_html( $ga4 ) : '&mdash;';
				break;

			case 'seo_web_status':
				$status = get_post_meta( $post_id, '_seo_web_status', true );
				$status = ( 'paused' === $status ) ? 'paused' : 'active';
				$label  = ( 'paused' === $status ) ? __( 'Tạm dừng', 'seo-web' ) : __( 'Đang hoạt động', 'seo-web' );
				printf(
					'<span class="seo-web-badge seo-web-badge--%s">%s</span>',
					esc_attr( $status ),
					esc_html( $label )
				);
				break;
		}
	}
}
