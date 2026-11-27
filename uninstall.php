<?php
/**
 * Uninstall cleanup for ForgeHub Unused Media Finder.
 *
 * @package ForgeHub_Unused_Media
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'wpfh_um_settings' );
delete_option( 'wpfh_um_last_scan' );
delete_option( 'wpfh_um_review_nudge' );
