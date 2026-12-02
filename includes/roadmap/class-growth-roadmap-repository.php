<?php
/**
 * Growth Roadmap Repository (Independent Persistent Table Storage).
 *
 * @package SEO_Web
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Persists Module 09 Growth Roadmap item states, priorities, and user notes separately from Action Plan.
 */
class SEO_Web_Growth_Roadmap_Repository {

	/**
	 * Database schema version option key.
	 *
	 * @var string
	 */
	const DB_VERSION_OPTION = 'seo_web_growth_roadmap_db_version';
	const DB_VERSION        = '1.0.0';

	/**
	 * Allowed item statuses.
	 *
	 * @var string[]
	 */
	const ALLOWED_STATUSES = array( 'pending', 'in_progress', 'completed', 'needs_data' );

	/**
	 * Allowed item priorities.
	 *
	 * @var string[]
	 */
	const ALLOWED_PRIORITIES = array( 'high', 'medium', 'low' );

	/**
	 * Full table name with WordPress prefix.
	 *
	 * @return string
	 */
	public static function get_table_name() {
		global $wpdb;
		return $wpdb->prefix . 'seo_web_growth_roadmap';
	}

	/**
	 * Create or upgrade the custom growth roadmap table.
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
			item_key char(32) NOT NULL,
			phase varchar(16) NOT NULL DEFAULT '30d',
			title varchar(255) NOT NULL,
			priority varchar(16) NOT NULL DEFAULT 'medium',
			status varchar(24) NOT NULL DEFAULT 'pending',
			user_note text NOT NULL,
			is_active tinyint(1) unsigned NOT NULL DEFAULT 1,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY item_key (item_key),
			KEY web_phase (web_id, phase),
			KEY web_status (web_id, status)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
	}

	/**
	 * Ensure table exists even if plugin was updated without re-activation.
	 *
	 * @return void
	 */
	public function maybe_install_table() {
		if ( self::DB_VERSION !== get_option( self::DB_VERSION_OPTION ) ) {
			self::create_table();
		}
	}

	/**
	 * Build deterministic item key stable across Analytics syncs.
	 *
	 * @param int    $web_id Website post ID.
	 * @param string $phase  Phase ('30d', '60d', '90d').
	 * @param string $slug   Stable item identifier slug.
	 * @return string
	 */
	public function build_item_key( $web_id, $phase, $slug ) {
		return md5( intval( $web_id ) . '|' . (string) $phase . '|' . (string) $slug );
	}

	/**
	 * Sync generated roadmap items with persisted user states without overwriting user notes/status/priority.
	 *
	 * @param int   $web_id Website post ID.
	 * @param array $items  Generated roadmap items.
	 * @return array Items enriched with persisted id, status, priority, user_note, updated_at.
	 */
	public function sync_items( $web_id, array $items ) {
		global $wpdb;

		$this->maybe_install_table();
		$table  = self::get_table_name();
		$web_id = intval( $web_id );
		$now    = current_time( 'mysql' );

		// Mark existing rows inactive; active ones will be re-enabled below.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$table,
			array( 'is_active' => 0 ),
			array( 'web_id' => $web_id ),
			array( '%d' ),
			array( '%d' )
		);

		$synced = array();

