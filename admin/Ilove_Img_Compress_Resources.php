<?php
namespace Ilove_Img_Compress;

use WP_Query;

/**
 * Utility class for managing resources and functionality related to image compression.
 *
 * This class serves as a utility for managing various resources and functionality
 * associated with image compression within the iLoveIMG plugin. It includes methods
 * for handling image compression resources, status, and related operations.
 *
 * @since 1.0.0
 */
class Ilove_Img_Compress_Resources {

    /**
     * Query arg that carries the file version (<mtime>-<size>) on image URLs rendered in wp-admin.
     *
     * The plugin overwrites images in place, so the URL must change for browsers to fetch the
     * new bytes. Prefixed so it can never replace a third-party "v" argument.
     *
     * @since 3.0.0
     * @var string
     */
    const IMAGE_VERSION_ARG = 'iloveimg_v';

    /**
     * Outcome of a size: the compression result was applied and is smaller than the original.
     *
     * Same vocabulary as iloveimg-wp-watermark.
     *
     * @since 3.0.0
     * @var string
     */
    const SIZE_STATUS_APPLIED = 'applied';

    /**
     * Outcome of a size: it was not processed, or its result was discarded. See the SIZE_REASON_* constants.
     *
     * @since 3.0.0
     * @var string
     */
    const SIZE_STATUS_SKIPPED = 'skipped';

    /**
     * Outcome of a size: the compression service failed for it.
     *
     * @since 3.0.0
     * @var string
     */
    const SIZE_STATUS_FAILED = 'failed';

    /**
     * Reason: the size is not enabled in the plugin settings.
     *
     * @since 3.0.0
     * @var string
     */
    const SIZE_REASON_NOT_SELECTED = 'not_selected';

    /**
     * Reason: there is no URL or file for the size (including sizes WordPress did not generate).
     *
     * @since 3.0.0
     * @var string
     */
    const SIZE_REASON_FILE_MISSING = 'file_missing';

    /**
     * Reason: the service result is not smaller than the original.
     *
     * @since 3.0.0
     * @var string
     */
    const SIZE_REASON_NOT_REDUCED = 'not_reduced';

    /**
     * Reason: the compression service returned an error for the size.
     *
     * @since 3.0.0
     * @var string
     */
    const SIZE_REASON_API_ERROR = 'api_error';

    /**
     * Reason: another size of the image resolves to the same file, which was already processed.
     *
     * @since 3.0.0
     * @var string
     */
    const SIZE_REASON_SHARED_FILE = 'shared_file';

    /**
     * Get the outcome of one size entry stored in the `iloveimg_compress` meta.
     *
     * Uses the stored status when it is a known one. Entries written by previous versions have no status,
     * so it is derived from their `initial` / `compressed` bytes.
     *
     * @param mixed $entry One per-size entry (`initial`, `compressed`, and optionally `status` / `reason`).
     * @return array{status: string, reason: string} The outcome; `reason` is an empty string when there is none.
     *
     * @since 3.0.0
     */
    public static function get_size_outcome( $entry ) {
        if ( ! is_array( $entry ) ) {
            return array(
                'status' => self::SIZE_STATUS_SKIPPED,
                'reason' => '',
            );
        }

        $initial    = isset( $entry['initial'] ) ? (int) $entry['initial'] : 0;
        $compressed = isset( $entry['compressed'] ) ? (int) $entry['compressed'] : 0;
        $reduced    = $compressed > 0 && $compressed < $initial;

        // A stored "applied" is only trusted when the bytes agree, so the detail never divides by zero.
        if ( isset( $entry['status'] ) && is_string( $entry['status'] ) ) {
            $stored_is_valid = self::SIZE_STATUS_APPLIED === $entry['status']
                ? $reduced
                : in_array( $entry['status'], array( self::SIZE_STATUS_SKIPPED, self::SIZE_STATUS_FAILED ), true );

            if ( $stored_is_valid ) {
                return array(
                    'status' => $entry['status'],
                    'reason' => ( isset( $entry['reason'] ) && is_string( $entry['reason'] ) ) ? $entry['reason'] : '',
                );
            }
        }

        // Legacy entry: the old writer stored null only for sizes that were not selected.
        if ( ! isset( $entry['compressed'] ) ) {
            return array(
                'status' => self::SIZE_STATUS_SKIPPED,
                'reason' => self::SIZE_REASON_NOT_SELECTED,
            );
        }

        if ( $reduced ) {
            return array(
                'status' => self::SIZE_STATUS_APPLIED,
                'reason' => '',
            );
        }

        return array(
            'status' => self::SIZE_STATUS_SKIPPED,
            'reason' => self::SIZE_REASON_NOT_REDUCED,
        );
    }

    /**
     * Whether a size entry counts as compressed (its result was applied and is smaller).
     *
     * @param mixed $entry One per-size entry of the `iloveimg_compress` meta.
     * @return bool True when the size was compressed.
     *
     * @since 3.0.0
     */
    public static function is_size_compressed( $entry ) {
        return self::SIZE_STATUS_APPLIED === self::get_size_outcome( $entry )['status'];
    }

