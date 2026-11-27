<?php
/**
 * Pro module for ForgeHub Unused Media & Orphan Image Finder.
 *
 * Adds Deep Scan (WooCommerce galleries, Elementor JSON, Gutenberg/FSE templates,
 * custom post meta) plus ZIP backup before bulk permanent deletion.
 *
 * @package ForgeHub_Unused_Media
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WPFH_UM_Pro
 */
class WPFH_UM_Pro {

	/**
	 * Singleton instance.
	 *
	 * @var WPFH_UM_Pro|null
	 */
	private static $instance = null;

	/**
	 * Backup subdirectory name inside wp-content/uploads.
	 */
	const BACKUP_DIR_NAME = 'forgehub-unused-media-backups';

	/**
	 * Return singleton instance.
	 *
	 * @return WPFH_UM_Pro
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		add_filter( 'wpfh_um_used_media_ids', array( $this, 'deep_scan_ids' ), 10, 3 );
		add_filter( 'wpfh_um_used_filenames', array( $this, 'deep_scan_filenames' ), 10, 3 );
		add_filter( 'wpfh_um_deep_scan_active', '__return_true' );

		add_action( 'wpfh_um_results_toolbar_after', array( $this, 'render_bulk_toolbar' ) );
		add_action( 'wpfh_um_table_checkbox_header', array( $this, 'render_checkbox_header' ) );
		add_action( 'wpfh_um_table_checkbox_cell', array( $this, 'render_checkbox_cell' ) );
		add_action( 'wpfh_um_settings_fields_after', array( $this, 'render_pro_settings_fields' ) );

		add_action( 'wp_ajax_wpfh_um_pro_bulk_delete', array( $this, 'ajax_bulk_delete' ) );
		add_action( 'wp_ajax_wpfh_um_pro_backup_only', array( $this, 'ajax_backup_only' ) );
		add_action( 'admin_post_wpfh_um_download_backup', array( $this, 'handle_download_backup' ) );
	}

	/**
	 * Cache for deep scan results within a single request.
	 *
	 * @var array|null
	 */
	private $deep_scan_cache = null;

