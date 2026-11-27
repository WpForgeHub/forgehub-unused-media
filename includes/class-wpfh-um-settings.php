<?php
/**
 * Settings management for ForgeHub Unused Media & Orphan Image Finder.
 *
 * @package ForgeHub_Unused_Media
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WPFH_UM_Settings
 */
class WPFH_UM_Settings {

	/**
	 * Option name in wp_options.
	 */
	const OPTION_NAME = 'wpfh_um_settings';

	/**
	 * Transient key for cached scan results.
	 */
	const SCAN_TRANSIENT = 'wpfh_um_last_scan';

	/**
	 * Return default plugin settings.
	 *
	 * @return array
	 */
	public static function get_defaults() {
		return array(
			'include_non_images'        => false,
			'skip_recent_days'          => 0,
			'delete_mode'               => 'trash',
			'exclude_ids'               => '',
			'scan_limit'                => 500,
			'deep_scan_woocommerce'     => true,
			'deep_scan_elementor'       => true,
			'deep_scan_gutenberg'       => true,
			'deep_scan_custom_meta'     => true,
			'backup_before_bulk_delete' => true,
		);
	}

	/**
	 * Retrieve merged plugin settings.
	 *
	 * @return array
	 */
	public static function get_all() {
		$saved = get_option( self::OPTION_NAME, array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}
		return wp_parse_args( $saved, self::get_defaults() );
	}

	/**
	 * Sanitize settings array before saving.
	 *
	 * @param array $raw Raw input values.
	 * @return array
	 */
	public static function sanitize( $raw ) {
		if ( ! is_array( $raw ) ) {
			$raw = array();
		}

		$delete_mode = isset( $raw['delete_mode'] ) ? sanitize_key( $raw['delete_mode'] ) : 'trash';
		if ( ! in_array( $delete_mode, array( 'trash', 'permanent' ), true ) ) {
			$delete_mode = 'trash';
		}

		$skip_recent = isset( $raw['skip_recent_days'] ) ? absint( $raw['skip_recent_days'] ) : 0;
		if ( $skip_recent > 365 ) {
			$skip_recent = 365;
		}

		$scan_limit = isset( $raw['scan_limit'] ) ? absint( $raw['scan_limit'] ) : 500;
		if ( $scan_limit < 50 ) {
			$scan_limit = 50;
		} elseif ( $scan_limit > 5000 ) {
			$scan_limit = 5000;
		}

		$exclude_raw = isset( $raw['exclude_ids'] ) ? sanitize_text_field( (string) $raw['exclude_ids'] ) : '';
		$exclude_arr = self::parse_id_list( $exclude_raw );

		return array(
			'include_non_images'        => ! empty( $raw['include_non_images'] ),
			'skip_recent_days'          => $skip_recent,
			'delete_mode'               => $delete_mode,
			'exclude_ids'               => implode( ', ', $exclude_arr ),
			'scan_limit'                => $scan_limit,
			'deep_scan_woocommerce'     => ! empty( $raw['deep_scan_woocommerce'] ),
			'deep_scan_elementor'       => ! empty( $raw['deep_scan_elementor'] ),
			'deep_scan_gutenberg'       => ! empty( $raw['deep_scan_gutenberg'] ),
			'deep_scan_custom_meta'     => ! empty( $raw['deep_scan_custom_meta'] ),
			'backup_before_bulk_delete' => ! empty( $raw['backup_before_bulk_delete'] ),
		);
	}

	/**
	 * Parse a comma-separated list of positive integer IDs.
	 *
	 * @param string $csv Comma-separated IDs.
	 * @return int[]
	 */
	public static function parse_id_list( $csv ) {
		if ( '' === trim( (string) $csv ) ) {
			return array();
		}

		$parts = preg_split( '/[\s,]+/', (string) $csv );
		$ids   = array();
		if ( is_array( $parts ) ) {
			foreach ( $parts as $part ) {
				$id = absint( $part );
				if ( $id > 0 ) {
					$ids[ $id ] = $id;
				}
			}
		}

		return array_values( $ids );
	}

	/**
	 * Add a single attachment ID to the protected whitelist.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array Updated settings.
	 */
	public static function add_excluded_id( $attachment_id ) {
		$attachment_id = absint( $attachment_id );
		$settings      = self::get_all();
		if ( $attachment_id <= 0 ) {
			return $settings;
		}

		$ids = self::parse_id_list( $settings['exclude_ids'] );
		if ( ! in_array( $attachment_id, $ids, true ) ) {
			$ids[]                   = $attachment_id;
			$settings['exclude_ids'] = implode( ', ', $ids );
			update_option( self::OPTION_NAME, $settings );
		}

		return $settings;
	}
}