    /**
     * Count the outcomes of all sizes of an image.
     *
     * @param mixed $sizes The `iloveimg_compress` meta value (per-size entries keyed by size name).
     * @return array{applied: int, skipped: int, failed: int, total: int} Count per outcome and the total of sizes.
     *
     * @since 3.0.0
     */
    public static function count_size_outcomes( $sizes ) {
        $counts = array(
            'applied' => 0,
            'skipped' => 0,
            'failed'  => 0,
            'total'   => 0,
        );

        if ( ! is_array( $sizes ) ) {
            return $counts;
        }

        foreach ( $sizes as $entry ) {
            $status = self::get_size_outcome( $entry )['status'];

            ++$counts[ $status ];
            ++$counts['total'];
        }

        return $counts;
    }

    /**
     * Get an array of image size options for image type selection.
     *
     * This method retrieves an array of image size options to be used for image type selection
     * in the settings. It includes options for the original image as well as available image sizes.
     *
     * @return array An array of image size options.
     *
     * @since 1.0.0
     */
    public static function get_type_images() {
        global $_wp_additional_image_sizes;

        $width  = 0;
        $height = 0;

        $sizes   = array();
        $sizes[] = array(
            'field_id' => 'full',
            'type'     => 'checkbox',
            'label'    => _x( 'Original', 'input checkbox', 'iloveimg' ),
            'default'  => true,
        );
        foreach ( get_intermediate_image_sizes() as $_size ) {
            if ( in_array( $_size, array( 'thumbnail', 'medium', 'medium_large', 'large' ), true ) ) {
                $width  = get_option( "{$_size}_size_w" );
                $height = get_option( "{$_size}_size_h" );
            } elseif ( isset( $_wp_additional_image_sizes[ $_size ] ) ) {
                $width  = $_wp_additional_image_sizes[ $_size ]['width'];
                $height = $_wp_additional_image_sizes[ $_size ]['height'];
            }

            $sizes[] = array(
                'field_id' => $_size,
                'type'     => 'checkbox',
                'label'    => $_size . ' (' . ( ( 0 === (int) $width ) ? '?' : $width ) . 'x' . ( ( 0 === (int) $height ) ? '?' : $height ) . ')',
                'default'  => true,
            );

        }
        return $sizes;
    }

    /**
     * Calculate and return the savings achieved through image compression.
     *
     * This method calculates the percentage of savings achieved through image compression
     * by comparing the initial image size with the compressed image size.
     *
     * @param mixed $images The per-size entries (`iloveimg_compress` meta) with initial and compressed sizes.
     * @return float The percentage of savings achieved.
     *
     * @since 1.0.0
     */
    public static function get_saving( $images ) {
        $initial    = 0;
        $compressed = 0;
        if ( ! is_array( $images ) ) {
            return 0;
        }
        foreach ( $images as $image ) {
            // Only count sizes that were actually compressed.
            if ( self::is_size_compressed( $image ) ) {
                $initial    += $image['initial'];
                $compressed += $image['compressed'];
            }
        }

        if ( 0 !== $initial ) {
            return round( 100 - ( ( $compressed * 100 ) / $initial ) );
        } else {
            return 0;
        }
    }

    /**
     * Get the count of enabled image sizes selected in the plugin settings.
     *
     * This method retrieves and returns the count of enabled image sizes selected in the plugin settings.
     *
     * @return int The count of enabled image sizes.
     *
     * @since 1.0.0
     */
    public static function get_sizes_enabled() {
        $options_compress = json_decode( get_option( 'iloveimg_options_compress' ), true );
        $image_sizes      = isset( $options_compress['iloveimg_field_sizes'] ) ? $options_compress['iloveimg_field_sizes'] : array();
        $count            = 0;
        foreach ( $image_sizes as $image ) {
            if ( $image ) {
                ++$count;
            }
        }
        return $count;
    }

    /**
     * Check if automatic image compression is enabled in the plugin settings.
     *
     * This method checks if automatic image compression is enabled in the plugin settings
     * and returns 1 if it is enabled or 0 if it is not.
     *
     * @return int 1 if auto compression is enabled, 0 if not.
     *
     * @since 1.0.0
     */
    public static function is_auto_compress() {
        $options_compress = json_decode( get_option( 'iloveimg_options_compress' ), true );
        return ( isset( $options_compress['iloveimg_field_autocompress'] ) ) ? 1 : 0;
    }

    /**
     * Check if image compression is activated in the plugin settings.
     *
     * This method checks if image compression is activated in the plugin settings
     * and returns 1 if it is activated or 0 if it is not.
     *
     * @return int 1 if compression is activated, 0 if not.
     *
     * @since 1.0.0
     */
    public static function is_activated() {
        $options_compress = json_decode( get_option( 'iloveimg_options_compress' ), true );
        return ( isset( $options_compress['iloveimg_field_compress_activated'] ) ) ? 1 : 0;
    }

