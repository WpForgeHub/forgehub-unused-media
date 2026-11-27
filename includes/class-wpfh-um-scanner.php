<?php
/**
 * Media library scanner and safe single-item cleanup engine.
 *
 * @package ForgeHub_Unused_Media
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WPFH_UM_Scanner
 */
class WPFH_UM_Scanner {

	/**
	 * Run a scan of media attachments against post_content and _thumbnail_id.
	 *
	 * @param array|null $settings Optional settings override.
	 * @return array Scan result summary and unused items list.
	 */
	public static function scan( $settings = null ) {
		global $wpdb;

		if ( null === $settings ) {
			$settings = WPFH_UM_Settings::get_all();
		}

		$include_non_images = ! empty( $settings['include_non_images'] );
		$skip_recent_days   = isset( $settings['skip_recent_days'] ) ? absint( $settings['skip_recent_days'] ) : 0;
		$scan_limit         = isset( $settings['scan_limit'] ) ? max( 50, absint( $settings['scan_limit'] ) ) : 500;
		$excluded_ids       = WPFH_UM_Settings::parse_id_list( isset( $settings['exclude_ids'] ) ? $settings['exclude_ids'] : '' );
		$excluded_lookup    = array_fill_keys( $excluded_ids, true );

		$query_args = array(
			'post_type'              => 'attachment',
			'post_status'            => 'inherit',
			'posts_per_page'         => $scan_limit,
			'orderby'                => 'ID',
			'order'                  => 'DESC',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
		);

		if ( ! $include_non_images ) {
			$query_args['post_mime_type'] = 'image';
		}

		if ( $skip_recent_days > 0 ) {
			$query_args['date_query'] = array(
				array(
					'before'    => gmdate( 'Y-m-d H:i:s', time() - ( $skip_recent_days * DAY_IN_SECONDS ) ),
					'inclusive' => false,
				),
			);
		}

		$attachments = get_posts( $query_args );
		if ( empty( $attachments ) ) {
			$empty_result = array(
				'total_scanned'     => 0,
				'used_count'        => 0,
				'unused_count'      => 0,
				'reclaimable_bytes' => 0,
				'reclaimable_human' => size_format( 0 ),
				'scanned_at'        => current_time( 'mysql' ),
				'deep_scan_active'  => false,
				'items'             => array(),
			);
			set_transient( WPFH_UM_Settings::SCAN_TRANSIENT, $empty_result, HOUR_IN_SECONDS );
			return $empty_result;
		}

		// 1. Collect used attachment IDs from _thumbnail_id meta.
		$used_ids = self::collect_featured_image_ids();

		// 2. Always protect site icon and custom logo.
		$site_icon = absint( get_option( 'site_icon', 0 ) );
		if ( $site_icon > 0 ) {
			$used_ids[ $site_icon ] = true;
		}
		$custom_logo = absint( get_theme_mod( 'custom_logo', 0 ) );
		if ( $custom_logo > 0 ) {
			$used_ids[ $custom_logo ] = true;
		}

		// 3. Collect used attachment IDs and upload file references from post_content.
		$content_refs   = self::collect_post_content_references();
		$used_ids       = $used_ids + $content_refs['ids'];
		$used_filenames = $content_refs['filenames'];

		/**
		 * Allow extensions (such as Pro Deep Scan) to register additional used attachment IDs.
		 *
		 * @param array $used_ids    Associative map of attachment ID => true.
		 * @param array $attachments Queried WP_Post attachment objects.
		 * @param array $settings    Current plugin settings.
		 */
		$used_ids = apply_filters( 'wpfh_um_used_media_ids', $used_ids, $attachments, $settings );

		/**
		 * Allow extensions (such as Pro Deep Scan) to register additional used filenames/relative paths.
		 *
		 * @param array $used_filenames Associative map of lowercase filename/path => true.
		 * @param array $attachments    Queried WP_Post attachment objects.
		 * @param array $settings       Current plugin settings.
		 */
		$used_filenames = apply_filters( 'wpfh_um_used_filenames', $used_filenames, $attachments, $settings );

		$upload_dir        = wp_upload_dir();
		$base_dir          = isset( $upload_dir['basedir'] ) ? trailingslashit( $upload_dir['basedir'] ) : '';
		$unused_items      = array();
		$used_count        = 0;
		$reclaimable_bytes = 0;

		foreach ( $attachments as $attachment ) {
			$att_id = (int) $attachment->ID;

			if ( isset( $excluded_lookup[ $att_id ] ) || isset( $used_ids[ $att_id ] ) ) {
				++$used_count;
				continue;
			}

			$attached_file = (string) get_post_meta( $att_id, '_wp_attached_file', true );
			$meta          = wp_get_attachment_metadata( $att_id );

			if ( self::matches_used_filenames( $attached_file, $meta, $used_filenames ) ) {
				++$used_count;
				continue;
			}

			$file_path = '' !== $attached_file && '' !== $base_dir ? $base_dir . ltrim( $attached_file, '/\\' ) : '';
			$file_size = self::calculate_attachment_disk_bytes( $file_path, $meta );
			$reclaimable_bytes += $file_size;

			$thumb_url = wp_get_attachment_image_url( $att_id, 'thumbnail' );
			if ( ! $thumb_url ) {
				$thumb_url = wp_mime_type_icon( $att_id );
			}

			$unused_items[] = array(
				'id'              => $att_id,
				'title'           => '' !== $attachment->post_title ? $attachment->post_title : basename( $attached_file ),
				'filename'        => '' !== $attached_file ? basename( $attached_file ) : '#' . $att_id,
				'relative_path'   => $attached_file,
				'mime_type'       => (string) $attachment->post_mime_type,
				'file_size'       => $file_size,
				'file_size_human' => size_format( $file_size ),
				'date'            => mysql2date( get_option( 'date_format' ), $attachment->post_date ),
				'thumb_url'       => $thumb_url ? esc_url_raw( $thumb_url ) : '',
				'edit_url'        => esc_url_raw( admin_url( 'post.php?post=' . $att_id . '&action=edit' ) ),
				'file_exists'     => '' !== $file_path && file_exists( $file_path ),
			);
		}

		$result = array(
			'total_scanned'     => count( $attachments ),
			'used_count'        => $used_count,
			'unused_count'      => count( $unused_items ),
			'reclaimable_bytes' => $reclaimable_bytes,
			'reclaimable_human' => size_format( $reclaimable_bytes ),
			'scanned_at'        => current_time( 'mysql' ),
			'deep_scan_active'  => (bool) apply_filters( 'wpfh_um_deep_scan_active', false, $settings ),
			'items'             => $unused_items,
		);

		set_transient( WPFH_UM_Settings::SCAN_TRANSIENT, $result, HOUR_IN_SECONDS );

		return $result;
	}

