<?php
/**
 * IloveIMG
 *
 * @link              https://iloveimg.com/
 * @since             1.0.4
 * @package           iloveimgcompress
 *
 * @wordpress-plugin
 * Plugin Name:       iLoveIMG
 * Plugin URI:        https://iloveapi.com/
 * Description:       Compress JPG, PNG, and GIF images in WordPress to speed up your site, improve SEO, and increase engagement.
 * Version:           3.0.0
 * Requires at least: 6.1
 * Requires PHP:      8.3
 * Author:            iLoveIMG
 * Author URI:        https://iloveimg.com/
 * License:           GPL-2.0+
 * License URI:       http://www.gnu.org/licenses/gpl-2.0.txt
 * Text Domain:       iloveimg
 * Domain Path:       /languages
 */

if ( ! defined( 'WPINC' ) ) {
    die;
}

// vendor/ está en .gitignore; sin él nada carga, así que mostramos un aviso en vez de un fatal error.
if ( ! file_exists( plugin_dir_path( __FILE__ ) . 'vendor/autoload.php' ) ) {
    add_action(
        'admin_notices',
        static function () {
            printf(
                '<div class="notice notice-error"><p>%s</p></div>',
                wp_kses_post(
                    sprintf(
                        /* translators: %s: command to run in the plugin directory. */
                        __( 'iLoveIMG: the Composer dependencies are missing. Run %s in the plugin directory, then deactivate and reactivate the plugin.', 'iloveimg' ),
                        '<code>composer install</code>'
                    )
                )
            );
        }
    );
    return;
}

require_once plugin_dir_path( __FILE__ ) . 'vendor/autoload.php';

if ( ini_get( 'max_execution_time' ) < 300 ) {
    set_time_limit( 300 );
}

$ilove_img_compress_upload_path = wp_upload_dir();

define( 'ILOVE_IMG_COMPRESS_REGISTER_URL', 'https://api.ilovepdf.com/v1/user' );
define( 'ILOVE_IMG_COMPRESS_LOGIN_URL', 'https://api.ilovepdf.com/v1/user/login' );
define( 'ILOVE_IMG_COMPRESS_USER_URL', 'https://api.ilovepdf.com/v1/user' );
define( 'ILOVE_IMG_COMPRESS_NUM_MAX_FILES', 3 );
if ( ! defined( 'ILOVE_IMG_COMPRESS_PROCESS_TIMEOUT' ) ) {
    define( 'ILOVE_IMG_COMPRESS_PROCESS_TIMEOUT', 300 );
}
define( 'ILOVE_IMG_COMPRESS_DB_VERSION', '1.1' );
define( 'ILOVE_IMG_COMPRESS_BACKUP_SCHEMA', 2 );
define( 'ILOVE_IMG_COMPRESS_UPLOAD_FOLDER', $ilove_img_compress_upload_path['basedir'] );
define( 'ILOVE_IMG_COMPRESS_BACKUP_FOLDER', $ilove_img_compress_upload_path['basedir'] . '/iloveimg-backup/' );
define( 'ILOVE_IMG_COMPRESS_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

// Cross-plugin cooperation contract version.
// Signals to the sibling watermark plugin that this build supports the
// do_action('iloveimg_auto_process_done') handoff. Bump when the contract changes.
define( 'ILOVE_IMG_COMPRESS_HANDOFF_VERSION', 1 );

// Bounded auto-retry: maximum number of attempts and stepped backoff delays (seconds).
define( 'ILOVE_IMG_COMPRESS_RETRY_MAX', 3 );
define( 'ILOVE_IMG_COMPRESS_RETRY_DELAY_1', 60 );
define( 'ILOVE_IMG_COMPRESS_RETRY_DELAY_2', 180 );
define( 'ILOVE_IMG_COMPRESS_RETRY_DELAY_3', 300 );

// Per-file processing notice transient TTL (~15 min to outlast the async upload→completion gap).
define( 'ILOVE_IMG_COMPRESS_NOTICE_TTL', 900 );

use Ilove_Img_Compress\Ilove_Img_Compress_Plugin;
use Ilove_Img_Compress\Ilove_Img_Compress_Resources;
use Ilove_Img_Compress\Ilove_Img_Compress_Serializer;
use Ilove_Img_Compress\Ilove_Img_Compress_Submenu;
use Ilove_Img_Compress\Ilove_Img_Compress_Submenu_Page;
use Ilove_Img_Compress\Ilove_Img_Compress_I18n;

// Client identifier for the "v" parameter, reported ONLY on the register/login/account requests
// (see Ilove_Img_Compress_Serializer and the account views), which the iLoveIMG API accepts.
// Ilove_Img_Compress_Plugin::VERSION is the single source of truth.
define( 'ILOVE_IMG_COMPRESS_API_CLIENT_VERSION', 'iloveimg-wp-compress.' . Ilove_Img_Compress_Plugin::VERSION );

// Iloveimg::setClientVersion() is called at the top of Ilove_Img_Compress_Process::compress()
// (pipeline entry) so the branded "v" is set immediately before each task is instantiated.
// Setting it per-pipeline-entry (rather than once at bootstrap) is intentional: the static
// Iloveimg class is shared with iloveimg-wp-watermark when both plugins are active in the same
// WordPress process, so each plugin must stamp its own branding immediately before its pipeline.

add_action( 'plugins_loaded', 'ilove_img_compress_custom_admin_settings' );

/**
 * Initialize custom admin settings for the iLoveIMG Compress plugin.
 *
 * This function initializes custom admin settings for the iLoveIMG Compress plugin, including
 * the serializer and submenu items.
 *
 * @since 1.0.0
 */
function ilove_img_compress_custom_admin_settings() {

    $serializer = new Ilove_Img_Compress_Serializer();
    $serializer->init();

    $plugin = new Ilove_Img_Compress_Submenu( new Ilove_Img_Compress_Submenu_Page() );
    $plugin->init();

    $i18 = new Ilove_Img_Compress_I18n();
    $i18->init();
}

/**
 * Add settings and bulk compress links to the plugin in the WordPress admin menu.
 *
 * This function adds links to the plugin's settings and bulk compress pages in the WordPress
 * admin menu.
 *
 * @since 1.0.0
 *
 * @param array $links An array of existing plugin links.
 *
 * @return array An updated array of plugin links with added settings and bulk compress links.
 */
function ilove_img_compress_add_plugin_page_settings_link( $links ) {
    $links[] = '<a href="' .
        admin_url( 'admin.php?page=iloveimg-compress-admin-page' ) .
        '">' . _x( 'Settings', 'button', 'iloveimg' ) . '</a>';
    $links[] = '<a href="' .
        admin_url( 'upload.php?page=iloveimg-media-page' ) .
        '">' . _x( 'Bulk Compress', 'button', 'iloveimg' ) . '</a>';
    return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), 'ilove_img_compress_add_plugin_page_settings_link' );