    /**
     * Get the count of image sizes that have been successfully compressed for a specific attachment.
     *
     * This method retrieves and returns the count of image sizes that have been successfully compressed
     * for a specific attachment identified by its column ID.
     *
     * @param int $column_id The ID of the attachment in the WordPress media library.
     * @return int The count of compressed image sizes for the attachment.
     *
     * @since 1.0.0
     */
    public static function get_sizes_compressed( $column_id ) {
        $images = get_post_meta( $column_id, 'iloveimg_compress', true );

        return self::count_size_outcomes( $images )['applied'];
    }

    /**
     * Check if the user is logged into the iLoveIMG service via the plugin.
     *
     * This method checks if the user is logged into the iLoveIMG service via the plugin
     * and returns true if logged in, or false if not logged in.
     *
     * @return bool True if the user is logged in, false if not logged in.
     *
     * @since 1.0.0
     */
    public static function is_loggued() {
        if ( get_option( 'iloveimg_account' ) ) {
            $account = json_decode( get_option( 'iloveimg_account' ), true );
            if ( array_key_exists( 'error', $account ) ) {
                return false;
            }
            return true;
        } else {
            return false;
        }
    }

    /**
     * Render the details of image compression for a specific attachment.
     *
     * This method generates and displays the details of image compression for a specific attachment
     * identified by its image ID. It includes information on each size of the image and its compression
     * status.
     *
     * @param int $image_id The ID of the attachment in the WordPress media library.
     *
     * @since 1.0.0
     */
    public static function render_compress_details( $image_id ) {
        $_sizes   = get_post_meta( $image_id, 'iloveimg_compress', true );
        $_sizes   = is_array( $_sizes ) ? $_sizes : array();
        $outcomes = self::count_size_outcomes( $_sizes );
        $saving   = self::get_saving( $_sizes );

        ?>
        <div id="iloveimg_detaills_compress_<?php echo (int) $image_id; ?>" style="display:none;">
            <table class="table__details__sizes">
                <tr>
                    <th><?php echo esc_html_x( 'File Name', 'column name', 'iloveimg' ); ?></th>
                    <th><?php echo esc_html_x( 'Original', 'column name', 'iloveimg' ); ?></th>
                    <th><?php echo esc_html_x( 'Compressed', 'column name', 'iloveimg' ); ?></th>
                </tr>
                <?php
                foreach ( $_sizes as $key => $size ) {
                    $outcome = self::get_size_outcome( $size );
                    $initial = ( is_array( $size ) && isset( $size['initial'] ) ) ? (int) $size['initial'] : 0;
                    ?>
                    <tr>
                        <td><?php echo esc_html( $key ); ?></td>
                        <td>
                            <?php
                            if ( $initial > 0 ) {
                                echo esc_html( round( $initial / 1024 ) . ' KB' );
                            } else {
                                echo '&mdash;';
                            }
                            ?>
                        </td>
                        <td>
                        <?php
                        if ( self::SIZE_STATUS_APPLIED === $outcome['status'] ) {
                            // Applied entries always have initial > 0, so there is no division by zero.
                            $percent = 100 - round( ( (int) $size['compressed'] * 100 ) / $initial );
                            echo esc_html( round( (int) $size['compressed'] / 1024 ) . ' KB' );
                            ?>
                            <small class="iloveimg__badge__percent">
                                <?php echo $percent >= 1 ? esc_html( '-' . (int) $percent . '%' ) : esc_html( '-<1%' ); ?>
                            </small>
                            <?php
                        } else {
                            echo esc_html( self::get_outcome_label( $outcome['status'], $outcome['reason'] ) );
                        }
                        ?>
                        </td>
                    </tr>
                    <?php
                }
                ?>
            </table>
        </div>
        <p><a href="#TB_inline?&width=550&height=440&inlineId=iloveimg_detaills_compress_<?php echo (int) $image_id; ?>" class="thickbox iloveimg_sizes_compressed" title="<?php echo esc_attr( get_the_title( $image_id ) ); ?>">
            <?php
            printf(
                esc_html(
                    /* translators: 1: number of compressed sizes, 2: total number of sizes */
                    _n( 'Compressed %1$d of %2$d size', 'Compressed %1$d of %2$d sizes', $outcomes['total'], 'iloveimg' )
                ),
                (int) $outcomes['applied'],
                (int) $outcomes['total']
            );
            ?>
        </a>
        <small class="iloveimg__badge__percent">
            <?php
            if ( $saving > 0 ) {
                echo esc_html( '-' . (int) $saving . '%' );
            } else {
                echo esc_html( '0%' );
            }
            ?>
        </small>
        <?php
        $notes = array();
        if ( $outcomes['skipped'] > 0 ) {
            /* translators: %d: number of skipped sizes */
            $notes[] = sprintf( _n( '%d skipped', '%d skipped', $outcomes['skipped'], 'iloveimg' ), $outcomes['skipped'] );
        }
        if ( $outcomes['failed'] > 0 ) {
            /* translators: %d: number of failed sizes */
            $notes[] = sprintf( _n( '%d failed', '%d failed', $outcomes['failed'], 'iloveimg' ), $outcomes['failed'] );
        }
        if ( $notes ) {
            ?>
            <span class="iloveimg-sizes-outcome"><?php echo esc_html( implode( ', ', $notes ) ); ?></span>
            <?php
        }
        ?>
        </p>
        <?php
    }