	/**
	 * Collect all attachment IDs referenced in _thumbnail_id post meta for active posts.
	 *
	 * @return array Map of attachment ID => true.
	 */
	private static function collect_featured_image_ids() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT pm.meta_value
				FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				WHERE pm.meta_key = %s
				AND pm.meta_value != ''
				AND p.post_status NOT IN ('trash', 'auto-draft')",
				'_thumbnail_id'
			)
		);

		$used = array();
		if ( is_array( $rows ) ) {
			foreach ( $rows as $val ) {
				$id = absint( $val );
				if ( $id > 0 ) {
					$used[ $id ] = true;
				}
			}
		}

		return $used;
	}

	/**
	 * Scan post_content across non-trashed posts/pages/CPTs for image IDs and upload URLs.
	 *
	 * @return array{ids: array, filenames: array}
	 */
	private static function collect_post_content_references() {
		global $wpdb;

		$ids       = array();
		$filenames = array();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$contents = $wpdb->get_col(
			"SELECT post_content
			FROM {$wpdb->posts}
			WHERE post_type NOT IN ('revision', 'attachment', 'oembed_cache')
			AND post_status NOT IN ('trash', 'auto-draft')
			AND post_content != ''"
		);

		if ( ! is_array( $contents ) ) {
			return array(
				'ids'       => $ids,
				'filenames' => $filenames,
			);
		}

		foreach ( $contents as $content ) {
			self::extract_references_from_text( (string) $content, $ids, $filenames );
		}

		return array(
			'ids'       => $ids,
			'filenames' => $filenames,
		);
	}

	/**
	 * Extract attachment IDs and upload filenames from an arbitrary content/meta string.
	 *
	 * @param string $text      Text or HTML/JSON string to inspect.
	 * @param array  $ids       Reference map of attachment ID => true.
	 * @param array  $filenames Reference map of lowercase filename/path => true.
	 * @return void
	 */
	public static function extract_references_from_text( $text, &$ids, &$filenames ) {
		if ( '' === $text ) {
			return;
		}

		// wp-image-{ID} CSS class.
		if ( preg_match_all( '/wp-image-(\d+)/i', $text, $matches ) ) {
			foreach ( $matches[1] as $id ) {
				$ids[ (int) $id ] = true;
			}
		}

		// Gutenberg block JSON "id":123 or "mediaId":123.
		if ( preg_match_all( '/"(?:id|mediaId)"\s*:\s*(\d+)/', $text, $matches ) ) {
			foreach ( $matches[1] as $id ) {
				$ids[ (int) $id ] = true;
			}
		}

		// Gutenberg gallery "ids":[1,2,3] or shortcode [gallery ids="1,2,3"].
		if ( preg_match_all( '/"ids"\s*:\s*\[([0-9,\s]+)\]/', $text, $matches ) ) {
			foreach ( $matches[1] as $list ) {
				foreach ( WPFH_UM_Settings::parse_id_list( $list ) as $id ) {
					$ids[ $id ] = true;
				}
			}
		}
		if ( preg_match_all( '/\[gallery[^\]]*ids=["\']([0-9,\s]+)["\']/i', $text, $matches ) ) {
			foreach ( $matches[1] as $list ) {
				foreach ( WPFH_UM_Settings::parse_id_list( $list ) as $id ) {
					$ids[ $id ] = true;
				}
			}
		}

		// Direct wp-content/uploads/ paths.
		if ( preg_match_all( '#wp-content/uploads/([^\s"\'<>)\]]+)#i', $text, $matches ) ) {
			foreach ( $matches[1] as $rel_path ) {
				$clean = strtolower( rawurldecode( strtok( ltrim( $rel_path, '/' ), '?#' ) ) );
				if ( '' !== $clean ) {
					$filenames[ $clean ]               = true;
					$filenames[ basename( $clean ) ]   = true;
					$scaled_stripped                   = preg_replace( '/-\d+x\d+(?=\.[a-z0-9]+$)/i', '', $clean );
					if ( is_string( $scaled_stripped ) && '' !== $scaled_stripped ) {
						$filenames[ $scaled_stripped ]             = true;
						$filenames[ basename( $scaled_stripped ) ] = true;
					}
				}
			}
		}
	}

	/**
	 * Check whether an attachment or any of its registered thumbnail sizes appear in used filenames.
	 *
	 * @param string $attached_file  Relative path from _wp_attached_file.
	 * @param mixed  $meta           Attachment metadata array.
	 * @param array  $used_filenames Map of lowercase filename/path => true.
	 * @return bool
	 */
	private static function matches_used_filenames( $attached_file, $meta, $used_filenames ) {
		if ( '' === $attached_file || empty( $used_filenames ) ) {
			return false;
		}

		$rel_lower  = strtolower( ltrim( str_replace( '\\', '/', $attached_file ), '/' ) );
		$base_lower = strtolower( basename( $rel_lower ) );

		if ( isset( $used_filenames[ $rel_lower ] ) || isset( $used_filenames[ $base_lower ] ) ) {
			return true;
		}

		// Also check unscaled original filename if WordPress created a -scaled version.
		$unscaled = preg_replace( '/-scaled(?=\.[a-z0-9]+$)/i', '', $base_lower );
		if ( is_string( $unscaled ) && isset( $used_filenames[ $unscaled ] ) ) {
			return true;
		}

		if ( is_array( $meta ) && ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
			$dir = dirname( $rel_lower );
			foreach ( $meta['sizes'] as $size_data ) {
				if ( empty( $size_data['file'] ) ) {
					continue;
				}
				$size_file = strtolower( (string) $size_data['file'] );
				$size_rel  = ( '.' !== $dir && '' !== $dir ) ? $dir . '/' . $size_file : $size_file;
				if ( isset( $used_filenames[ $size_file ] ) || isset( $used_filenames[ $size_rel ] ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Calculate total disk usage of an attachment including generated thumbnail sizes.
	 *
	 * @param string $file_path Absolute path to original file.
	 * @param mixed  $meta      Attachment metadata.
	 * @return int Bytes.
	 */
	public static function calculate_attachment_disk_bytes( $file_path, $meta ) {
		$bytes = 0;

		if ( '' !== $file_path && file_exists( $file_path ) ) {
			$size = filesize( $file_path );
			if ( false !== $size ) {
				$bytes += (int) $size;
			}

			if ( is_array( $meta ) && ! empty( $meta['sizes'] ) && is_array( $meta['sizes'] ) ) {
				$dir = trailingslashit( dirname( $file_path ) );
				foreach ( $meta['sizes'] as $size_data ) {
					if ( empty( $size_data['file'] ) ) {
						continue;
					}
					$thumb_path = $dir . $size_data['file'];
					if ( file_exists( $thumb_path ) ) {
						$thumb_size = filesize( $thumb_path );
						if ( false !== $thumb_size ) {
							$bytes += (int) $thumb_size;
						}
					}
				}
			}
		}

		return $bytes;
	}

	/**
	 * Safely trash or delete a single unused attachment.
	 *
	 * @param int  $attachment_id Attachment ID.
	 * @param bool $force_delete  Whether to permanently delete (bypassing trash).
	 * @return array{ok: bool, message: string, trashed: bool, freed_bytes: int}
	 */
	public static function delete_single_attachment( $attachment_id, $force_delete = false ) {
		$attachment_id = absint( $attachment_id );
		if ( $attachment_id <= 0 || 'attachment' !== get_post_type( $attachment_id ) ) {
			return array(
				'ok'          => false,
				'message'     => __( 'Attachment not found.', 'forgehub-unused-media' ),
				'trashed'     => false,
				'freed_bytes' => 0,
			);
		}

		$settings     = WPFH_UM_Settings::get_all();
		$excluded_ids = WPFH_UM_Settings::parse_id_list( $settings['exclude_ids'] );
		if ( in_array( $attachment_id, $excluded_ids, true ) ) {
			return array(
				'ok'          => false,
				'message'     => __( 'This attachment is on your protected whitelist.', 'forgehub-unused-media' ),
				'trashed'     => false,
				'freed_bytes' => 0,
			);
		}

		$upload_dir    = wp_upload_dir();
		$attached_file = (string) get_post_meta( $attachment_id, '_wp_attached_file', true );
		$file_path     = ( '' !== $attached_file && ! empty( $upload_dir['basedir'] ) )
			? trailingslashit( $upload_dir['basedir'] ) . ltrim( $attached_file, '/\\' )
			: '';
		$meta          = wp_get_attachment_metadata( $attachment_id );
		$freed_bytes   = self::calculate_attachment_disk_bytes( $file_path, $meta );

		$media_trash_enabled = defined( 'MEDIA_TRASH' ) && MEDIA_TRASH;
		$actually_force      = $force_delete || ! $media_trash_enabled;

		$deleted = wp_delete_attachment( $attachment_id, $actually_force );
		if ( false === $deleted || null === $deleted ) {
			return array(
				'ok'          => false,
				'message'     => __( 'Could not remove the attachment.', 'forgehub-unused-media' ),
				'trashed'     => false,
				'freed_bytes' => 0,
			);
		}

		// Remove from cached transient so reload stays accurate.
		self::remove_ids_from_cached_scan( array( $attachment_id ), $freed_bytes );

		return array(
			'ok'          => true,
			'message'     => $actually_force
				? __( 'Attachment permanently deleted.', 'forgehub-unused-media' )
				: __( 'Attachment moved to Trash.', 'forgehub-unused-media' ),
			'trashed'     => ! $actually_force,
			'freed_bytes' => $freed_bytes,
		);
	}

	/**
	 * Remove deleted/protected IDs from the cached scan transient.
	 *
	 * @param int[] $removed_ids Attachment IDs to remove.
	 * @param int   $freed_bytes Bytes reclaimed.
	 * @return void
	 */
	public static function remove_ids_from_cached_scan( $removed_ids, $freed_bytes = 0 ) {
		$cached = get_transient( WPFH_UM_Settings::SCAN_TRANSIENT );
		if ( ! is_array( $cached ) || empty( $cached['items'] ) ) {
			return;
		}

		$remove_map        = array_fill_keys( array_map( 'absint', $removed_ids ), true );
		$remaining         = array();
		$reclaimable_bytes = 0;

		foreach ( $cached['items'] as $item ) {
			$id = isset( $item['id'] ) ? absint( $item['id'] ) : 0;
			if ( isset( $remove_map[ $id ] ) ) {
				continue;
			}
			$remaining[]        = $item;
			$reclaimable_bytes += isset( $item['file_size'] ) ? (int) $item['file_size'] : 0;
		}

		$cached['items']             = $remaining;
		$cached['unused_count']      = count( $remaining );
		$cached['reclaimable_bytes'] = $reclaimable_bytes;
		$cached['reclaimable_human'] = size_format( $reclaimable_bytes );

		set_transient( WPFH_UM_Settings::SCAN_TRANSIENT, $cached, HOUR_IN_SECONDS );
	}
}
