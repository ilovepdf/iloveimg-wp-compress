<?php

namespace Ilove_Img_Compress;

/**
 * The admin-specific functionality of the plugin.
 *
 * @link       https://iloveimg.com/
 * @since      1.0.0
 *
 * @package    iloveimgcompress
 * @subpackage iloveimgcompress/admin
 */
class Ilove_Img_Compress_Plugin {


    /**
     * The current version of the plugin.
     *
     * @since    1.0.0
     * @access   public
     * @var      string    VERSION    The current version of the plugin.
     */
    const VERSION = '3.0.0';

    /**
     * The unique identifier of this plugin.
     *
     * @since    1.0.0
     * @access   public
     * @var      string    NAME    The string used to uniquely identify this plugin.
     */
    const NAME = 'Ilove_Img_Compress_plugin';

    /**
     * The unique nonce identifier.
     *
     * @since    1.0.6
     * @access   public
     * @var      string    $img_nonce    The string used to uniquely nonce identify.
     */
    protected static $img_nonce;

    /**
     * File formats.
     *
     * @since    2.2.6
     * @access   public
     * @var      array    $accepted_file_format    List of accepted file formats.
     */
    public static $accepted_file_format = array( 'image/jpeg', 'image/jpg', 'image/png', 'image/gif', 'image/svg+xml' );

    /**
     * This constructor defines the core functionality of the plugin.
     *
     * In this method, we set the plugin's name and version for reference throughout the codebase. We also load any necessary dependencies, define the plugin's locale for translation purposes, and set up hooks for the admin area.
     *
     * This constructor is executed when the plugin is initialized.
     *
     * @since    1.0.0
     */
    public function __construct() {
        add_action( 'admin_init', array( $this, 'admin_init' ) );
        // Register on wp_generate_attachment_metadata in the constructor so the hook fires
        // in every upload context (classic admin, Gutenberg/REST, WP-CLI, cron), not only
        // when admin_init runs. Priority 11 keeps compress AFTER watermark (priority 10).
        add_filter( 'wp_generate_attachment_metadata', array( $this, 'process_attachment' ), 11, 2 );
        // Registered on every request (REST, WP-CLI, cron too) so deletes never orphan backup files.
        add_action( 'delete_attachment', array( $this, 'before_delete_attachment' ) );
        // Hide the backup meta keys from custom-field edits (admin meta box, AJAX, REST).
        add_filter( 'is_protected_meta', array( $this, 'protect_backup_meta' ), 10, 2 );
        // Registered in the constructor (not admin_init) so it is present in admin-ajax and
        // WP-Cron contexts, where admin_init never fires.
        add_action( 'iloveimg_compress_auto_retry', array( $this, 'run_auto_retry' ), 10, 2 );
    }

    /**
     * Register all of the hooks related to the admin area functionality
     * of the plugin.
     *
     * This method is responsible for registering various hooks and filters specific to the admin area functionality of the plugin. These hooks and filters handle tasks such as enqueueing scripts, managing media columns, processing attachment metadata, and displaying notices.
     *
     * @since    1.0.0
     * @access   public
     */
    public function admin_init() {
        // create nonce
        self::$img_nonce = wp_create_nonce();

        // Enqueue scripts for the admin area.
        add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );

        // Manage media columns.
        add_filter( 'manage_media_columns', array( $this, 'column_id' ) );
        add_filter( 'manage_media_custom_column', array( $this, 'column_id_row' ), 10, 2 );
        add_filter( 'bulk_actions-upload', array( $this, 'add_bulk_compression_action' ) );
        add_filter( 'handle_bulk_actions-upload', array( $this, 'handle_bulk_compression_action' ), 10, 3 );
        add_filter( 'query_vars', array( $this, 'add_custom_query_vars' ) );

        // Handle AJAX requests for the library.
        add_action( 'wp_ajax_ilove_img_compress_library', array( $this, 'ilove_img_compress_library' ) );
        add_action( 'wp_ajax_ilove_img_compress_library_is_compressed', array( $this, 'ilove_img_compress_library_is_compressed' ) );
        add_action( 'wp_ajax_ilove_img_compress_restore_all', array( $this, 'ilove_img_restore_all' ) );
        add_action( 'wp_ajax_ilove_img_compress_clear_backup', array( $this, 'ilove_img_compress_clear_backup' ) );
        add_action( 'wp_ajax_ilove_img_compress_restore', array( $this, 'ilove_img_restore' ) );
        add_action( 'wp_ajax_ilove_img_compress_get_overview', array( $this, 'ilove_img_compress_get_overview' ) );

        // Display media information in the attachment submit box.
        add_action( 'attachment_submitbox_misc_actions', array( $this, 'show_media_info' ) );

        // Display admin notices.
        add_action( 'admin_notices', array( $this, 'show_notices' ) );

        // Add Thickbox functionality.
        add_thickbox();

        // Convert the legacy backup registry into per-attachment records (skips AJAX requests itself).
        Ilove_Img_Compress_Backup::maybe_migrate();