		foreach ( $items as $item ) {
			$phase    = in_array( $item['phase'] ?? '', array( '30d', '60d', '90d' ), true ) ? $item['phase'] : '30d';
			$slug     = sanitize_key( $item['slug'] ?? 'item' );
			$item_key = $this->build_item_key( $web_id, $phase, $slug );
			$title    = sanitize_text_field( $item['title'] ?? '' );
			$priority = in_array( $item['priority'] ?? '', self::ALLOWED_PRIORITIES, true ) ? $item['priority'] : 'medium';
			$status   = in_array( $item['status'] ?? '', self::ALLOWED_STATUSES, true ) ? $item['status'] : 'pending';

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$existing = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT id, priority, status, user_note, updated_at FROM {$table} WHERE item_key = %s LIMIT 1",
					$item_key
				),
				ARRAY_A
			);

			if ( $existing ) {
				// Preserve user's status, priority, and user_note; only refresh title & is_active.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->update(
					$table,
					array(
						'phase'     => $phase,
						'title'     => $title,
						'is_active' => 1,
					),
					array( 'id' => intval( $existing['id'] ) ),
					array( '%s', '%s', '%d' ),
					array( '%d' )
				);

				$item['id']         = (int) $existing['id'];
				$item['item_key']   = $item_key;
				$item['priority']   = (string) $existing['priority'];
				$item['status']     = (string) $existing['status'];
				$item['user_note']  = (string) $existing['user_note'];
				$item['updated_at'] = (string) $existing['updated_at'];
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
				$wpdb->insert(
					$table,
					array(
						'web_id'     => $web_id,
						'item_key'   => $item_key,
						'phase'      => $phase,
						'title'      => $title,
						'priority'   => $priority,
						'status'     => $status,
						'user_note'  => '',
						'is_active'  => 1,
						'created_at' => $now,
						'updated_at' => $now,
					),
					array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s' )
				);

				$item['id']         = (int) $wpdb->insert_id;
				$item['item_key']   = $item_key;
				$item['priority']   = $priority;
				$item['status']     = $status;
				$item['user_note']  = '';
				$item['updated_at'] = $now;
			}

			$synced[] = $item;
		}

		return $synced;
	}

	/**
	 * Update user status, priority, or note for a persisted roadmap item.
	 *
	 * @param int         $item_id  Row ID.
	 * @param string|null $status   New status or null to keep.
	 * @param string|null $priority New priority or null to keep.
	 * @param string|null $note     New note or null to keep.
	 * @return array|WP_Error
	 */
	public function update_item( $item_id, $status = null, $priority = null, $note = null ) {
		global $wpdb;

		$this->maybe_install_table();
		$table = self::get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", intval( $item_id ) ), ARRAY_A );

		if ( ! $row ) {
			return new WP_Error( 'roadmap_item_not_found', __( 'Không tìm thấy hạng mục trong Lộ trình phát triển.', 'seo-web' ) );
		}

		$now         = current_time( 'mysql' );
		$update_data = array( 'updated_at' => $now );
		$formats     = array( '%s' );

		if ( null !== $status ) {
			$clean_status = sanitize_key( $status );
			if ( ! in_array( $clean_status, self::ALLOWED_STATUSES, true ) ) {
				return new WP_Error( 'invalid_status', __( 'Trạng thái lộ trình không hợp lệ.', 'seo-web' ) );
			}
			$update_data['status'] = $clean_status;
			$formats[]             = '%s';
		}

		if ( null !== $priority ) {
			$clean_prio = sanitize_key( $priority );
			if ( ! in_array( $clean_prio, self::ALLOWED_PRIORITIES, true ) ) {
				return new WP_Error( 'invalid_priority', __( 'Mức độ ưu tiên không hợp lệ.', 'seo-web' ) );
			}
			$update_data['priority'] = $clean_prio;
			$formats[]               = '%s';
		}

		if ( null !== $note ) {
			$update_data['user_note'] = sanitize_textarea_field( $note );
			$formats[]                = '%s';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$table,
			$update_data,
			array( 'id' => intval( $item_id ) ),
			$formats,
			array( '%d' )
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$updated = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", intval( $item_id ) ), ARRAY_A );
		return array(
			'id'         => (int) $updated['id'],
			'web_id'     => (int) $updated['web_id'],
			'item_key'   => (string) $updated['item_key'],
			'phase'      => (string) $updated['phase'],
			'priority'   => (string) $updated['priority'],
			'status'     => (string) $updated['status'],
			'user_note'  => (string) $updated['user_note'],
			'updated_at' => (string) $updated['updated_at'],
		);
	}
}