    /**
     * Get the translated label that explains why a size was not compressed.
     *
     * One message per status and reason pair, so translators get whole sentences. The raw service error
     * is never part of it.
     *
     * @param string $status A SIZE_STATUS_* value.
     * @param string $reason A SIZE_REASON_* value, or an empty string.
     * @return string The label.
     *
     * @since 3.0.0
     */
    private static function get_outcome_label( $status, $reason ) {
        if ( self::SIZE_STATUS_FAILED === $status ) {
            if ( self::SIZE_REASON_API_ERROR === $reason ) {
                return __( 'Failed: compression error', 'iloveimg' );
            }
            return __( 'Failed', 'iloveimg' );
        }

        switch ( $reason ) {
            case self::SIZE_REASON_NOT_SELECTED:
                return __( 'Skipped: not selected in settings', 'iloveimg' );
            case self::SIZE_REASON_FILE_MISSING:
                return __( 'Skipped: no file for this size', 'iloveimg' );
            case self::SIZE_REASON_NOT_REDUCED:
                return __( 'Skipped: no size reduction', 'iloveimg' );
            case self::SIZE_REASON_SHARED_FILE:
                return __( 'Skipped: same file as another size', 'iloveimg' );
            default:
                return __( 'Skipped', 'iloveimg' );
        }
    }

    /**
     * Return the effective compression status for an attachment, resetting stale in-flight rows.
     *
     * Only processing (status=1) and queued (status=3) rows can get stuck; 0 and 2 are terminal and
     * are returned unchanged.  A row is "stale" when its iloveimg_compress_started timestamp is
     * missing or older than ILOVE_IMG_COMPRESS_PROCESS_TIMEOUT seconds.  On a cold page render an
     * orphaned status=3 (queued) row is unconditionally reset to 0 because there is no persistent
     * queue-drain worker; a queued state left over from a previous request will never be processed, and
     * a missing timestamp can only mean no active worker is running.
     *
     * @param int  $column_id   Post/attachment ID.
     * @param bool $page_render True when called during a cold page render (e.g. get_status_of_column()).
     *                          A queued (status=3) row is unconditionally reset to idle on cold renders
     *                          because there is no queue-drain worker; the queued state is only valid
     *                          while the originating request is still alive.  Default false preserves
     *                          existing behaviour for poll-endpoint and bulk-action callers.
     * @return int Effective status (possibly reset to 0).
     */
    public static function reset_if_stale( int $column_id, bool $page_render = false ): int {
        $status = (int) get_post_meta( $column_id, 'iloveimg_status_compress', true );

        // Only processing (1) and queued (3) rows can be stuck; 0 and 2 are terminal.
        if ( 1 !== $status && 3 !== $status ) {
            return $status;
        }

        // On a cold page render an orphaned status=3 (queued) row must be cleared: there is
        // no persistent queue-drain worker, so a queued state left over from a previous request
        // will never be processed.  Status=1 is intentionally NOT cleared here — a genuinely
        // in-flight job still writes a fresh timestamp and must stay visible as "processing".
        if ( $page_render && 3 === $status ) {
            update_post_meta( $column_id, 'iloveimg_status_compress', 0 );
            delete_post_meta( $column_id, 'iloveimg_compress_started' );
            return 0;
        }

        $started = (int) get_post_meta( $column_id, 'iloveimg_compress_started', true );

        // Fresh, genuinely in-flight job: leave it alone to avoid racing the worker.
        if ( $started && ( time() - $started ) < ILOVE_IMG_COMPRESS_PROCESS_TIMEOUT ) {
            return $status;
        }

        // Stale (timed out) or legacy row with no timestamp: treat as failed → idle.
        update_post_meta( $column_id, 'iloveimg_status_compress', 0 );
        delete_post_meta( $column_id, 'iloveimg_compress_started' );
        return 0;
    }