/**
 * Activation function for the iLoveIMG Compress plugin.
 *
 * This function is called when the plugin is activated. It sets the plugin's database version,
 * initializes default options if they don't exist, and updates settings related to image sizes.
 *
 * @since 1.0.0
 */
function ilove_img_compress_activate() {
    Ilove_Img_Compress_Resources::update_option( 'ilove_img_compress_db_version', ILOVE_IMG_COMPRESS_DB_VERSION, true );

    if ( ! file_exists( ILOVE_IMG_COMPRESS_BACKUP_FOLDER ) ) {
        wp_mkdir_p( ILOVE_IMG_COMPRESS_BACKUP_FOLDER );
    }

    if ( ! get_option( 'iloveimg_options_compress' ) ) {
        $iloveimg_thumbnails = array( 'full', 'thumbnail', 'medium', 'medium_large', 'large' );
        if ( ! extension_loaded( 'gd' ) ) {
            $iloveimg_thumbnails = array( 'full' );
        }

        Ilove_Img_Compress_Resources::update_option(
            'iloveimg_options_compress',
            wp_json_encode(
                array(
                    'iloveimg_field_sizes'            => $iloveimg_thumbnails,
                    'iloveimg_field_resize_full'      => 0,
                    'iloveimg_field_size_full_width'  => 2048,
                    'iloveimg_field_size_full_height' => 2048,
                    'iloveimg_field_backup'           => 'on',
                )
            ),
            true
        );
    } else {
        $old_data = get_option( 'iloveimg_options_compress' );

        if ( is_serialized( $old_data ) ) {
            $old_data_serialize = unserialize( get_option( 'iloveimg_options_compress' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
            Ilove_Img_Compress_Resources::update_option( 'iloveimg_options_compress', wp_json_encode( $old_data_serialize ), true );
        }
    }
}

register_activation_hook( __FILE__, 'ilove_img_compress_activate' );

/**
 * Deactivation function for the iLoveIMG Compress plugin.
 *
 * Clears any pending auto-retry cron events so no orphan jobs remain
 * after deactivation.
 *
 * @since 1.0.0
 */
function ilove_img_compress_deactivate() {
    wp_clear_scheduled_hook( 'iloveimg_compress_auto_retry' );
}

register_deactivation_hook( __FILE__, 'ilove_img_compress_deactivate' );

new Ilove_Img_Compress_Plugin();
