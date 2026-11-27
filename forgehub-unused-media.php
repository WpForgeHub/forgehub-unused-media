<?php
/**
 * Plugin Name:       ForgeHub Unused Media & Orphan Image Finder
 * Plugin URI:        https://wpforgehub.com/product/unused-media/
 * Description:       Find unused media library attachments by scanning post content and featured images, then safely trash or delete orphan files one by one.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            WPForgeHub
 * Author URI:        https://wpforgehub.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       forgehub-unused-media
 * Domain Path:       /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WPFH_UM_VERSION', '1.0.0' );
define( 'WPFH_UM_FILE', __FILE__ );
define( 'WPFH_UM_PATH', plugin_dir_path( __FILE__ ) );
define( 'WPFH_UM_URL', plugin_dir_url( __FILE__ ) );

// <wpfh-pro-only>
/**
 * Freemius SDK helper wrapper (included only in the Pro build).
 *
 * @return object
 */
if ( ! function_exists( 'wpfh_um_fs' ) ) {
	function wpfh_um_fs() {
		global $wpfh_um_fs;

		if ( ! isset( $wpfh_um_fs ) ) {
			$fs_config = apply_filters(
				'wpfh_um_fs_config',
				array(
					'id'         => get_option( 'wpfh_um_fs_id', '' ),
					'public_key' => get_option( 'wpfh_um_fs_public_key', '' ),
				)
			);
			$force_pro = defined( 'WPFH_UM_FORCE_PRO' ) && WPFH_UM_FORCE_PRO;
			$fs_path   = WPFH_UM_PATH . 'freemius/start.php';

			if ( ! $force_pro && ! empty( $fs_config['id'] ) && ! empty( $fs_config['public_key'] ) && file_exists( $fs_path ) ) {
				require_once $fs_path;
				$wpfh_um_fs = fs_dynamic_init(
					array(
						'id'             => (string) $fs_config['id'],
						'slug'           => 'forgehub-unused-media',
						'type'           => 'plugin',
						'public_key'     => (string) $fs_config['public_key'],
						'is_premium'     => false,
						'has_addons'     => false,
						'has_paid_plans' => true,
						'menu'           => array(
							'slug'       => 'forgehub-unused-media',
							'first-path' => 'upload.php?page=forgehub-unused-media',
							'parent'     => array(
								'slug' => 'upload.php',
							),
						),
					)
				);
				$wpfh_um_fs->add_action( 'after_uninstall', 'wpfh_um_uninstall_cleanup' );
			} else {
				$wpfh_um_fs = new class( $force_pro ) {
					private $force_pro;

					public function __construct( $force_pro = false ) {
						$this->force_pro = (bool) $force_pro;
					}

					public function can_use_premium_code() {
						if ( $this->force_pro ) {
							return true;
						}
						// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
						return (bool) apply_filters( 'fs_can_use_premium_code__forgehub-unused-media', false );
					}

					public function is__premium_only() {
						return $this->can_use_premium_code();
					}

					public function is_plan( $plan ) {
						// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
						return (bool) apply_filters( 'fs_is_plan__forgehub-unused-media', false, $plan );
					}

					public function get_upgrade_url() {
						return 'https://wpforgehub.com/product/unused-media/#pricing';
					}
				};
			}
		}

		return $wpfh_um_fs;
	}

	wpfh_um_fs();
}

/**
 * Cleanup plugin data on uninstall (Pro build via after_uninstall hook).
 *
 * @return void
 */
function wpfh_um_uninstall_cleanup() {
	delete_option( 'wpfh_um_settings' );
	delete_option( 'wpfh_um_review_nudge' );
	delete_transient( 'wpfh_um_last_scan' );
}
// </wpfh-pro-only>

/**
 * Return the canonical upgrade URL.
 *
 * @return string
 */
function wpfh_um_get_upgrade_url() {
	$url = 'https://wpforgehub.com/product/unused-media/#pricing';
	// <wpfh-pro-only>
	if ( function_exists( 'wpfh_um_fs' ) ) {
		$url = wpfh_um_fs()->get_upgrade_url();
	}
	// </wpfh-pro-only>
	return $url;
}