    /**
     * Get and display the status of image compression for a specific attachment column.
     *
     * This method retrieves and displays the status of image compression for a specific attachment
     * column identified by its column ID. It checks the image's MIME type and the status of compression
     * and provides relevant actions or information to the user.
     *
     * @param int  $column_id   The ID of the attachment column in the WordPress media library.
     * @param bool $page_render Whether to allow reset_if_stale to reset stale/orphaned statuses.
     *                          Defaults to true (existing behaviour for all current callers).
     *                          Pass false to suppress only the unconditional status=3 orphan reset;
     *                          stale/timed-out rows (expired processing timestamp) are still reset
     *                          to 0 regardless.
     *
     * @since 1.0.0
     */
    public static function get_status_of_column( int $column_id, bool $page_render = true ) {

        $post = get_post( $column_id );

        $img_nonce = wp_create_nonce( 'iloveimg_compress_nonce' );

        if ( in_array( $post->post_mime_type, Ilove_Img_Compress_Plugin::$accepted_file_format, true ) ) :
            $_sizes = get_post_meta( $column_id, 'iloveimg_compress', true );
            // reset_if_stale( …, $page_render ) resets timed-out 1/3 rows AND orphaned status=3
            // rows to 0 when $page_render is true (the default), so the button renders as enabled
            // and no .iloveimg_compressing poll div is emitted.  Pass false to skip the reset.
            $status_compress   = self::reset_if_stale( $column_id, $page_render );
            $images_compressed = self::get_sizes_compressed( $column_id );

            if ( $_sizes && $images_compressed ) :
                self::render_compress_details( $column_id );
                self::render_button_restore( $column_id );
            else :
                ?>
                                    
                    <?php if ( self::is_loggued() ) : ?>
                        <!-- <p><?php echo (int) self::get_sizes_enabled(); ?> sizes to be compressed</p> -->
                        <?php if ( self::get_sizes_enabled() ) : ?>
                            <button type="button" class="iloveimg-compress button button-small button-primary" data-imgnonce="<?php echo sanitize_key( wp_unslash( $img_nonce ) ); ?>" data-id="<?php echo (int) $column_id; ?>" <?php echo ( 1 === $status_compress || 3 === $status_compress ) ? 'disabled="disabled"' : ''; ?>><?php echo esc_html_x( 'Compress', 'button', 'iloveimg' ); ?></button>
                            <img class="iloveimg-spinner" src="<?php echo esc_url( plugins_url( '/assets/images/spinner.gif', __DIR__ ) ); ?>" width="20" height="20" style="<?php echo ( 1 === $status_compress || 3 === $status_compress ) ? '' : 'display: none;'; ?>; margin-top: 7px" />
                            <?php if ( 3 === $status_compress ) : ?>
                                <!-- <p>In queue...</p> -->
                            <?php endif; ?>
                        <?php else : ?>
                            <a href="<?php echo esc_url( admin_url( 'admin.php?page=iloveimg-compress-admin-page' ) ); ?>" class="iloveimg_link"><?php echo esc_html_x( 'Go to settings', 'button', 'iloveimg' ); ?></button>
							<?php
                        endif;
                    else :
						?>
                        <p><?php esc_html_e( 'Sign up required', 'iloveimg' ); ?></p>
                        <a href="<?php echo esc_url( admin_url( 'admin.php?page=iloveimg-compress-admin-page' ) ); ?>" class="iloveimg_link"><?php echo esc_html_x( 'Go to settings', 'button', 'iloveimg' ); ?></button>
						<?php
                    endif;
                    if ( 1 === $status_compress || 3 === $status_compress ) :
						?>
                        <div class="iloveimg_compressing" style="display: none;" data-id="<?php echo (int) $column_id; ?>" data-imgnonce="<?php echo sanitize_key( wp_unslash( $img_nonce ) ); ?>"></div>
						<?php
                    endif;
            endif;
        endif;
    }

    /**
     * Get the count of files with compressed images in the media library.
     *
     * This method retrieves and returns the count of files in the WordPress media library that have
     * compressed images stored as metadata.
     *
     * @return int The count of files with compressed images.
     *
     * @since 1.0.0
     */
    public static function get_files_compressed() {
        global $wpdb;

        $rows = $wpdb->get_results( "SELECT meta_value FROM $wpdb->postmeta WHERE meta_key = 'iloveimg_compress'" ); // phpcs:ignore
        $count = 0;

        foreach ( $rows as $row ) {
            $images = maybe_unserialize( $row->meta_value );

            if ( ! is_array( $images ) ) {
                $images = json_decode( $row->meta_value, true );
            }

            if ( is_array( $images ) ) {
                // Check if at least one size was actually compressed (compressed < initial)
                foreach ( $images as $image ) {
                    if ( self::is_size_compressed( $image ) ) {
                        ++$count;
                        break; // Count this image once and move to next
                    }
                }
            }
        }

        return (int) $count;
    }

    /**
     * Get the total count of images in the media library.
     *
     * This method retrieves and returns the total count of images in the WordPress media library.
     *
     * @return int The total count of images in the media library.
     *
     * @since 1.0.0
     */
    public static function get_total_images() {
        $query_img_args = array(
			'post_type'      => 'attachment',
			'post_mime_type' => array(
				'jpg|jpeg|jpe' => 'image/jpeg',
				'gif'          => 'image/gif',
				'png'          => 'image/png',
			),
			'post_status'    => 'inherit',
			'posts_per_page' => -1,
        );
        $query_img      = new WP_Query( $query_img_args );
        return (int) $query_img->post_count;
    }

    /**
     * Get the total file sizes and total compressed file sizes.
     *
     * This method retrieves and calculates the total file sizes and total compressed file sizes for
     * images in the media library. It returns an array with two values: total file size and total
     * compressed file size.
     *
     * @return array An array containing two integers: total file size and total compressed file size.
     *
     * @since 1.0.0
     */
    public static function get_files_sizes() {
        global $wpdb;
        $rows             = $wpdb->get_results( "SELECT * FROM $wpdb->postmeta WHERE meta_key = 'iloveimg_compress'" ); // phpcs:ignore
        $total            = 0;
        $total_compressed = 0;
        foreach ( $rows as $row ) {
            $stadistics = maybe_unserialize( $row->meta_value );

            if ( ! is_array( $stadistics ) ) {
                $stadistics = json_decode( $row->meta_value, true );
            }

            if ( is_array( $stadistics ) ) {
                foreach ( $stadistics as $key => $value ) {
                    // Only count sizes that were actually compressed.
                    if ( self::is_size_compressed( $value ) ) {
                        $total            = $total + (int) $value['initial'];
                        $total_compressed = $total_compressed + (int) $value['compressed'];
                    }
                }
            }
        }
        return array( $total, $total_compressed );
    }

