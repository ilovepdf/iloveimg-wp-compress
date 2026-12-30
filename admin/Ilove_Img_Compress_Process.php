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
     * @throws \Throwable Only internally: a 401 from the service is rethrown to the outer catch, which turns it into the credentials error.
     *
     * @since 1.0.0
     * @access public
     */
    public function compress( $images_id ) {
        global $wpdb;
        Iloveimg::setClientVersion( ILOVE_IMG_COMPRESS_API_CLIENT_VERSION );

        $file_mime_type = get_post_mime_type( $images_id );
        $images         = array();

        // Defaults keep the processed marker untouched for exits before the job sets it.
        $was_processed = true;
        $file_written  = false;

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

                    return array(
                        'error'     => true,
                        'error_msg' => $backup->get_error_message(),
                    );
                }

                // Read before the job writes anything: the marker is shared with the watermark plugin.
                $was_processed = Ilove_Img_Compress_Backup::is_processed( (int) $images_id );

                // Written whatever the backup toggle says, so a later backup never stores a processed file as the original.
                Ilove_Img_Compress_Backup::mark_processed( (int) $images_id );

                $failed          = array();
                $processed_paths = array();

                foreach ( $_sizes as $_size ) {
                    // C3: Guard wp_get_attachment_image_src() — returns false for missing/invalid sizes.
                    $image = wp_get_attachment_image_src( $images_id, $_size );

                    // For a size WordPress did not generate, it falls back to the full image URL with
                    // $image[3] === false. Compressing that file again under this size's name would
                    // count the original twice, so only `full` may use a non-intermediate result.
                    if ( ! is_array( $image ) || empty( $image[0] ) || ( 'full' !== $_size && empty( $image[3] ) ) ) {
                        $images[ $_size ] = $this->size_entry( 0, null, Ilove_Img_Compress_Resources::SIZE_STATUS_SKIPPED, Ilove_Img_Compress_Resources::SIZE_REASON_FILE_MISSING );
                        continue;
                    }

                    // H4: Resolve the absolute filesystem path using wp_upload_dir(),
                    // which is reliable in async (admin-ajax) context unlike $_SERVER['DOCUMENT_ROOT'].
                    $path_file = $this->resolve_source_path( $image[0] );

                    if ( '' === $path_file || ! file_exists( $path_file ) ) {
                        $images[ $_size ] = $this->size_entry( 0, null, Ilove_Img_Compress_Resources::SIZE_STATUS_SKIPPED, Ilove_Img_Compress_Resources::SIZE_REASON_FILE_MISSING );
                        continue;
                    }

                    $initial = (int) filesize( $path_file );

                    if ( ! in_array( $_size, $options_compress['iloveimg_field_sizes'], true ) ) {
                        $images[ $_size ] = $this->size_entry( $initial, null, Ilove_Img_Compress_Resources::SIZE_STATUS_SKIPPED, Ilove_Img_Compress_Resources::SIZE_REASON_NOT_SELECTED );
                        continue;
                    }

                    // Another size that resolves to the same file was already sent: compressing it again would
                    // count one file twice. Recorded before the service call so a failure is not retried for the alias.
                    if ( isset( $processed_paths[ $path_file ] ) ) {
                        $images[ $_size ] = $this->size_entry( $initial, null, Ilove_Img_Compress_Resources::SIZE_STATUS_SKIPPED, Ilove_Img_Compress_Resources::SIZE_REASON_SHARED_FILE );
                        continue;
                    }

                    $processed_paths[ $path_file ] = $_size;

                    try {
                        if ( 'full' === $_size ) {
                            if ( isset( $options_compress['iloveimg_field_resize_full'] ) && 'on' === $options_compress['iloveimg_field_resize_full'] ) {
                                $file_written = true;
                                $metadata     = wp_get_attachment_metadata( $images_id );
                                $editor       = wp_get_image_editor( $path_file );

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

                        $executed = $this->compress_file( $path_file, $file_written );
                    } catch ( \Throwable $e ) {
                        // Invalid credentials fail every size the same way: stop and show the credentials message.
                        if ( 401 === $e->getCode() ) {
                            throw $e;
                        }

                        error_log( sprintf( 'Compress size "%s" of attachment %d failed: %s', $_size, $images_id, $e->getMessage() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                        $executed = false;
                    }

                    if ( ! $executed ) {
                        $failed[]         = $_size;
                        $images[ $_size ] = $this->size_entry( $initial, null, Ilove_Img_Compress_Resources::SIZE_STATUS_FAILED, Ilove_Img_Compress_Resources::SIZE_REASON_API_ERROR );
                        continue;
                    }

                    // filesize() is cached per path and this one was measured before the download.
                    clearstatcache( true, $path_file );
                    $compressed_size = (int) filesize( $path_file );

                    if ( $compressed_size > 0 && $compressed_size < $initial ) {
                        $images[ $_size ] = $this->size_entry( $initial, $compressed_size, Ilove_Img_Compress_Resources::SIZE_STATUS_APPLIED );
                    } else {
                        $images[ $_size ] = $this->size_entry( $initial, $compressed_size, Ilove_Img_Compress_Resources::SIZE_STATUS_SKIPPED, Ilove_Img_Compress_Resources::SIZE_REASON_NOT_REDUCED );
                    }
                }

                $counts = Ilove_Img_Compress_Resources::count_size_outcomes( $images );

                // Nothing was compressed and something failed: keep the image retryable and name the failed sizes.
                if ( 0 === $counts['applied'] && $failed ) {
                    // Roll the marker back first, so a concurrent watermark job never sees a free status with the marker still set.
                    // A narrow cross-plugin race remains (needs locking across plugins); documented, not solved.
                    if ( ! $was_processed && ! $file_written ) {
                        Ilove_Img_Compress_Backup::unmark_processed( (int) $images_id );
                    }

                    update_post_meta( $images_id, 'iloveimg_status_compress', 0 );
                    delete_post_meta( $images_id, 'iloveimg_compress_started' );

                    return array(
                        'error'     => true,
                        'error_msg' => sprintf(
                            /* translators: %s: comma-separated list of image size names */
                            __( 'Could not compress these sizes: %s. Please try again.', 'iloveimg' ),
                            implode( ', ', $failed )
                        ),
                    );
                }

                update_post_meta( $images_id, 'iloveimg_compress', $images );
                update_post_meta( $images_id, 'iloveimg_status_compress', 2 ); // status compressed

                return array(
                    'error'  => false,
                    'images' => $images,
                );

            } else {
                update_post_meta( $images_id, 'iloveimg_status_compress', 3 ); // status queue
                // Stamp the started time so reset_if_stale() treats this queued row as fresh
                // and does not immediately reset it to 0 — mirrors watermark's behaviour.
                update_post_meta( $images_id, 'iloveimg_compress_started', time() );

                return array(
                    'error'     => true,
                    'error_msg' => __( 'Could not process the request.', 'iloveimg' ),
                );
            }
        } catch ( \Throwable $e ) { // H3: catch \Throwable so PHP 8.4 TypeError/Error are caught and status is not left stuck at 1.
            // Marker first, then the status (see the "nothing applied" exit above).
            if ( ! $was_processed && ! $file_written ) {
                Ilove_Img_Compress_Backup::unmark_processed( (int) $images_id );
            }

            update_post_meta( $images_id, 'iloveimg_status_compress', 0 );
            delete_post_meta( $images_id, 'iloveimg_compress_started' );
            error_log( 'Exception on Compress Method: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log

            $error_msg = __( 'Could not process the request.', 'iloveimg' );

            if ( 401 === $e->getCode() ) {
                $error_msg = __( 'Check your plugin credentials. If you deleted a project in your iLoveAPI account, try switching projects to correctly store your API keys.', 'iloveimg' );
            }

            return array(
                'error'     => true,
                'error_msg' => $error_msg,
            );
        }
    }

    /**
     * Compress one file in place with the iLoveIMG service.
     *
     * Kept separate so the API call is the only thing a test has to replace.
     *
     * The SDK signals failures with exceptions, which propagate; the falsy-result branch is only defensive.
     * `download()` is the only call that writes the file, so the flag is raised right before it.
     *
     * @param string $path_file    Absolute path of the file to compress.
     * @param bool   $file_written Set to true right before the result is downloaded over the file.
     *
     * @return bool False when the service returned no result; SDK exceptions propagate.
     *
     * @since 3.0.0
     */
    protected function compress_file( string $path_file, bool &$file_written ): bool {
        $my_task          = new CompressImageTask( $this->proyect_public, $this->secret_key );
        $file             = $my_task->addFile( $path_file );
        $execute_compress = $my_task->execute();

        if ( ! $execute_compress ) { /* @phpstan-ignore-line */
            return false;
        }

        $file_written = true;
        $my_task->download( dirname( $path_file ) );

        return true;
    }

    /**
     * Build the per-size entry stored in the `iloveimg_compress` meta.
     *
     * `initial` and `compressed` are always present so the previous plugin version can still read it.
     *
     * @param int         $initial    Original size in bytes (0 when there is no file).
     * @param int|null    $compressed Size in bytes after compression, or null when it was not compressed.
     * @param string      $status     A Ilove_Img_Compress_Resources::SIZE_STATUS_* value.
     * @param string|null $reason     A Ilove_Img_Compress_Resources::SIZE_REASON_* value; omitted for applied sizes.
     *
     * @return array<string, int|string|null> The entry.
     *
     * @since 3.0.0
     */
    private function size_entry( int $initial, ?int $compressed, string $status, ?string $reason = null ): array {
        $entry = array(
            'initial'    => $initial,
            'compressed' => $compressed,
            'status'     => $status,
        );

        if ( null !== $reason ) {
            $entry['reason'] = $reason;
        }

        return $entry;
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
