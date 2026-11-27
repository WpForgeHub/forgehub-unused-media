<?php
/**
 * Admin UI and AJAX handlers for ForgeHub Unused Media & Orphan Image Finder.
 *
 * @package ForgeHub_Unused_Media
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WPFH_UM_Admin
 */
class WPFH_UM_Admin {

	/**
	 * Singleton instance.
	 *
	 * @var WPFH_UM_Admin|null
	 */
	private static $instance = null;

	/**
	 * Return singleton instance.
	 *
	 * @return WPFH_UM_Admin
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
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'admin_post_wpfh_um_save_settings', array( $this, 'handle_save_settings' ) );
		add_action( 'wp_ajax_wpfh_um_run_scan', array( $this, 'ajax_run_scan' ) );
		add_action( 'wp_ajax_wpfh_um_delete_single', array( $this, 'ajax_delete_single' ) );
		add_action( 'wp_ajax_wpfh_um_whitelist_add', array( $this, 'ajax_whitelist_add' ) );
	}

	/**
	 * Register submenu page under Media.
	 *
	 * @return void
	 */
	public function register_menu() {
		add_media_page(
			__( 'ForgeHub Unused Media', 'forgehub-unused-media' ),
			__( 'Unused Media', 'forgehub-unused-media' ),
			'manage_options',
			'forgehub-unused-media',
			array( $this, 'render_page' )
		);
	}

	/**
	 * Enqueue admin CSS/JS with filemtime() cache-busting only on our screen.
	 *
	 * @param string $hook_suffix Current admin hook suffix.
	 * @return void
	 */
	public function enqueue_assets( $hook_suffix ) {
		if ( 'media_page_forgehub-unused-media' !== $hook_suffix ) {
			return;
		}

		$css_path = WPFH_UM_PATH . 'assets/css/admin.css';
		$js_path  = WPFH_UM_PATH . 'assets/js/admin.js';

		wp_enqueue_style(
			'wpfh-um-admin',
			WPFH_UM_URL . 'assets/css/admin.css',
			array(),
			file_exists( $css_path ) ? (string) filemtime( $css_path ) : WPFH_UM_VERSION
		);

		wp_enqueue_script(
			'wpfh-um-admin',
			WPFH_UM_URL . 'assets/js/admin.js',
			array(),
			file_exists( $js_path ) ? (string) filemtime( $js_path ) : WPFH_UM_VERSION,
			true
		);

		$settings = WPFH_UM_Settings::get_all();

		wp_localize_script(
			'wpfh-um-admin',
			'wpfhUmConfig',
			array(
				'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
				'nonce'      => wp_create_nonce( 'wpfh_um_nonce' ),
				'isPro'      => wpfh_um_is_pro(),
				'deleteMode' => $settings['delete_mode'],
				'i18n'       => array(
					'scanning'             => __( 'Scanning media library...', 'forgehub-unused-media' ),
					'scanComplete'         => __( 'Scan complete.', 'forgehub-unused-media' ),
					'scanError'            => __( 'Scan failed. Please try again.', 'forgehub-unused-media' ),
					'confirmDelete'        => __( 'Are you sure you want to remove this unused media file?', 'forgehub-unused-media' ),
					'confirmBulkDelete'    => __( 'Remove all selected unused media files? If ZIP backup is enabled, a backup archive will be created first.', 'forgehub-unused-media' ),
					'selectAtLeastOne'     => __( 'Select at least one unused media item first.', 'forgehub-unused-media' ),
					'processing'           => __( 'Processing...', 'forgehub-unused-media' ),
					'deleteBtn'            => __( 'Delete', 'forgehub-unused-media' ),
					'protectBtn'           => __( 'Protect', 'forgehub-unused-media' ),
					'editBtn'              => __( 'Edit', 'forgehub-unused-media' ),
					'noUnusedItems'        => __( 'No unused media found! Your media library is clean.', 'forgehub-unused-media' ),
					'protectedSuccess'     => __( 'Attachment added to protected whitelist.', 'forgehub-unused-media' ),
					'downloadBackupLink'   => __( 'Download ZIP Backup', 'forgehub-unused-media' ),
					'bulkBackupProcessing' => __( 'Creating ZIP backup and cleaning selected files...', 'forgehub-unused-media' ),
				),
			)
		);
	}