    /**
     * Recursively remove a directory and its contents.
     *
     * This method recursively deletes the specified directory and all its contents, including files and subdirectories.
     *
     * @since 2.1.0
     * @param string $dir The path to the directory to be removed.
     */
    public static function rrmdir( $dir ) {

        if ( ! WP_Filesystem() ) {
			return new \WP_Error(
				'Unable Filesystem',
				esc_html__( 'Filesystem connection failed.', 'iloveimg' )
			);
		}

        global $wp_filesystem;

        if ( is_dir( $dir ) ) {
            $files = scandir( $dir );

            foreach ( $files as $file ) {
				if ( '.' !== $file && '..' !== $file ) {
					self::rrmdir( "$dir/$file" );
				}
            }

            $wp_filesystem->rmdir( $dir );

        } elseif ( file_exists( $dir ) ) {
			wp_delete_file( $dir );
        }
    }

    /**
     * Recursively copy a directory and its contents to a destination directory.
     *
     * This method recursively copies the contents of the source directory to the destination directory, including files and subdirectories.
     *
     * @since 2.1.0
     * @param string $src The source directory to be copied.
     * @param string $dst The destination directory where the contents will be copied to.
     */
    public static function rcopy( $src, $dst ) {

        if ( ! WP_Filesystem() ) {
			return new \WP_Error(
				'Unable Filesystem',
				esc_html__( 'Filesystem connection failed.', 'iloveimg' )
			);
		}

        global $wp_filesystem;

        if ( is_dir( $src ) ) {
            $wp_filesystem->mkdir( $dst );

            $files = scandir( $src );

            foreach ( $files as $file ) {
				if ( '.' !== $file && '..' !== $file ) {
					self::rcopy( "$src/$file", "$dst/$file" );
				}
            }
		} elseif ( file_exists( $src ) ) {
            $base_file_name             = basename( $src );
            $compare_dst_base_file_name = basename( $dst );

            if ( ! file_exists( $dst ) ) {
                $wp_filesystem->mkdir( $dst );
            }

            if ( $compare_dst_base_file_name === $base_file_name ) {
                copy( $src, $dst );
            } else {
                copy( $src, $dst . '/' . $base_file_name );
            }
        }
    }

    /**
     * Check if a backup directory exists.
     *
     * This method checks for the existence of a backup directory within the specified folder.
     *
     * @since 2.1.0
     * @return bool True if the backup directory exists, false otherwise.
     */
    public static function is_there_backup() {
        return is_dir( ILOVE_IMG_COMPRESS_BACKUP_FOLDER );
    }

    /**
     * Calculate the size of a folder and its contents recursively.
     *
     * This method calculates the total size of a folder and all its contents, including files and subdirectories.
     *
     * @since 2.1.0
     * @param string $dir The path to the folder for which the size should be calculated.
     * @return int The total size of the folder and its contents in bytes.
     */
    public static function folder_size( $dir ) {
        $size = 0;

        foreach ( glob( rtrim( $dir, '/' ) . '/*', GLOB_NOSORT ) as $each ) {
            $size += is_file( $each ) ? filesize( $each ) : self::folder_size( $each );
        }

        return $size;
    }

    /**
     * Get the size of the backup folder in megabytes (MB).
     *
     * This method checks if a backup directory exists and calculates its size in megabytes.
     *
     * @since 2.1.0
     * @return float The size of the backup folder in megabytes (MB). Returns 0 if the backup directory doesn't exist.
     */
    public static function get_size_backup() {
        if ( is_dir( ILOVE_IMG_COMPRESS_BACKUP_FOLDER ) ) {
            $folder = ILOVE_IMG_COMPRESS_BACKUP_FOLDER;

            $size = self::folder_size( $folder );

            return ( $size / 1024 ) / 1024;
        } else {
            return 0;
        }
    }

