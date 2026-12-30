<?php
namespace Ilove_Img_Compress;

use Iloveimg\CompressImageTask;
use Iloveimg\Iloveimg;
use Iloveimg\ResizeImageTask;

/**
 * Class for handling image compression and processing using the iLoveIMG API.
 *
 * This class is responsible for image compression and processing tasks
 * using the iLoveIMG API. It provides methods for compressing images
 * and performing various image-related operations.
 *
 * @since 1.0.0
 */
class Ilove_Img_Compress_Process {

    /**
     * Public project key for iLoveIMG API.
     *
     * @var string $proyect_public The public project key for the iLoveIMG API.
     *
     * @since 1.0.0
     * @access public
     */
    public $proyect_public = '';

    /**
     * Secret key for iLoveIMG API.
     *
     * @var string $secret_key The secret key for the iLoveIMG API.
     *
     * @since 1.0.0
     * @access public
     */
    public $secret_key = '';

    /**
     * Compress and optimize images using the iLoveIMG service.
     *
     * This method handles the compression and optimization of images using the iLoveIMG service. It retrieves the project's API keys, checks if the images are ready for compression, and processes them accordingly. It also updates the status of the images during the compression process.
     *
     * @param int $images_id The ID of the image to compress.
     * @return array|false An array of compressed image data or false if compression fails.
     *                     An image that already has compression results returns `error => false, skipped => true`
     *                     with the stored `images` meta; one being compressed right now returns `error => true`.
     *                     Neither case writes anything.
     *
     * @since 1.0.0
     * @access public
     */
    public function compress( $images_id ) {
        global $wpdb;
        Iloveimg::setClientVersion( ILOVE_IMG_COMPRESS_API_CLIENT_VERSION );

        $images         = array();
        $file_mime_type = get_post_mime_type( $images_id );
        // Pre-initialised so the catch block always has a defined string even if an
        // exception fires before the attachment meta is reachable.
        $filename = '';

        try {

            if ( ! in_array( $file_mime_type, Ilove_Img_Compress_Plugin::$accepted_file_format, true ) ) {
                return array(
                    'error'     => true,
                    'error_msg' => sprintf(
                        /* translators: %d: ID of File */
                        __( 'File %d is not a valid image.', 'iloveimg' ),
                        $images_id
                    ),
                );
            }

            // Already compressed: report the stored result without touching the image, the status or the API.
            $stored = get_post_meta( $images_id, 'iloveimg_compress', true );
            if ( is_array( $stored ) ) {
                foreach ( $stored as $size_data ) {
                    if ( is_array( $size_data ) && isset( $size_data['compressed'] ) && (int) $size_data['compressed'] > 0 ) {
                        return array(
                            'error'   => false,
                            'skipped' => true,
                            'images'  => $stored,
                        );
                    }
                }
            }

            if ( $this->is_running( (int) $images_id ) ) {
                return array(
                    'error'     => true,
                    'error_msg' => __( 'This image is already being compressed.', 'iloveimg' ),
                );
            }

            if ( get_option( 'iloveimg_proyect' ) ) {
                $proyect              = explode( '#', get_option( 'iloveimg_proyect' ) );
                $this->proyect_public = $proyect[0];
                $this->secret_key     = $proyect[1];
            } elseif ( get_option( 'iloveimg_account' ) ) {
                $account              = json_decode( get_option( 'iloveimg_account' ), true );
                $this->proyect_public = $account['projects'][0]['public_key'];
                $this->secret_key     = $account['projects'][0]['secret_key'];
            }

            // Resolved once here so all terminal-outcome paths (success, failure, catch) share it.
            $filename = wp_basename( get_attached_file( $images_id ) );

            $files_processing = $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->postmeta WHERE meta_key = 'iloveimg_status_compress' AND meta_value = 1" ); // phpcs:ignore

            $image_watermark_processing = $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->postmeta WHERE meta_key = 'iloveimg_status_watermark' AND meta_value = 1 AND post_id =  " . $images_id ); // phpcs:ignore

            if ( $files_processing < (int) apply_filters( 'ilove_img_compress_num_max_files', ILOVE_IMG_COMPRESS_NUM_MAX_FILES ) && 0 === (int) $image_watermark_processing ) {
                update_post_meta( $images_id, 'iloveimg_status_compress', 1 ); // status compressing
                update_post_meta( $images_id, 'iloveimg_compress_started', time() );

                $_sizes = get_intermediate_image_sizes();

                array_unshift( $_sizes, 'full' );

                $options_compress = json_decode( get_option( 'iloveimg_options_compress' ), true );

                // The original must be backed up before any byte of the attached file changes.
                // On failure the image is left untouched and the job ends as failed (status 0).
                $backup = Ilove_Img_Compress_Backup::ensure_backup( (int) $images_id );

                if ( is_wp_error( $backup ) ) {
                    update_post_meta( $images_id, 'iloveimg_status_compress', 0 );
                    delete_post_meta( $images_id, 'iloveimg_compress_started' );
                    $backup_error_msg = $backup->get_error_message();
                    do_action( 'iloveimg_auto_process_done', (int) $images_id, 'compress', false );
                    Ilove_Img_Compress_Plugin::add_notice(
                        sprintf(
                            /* translators: 1: image filename; 2: error message */
                            __( '%1$s: %2$s', 'iloveimg' ),
                            $filename,
                            $backup_error_msg
                        ),
                        'error'
                    );

                    return array(
                        'error'     => true,
                        'error_msg' => $backup_error_msg,
                    );
                }

                // Written whatever the backup toggle says, so a later backup never stores a processed file as the original.
                Ilove_Img_Compress_Backup::mark_processed( (int) $images_id );

                foreach ( $_sizes as $_size ) {
                    // C3: Guard wp_get_attachment_image_src() — returns false for missing/invalid sizes.
                    $image = wp_get_attachment_image_src( $images_id, $_size );
                    if ( ! is_array( $image ) || empty( $image[0] ) ) {
                        continue;
                    }

                    // H4: Resolve the absolute filesystem path using wp_upload_dir(),
                    // which is reliable in async (admin-ajax) context unlike $_SERVER['DOCUMENT_ROOT'].
                    $path_file = $this->resolve_source_path( $image[0] );

                    if ( '' === $path_file || ! file_exists( $path_file ) ) {
                        continue;
                    }

                    $images[ $_size ] = array(
						'initial'    => filesize( $path_file ),
						'compressed' => null,
					);

                    if ( in_array( $_size, $options_compress['iloveimg_field_sizes'], true ) ) {
                        if ( 'full' === $_size ) {
                            if ( isset( $options_compress['iloveimg_field_resize_full'] ) && 'on' === $options_compress['iloveimg_field_resize_full'] ) {
                                $metadata = wp_get_attachment_metadata( $images_id );
                                $editor   = wp_get_image_editor( $path_file );

                                if ( ! is_wp_error( $editor ) ) {
                                    $editor->resize( $options_compress['iloveimg_field_size_full_width'], $options_compress['iloveimg_field_size_full_height'], false );
                                    $editor->save( $path_file );
                                    $resize             = $editor->get_size();
                                    $metadata['width']  = $resize['width'];
                                    $metadata['height'] = $resize['height'];

                                } else {
                                    $my_task = new ResizeImageTask( $this->proyect_public, $this->secret_key );
                                    $file    = $my_task->addFile( $path_file );
                                    $my_task->setPixelsWidth( $options_compress['iloveimg_field_size_full_width'] );
                                    $my_task->setPixelsHeight( $options_compress['iloveimg_field_size_full_height'] );
                                    $my_task->execute();
                                    $my_task->download( dirname( $path_file ) );
                                    list($width, $height) = getimagesize( $path_file );
                                    $metadata['width']    = $width;
                                    $metadata['height']   = $height;
                                }
                                wp_update_attachment_metadata( $images_id, $metadata );
                            }
                        }
                        $my_task          = new CompressImageTask( $this->proyect_public, $this->secret_key );
                        $file             = $my_task->addFile( $path_file );
                        $execute_compress = $my_task->execute();

                        if ( $execute_compress ) { /* @phpstan-ignore-line */
                            $my_task->download( dirname( $path_file ) );
                            $compressed_size = filesize( $path_file );

                            // Always set the compressed size after compression
                            $images[ $_size ]['compressed'] = $compressed_size;
                        } else {
                            // C1: Return a proper error array so callers that test $result['error'] behave correctly.
                            $c1_error_msg = __( 'Compression API returned no result.', 'iloveimg' );
                            update_post_meta( $images_id, 'iloveimg_status_compress', 0 );
                            delete_post_meta( $images_id, 'iloveimg_compress_started' );
                            do_action( 'iloveimg_auto_process_done', (int) $images_id, 'compress', false );
                            Ilove_Img_Compress_Plugin::add_notice(
                                sprintf(
                                    /* translators: 1: image filename; 2: error message */
                                    __( '%1$s: %2$s', 'iloveimg' ),
                                    $filename,
                                    $c1_error_msg
                                ),
                                'error'
                            );
                            return array(
                                'error'     => true,
                                'error_msg' => $c1_error_msg,
                            );
                        }
					}
                }
                update_post_meta( $images_id, 'iloveimg_compress', $images );
                update_post_meta( $images_id, 'iloveimg_status_compress', 2 ); // status compressed

                do_action( 'iloveimg_auto_process_done', (int) $images_id, 'compress', true );
                Ilove_Img_Compress_Plugin::add_notice(
                    __( 'Image compressed successfully.', 'iloveimg' ),
                    'success'
                );

                return array(
                    'error'  => false,
                    'images' => $images,
                );

            } else {
                update_post_meta( $images_id, 'iloveimg_status_compress', 3 ); // status queue
                // Stamp the started time so reset_if_stale() treats this queued row as fresh
                // and does not immediately reset it to 0 — mirrors watermark's behaviour.
                update_post_meta( $images_id, 'iloveimg_compress_started', time() );
                // Schedule a bounded retry so a parked job is never permanently lost.
                Ilove_Img_Compress_Plugin::schedule_auto_retry( (int) $images_id );

                return array(
                    'error'     => true,
                    'error_msg' => __( 'Could not process the request.', 'iloveimg' ),
                );
            }
        } catch ( \Throwable $e ) { // H3: catch \Throwable so PHP 8.4 TypeError/Error are caught and status is not left stuck at 1.
            update_post_meta( $images_id, 'iloveimg_status_compress', 0 );
            delete_post_meta( $images_id, 'iloveimg_compress_started' );
            error_log( 'Exception on Compress Method: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log

            $error_msg = __( 'Could not process the request.', 'iloveimg' );

            if ( 401 === $e->getCode() ) {
                $error_msg = __( 'Check your plugin credentials. If you deleted a project in your iLoveAPI account, try switching projects to correctly store your API keys.', 'iloveimg' );
            }

            do_action( 'iloveimg_auto_process_done', (int) $images_id, 'compress', false );
            Ilove_Img_Compress_Plugin::add_notice(
                sprintf(
                    /* translators: 1: image filename; 2: error message */
                    __( '%1$s: %2$s', 'iloveimg' ),
                    $filename,
                    $error_msg
                ),
                'error'
            );

            return array(
                'error'     => true,
                'error_msg' => $error_msg,
            );
        }
    }

    /**
     * Resolve an attachment image URL to an absolute filesystem path.
     *
     * Uses the uploads dir, which is correct in both sync and async (admin-ajax)
     * contexts, unlike $_SERVER['DOCUMENT_ROOT'] which may be absent in async requests.
     * The scheme, query string (e.g. the ?iloveimg_v= version), fragment and
     * percent-encoding are ignored.
     *
     * @param string $image_url The public URL of the attachment image.
     *
     * @return string The absolute filesystem path, or an empty string when the URL is outside the uploads directory.
     *
     * @since 3.0.0
     */
    private function resolve_source_path( string $image_url ): string {
        return Ilove_Img_Compress_Resources::get_upload_path_from_url( $image_url );
    }

    /**
     * Whether this plugin is compressing the image right now.
     *
     * Only status 1 with a start time inside the process timeout counts; a queued (3) or stale job does not.
     *
     * @param int $id Attachment ID.
     *
     * @return bool True when a fresh compress job is in flight.
     *
     * @since 3.0.0
     */
    private function is_running( int $id ): bool {
        $started = (int) get_post_meta( $id, 'iloveimg_compress_started', true );

        return 1 === (int) get_post_meta( $id, 'iloveimg_status_compress', true )
            && $started > 0
            && ( time() - $started ) < ILOVE_IMG_COMPRESS_PROCESS_TIMEOUT;
    }
}