        if ( current_user_can( 'upload_files' ) ) {
            $this->register_image_version_filters();
        }
    }

    /**
     * Version the image URLs rendered in wp-admin so a compress or Restore shows at once.
     *
     * Only called from admin_init, so front-end URLs are untouched.
     *
     * @since 3.0.0
     *
     * @return void
     */
    public function register_image_version_filters(): void {
        add_filter( 'wp_get_attachment_image_src', array( $this, 'filter_image_src_version' ), 10, 1 );
        add_filter( 'wp_calculate_image_srcset', array( $this, 'filter_srcset_version' ), 10, 1 );
        add_filter( 'wp_prepare_attachment_for_js', array( $this, 'filter_attachment_js_version' ), 10, 1 );
    }

    /**
     * Add the file version to the URL returned by wp_get_attachment_image_src().
     *
     * @since 3.0.0
     *
     * @param array|false $image Array of image data (url, width, height, is_intermediate), or false.
     *
     * @return array|false The image data with a versioned URL, or the input unchanged.
     */
    public function filter_image_src_version( $image ) {
        if ( is_array( $image ) && isset( $image[0] ) && is_string( $image[0] ) && '' !== $image[0] ) {
            $image[0] = Ilove_Img_Compress_Resources::add_version_to_url( $image[0] );
        }

        return $image;
    }

    /**
     * Add the file version to every srcset candidate URL.
     *
     * @since 3.0.0
     *
     * @param mixed $sources The srcset sources keyed by width descriptor; other filters may pass a non-array.
     *
     * @return mixed The sources with versioned URLs, or the input unchanged.
     */
    public function filter_srcset_version( $sources ) {
        if ( ! is_array( $sources ) ) {
            return $sources;
        }

        foreach ( $sources as $key => $source ) {
            if ( is_array( $source ) && isset( $source['url'] ) && is_string( $source['url'] ) ) {
                $sources[ $key ]['url'] = Ilove_Img_Compress_Resources::add_version_to_url( $source['url'] );
            }
        }

        return $sources;
    }

    /**
     * Add the file version to the size URLs sent to the media grid and modal.
     *
     * The top-level "url" stays unversioned: it is the "File URL" field.
     *
     * @since 3.0.0
     *
     * @param mixed $response The attachment data prepared for JavaScript; other filters may pass a non-array.
     *
     * @return mixed The attachment data with versioned size URLs, or the input unchanged.
     */
    public function filter_attachment_js_version( $response ) {
        if ( ! is_array( $response ) || empty( $response['sizes'] ) || ! is_array( $response['sizes'] ) ) {
            return $response;
        }

        foreach ( $response['sizes'] as $size => $data ) {
            if ( is_array( $data ) && isset( $data['url'] ) && is_string( $data['url'] ) ) {
                $response['sizes'][ $size ]['url'] = Ilove_Img_Compress_Resources::add_version_to_url( $data['url'] );
            }
        }

        return $response;
    }

    /**
     * Shows an actionable notice when the compiled assets have not been built yet.
     */
    public function render_missing_build_notice() {
        printf(
            '<div class="notice notice-error"><p>%s</p></div>',
            wp_kses_post(
                sprintf(
                    /* translators: %s: command to run in the plugin directory. */
                    __( 'iLoveIMG: the build assets are missing. Run %s in the plugin directory.', 'iloveimg' ),
                    '<code>npm ci &amp;&amp; npm run build</code>'
                )
            )
        );
    }

    /**
     * Register scripts and styles for the admin area functionality of the plugin.
     *
     * This method is responsible for registering the necessary scripts and styles for the admin area functionality of the plugin.
     *
     * @since    1.0.0
     * @access   public
     */
    public function enqueue_scripts() {

        global $pagenow, $hook_suffix;

        if ( ( 'upload.php' === $pagenow || 'iloveimg_page_iloveimg-compress-admin-page' === $hook_suffix || 'iloveimg_page_iloveimg-watermark-admin-page' === $hook_suffix || 'media-new.php' === $pagenow || 'post.php' === $pagenow ) && get_current_screen()->post_type !== 'product' ) {

            $main_js = plugin_dir_path( __DIR__ ) . 'assets/js/main.min.js';

            // Los assets se generan con `npm run build` y están git-ignored; un clon fresco debe construirlos.
            if ( ! file_exists( $main_js ) ) {
                add_action( 'admin_notices', array( $this, 'render_missing_build_notice' ) );
                return;
            }

            // Enqueue the main JavaScript file with jQuery and wp-i18n dependencies.
            wp_enqueue_script(
                'iloveimg-compress-main',
                plugins_url( '/assets/js/main.min.js', __DIR__ ),
                array( 'jquery', 'wp-i18n', 'common' ),
                filemtime( plugin_dir_path( __DIR__ ) . 'assets/js/main.min.js' ),
                true
            );

            // Set translations for the script.
            wp_set_script_translations( 'iloveimg-compress-main', 'iloveimg', plugin_dir_path( __DIR__ ) . 'languages' );

            // Localize script with necessary data.
            wp_localize_script(
                'iloveimg-compress-main',
                'iloveimgCompress',
                array(
                    'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
                    'nonce'           => wp_create_nonce( 'iloveimg_compress_nonce' ),
                    'logoUrl'         => esc_url( plugins_url( '/assets/images/logo.svg', __DIR__ ) ),
                    // Max concurrent in-flight files for the client-side pool runner.
                    // Defaults to the (filtered) server gate so the client pool aligns with
                    // the server unless independently overridden via ilove_img_compress_bulk_concurrency.
                    'bulkConcurrency' => max( 1, (int) apply_filters( 'ilove_img_compress_bulk_concurrency', (int) apply_filters( 'ilove_img_compress_num_max_files', ILOVE_IMG_COMPRESS_NUM_MAX_FILES ) ) ),
                )
            );

            // Enqueue the main CSS file.
            wp_enqueue_style(
                self::NAME . '_admin',
                plugins_url( '/assets/css/app.min.css', __DIR__ ),
                array(),
                filemtime( plugin_dir_path( __DIR__ ) . 'assets/css/app.min.css' )
            );
        }
    }

    /**
     * Handle the AJAX request to compress images using the iLoveIMG library.
     *
     * This method is responsible for handling an AJAX request to compress images using the iLoveIMG library. It checks for the presence of an 'id' parameter in the POST request, initializes the Ilove_Img_Compress_Process class, and attempts to compress the specified attachment. If compression is successful, it renders the compression details; otherwise, it displays a message indicating the need for more files.
     *
     * @since 1.0.0
     * @access public
     */
    public function ilove_img_compress_library() {
        // Guarantee the job always completes even if the proxy/client disconnects mid-request.
        // The client-side poll loop depends on being able to reach a true terminal status (2 or 0).
        ignore_user_abort( true );

        // Nonce check runs first (before capability checks and before reading POST values)
        // so unauthenticated requests are rejected cheaply without touching user-data APIs.
        if ( ! isset( $_POST['imgnonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['imgnonce'] ) ), 'iloveimg_compress_nonce' ) ) {
            wp_send_json_error( null, 401 );
        }

        if ( ! current_user_can( 'upload_files' ) ) {
            wp_send_json_error( null, 403 );
        }
        $attachment_id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
        if ( ! $attachment_id || ! current_user_can( 'edit_post', $attachment_id ) ) {
            wp_send_json_error( null, 403 );
        }

        $ilove  = new Ilove_Img_Compress_Process();
        $images = $ilove->compress( $attachment_id );

        if ( ! empty( $images['skipped'] ) ) {
            // Already compressed: show the stored result. The hidden marker lets the bulk loop count it as skipped.
            Ilove_Img_Compress_Resources::render_compress_done_fragment( $attachment_id );
            echo '<span class="iloveimg-skipped" hidden></span>';
        } elseif ( ! $images['error'] ) {
            Ilove_Img_Compress_Resources::render_compress_done_fragment( $attachment_id );
        } else {
            $current_status = (int) get_post_meta( $attachment_id, 'iloveimg_status_compress', true );
            if ( 1 === $current_status || 3 === $current_status ) {
                // Job is queued/in-flight: emit the .iloveimg_compressing div so the
                // JS poller re-attaches and resolves to the terminal result.
                // page_render=false: this is the trigger response, NOT a cold render, so
                // the queued status MUST be kept (reset_if_stale would otherwise wipe a
                // fresh status=3 to 0 and suppress the poller).
                Ilove_Img_Compress_Resources::get_status_of_column( $attachment_id, false );
            } else {
                ?>
                <p><?php echo esc_html( $images['error_msg'] ); ?></p>
                <?php
            }
        }
        wp_die();
    }

    /**
     * Handle the AJAX request to check if an image is compressed and return appropriate responses.
     *
     * This method is responsible for handling an AJAX request to check the compression status of an image. It checks for the presence of an 'id' parameter in the POST request, retrieves the status of compression for the specified attachment, and based on the status, it returns different responses. If the status is 1 or 3, it returns a 500 HTTP response code. If the status is 2, it renders the compression details. If the status is 0 or not set, it returns a message indicating the need to try again or purchase more files.
     *
     * @since 1.0.0
     * @access public
     */
    public function ilove_img_compress_library_is_compressed() {

        // Nonce check runs first (before capability checks and before reading POST values)
        // so unauthenticated requests are rejected cheaply without touching user-data APIs.
        if ( ! isset( $_POST['imgnonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['imgnonce'] ) ), 'iloveimg_compress_nonce' ) ) {
            wp_send_json_error( null, 401 );
        }

        if ( ! current_user_can( 'upload_files' ) ) {
            wp_send_json_error( null, 403 );
        }
        $attachment_id = isset( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
        if ( ! $attachment_id || ! current_user_can( 'edit_post', $attachment_id ) ) {
            wp_send_json_error( null, 403 );
        }

        // reset_if_stale() resets timed-out 1/3 rows to 0 so they fall through below.
        // A fresh in-flight job (started within ILOVE_IMG_COMPRESS_PROCESS_TIMEOUT) is left as-is.
        $status_compress = Ilove_Img_Compress_Resources::reset_if_stale( $attachment_id );

        if ( 1 === $status_compress || 3 === $status_compress ) {
            // Genuinely in-flight: signal JS to keep polling with an unambiguous HTTP 202.
            // Using wp_die() (not http_response_code) so WordPress doesn't silently rewrite
            // the status to 200 via _ajax_wp_die_handler (the original bug cause).
            wp_die( '', '', array( 'response' => 202 ) );
        } elseif ( 2 === $status_compress ) {
            // Completed: return the detail fragment so JS can replace the cell in place.
            Ilove_Img_Compress_Resources::render_compress_done_fragment( $attachment_id );
        } else {
            // Status 0 — either never processed, failed, or just reset from a stale 1/3.
            esc_html_e( 'Try again or buy more credits', 'iloveimg' );
        }
        wp_die();
    }

    /**
     * Add the 'Status Compress' column to the media library if the plugin is activated.
     *
     * This method adds a new column titled 'Status Compress' to the media library columns array. The column is added only if the plugin is activated (indicated by a non-zero value). This column can be used to display the status of image compression.
     *
     * @param array $columns An array of existing columns in the media library.
     *
     * @return array An updated array of columns including the 'Status Compress' column, if applicable.
     *
     * @since 1.0.0
     * @access public
     */
    public function column_id( $columns ) {
        if ( (int) Ilove_Img_Compress_Resources::is_activated() === 0 ) {
            return $columns;
        }
        $columns['iloveimg_status_compress'] = _x( 'Compression status', 'column name', 'iloveimg' );
        return $columns;
    }

    /**
     * Handle the content of the 'Status Compress' column in the media library.
     *
     * This method is responsible for determining and displaying the content of the 'Status Compress' column in the media library. It checks if the current column name matches 'iloveimg_status_compress' and then calls a method to get and render the status for the corresponding media item.
     *
     * @param string $column_name The name of the current column being processed.
     * @param int    $column_id   The ID of the media item corresponding to the column.
     *
     * @since 1.0.0
     * @access public
     */
    public function column_id_row( $column_name, $column_id ) {
        if ( 'iloveimg_status_compress' === $column_name ) {
            Ilove_Img_Compress_Resources::get_status_of_column( $column_id );
        }
    }

    /**
     * Process attachment metadata and initiate asynchronous compression if conditions are met.
     *
     * This method processes the metadata of an attachment, updates the 'iloveimg_status_compress' post meta value to indicate that the image is not compressed, and then checks various conditions. If automatic compression is enabled, the user is logged in, and the plugin is activated, it updates the attachment metadata and initiates an asynchronous compression process for the attachment.
     *
     * @param array $metadata      The metadata of the attachment being processed.
     * @param int   $attachment_id The ID of the attachment being processed.
     *
     * @return array The updated metadata.
     *
     * @since 1.0.0
     * @access public
     */
    public function process_attachment( $metadata, $attachment_id ) {
        $file = get_post( $attachment_id );

        // Guard: get_post() returns null for missing/invalid attachments.
        // Dereferencing post_mime_type on null is a PHP 8.x warning and PHPStan fatal.
        if ( ! $file instanceof \WP_Post ) {
            return $metadata;
        }

        if ( ! in_array( $file->post_mime_type, self::$accepted_file_format, true ) ) {
            return $metadata;
        }

        // Idempotency guard: wp_generate_attachment_metadata can fire multiple times during the
        // client-side create→sideload→finalize upload flow (WP 5.7+). If this attachment was
        // already auto-dispatched within the last 120s, make this a FULL no-op — do not reset the
        // status (which would clobber an in-flight or finished job) and do not re-dispatch.
        if ( get_transient( 'iloveimg_compress_autodispatch_' . $attachment_id ) ) {
            return $metadata;
        }

        update_post_meta( $attachment_id, 'iloveimg_status_compress', 0 ); // status no compressed

        if ( (int) Ilove_Img_Compress_Resources::is_auto_compress() === 1 && Ilove_Img_Compress_Resources::is_loggued() && (int) Ilove_Img_Compress_Resources::is_activated() === 1 && ! Ilove_Img_Compress_Backup::has_backup( (int) $attachment_id ) ) {
            set_transient( 'iloveimg_compress_autodispatch_' . $attachment_id, 1, 120 );
            wp_update_attachment_metadata( $attachment_id, $metadata );
            $this->async_compress( $attachment_id );
        }

        return $metadata;
    }

    /**
     * Initiate an asynchronous image compression request for the specified attachment.
     *
     * This method initiates an asynchronous image compression request by making a POST request to the WordPress admin-ajax endpoint. It provides the necessary parameters, including the 'action' as 'ilove_img_compress_library' and the 'id' of the attachment to be compressed.

     * @param int $attachment_id The ID of the attachment to be compressed.
     *
     * @since 1.0.0
     * @access public
     */
    public function async_compress( $attachment_id ) {
        $args = array(
            'method'    => 'POST',
            'timeout'   => 0.01,
            'blocking'  => false,
            'body'      => array(
                'action'   => 'ilove_img_compress_library',
                'id'       => $attachment_id,
                'imgnonce' => wp_create_nonce( 'iloveimg_compress_nonce' ),
            ),
            'cookies'   => $_COOKIE,
            'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
        );
        wp_remote_post( admin_url( 'admin-ajax.php' ), $args );
    }

    /**
     * Display admin notices based on various conditions.
     *
     * This method is responsible for displaying admin notices in the WordPress admin area. It checks for different conditions, including the user's login status, potential account errors, and limitations on file usage. Based on these conditions, it displays appropriate notices to inform the user about their status and provide necessary actions.

     * @since 1.0.0
     * @access public
     */
    public function show_notices() {
        if ( ! Ilove_Img_Compress_Resources::is_loggued() && get_current_screen()->parent_base !== 'iloveimg-admin-page' ) {
            ?>
            <div class="notice notice-warning is-dismissible">
                <p><strong>iLoveIMG</strong> - <?php esc_html_e( 'Please log in or sign up to continue.', 'iloveimg' ); ?> <a href="<?php echo esc_url( admin_url( 'admin.php?page=iloveimg-compress-admin-page' ) ); ?>"><?php echo esc_html_x( 'Go to settings', 'button', 'iloveimg' ); ?></a></p>
            </div>
            <?php
        }

        if ( get_option( 'iloveimg_account_error' ) ) {
            $iloveimg_account_error = json_decode( get_option( 'iloveimg_account_error' ), true );

            if ( 'login' === $iloveimg_account_error['action'] ) :
				?>
                <div class="notice notice-error is-dismissible">
                    <p><?php esc_html_e( 'Incorrect email or password.', 'iloveimg' ); ?></p>
                </div>
            <?php endif; ?>
            <?php if ( 'register' === $iloveimg_account_error['action'] ) : ?>
                <div class="notice notice-error is-dismissible">
                    <p><?php esc_html_e( 'This email is already in use.', 'iloveimg' ); ?></p>
                </div>
            <?php endif; ?>
            <?php if ( 'register_limit' === $iloveimg_account_error['action'] ) : ?>
                <div class="notice notice-error is-dismissible">
                    <p><?php esc_html_e( 'You\'ve reached the maximum number of users for this plugin. Please log in with an existing user.', 'iloveimg' ); ?></p>
                </div>
            <?php endif; ?>
            <?php

        }
        // do query
        if ( get_option( 'iloveimg_account' ) ) {
            $account = json_decode( get_option( 'iloveimg_account' ), true );
            if ( ! array_key_exists( 'error', $account ) ) {
                $token    = $account['token'];
                $response = wp_remote_get(
                    add_query_arg( 'v', ILOVE_IMG_COMPRESS_API_CLIENT_VERSION, ILOVE_IMG_COMPRESS_USER_URL . '/' . $account['id'] ),
                    array(
                        'headers' => array( 'Authorization' => 'Bearer ' . $token ),
                    )
                );

                if ( is_wp_error( $response ) ) {
					?>
                    <div class="notice notice-error is-dismissible">
                        <p><strong>iLoveIMG</strong> - <?php echo wp_kses_post( $response->get_error_message() ); ?> </p>
                    </div>
                    <?php
                } elseif ( 200 === (int) $response['response']['code'] ) {
                    $account = json_decode( $response['body'], true );

                    if ( ! Ilove_Img_Compress_Resources::has_credits( $account ) ) {
						?>
                        <div class="notice notice-warning is-dismissible">
                            <p><strong>iLoveIMG</strong> - <?php esc_html_e( 'You\'re out of credits!', 'iloveimg' ); ?> <a href="https://iloveapi.com/pricing" target="_blank"><?php echo esc_html_x( 'Buy more credits', 'button', 'iloveimg' ); ?></a></p>
                        </div>
						<?php
                    }
                }
            }
        }

        if ( get_current_screen()->parent_base === 'upload' && get_query_var( 'iloveimg-bulk-compression' ) === 'nojs' ) {
            ?>
            <div class="notice notice-info is-dismissible">
                <p><?php esc_html_e( 'Bulk compression requires JavaScript. Please enable it and try again.', 'iloveimg' ); ?></p>
            </div>
            <?php
        }

        // Option C: warn only when both auto-processes are on but cooperation cannot run.
        // This happens when one plugin is too old to expose the handoff version constant.
        // We never disable any toggle — the notice tells the user how to resolve the skew.
        if (
            (int) Ilove_Img_Compress_Resources::is_auto_compress() === 1
            && self::check_iloveimg_plugins_is_activated()
            && ! self::watermark_cooperation_ready()
        ) {
            $wm_opts    = json_decode( (string) get_option( 'iloveimg_options_watermark', '' ), true );
            $auto_wm_on = is_array( $wm_opts ) && isset( $wm_opts['iloveimg_field_autowatermark'] );
            if ( $auto_wm_on ) {
                ?>
                <div class="notice notice-warning is-dismissible">
                    <p><strong>iLoveIMG</strong> - <?php esc_html_e( 'Both auto-compress and auto-watermark are enabled, but the plugins cannot coordinate because one is out of date. Update both plugins, or disable one auto-process, to avoid a transformation being skipped.', 'iloveimg' ); ?></p>
                </div>
                <?php
            }
        }

        // Per-file processing notices written by the async worker (success/error per attachment).
        self::render_and_clear_notices();
    }

    /**
     * Display iLoveIMG information in the media details section.
     *
     * This method is responsible for displaying iLoveIMG-related information in the media details section of a post or media item. It retrieves the compression status and information about compressed image sizes and renders the appropriate content accordingly.

     * @since 1.0.0
     * @access public
     * @param \WP_Post $post Post object.
     */
    public function show_media_info( $post ) {

        if ( in_array( $post->post_mime_type, self::$accepted_file_format, true ) ) {

            echo '<div class="misc-pub-section iloveimg-compress-images">';
            echo '<h4>';
            echo esc_attr_x( 'iLoveIMG Compress', 'Subtitle for individual page of the file', 'iloveimg' );
            echo '</h4>';
            echo '<div class="iloveimg-container">';
            echo '<table><tr><td>';
            $status_compress = get_post_meta( $post->ID, 'iloveimg_status_compress', true );

            $images_compressed = Ilove_Img_Compress_Resources::get_sizes_compressed( $post->ID );

            if ( 2 === (int) $status_compress ) {
                Ilove_Img_Compress_Resources::render_compress_details( $post->ID );
                Ilove_Img_Compress_Resources::render_button_restore( $post->ID );
            } else {
                Ilove_Img_Compress_Resources::get_status_of_column( $post->ID );
            }
            echo '</td></tr></table>';
            echo '</div>';
            echo '</div>';
        }
    }

    /**
     * Return Nonce seucrity code.
     *
     * @since 1.0.6
     * @access public
     */
    public static function get_img_nonce() {
        return self::$img_nonce;
    }

    /**
     * Check if any 'iloveimg' related plugins are activated.
     *
     * This function iterates through all installed plugins and checks if any of them are related to 'iloveimg'. It specifically
     * looks for plugins with names that start with 'iloveimg'. If such a plugin is found, it further checks if it is active.
     * If an active 'iloveimg' plugin related to 'watermark' is found, it returns true.
     *
     * @since 1.0.6
     * @return bool True if an active 'iloveimg' related plugin is found, false otherwise.
     */
    public static function check_iloveimg_plugins_is_activated() {
        $all_plugins = get_plugins();

        $iloveimg_watermark_found = false;

        foreach ( $all_plugins as $plugin_file => $plugin_info ) {

            if ( strpos( $plugin_file, 'iloveimg' ) || strpos( $plugin_file, 'ilove-img' ) ) {

                if ( is_plugin_active( $plugin_file ) ) {

                    if ( strpos( $plugin_file, 'watermark' ) !== false ) {
                        $iloveimg_watermark_found = true;

                        return $iloveimg_watermark_found;
                    }
                }
            }
        }

        return $iloveimg_watermark_found;
    }

    // -------------------------------------------------------------------------
    // Cross-plugin cooperation helpers (T1/T3 — auto-process dual-plugin fix)
    // -------------------------------------------------------------------------

    /**
     * Whether the sibling watermark plugin is active AND exposes the cooperation contract.
     *
     * Reuses check_iloveimg_plugins_is_activated() for the "active" check and adds the
     * defined() guard so the C warning fires only when cooperation is impossible (version
     * skew), not when both plugins are cooperating correctly.
     *
     * @since 1.0.0
     * @return bool
     */
    public static function watermark_cooperation_ready(): bool {
        return self::check_iloveimg_plugins_is_activated() && defined( 'ILOVE_IMG_WM_HANDOFF_VERSION' );
    }

    /**
     * Append one per-file notice to the site-wide transient queue.
     *
     * Written by the async worker (no current user) and read on the next admin page
     * load via show_notices() → render_and_clear_notices(). Mirrors ilovepdf-wp's
     * Admin_Notice mechanism without adding a new file (YAGNI).
     *
     * @since 1.0.0
     *
     * @param string $message Plain-text message; will be escaped on output.
     * @param string $type    Notice type: 'success' or 'error'.
     */
    public static function add_notice( string $message, string $type ): void {
        $notices   = get_site_transient( 'iloveimg_compress_notices' );
        $notices   = is_array( $notices ) ? $notices : array();
        $notices[] = array(
            'message' => $message,
            'type'    => $type,
        );
        set_site_transient( 'iloveimg_compress_notices', $notices, ILOVE_IMG_COMPRESS_NOTICE_TTL );
    }

    /**
     * Render and immediately clear the per-file notice queue.
     *
     * Called from show_notices() so notices appear on the next admin page load.
     * Deletes the transient first to prevent double-display on concurrent page loads.
     *
     * @since 1.0.0
     */
    public static function render_and_clear_notices(): void {
        $notices = get_site_transient( 'iloveimg_compress_notices' );
        if ( ! is_array( $notices ) || empty( $notices ) ) {
            return;
        }
        delete_site_transient( 'iloveimg_compress_notices' );
        foreach ( $notices as $notice ) {
            if ( ! is_array( $notice ) || ! isset( $notice['message'], $notice['type'] ) ) {
                continue;
            }
            ?>
            <?php // `inline` opts these out of WP core's common.js notice relocation (which otherwise moves them below the first .wrap h1/h2, e.g. the "Summary" heading); keeps them at the top of the page. ?>
            <div class="ipdf-notice ilovepdf-base__layout-flex notice notice-<?php echo esc_attr( (string) $notice['type'] ); ?> is-dismissible inline">
                <figure class="ipdf-logo ilovepdf-base__layout-flex ilovepdf-base__layout-items--center">
                    <img src="<?php echo esc_url( ILOVE_IMG_COMPRESS_PLUGIN_URL . 'assets/images/logo.svg' ); ?>" alt="logo iloveimg" />
                </figure>
                <p><?php echo esc_html( (string) $notice['message'] ); ?></p>
            </div>
            <?php
        }
    }

    /**
     * Schedule one auto-retry cron event for the given attachment ID.
     *
     * Guarded by wp_next_scheduled so duplicate events are never registered.
     * Backoff delays: 60s (attempt 1), 180s (attempt 2), 300s (attempt 3).
     *
     * @since 1.0.0
     *
     * @param int $id      Attachment ID.
     * @param int $attempt Attempt number (1-indexed, clamped to RETRY_MAX).
     */
    public static function schedule_auto_retry( int $id, int $attempt = 1 ): void {
        if ( $attempt > ILOVE_IMG_COMPRESS_RETRY_MAX ) {
            return;
        }
        $delays = array(
            1 => ILOVE_IMG_COMPRESS_RETRY_DELAY_1,
            2 => ILOVE_IMG_COMPRESS_RETRY_DELAY_2,
            3 => ILOVE_IMG_COMPRESS_RETRY_DELAY_3,
        );
        $delay  = isset( $delays[ $attempt ] ) ? $delays[ $attempt ] : ILOVE_IMG_COMPRESS_RETRY_DELAY_3;

        if ( ! wp_next_scheduled( 'iloveimg_compress_auto_retry', array( $id, $attempt ) ) ) {
            wp_schedule_single_event( time() + $delay, 'iloveimg_compress_auto_retry', array( $id, $attempt ) );
        }
    }

    /**
     * Cron callback: re-dispatch the compress worker for a parked attachment.
     *
     * Short-circuits without spending a credit when the attachment is already done
     * (status 2 or result meta present). Reschedules the next attempt as a safety
     * net if still within the retry budget.
     *
     * @since 1.0.0
     *
     * @param int $id      Attachment ID.
     * @param int $attempt Current attempt number (1-indexed).
     */
    public function run_auto_retry( int $id, int $attempt ): void {
        if ( ! $id ) {
            return;
        }

        // Short-circuit: already done by status.
        if ( 2 === (int) get_post_meta( $id, 'iloveimg_status_compress', true ) ) {
            return;
        }

        // Short-circuit: result meta present (defense in depth, mirrors the compress() skip guard).
        $stored = get_post_meta( $id, 'iloveimg_compress', true );
        if ( is_array( $stored ) ) {
            foreach ( $stored as $size_data ) {
                if ( is_array( $size_data ) && isset( $size_data['compressed'] ) && (int) $size_data['compressed'] > 0 ) {
                    return;
                }
            }
        }

        // Re-dispatch the async worker; the AJAX handler's skip guards prevent double-charging.
        $this->async_compress( $id );

        // Schedule the next retry as a net in case this dispatch is also lost.
        if ( $attempt < ILOVE_IMG_COMPRESS_RETRY_MAX ) {
            self::schedule_auto_retry( $id, $attempt + 1 );
        }
    }

    /**
     * Handle the AJAX request to restore every backed-up image, one batch per request.
     *
     * The client sends the returned `cursor` back until `done` is true. The cursor moves past
     * failed images too, so the loop always ends; failed images keep their backup for a retry.
     *
     * @since 2.1.0
     */
    public function ilove_img_restore_all() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( __( 'You are not allowed to perform this action.', 'iloveimg' ), 403 );
        }

        check_ajax_referer( 'iloveimg_compress_nonce', 'nonce' );

        $batch_size = 10;
        $cursor     = isset( $_POST['cursor'] ) ? absint( $_POST['cursor'] ) : 0;

        // One extra ID tells whether more images remain after this batch.
        $ids      = Ilove_Img_Compress_Backup::get_restorable_ids( $cursor, $batch_size + 1 );
        $restored = 0;
        $failed   = array();

        foreach ( array_slice( $ids, 0, $batch_size ) as $attachment_id ) {
            $result = Ilove_Img_Compress_Backup::restore( $attachment_id );

            if ( is_wp_error( $result ) ) {
                $failed[] = array(
                    'id'      => $attachment_id,
                    'message' => $result->get_error_message(),
                );
            } else {
                ++$restored;
            }

            $cursor = $attachment_id;
        }

        wp_send_json_success(
            array(
                'done'     => count( $ids ) <= $batch_size,
                'cursor'   => $cursor,
                'restored' => $restored,
                'failed'   => $failed,
            )
        );
    }

    /**
     * Handle the AJAX request to restore an watermarked/compressed image.
     *
     * Copies the original back from the backup and verifies it before deleting the backup and
     * the processing state. Any failure keeps the backup, so the request can be retried.
     *
     * @since 2.1.0
     */
    public function ilove_img_restore() {

        if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), 'iloveimg_compress_nonce' ) ) {
            wp_send_json_error( __( 'Couldn\'t complete the request. Please refresh and try again.', 'iloveimg' ), 401 );
        }

        if ( ! current_user_can( 'upload_files' ) ) {
            wp_send_json_error( __( 'You do not have permission to process files.', 'iloveimg' ), 403 );
        }

        $attachment_id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
        if ( ! $attachment_id ) {
            wp_send_json_error( __( 'Error processing your request. Invalid Image ID', 'iloveimg' ), 400 );
        }

        if ( ! current_user_can( 'edit_post', $attachment_id ) ) {
            wp_send_json_error( __( 'You cannot edit this attachment.', 'iloveimg' ), 403 );
        }

        $result = Ilove_Img_Compress_Backup::restore( $attachment_id );

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( $result->get_error_message(), self::get_error_status( $result ) );
        }

        wp_send_json_success( __( 'File restored successfully.', 'iloveimg' ), 200 );
    }

    /**
     * HTTP status carried by a backup WP_Error, 500 when it has none.
     *
     * @param \WP_Error $error Error returned by Ilove_Img_Compress_Backup.
     * @return int
     */
    private static function get_error_status( \WP_Error $error ): int {
        $data = $error->get_error_data();

        return is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 500;
    }

    /**
     * Handle the AJAX request to clear the backup of both iLoveIMG plugins.
     *
     * Deletes every backup file and record. Replies with a JSON error when the backup folder
     * could not be removed completely.
     *
     * @since 2.1.0
     */
    public function ilove_img_compress_clear_backup() {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( __( 'You are not allowed to perform this action.', 'iloveimg' ), 403 );
        }

        check_ajax_referer( 'iloveimg_compress_nonce', 'nonce' );

        $result = Ilove_Img_Compress_Backup::clear_all();

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( $result->get_error_message(), self::get_error_status( $result ) );
        }

        wp_send_json_success( __( 'The backup was deleted.', 'iloveimg' ) );
    }

    /**
     * Delete a file from the backup.
     *
     * Runs on `delete_attachment`, before core removes the attachment's postmeta, so the backup
     * path can still be resolved. Core deletes the backup record meta afterwards.
     *
     * @since 2.2.6
     * @param int $post_id Attachment ID.
     */
    public function before_delete_attachment( $post_id ) {
        Ilove_Img_Compress_Backup::delete_for_attachment( (int) $post_id );
    }

    /**
     * Mark the backup meta keys as protected so users cannot edit them as custom fields.
     *
     * Without this, anyone who can edit an attachment could point its backup record at another
     * attachment's backup, or set the processed marker to suppress backup creation.
     *
     * @since 3.0.0
     *
     * @param bool   $is_protected Whether the key is protected.
     * @param string $meta_key     The meta key.
     *
     * @return bool True for the backup record and processed marker keys, the input otherwise.
     */
    public function protect_backup_meta( $is_protected, $meta_key ) {
        if ( Ilove_Img_Compress_Backup::RECORD_META === $meta_key || Ilove_Img_Compress_Backup::PROCESSED_META === $meta_key ) {
            return true;
        }

        return $is_protected;
    }

    /**
     * Add bulk action
     *
     * @since 2.2.11
     * @param array $actions An array of the available bulk actions.
     */
    public function add_bulk_compression_action( $actions ) {

        if ( get_option( 'iloveimg_account' ) ) {
            $actions['iloveimg_compress'] = _x( 'Compress', 'button', 'iloveimg' );
        }

        return $actions;
    }

    /**
     * Handle bulk compression action
     *
     * @since 2.2.11
     * @param string $redirect_to The redirect URL.
     * @param string $doaction The action being taken.
     * @param array  $post_ids An array of post IDs.
     */
    public function handle_bulk_compression_action( $redirect_to, $doaction, $post_ids ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- hook signature requires $post_ids; processing is browser-driven so it is intentionally unused.
        if ( 'iloveimg_compress' !== $doaction ) {
            return $redirect_to;
        }

        // Processing is browser-driven (sequential per-file AJAX). This server path is reached
        // only when JS did not intercept the submit (e.g. JS disabled) — never run the old
        // all-at-once foreach. Inform the user instead.
        return add_query_arg( 'iloveimg-bulk-compression', 'nojs', $redirect_to );
    }

    /**
     * Add custom query variables
     *
     * @since 2.2.11
     * @param array $qvars An array of query variables.
     */
    public function add_custom_query_vars( $qvars ) {
        $qvars[] = 'iloveimg-bulk-compression';

        return $qvars;
    }

    /**
     * Return current overview statistics as JSON (read-only, nonce + auth guarded).
     *
     * Reuses the existing static stat methods from Ilove_Img_Compress_Resources so
     * no logic is duplicated (YAGNI). Does not modify any data (read-only endpoint).
     *
     * @since 3.0.0
     */
    public function ilove_img_compress_get_overview() {
        if ( ! current_user_can( 'upload_files' ) || ! isset( $_POST['imgnonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['imgnonce'] ) ), 'iloveimg_compress_nonce' ) ) {
            wp_send_json_error( null, 403 );
        }

        $files_sizes      = Ilove_Img_Compress_Resources::get_files_sizes();
        $total_images     = Ilove_Img_Compress_Resources::get_total_images();
        $files_compressed = Ilove_Img_Compress_Resources::get_files_compressed();

        $original   = (int) $files_sizes[0];
        $compressed = (int) $files_sizes[1];

        $percent_saved      = $original > 0 ? (float) round( ( ( $original - $compressed ) * 100 ) / $original ) : 0.0;
        $percent_compressed = $total_images > 0 ? (float) round( ( $files_compressed * 100 ) / $total_images ) : 0.0;

        wp_send_json_success(
            array(
                'percent_saved'      => $percent_saved,
                'original_mb'        => (float) round( $original / 1024 / 1024, 2 ),
                'compressed_mb'      => (float) round( $compressed / 1024 / 1024, 2 ),
                'percent_compressed' => $percent_compressed,
                'total_images'       => $total_images,
                'files_compressed'   => $files_compressed,
            )
        );
    }
}