    /**
     * Render the restore button for an image.
     *
     * This method generates and displays button restore of image compression for a specific attachment
     * identified by its image ID.
     *
     * @param int $image_id The ID of the attachment in the WordPress media library.
     *
     * @since 2.1.0
     */
    public static function render_button_restore( $image_id ) {
        $has_backup = null !== \Ilove_Img_Compress\Ilove_Img_Compress_Backup::get_backup_path( (int) $image_id );
        $img_nonce  = wp_create_nonce( 'iloveimg_compress_nonce' );

        ?>
            <?php if ( ! $has_backup && \Ilove_Img_Compress\Ilove_Img_Compress_Backup::is_enabled() && \Ilove_Img_Compress\Ilove_Img_Compress_Backup::is_processed( (int) $image_id ) ) : ?>
                <p class="iloveimg-compress iloveimg-no-backup-note"><?php echo esc_html__( 'Original not available to restore', 'iloveimg' ); ?></p>
            <?php endif; ?>
            <?php if ( $has_backup ) : ?>
                <div class="iloveimg-compress iloveimg_restore_button_wrapper">
                    <button class="iloveimg_restore_button button button-secondary" data-id="<?php echo intval( $image_id ); ?>" data-action="ilove_img_compress_restore">
                        <?php echo esc_html_x( 'Restore original', 'button', 'iloveimg' ); ?>
                    </button>
                    <br/>
                    <input type="hidden" id="_wpnonce" name="_wpnonce_iloveimg_compress_restore" value="<?php echo esc_attr( $img_nonce ); ?>">
                    <p class="loading iloveimg-status" style="display: none; margin-top: 5px;"><span><?php echo esc_html_x( 'Processing…', 'The file is being processed', 'iloveimg' ); ?></span></p>
                    <p class="error iloveimg-status" style="margin-top: 5px;"><span><?php echo esc_html_x( 'Error processing. Please refresh and try again.', 'File processing had an error', 'iloveimg' ); ?></span></p>
                    <p class="success iloveimg-status" style="margin-top: 5px;"><span><?php echo esc_html_x( 'Done. Please refresh the page.', 'File processing was successful', 'iloveimg' ); ?></span></p>
                </div>
            <?php endif; ?>
        <?php
    }

    /**
     * Map a URL inside the uploads folder to its absolute file path.
     *
     * Ignores the scheme, the query string, the fragment and percent-encoding, so versioned
     * (?iloveimg_v=) and https-rewritten URLs still resolve.
     *
     * @param string $url The image URL.
     *
     * @return string The absolute file path, or an empty string when the URL is outside uploads or unsafe.
     *
     * @since 3.0.0
     */
    public static function get_upload_path_from_url( string $url ): string {
        $uploads = wp_get_upload_dir();
        if ( empty( $uploads['baseurl'] ) || empty( $uploads['basedir'] ) ) {
            return '';
        }

        $url     = rawurldecode( (string) strtok( (string) preg_replace( '#^https?:#i', '', $url ), '?#' ) );
        $baseurl = trailingslashit( (string) preg_replace( '#^https?:#i', '', $uploads['baseurl'] ) );

        if ( 0 !== strpos( $url, $baseurl ) ) {
            return '';
        }

        $relative = substr( $url, strlen( $baseurl ) );

        // Never let a decoded URL escape the uploads folder or smuggle a NUL byte into a file call.
        if ( '' === $relative || false !== strpos( $relative, "\0" ) || in_array( '..', explode( '/', str_replace( '\\', '/', $relative ) ), true ) ) {
            return '';
        }

        return trailingslashit( $uploads['basedir'] ) . $relative;
    }

    /**
     * Get the version of a file: its modification time and size, as "<mtime>-<size>".
     *
     * The size is included so an overwrite within the same second still changes the version.
     * The stat cache is cleared first because the done fragment is rendered in the same request
     * that overwrote the files.
     *
     * @param string $path The absolute file path.
     *
     * @return string The "<mtime>-<size>" version, or an empty string when the file does not exist.
     *
     * @since 3.0.0
     */
    public static function get_file_version( string $path ): string {
        if ( '' === $path ) {
            return '';
        }

        clearstatcache( true, $path );

        if ( ! is_file( $path ) ) {
            return '';
        }

        $stat = stat( $path );

        return false === $stat ? '' : (int) $stat['mtime'] . '-' . (int) $stat['size'];
    }

    /**
     * Add the file version to an image URL so browsers fetch it again after it changes.
     *
     * Idempotent: an existing version arg is replaced, and other query args are kept.
     *
     * @param string $url The image URL.
     *
     * @return string The versioned URL, or the URL unchanged when it does not map to a file in uploads.
     *
     * @since 3.0.0
     */
    public static function add_version_to_url( string $url ): string {
        $version = self::get_file_version( self::get_upload_path_from_url( $url ) );
        if ( '' === $version ) {
            return $url;
        }

        return add_query_arg( self::IMAGE_VERSION_ARG, $version, $url );
    }

    /**
     * Render a hidden element mapping each size's URL to its current versioned URL.
     *
     * The JS done-handler uses it to refresh the row's <img> src and srcset in place.
     *
     * @param int $image_id The attachment ID.
     *
     * @return void
     *
     * @since 3.0.0
     */
    public static function render_image_urls( int $image_id ): void {
        $sizes    = array( 'full' );
        $metadata = wp_get_attachment_metadata( $image_id );
        if ( is_array( $metadata ) && ! empty( $metadata['sizes'] ) ) {
            $sizes = array_merge( $sizes, array_keys( $metadata['sizes'] ) );
        }

        $map = array();
        foreach ( $sizes as $size ) {
            $image = wp_get_attachment_image_src( $image_id, $size );
            if ( ! is_array( $image ) || empty( $image[0] ) ) {
                continue;
            }

            $base         = (string) strtok( $image[0], '?#' );
            $map[ $base ] = self::add_version_to_url( $image[0] );
        }

        echo '<span class="iloveimg-compress-image-urls" hidden data-iloveimg-compress-image-urls="' . esc_attr( (string) wp_json_encode( (object) $map ) ) . '"></span>';
    }