	/**
	 * Execute deep scan across WooCommerce galleries, Elementor JSON, Gutenberg FSE, and custom meta.
	 *
	 * @param array $settings Current settings.
	 * @return array{ids: array, filenames: array}
	 */
	private function run_deep_scan( $settings ) {
		if ( null !== $this->deep_scan_cache ) {
			return $this->deep_scan_cache;
		}

		global $wpdb;

		$ids       = array();
		$filenames = array();

		// 1. WooCommerce product galleries (_product_image_gallery) and category thumbnails (wp_termmeta.thumbnail_id).
		if ( ! empty( $settings['deep_scan_woocommerce'] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$galleries = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT pm.meta_value
					FROM {$wpdb->postmeta} pm
					INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
					WHERE pm.meta_key = %s
					AND pm.meta_value != ''
					AND p.post_status NOT IN ('trash', 'auto-draft')",
					'_product_image_gallery'
				)
			);
			if ( is_array( $galleries ) ) {
				foreach ( $galleries as $csv ) {
					foreach ( WPFH_UM_Settings::parse_id_list( $csv ) as $id ) {
						$ids[ $id ] = true;
					}
				}
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$term_thumbs = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT meta_value FROM {$wpdb->termmeta} WHERE meta_key = %s AND meta_value != ''",
					'thumbnail_id'
				)
			);
			if ( is_array( $term_thumbs ) ) {
				foreach ( $term_thumbs as $val ) {
					$id = absint( $val );
					if ( $id > 0 ) {
						$ids[ $id ] = true;
					}
				}
			}
		}

		// 2. Elementor JSON data (_elementor_data).
		if ( ! empty( $settings['deep_scan_elementor'] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$elementor_rows = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT pm.meta_value
					FROM {$wpdb->postmeta} pm
					INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
					WHERE pm.meta_key = %s
					AND pm.meta_value != ''
					AND p.post_status NOT IN ('trash', 'auto-draft')",
					'_elementor_data'
				)
			);
			if ( is_array( $elementor_rows ) ) {
				foreach ( $elementor_rows as $json_str ) {
					$decoded = json_decode( (string) $json_str, true );
					if ( is_array( $decoded ) ) {
						$this->walk_elementor_tree( $decoded, $ids, $filenames );
					}
					WPFH_UM_Scanner::extract_references_from_text( (string) $json_str, $ids, $filenames );
				}
			}
		}

		// 3. Gutenberg reusable blocks, FSE templates, template parts, and widget blocks.
		if ( ! empty( $settings['deep_scan_gutenberg'] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$block_contents = $wpdb->get_col(
				"SELECT post_content
				FROM {$wpdb->posts}
				WHERE post_type IN ('wp_block', 'wp_template', 'wp_template_part', 'wp_navigation')
				AND post_status NOT IN ('trash', 'auto-draft')
				AND post_content != ''"
			);
			if ( is_array( $block_contents ) ) {
				foreach ( $block_contents as $content ) {
					WPFH_UM_Scanner::extract_references_from_text( (string) $content, $ids, $filenames );
				}
			}

			$widget_blocks = get_option( 'widget_block', array() );
			if ( is_array( $widget_blocks ) ) {
				foreach ( $widget_blocks as $wb ) {
					if ( is_array( $wb ) && ! empty( $wb['content'] ) ) {
						WPFH_UM_Scanner::extract_references_from_text( (string) $wb['content'], $ids, $filenames );
					}
				}
			}
		}

		// 4. Custom fields / post meta (ACF, Meta Box, Pods, custom meta storing upload URLs or JSON).
		if ( ! empty( $settings['deep_scan_custom_meta'] ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$meta_rows = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT pm.meta_value
					FROM {$wpdb->postmeta} pm
					INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
					WHERE pm.meta_key NOT IN ('_wp_attached_file', '_wp_attachment_metadata', '_edit_lock', '_edit_last', '_thumbnail_id', '_product_image_gallery', '_elementor_data')
					AND pm.meta_value LIKE %s
					AND p.post_status NOT IN ('trash', 'auto-draft')",
					'%wp-content/uploads/%'
				)
			);
			if ( is_array( $meta_rows ) ) {
				foreach ( $meta_rows as $val ) {
					WPFH_UM_Scanner::extract_references_from_text( (string) $val, $ids, $filenames );
				}
			}
		}

		$this->deep_scan_cache = array(
			'ids'       => $ids,
			'filenames' => $filenames,
		);

		return $this->deep_scan_cache;
	}

	/**
	 * Recursively inspect decoded Elementor JSON arrays for image IDs and URLs.
	 *
	 * @param array $node      Elementor JSON node.
	 * @param array $ids       Reference map of attachment ID => true.
	 * @param array $filenames Reference map of lowercase filename/path => true.
	 * @return void
	 */
	private function walk_elementor_tree( $node, &$ids, &$filenames ) {
		foreach ( $node as $key => $value ) {
			if ( is_array( $value ) ) {
				if ( isset( $value['id'], $value['url'] ) && is_numeric( $value['id'] ) && is_string( $value['url'] ) ) {
					$img_id = absint( $value['id'] );
					if ( $img_id > 0 ) {
						$ids[ $img_id ] = true;
					}
					WPFH_UM_Scanner::extract_references_from_text( $value['url'], $ids, $filenames );
				}
				$this->walk_elementor_tree( $value, $ids, $filenames );
			} elseif ( is_string( $value ) && false !== strpos( $value, 'wp-content/uploads/' ) ) {
				WPFH_UM_Scanner::extract_references_from_text( $value, $ids, $filenames );
			}
		}
	}

	/**
	 * Filter hook: merge deep-scanned attachment IDs into used IDs.
	 *
	 * @param array $used_ids    Existing used IDs.
	 * @param array $attachments Queried attachments.
	 * @param array $settings    Current settings.
	 * @return array
	 */
	public function deep_scan_ids( $used_ids, $attachments, $settings ) {
		$deep = $this->run_deep_scan( $settings );
		return $used_ids + $deep['ids'];
	}

	/**
	 * Filter hook: merge deep-scanned filenames into used filenames.
	 *
	 * @param array $used_filenames Existing used filenames.
	 * @param array $attachments    Queried attachments.
	 * @param array $settings       Current settings.
	 * @return array
	 */
	public function deep_scan_filenames( $used_filenames, $attachments, $settings ) {
		$deep = $this->run_deep_scan( $settings );
		return $used_filenames + $deep['filenames'];
	}

	/**
	 * Render Pro bulk action buttons in the results toolbar.
	 *
	 * @param array $settings Current settings.
	 * @return void
	 */
	public function render_bulk_toolbar( $settings ) {
		$backup_enabled = ! empty( $settings['backup_before_bulk_delete'] );
		?>
		<button type="button" id="wpfh-um-pro-backup-btn" class="button">
			<?php esc_html_e( 'Download ZIP Backup of Selected', 'forgehub-unused-media' ); ?>
		</button>
		<button type="button" id="wpfh-um-pro-bulk-delete-btn" class="button wpfh-um-btn-danger">
			<?php
			if ( $backup_enabled ) {
				esc_html_e( 'Backup ZIP & Bulk Delete Selected', 'forgehub-unused-media' );
			} else {
				esc_html_e( 'Bulk Delete Selected', 'forgehub-unused-media' );
			}
			?>
		</button>
		<?php
	}

	/**
	 * Render select-all checkbox header cell.
	 *
	 * @return void
	 */
	public function render_checkbox_header() {
		?>
		<th class="wpfh-um-col-check">
			<input type="checkbox" id="wpfh-um-select-all" aria-label="<?php esc_attr_e( 'Select all unused media', 'forgehub-unused-media' ); ?>" />
		</th>
		<?php
	}

	/**
	 * Render per-row checkbox cell.
	 *
	 * @param array $item Unused attachment item.
	 * @return void
	 */
	public function render_checkbox_cell( $item ) {
		?>
		<td class="wpfh-um-col-check">
			<input
				type="checkbox"
				class="wpfh-um-row-check"
				value="<?php echo esc_attr( (string) $item['id'] ); ?>"
				aria-label="<?php echo esc_attr( $item['filename'] ); ?>"
			/>
		</td>
		<?php
	}

	/**
	 * Render Pro deep scan & backup settings rows inside the settings form.
	 *
	 * @param array $settings Current settings.
	 * @return void
	 */
	public function render_pro_settings_fields( $settings ) {
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Pro Deep Scan Sources', 'forgehub-unused-media' ); ?></th>
			<td>
				<fieldset class="wpfh-um-fieldset">
					<label class="wpfh-um-checkbox-label">
						<input type="checkbox" name="deep_scan_woocommerce" value="1" <?php checked( ! empty( $settings['deep_scan_woocommerce'] ) ); ?> />
						<?php esc_html_e( 'WooCommerce product galleries (_product_image_gallery) & category thumbnails', 'forgehub-unused-media' ); ?>
					</label>
					<label class="wpfh-um-checkbox-label">
						<input type="checkbox" name="deep_scan_elementor" value="1" <?php checked( ! empty( $settings['deep_scan_elementor'] ) ); ?> />
						<?php esc_html_e( 'Elementor JSON layouts (_elementor_data)', 'forgehub-unused-media' ); ?>
					</label>
					<label class="wpfh-um-checkbox-label">
						<input type="checkbox" name="deep_scan_gutenberg" value="1" <?php checked( ! empty( $settings['deep_scan_gutenberg'] ) ); ?> />
						<?php esc_html_e( 'Gutenberg reusable blocks, FSE templates & block widgets', 'forgehub-unused-media' ); ?>
					</label>
					<label class="wpfh-um-checkbox-label">
						<input type="checkbox" name="deep_scan_custom_meta" value="1" <?php checked( ! empty( $settings['deep_scan_custom_meta'] ) ); ?> />
						<?php esc_html_e( 'Custom fields & post meta (ACF, Meta Box, Pods URL references)', 'forgehub-unused-media' ); ?>
					</label>
				</fieldset>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php esc_html_e( 'Pro Safety Backup', 'forgehub-unused-media' ); ?></th>
			<td>
				<label class="wpfh-um-checkbox-label">
					<input type="checkbox" name="backup_before_bulk_delete" value="1" <?php checked( ! empty( $settings['backup_before_bulk_delete'] ) ); ?> />
					<?php esc_html_e( 'Automatically create a downloadable ZIP archive before bulk permanent deletion', 'forgehub-unused-media' ); ?>
				</label>
			</td>
		</tr>
		<?php
	}

	/**
	 * Create a ZIP backup archive of the given attachment IDs.
	 *
	 * @param int[] $attachment_ids Attachment IDs to archive.
	 * @return array{ok: bool, message: string, filename: string, download_url: string, file_count: int}
	 */
	private function create_zip_backup( $attachment_ids ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return array(
				'ok'           => false,
				'message'      => __( 'PHP ZipArchive extension is required to create ZIP backups.', 'forgehub-unused-media' ),
				'filename'     => '',
				'download_url' => '',
				'file_count'   => 0,
			);
		}

		$upload_dir = wp_upload_dir();
		if ( empty( $upload_dir['basedir'] ) ) {
			return array(
				'ok'           => false,
				'message'      => __( 'Unable to resolve WordPress uploads directory.', 'forgehub-unused-media' ),
				'filename'     => '',
				'download_url' => '',
				'file_count'   => 0,
			);
		}

		$backup_dir = trailingslashit( $upload_dir['basedir'] ) . self::BACKUP_DIR_NAME;
		if ( ! file_exists( $backup_dir ) ) {
			wp_mkdir_p( $backup_dir );
		}

		global $wp_filesystem;
		if ( empty( $wp_filesystem ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}

		if ( $wp_filesystem ) {
			$htaccess = trailingslashit( $backup_dir ) . '.htaccess';
			if ( ! $wp_filesystem->exists( $htaccess ) ) {
				$wp_filesystem->put_contents( $htaccess, "Deny from all\n", FS_CHMOD_FILE );
			}
			$index_php = trailingslashit( $backup_dir ) . 'index.php';
			if ( ! $wp_filesystem->exists( $index_php ) ) {
				$wp_filesystem->put_contents( $index_php, "<?php\n// Silence is golden.\n", FS_CHMOD_FILE );
			}
		}

		$zip_name = 'unused-media-backup-' . gmdate( 'Ymd-His' ) . '-' . wp_generate_password( 6, false, false ) . '.zip';
		$zip_path = trailingslashit( $backup_dir ) . $zip_name;

		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			return array(
				'ok'           => false,
				'message'      => __( 'Could not create backup ZIP archive on disk.', 'forgehub-unused-media' ),
				'filename'     => '',
				'download_url' => '',
				'file_count'   => 0,
			);
		}

		$base_dir   = trailingslashit( $upload_dir['basedir'] );
		$manifest   = array();
		$file_count = 0;

		foreach ( $attachment_ids as $att_id ) {
			$att_id = absint( $att_id );
			if ( $att_id <= 0 || 'attachment' !== get_post_type( $att_id ) ) {
				continue;
			}

			$attached_file = (string) get_post_meta( $att_id, '_wp_attached_file', true );
			if ( '' === $attached_file ) {
				continue;
			}

			$full_path = $base_dir . ltrim( $attached_file, '/\\' );
			if ( file_exists( $full_path ) && is_readable( $full_path ) ) {
				$zip->addFile( $full_path, 'uploads/' . ltrim( str_replace( '\\', '/', $attached_file ), '/' ) );
				++$file_count;
			}

			$meta = wp_get_attachment_metadata( $att_id );
			if ( is_array( $meta ) && ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
				$dir_rel = dirname( str_replace( '\\', '/', $attached_file ) );
				$dir_abs = trailingslashit( dirname( $full_path ) );
				foreach ( $meta['sizes'] as $size_data ) {
					if ( empty( $size_data['file'] ) ) {
						continue;
					}
					$thumb_abs = $dir_abs . $size_data['file'];
					if ( file_exists( $thumb_abs ) && is_readable( $thumb_abs ) ) {
						$thumb_rel = ( '.' !== $dir_rel && '' !== $dir_rel ) ? $dir_rel . '/' . $size_data['file'] : $size_data['file'];
						$zip->addFile( $thumb_abs, 'uploads/' . ltrim( $thumb_rel, '/' ) );
					}
				}
			}

			$manifest[] = array(
				'id'            => $att_id,
				'title'         => get_the_title( $att_id ),
				'relative_path' => $attached_file,
				'mime_type'     => get_post_mime_type( $att_id ),
			);
		}

		$zip->addFromString( 'manifest.json', wp_json_encode( $manifest, JSON_PRETTY_PRINT ) );
		$zip->close();

		$download_url = wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'wpfh_um_download_backup',
					'file'   => rawurlencode( $zip_name ),
				),
				admin_url( 'admin-post.php' )
			),
			'wpfh_um_download_backup_' . $zip_name
		);

		return array(
			'ok'           => true,
			'message'      => __( 'ZIP backup archive created.', 'forgehub-unused-media' ),
			'filename'     => $zip_name,
			'download_url' => $download_url,
			'file_count'   => $file_count,
		);
	}

	/**
	 * AJAX: Create ZIP backup only for selected attachment IDs.
	 *
	 * @return void
	 */
	public function ajax_backup_only() {
		check_ajax_referer( 'wpfh_um_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'forgehub-unused-media' ) ), 403 );
		}

		$raw_ids = isset( $_POST['attachment_ids'] ) ? sanitize_text_field( wp_unslash( $_POST['attachment_ids'] ) ) : '';
		$ids     = WPFH_UM_Settings::parse_id_list( $raw_ids );
		if ( empty( $ids ) ) {
			wp_send_json_error( array( 'message' => __( 'Select at least one unused media item.', 'forgehub-unused-media' ) ) );
		}

		$backup = $this->create_zip_backup( $ids );
		if ( ! $backup['ok'] ) {
			wp_send_json_error( array( 'message' => $backup['message'] ) );
		}

		wp_send_json_success( $backup );
	}

	/**
	 * AJAX: Optional ZIP backup + bulk permanent deletion of selected attachment IDs.
	 *
	 * @return void
	 */
	public function ajax_bulk_delete() {
		check_ajax_referer( 'wpfh_um_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'forgehub-unused-media' ) ), 403 );
		}

		$raw_ids = isset( $_POST['attachment_ids'] ) ? sanitize_text_field( wp_unslash( $_POST['attachment_ids'] ) ) : '';
		$ids     = WPFH_UM_Settings::parse_id_list( $raw_ids );
		if ( empty( $ids ) ) {
			wp_send_json_error( array( 'message' => __( 'Select at least one unused media item.', 'forgehub-unused-media' ) ) );
		}

		$settings     = WPFH_UM_Settings::get_all();
		$download_url = '';

		if ( ! empty( $settings['backup_before_bulk_delete'] ) ) {
			$backup = $this->create_zip_backup( $ids );
			if ( ! $backup['ok'] ) {
				wp_send_json_error( array( 'message' => $backup['message'] ) );
			}
			$download_url = $backup['download_url'];
		}

		$deleted_ids = array();
		$freed_bytes = 0;

		foreach ( $ids as $att_id ) {
			$res = WPFH_UM_Scanner::delete_single_attachment( $att_id, true );
			if ( $res['ok'] ) {
				$deleted_ids[] = $att_id;
				$freed_bytes  += (int) $res['freed_bytes'];
			}
		}

		$nudge = WPFH_Unused_Media::get_instance()->get_review_nudge();
		if ( $nudge && ! empty( $deleted_ids ) ) {
			$nudge->record_success();
		}

		wp_send_json_success(
			array(
				'deleted_ids'  => $deleted_ids,
				'deleted'      => count( $deleted_ids ),
				'freed_bytes'  => $freed_bytes,
				'freed_human'  => size_format( $freed_bytes ),
				'download_url' => $download_url,
				'message'      => sprintf(
					// translators: 1: number of deleted attachments, 2: human-readable disk space reclaimed.
					__( 'Permanently deleted %1$d unused attachments (%2$s reclaimed).', 'forgehub-unused-media' ),
					count( $deleted_ids ),
					size_format( $freed_bytes )
				),
			)
		);
	}

	/**
	 * Stream a generated ZIP backup archive to an authorized administrator.
	 *
	 * @return void
	 */
	public function handle_download_backup() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized request.', 'forgehub-unused-media' ) );
		}

		$file = isset( $_GET['file'] ) ? sanitize_file_name( wp_unslash( $_GET['file'] ) ) : '';
		if ( '' === $file || ! preg_match( '/^unused-media-backup-[0-9]{8}-[0-9]{6}-[A-Za-z0-9]{6}\.zip$/', $file ) ) {
			wp_die( esc_html__( 'Invalid backup filename.', 'forgehub-unused-media' ) );
		}

		check_admin_referer( 'wpfh_um_download_backup_' . $file );

		$upload_dir = wp_upload_dir();
		$zip_path   = trailingslashit( $upload_dir['basedir'] ) . self::BACKUP_DIR_NAME . '/' . $file;

		if ( ! file_exists( $zip_path ) ) {
			wp_die( esc_html__( 'Backup archive not found.', 'forgehub-unused-media' ) );
		}

		global $wp_filesystem;
		if ( empty( $wp_filesystem ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}

		$contents = $wp_filesystem ? $wp_filesystem->get_contents( $zip_path ) : '';
		if ( false === $contents || '' === $contents ) {
			wp_die( esc_html__( 'Unable to read backup archive.', 'forgehub-unused-media' ) );
		}

		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . $file . '"' );
		header( 'Content-Length: ' . strlen( $contents ) );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $contents;
		exit;
	}
}