/**
 * Check whether Pro features are available and licensed.
 *
 * @return bool
 */
function wpfh_um_is_pro() {
	$is_pro = false;
	// <wpfh-pro-only>
	$is_pro = file_exists( WPFH_UM_PATH . 'includes/pro/class-wpfh-um-pro.php' )
		&& function_exists( 'wpfh_um_fs' )
		&& wpfh_um_fs()->can_use_premium_code();
	// </wpfh-pro-only>
	return $is_pro;
}

/**
 * Main Plugin Bootstrap Class.
 */
final class WPFH_Unused_Media {

	/**
	 * Singleton instance.
	 *
	 * @var WPFH_Unused_Media|null
	 */
	private static $instance = null;

	/**
	 * Review nudge instance.
	 *
	 * @var WPFH_Review_Nudge|null
	 */
	private $review_nudge = null;

	/**
	 * Return singleton instance.
	 *
	 * @return WPFH_Unused_Media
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
		add_action( 'plugins_loaded', array( $this, 'init' ), 10 );
		add_filter( 'plugin_action_links_' . plugin_basename( WPFH_UM_FILE ), array( $this, 'action_links' ) );
		register_activation_hook( WPFH_UM_FILE, array( $this, 'on_activate' ) );
	}

	/**
	 * Initialize default options on first activation.
	 *
	 * @return void
	 */
	public function on_activate() {
		require_once WPFH_UM_PATH . 'includes/class-wpfh-um-settings.php';
		if ( false === get_option( WPFH_UM_Settings::OPTION_NAME, false ) ) {
			add_option( WPFH_UM_Settings::OPTION_NAME, WPFH_UM_Settings::get_defaults() );
		}
	}

	/**
	 * Initialize plugin modules.
	 *
	 * @return void
	 */
	public function init() {
		require_once WPFH_UM_PATH . 'includes/class-wpfh-review-nudge.php';
		require_once WPFH_UM_PATH . 'includes/class-wpfh-um-settings.php';
		require_once WPFH_UM_PATH . 'includes/class-wpfh-um-scanner.php';
		require_once WPFH_UM_PATH . 'includes/class-wpfh-um-admin.php';

		$this->review_nudge = new WPFH_Review_Nudge(
			array(
				'plugin_slug'   => 'forgehub-unused-media',
				'plugin_name'   => 'ForgeHub Unused Media & Orphan Image Finder',
				'option_prefix' => 'wpfh_um',
				'github_url'    => 'https://github.com/WpForgeHub/forgehub-unused-media',
				'min_actions'   => 5,
				'min_days'      => 7,
				'trigger_mode'  => 'or',
				'screens'       => array( 'media_page_forgehub-unused-media' ),
			)
		);
		$this->review_nudge->register();

		WPFH_UM_Admin::get_instance();

		// <wpfh-pro-only>
		if ( wpfh_um_is_pro() ) {
			$pro_file = WPFH_UM_PATH . 'includes/pro/class-wpfh-um-pro.php';
			if ( file_exists( $pro_file ) ) {
				require_once $pro_file;
				WPFH_UM_Pro::get_instance();
			}
		}
		// </wpfh-pro-only>
	}

	/**
	 * Return review nudge instance.
	 *
	 * @return WPFH_Review_Nudge|null
	 */
	public function get_review_nudge() {
		return $this->review_nudge;
	}

	/**
	 * Add Settings and calm Priority Support & Pro links to the Plugins screen.
	 *
	 * @param array $links Existing action links.
	 * @return array
	 */
	public function action_links( $links ) {
		$settings_url = admin_url( 'upload.php?page=forgehub-unused-media' );
		$custom_links = array(
			'<a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Settings', 'forgehub-unused-media' ) . '</a>',
		);

		if ( ! wpfh_um_is_pro() ) {
			$custom_links[] = '<a href="' . esc_url( wpfh_um_get_upgrade_url() ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Priority Support & Pro', 'forgehub-unused-media' ) . '</a>';
		}

		return array_merge( $custom_links, $links );
	}
}

WPFH_Unused_Media::get_instance();