	/**
	 * Handle settings form submission.
	 *
	 * @return void
	 */
	public function handle_save_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized request.', 'forgehub-unused-media' ) );
		}

		check_admin_referer( 'wpfh_um_save_settings', 'wpfh_um_settings_nonce' );

		$raw = array(
			'include_non_images'        => isset( $_POST['include_non_images'] ) ? 1 : 0,
			'skip_recent_days'          => isset( $_POST['skip_recent_days'] ) ? absint( wp_unslash( $_POST['skip_recent_days'] ) ) : 0,
			'delete_mode'               => isset( $_POST['delete_mode'] ) ? sanitize_key( wp_unslash( $_POST['delete_mode'] ) ) : 'trash',
			'exclude_ids'               => isset( $_POST['exclude_ids'] ) ? sanitize_text_field( wp_unslash( $_POST['exclude_ids'] ) ) : '',
			'scan_limit'                => isset( $_POST['scan_limit'] ) ? absint( wp_unslash( $_POST['scan_limit'] ) ) : 500,
			'deep_scan_woocommerce'     => isset( $_POST['deep_scan_woocommerce'] ) ? 1 : 0,
			'deep_scan_elementor'       => isset( $_POST['deep_scan_elementor'] ) ? 1 : 0,
			'deep_scan_gutenberg'       => isset( $_POST['deep_scan_gutenberg'] ) ? 1 : 0,
			'deep_scan_custom_meta'     => isset( $_POST['deep_scan_custom_meta'] ) ? 1 : 0,
			'backup_before_bulk_delete' => isset( $_POST['backup_before_bulk_delete'] ) ? 1 : 0,
		);

		$clean = WPFH_UM_Settings::sanitize( $raw );
		update_option( WPFH_UM_Settings::OPTION_NAME, $clean );
		delete_transient( WPFH_UM_Settings::SCAN_TRANSIENT );

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'             => 'forgehub-unused-media',
					'wpfh_um_updated'  => '1',
				),
				admin_url( 'upload.php' )
			)
		);
		exit;
	}

	/**
	 * AJAX: Run media scan.
	 *
	 * @return void
	 */
	public function ajax_run_scan() {
		check_ajax_referer( 'wpfh_um_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'forgehub-unused-media' ) ), 403 );
		}

		$result = WPFH_UM_Scanner::scan();

		$nudge = WPFH_Unused_Media::get_instance()->get_review_nudge();
		if ( $nudge ) {
			$nudge->record_success();
		}

		wp_send_json_success( $result );
	}

	/**
	 * AJAX: Safely trash or delete a single unused attachment.
	 *
	 * @return void
	 */
	public function ajax_delete_single() {
		check_ajax_referer( 'wpfh_um_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'forgehub-unused-media' ) ), 403 );
		}

		$attachment_id = isset( $_POST['attachment_id'] ) ? absint( wp_unslash( $_POST['attachment_id'] ) ) : 0;
		$settings      = WPFH_UM_Settings::get_all();
		$force_delete  = ( 'permanent' === $settings['delete_mode'] );

		$outcome = WPFH_UM_Scanner::delete_single_attachment( $attachment_id, $force_delete );
		if ( ! $outcome['ok'] ) {
			wp_send_json_error( array( 'message' => $outcome['message'] ) );
		}

		$nudge = WPFH_Unused_Media::get_instance()->get_review_nudge();
		if ( $nudge ) {
			$nudge->record_success();
		}

		wp_send_json_success( $outcome );
	}

	/**
	 * AJAX: Add an attachment ID to the protected whitelist.
	 *
	 * @return void
	 */
	public function ajax_whitelist_add() {
		check_ajax_referer( 'wpfh_um_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'forgehub-unused-media' ) ), 403 );
		}

		$attachment_id = isset( $_POST['attachment_id'] ) ? absint( wp_unslash( $_POST['attachment_id'] ) ) : 0;
		if ( $attachment_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Invalid attachment ID.', 'forgehub-unused-media' ) ) );
		}

		$updated = WPFH_UM_Settings::add_excluded_id( $attachment_id );
		WPFH_UM_Scanner::remove_ids_from_cached_scan( array( $attachment_id ) );

		wp_send_json_success(
			array(
				'exclude_ids' => $updated['exclude_ids'],
				'message'     => __( 'Attachment added to protected whitelist.', 'forgehub-unused-media' ),
			)
		);
	}

	/**
	 * Render the admin screen.
	 *
	 * @return void
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings   = WPFH_UM_Settings::get_all();
		$last_scan  = get_transient( WPFH_UM_Settings::SCAN_TRANSIENT );
		$is_pro     = wpfh_um_is_pro();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$is_updated = isset( $_GET['wpfh_um_updated'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['wpfh_um_updated'] ) );

		$total_scanned     = is_array( $last_scan ) && isset( $last_scan['total_scanned'] ) ? (int) $last_scan['total_scanned'] : 0;
		$used_count        = is_array( $last_scan ) && isset( $last_scan['used_count'] ) ? (int) $last_scan['used_count'] : 0;
		$unused_count      = is_array( $last_scan ) && isset( $last_scan['unused_count'] ) ? (int) $last_scan['unused_count'] : 0;
		$reclaimable_human = is_array( $last_scan ) && isset( $last_scan['reclaimable_human'] ) ? (string) $last_scan['reclaimable_human'] : '0 B';
		$items             = is_array( $last_scan ) && isset( $last_scan['items'] ) && is_array( $last_scan['items'] ) ? $last_scan['items'] : array();
		?>
		<div class="wrap wpfh-um-wrap">
			<div class="wpfh-um-header">
				<div>
					<h1><?php esc_html_e( 'ForgeHub Unused Media & Orphan Image Finder', 'forgehub-unused-media' ); ?></h1>
					<p class="wpfh-um-subtitle">
						<?php esc_html_e( 'Detect orphan media library attachments not referenced in posts, pages, or featured images and reclaim disk space safely.', 'forgehub-unused-media' ); ?>
					</p>
				</div>
				<div class="wpfh-um-badges">
					<?php if ( $is_pro ) : ?>
						<span class="wpfh-um-badge wpfh-um-badge-pro"><?php esc_html_e( 'Pro Deep Scan Active', 'forgehub-unused-media' ); ?></span>
					<?php else : ?>
						<span class="wpfh-um-badge wpfh-um-badge-free"><?php esc_html_e( 'Core Scanner Ready', 'forgehub-unused-media' ); ?></span>
					<?php endif; ?>
				</div>
			</div>

			<?php if ( $is_updated ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php esc_html_e( 'Scan settings saved. Run a fresh scan to apply your updated rules.', 'forgehub-unused-media' ); ?></p>
				</div>
			<?php endif; ?>

			<div id="wpfh-um-notice" class="wpfh-um-inline-notice" role="status" aria-live="polite" hidden></div>

			<div class="wpfh-um-kpi-grid">
				<div class="wpfh-um-kpi-card">
					<span class="wpfh-um-kpi-label"><?php esc_html_e( 'Total Scanned', 'forgehub-unused-media' ); ?></span>
					<strong class="wpfh-um-kpi-value" id="wpfh-um-stat-total"><?php echo esc_html( (string) $total_scanned ); ?></strong>
				</div>
				<div class="wpfh-um-kpi-card">
					<span class="wpfh-um-kpi-label"><?php esc_html_e( 'In Use / Protected', 'forgehub-unused-media' ); ?></span>
					<strong class="wpfh-um-kpi-value" id="wpfh-um-stat-used"><?php echo esc_html( (string) $used_count ); ?></strong>
				</div>
				<div class="wpfh-um-kpi-card">
					<span class="wpfh-um-kpi-label"><?php esc_html_e( 'Unused Media', 'forgehub-unused-media' ); ?></span>
					<strong class="wpfh-um-kpi-value wpfh-um-kpi-alert" id="wpfh-um-stat-unused"><?php echo esc_html( (string) $unused_count ); ?></strong>
				</div>
				<div class="wpfh-um-kpi-card">
					<span class="wpfh-um-kpi-label"><?php esc_html_e( 'Reclaimable Space', 'forgehub-unused-media' ); ?></span>
					<strong class="wpfh-um-kpi-value" id="wpfh-um-stat-size"><?php echo esc_html( $reclaimable_human ); ?></strong>
				</div>
			</div>

			<div class="wpfh-um-card">
				<div class="wpfh-um-toolbar">
					<div class="wpfh-um-toolbar-left">
						<button type="button" id="wpfh-um-scan-btn" class="button button-primary button-large">
							<?php esc_html_e( 'Scan Media Library', 'forgehub-unused-media' ); ?>
						</button>
						<input
							type="search"
							id="wpfh-um-filter-input"
							class="regular-text"
							placeholder="<?php esc_attr_e( 'Filter results by filename or title...', 'forgehub-unused-media' ); ?>"
							aria-label="<?php esc_attr_e( 'Filter unused media results', 'forgehub-unused-media' ); ?>"
						/>
					</div>
					<div class="wpfh-um-toolbar-right">
						<?php
						/**
						 * Render additional toolbar controls (e.g., Pro ZIP backup & bulk delete buttons).
						 *
						 * @param array $settings Current settings.
						 */
						do_action( 'wpfh_um_results_toolbar_after', $settings );
						?>
					</div>
				</div>

				<div class="wpfh-um-table-wrap">
					<table class="widefat striped wpfh-um-table" id="wpfh-um-results-table">
						<thead>
							<tr>
								<?php do_action( 'wpfh_um_table_checkbox_header' ); ?>
								<th class="wpfh-um-col-thumb"><?php esc_html_e( 'Preview', 'forgehub-unused-media' ); ?></th>
								<th><?php esc_html_e( 'File & Title', 'forgehub-unused-media' ); ?></th>
								<th><?php esc_html_e( 'Type', 'forgehub-unused-media' ); ?></th>
								<th><?php esc_html_e( 'Disk Size', 'forgehub-unused-media' ); ?></th>
								<th><?php esc_html_e( 'Uploaded', 'forgehub-unused-media' ); ?></th>
								<th class="wpfh-um-col-actions"><?php esc_html_e( 'Actions', 'forgehub-unused-media' ); ?></th>
							</tr>
						</thead>
						<tbody id="wpfh-um-results-body">
							<?php if ( empty( $items ) ) : ?>
								<tr class="wpfh-um-empty-row">
									<td colspan="<?php echo $is_pro ? '7' : '6'; ?>">
										<?php
										if ( is_array( $last_scan ) ) {
											esc_html_e( 'No unused media found! Your media library is clean.', 'forgehub-unused-media' );
										} else {
											esc_html_e( 'Click "Scan Media Library" to detect unused attachments.', 'forgehub-unused-media' );
										}
										?>
									</td>
								</tr>
							<?php else : ?>
								<?php foreach ( $items as $item ) : ?>
									<tr data-id="<?php echo esc_attr( (string) $item['id'] ); ?>" data-search="<?php echo esc_attr( strtolower( $item['title'] . ' ' . $item['filename'] ) ); ?>">
										<?php do_action( 'wpfh_um_table_checkbox_cell', $item ); ?>
										<td class="wpfh-um-col-thumb">
											<?php if ( ! empty( $item['thumb_url'] ) ) : ?>
												<img src="<?php echo esc_url( $item['thumb_url'] ); ?>" alt="" class="wpfh-um-thumb" loading="lazy" />
											<?php endif; ?>
										</td>
										<td>
											<strong><?php echo esc_html( $item['title'] ); ?></strong>
											<div class="wpfh-um-filename"><code><?php echo esc_html( $item['filename'] ); ?></code> (#<?php echo esc_html( (string) $item['id'] ); ?>)</div>
										</td>
										<td><?php echo esc_html( $item['mime_type'] ); ?></td>
										<td><?php echo esc_html( $item['file_size_human'] ); ?></td>
										<td><?php echo esc_html( $item['date'] ); ?></td>
										<td class="wpfh-um-col-actions">
											<a href="<?php echo esc_url( $item['edit_url'] ); ?>" class="button button-small" target="_blank" rel="noopener noreferrer">
												<?php esc_html_e( 'Edit', 'forgehub-unused-media' ); ?>
											</a>
											<button type="button" class="button button-small wpfh-um-protect-btn" data-id="<?php echo esc_attr( (string) $item['id'] ); ?>">
												<?php esc_html_e( 'Protect', 'forgehub-unused-media' ); ?>
											</button>
											<button type="button" class="button button-small wpfh-um-delete-btn" data-id="<?php echo esc_attr( (string) $item['id'] ); ?>">
												<?php esc_html_e( 'Delete', 'forgehub-unused-media' ); ?>
											</button>
										</td>
									</tr>
								<?php endforeach; ?>
							<?php endif; ?>
						</tbody>
					</table>
				</div>
			</div>

			<div class="wpfh-um-card">
				<h2><?php esc_html_e( 'Scanner & Safety Settings', 'forgehub-unused-media' ); ?></h2>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="wpfh_um_save_settings" />
					<?php wp_nonce_field( 'wpfh_um_save_settings', 'wpfh_um_settings_nonce' ); ?>

					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Media Types', 'forgehub-unused-media' ); ?></th>
							<td>
								<label class="wpfh-um-checkbox-label">
									<input type="checkbox" name="include_non_images" value="1" <?php checked( ! empty( $settings['include_non_images'] ) ); ?> />
									<?php esc_html_e( 'Include non-image attachments (PDFs, videos, audio files) in scans', 'forgehub-unused-media' ); ?>
								</label>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="wpfh-um-skip-recent"><?php esc_html_e( 'Skip Recently Uploaded (Days)', 'forgehub-unused-media' ); ?></label>
							</th>
							<td>
								<input type="number" id="wpfh-um-skip-recent" name="skip_recent_days" min="0" max="365" value="<?php echo esc_attr( (string) $settings['skip_recent_days'] ); ?>" class="small-text" />
								<p class="description"><?php esc_html_e( 'Keep files uploaded within the last N days out of unused results (0 = scan all).', 'forgehub-unused-media' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="wpfh-um-delete-mode"><?php esc_html_e( 'Single Delete Behavior', 'forgehub-unused-media' ); ?></label>
							</th>
							<td>
								<select id="wpfh-um-delete-mode" name="delete_mode">
									<option value="trash" <?php selected( $settings['delete_mode'], 'trash' ); ?>>
										<?php esc_html_e( 'Move to Trash when MEDIA_TRASH is enabled (Safest)', 'forgehub-unused-media' ); ?>
									</option>
									<option value="permanent" <?php selected( $settings['delete_mode'], 'permanent' ); ?>>
										<?php esc_html_e( 'Delete Permanently immediately', 'forgehub-unused-media' ); ?>
									</option>
								</select>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="wpfh-um-scan-limit"><?php esc_html_e( 'Max Attachments Per Scan', 'forgehub-unused-media' ); ?></label>
							</th>
							<td>
								<input type="number" id="wpfh-um-scan-limit" name="scan_limit" min="50" max="5000" step="50" value="<?php echo esc_attr( (string) $settings['scan_limit'] ); ?>" class="small-text" />
								<p class="description"><?php esc_html_e( 'Limits memory usage on large media libraries (default: 500).', 'forgehub-unused-media' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="wpfh-um-exclude-ids"><?php esc_html_e( 'Protected Attachment IDs (Whitelist)', 'forgehub-unused-media' ); ?></label>
							</th>
							<td>
								<input type="text" id="wpfh-um-exclude-ids" name="exclude_ids" value="<?php echo esc_attr( $settings['exclude_ids'] ); ?>" class="regular-text" placeholder="12, 45, 89" />
								<p class="description"><?php esc_html_e( 'Comma-separated attachment IDs that should never be flagged or deleted.', 'forgehub-unused-media' ); ?></p>
							</td>
						</tr>
						<?php
						/**
						 * Render additional Pro settings rows (Deep Scan sources & ZIP backup toggle).
						 *
						 * @param array $settings Current settings.
						 */
						do_action( 'wpfh_um_settings_fields_after', $settings );
						?>
					</table>

					<?php submit_button( __( 'Save Settings', 'forgehub-unused-media' ) ); ?>
				</form>
			</div>

			<?php if ( ! $is_pro ) : ?>
				<p class="wpfh-um-footer-note">
					<?php
					echo wp_kses(
						sprintf(
							// translators: %s is the URL to the optional Pro & Priority Support page.
							__( 'Need WooCommerce gallery, Elementor, Gutenberg & custom field deep scans plus one-click ZIP backup and bulk delete? <a href="%s" target="_blank" rel="noopener noreferrer">Optional Pro &amp; Priority Support</a>.', 'forgehub-unused-media' ),
							esc_url( wpfh_um_get_upgrade_url() )
						),
						array(
							'a' => array(
								'href'   => array(),
								'target' => array(),
								'rel'    => array(),
							),
						)
					);
					?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}
}