    /**
     * Render the fragment returned when a compress job is done.
     *
     * Matches a done row rendered on page load (details plus restore button) and adds the
     * image URL map for the JS done-handler.
     *
     * @param int $image_id The attachment ID.
     *
     * @return void
     *
     * @since 3.0.0
     */
    public static function render_compress_done_fragment( int $image_id ): void {
        self::render_compress_details( $image_id );
        self::render_button_restore( $image_id );
        self::render_image_urls( $image_id );
    }

    /**
     * Regenerate attachment metadata
     *
     * @since      2.1.0
     * @param int $attachment_id File ID.
     * @return bool False when metadata generation failed, true otherwise.
     */
    public static function regenerate_attachment_data( $attachment_id ) {

        if ( ! $attachment_id ) {
            return false;
        }

        $filename = get_attached_file( $attachment_id ); // Get Filename of attachment
        $metadata = wp_generate_attachment_metadata( $attachment_id, $filename ); // Regenerate attachment metadata

        if ( empty( $metadata ) ) {
            return false;
        }

        wp_update_attachment_metadata( $attachment_id, $metadata ); // Update new attachment metadata

        return true;
    }

    /**
	 * Update option, works with multisite if enabled
	 *
	 * @since  2.2.5
	 * @param  string    $option Name of the option to update. Expected to not be SQL-escaped.
	 * @param  mixed     $value Option value. Must be serializable if non-scalar. Expected to not be SQL-escaped.
     * @param  bool      $update_all_sites Optional. Whether to update all sites in the network.
	 * @param  bool|null $autoload Optional. Whether to load the option when WordPress starts up. Accepts a boolean, or null.
	 */
	public static function update_option( $option, $value, $update_all_sites = false, $autoload = null ) {

		if ( ! is_multisite() ) {
			update_option( $option, $value, $autoload );
			return;
		}

        if ( ! $update_all_sites ) {
            self::switch_update_blog( get_current_blog_id(), $option, $value, $autoload );
            return;
        }

        $sites = get_sites();
        foreach ( $sites as $site ) {
            self::switch_update_blog( (int) $site->blog_id, $option, $value, $autoload );
        }
	}

    /**
     * Switch to blog and update option
     *
     * @since  2.2.6
     * @param  int       $blog_id ID of the blog to switch to.
     * @param  string    $option Name of the option to update.
     * @param  mixed     $value Option value.
     * @param  bool|null $autoload Whether to load the option when WordPress starts up.
     */
    private static function switch_update_blog( $blog_id, $option, $value, $autoload ) {
        switch_to_blog( $blog_id );
        update_option( $option, $value, $autoload );
        restore_current_blog();
    }

    /**
     * Read a numeric value from the account data returned by the iLoveAPI.
     *
     * @param mixed  $account       The decoded account data, which is null when the stored option is unreadable.
     * @param string $key           The key to read.
     * @param int    $default_value Returned when the key is missing or not numeric.
     *
     * @return int The value for the key.
     *
     * @since 3.0.0
     */
    public static function get_account_value( $account, $key, $default_value = 0 ) {

        if ( ! is_array( $account ) || ! isset( $account[ $key ] ) || ! is_numeric( $account[ $key ] ) ) {
            return $default_value;
        }

        return (int) $account[ $key ];
    }

    /**
     * Get the percentage of credits used, guarded against a missing or zero limit.
     *
     * @param int $used  The number of credits used.
     * @param int $limit The total number of credits available.
     *
     * @return float The percentage used, capped at 100.
     *
     * @since 3.0.0
     */
    public static function get_account_percent( $used, $limit ) {

        $limit = (int) $limit;

        if ( $limit <= 0 ) {
            return 0;
        }

        $percent = ( (int) $used * 100 ) / $limit;

        return ( $percent > 100 ) ? 100 : $percent;
    }

    /**
     * Check whether any credit tier still has credits available.
     *
     * A tier the user does not have reports 0/0, which must not count as exhausted:
     * otherwise a spent free tier reads as "out of credits" while a package still has
     * millions of files left.
     *
     * @param mixed $account The decoded account data, which is null when the stored option is unreadable.
     *
     * @return bool True when at least one funded tier has credits remaining.
     *
     * @since 3.0.0
     */
    public static function has_credits( $account ) {

        return self::get_remaining_credits( $account ) > 0;
    }

    /**
     * Count the credits still available across every funded tier.
     *
     * The free tier resets monthly and is usually the first to run out, so reporting it
     * alone makes a working account look exhausted. This is the number that decides
     * whether files can still be processed.
     *
     * @param mixed $account The decoded account data, which is null when the stored option is unreadable.
     *
     * @return int The credits remaining.
     *
     * @since 3.0.0
     */
    public static function get_remaining_credits( $account ) {

        $remaining = 0;

        foreach ( array( 'free', 'package', 'subscription' ) as $tier ) {
            $limit = self::get_account_value( $account, $tier . '_files_limit' );

            if ( $limit > 0 ) {
                $remaining += max( 0, $limit - self::get_account_value( $account, $tier . '_files_used' ) );
            }
        }

        return $remaining;
    }
}
