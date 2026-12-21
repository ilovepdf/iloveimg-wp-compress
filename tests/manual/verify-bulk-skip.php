<?php
/**
 * Manual check: compress() must skip an already compressed image and refuse a running one.
 *
 * Bulk compress, a direct request and a double click all end in Ilove_Img_Compress_Process::compress().
 * It must return a skipped result for an image that already has compression results, and an error for
 * an image that is being compressed right now, without writing anything in either case.
 *
 * This probe checks, WITHOUT any call to the iLoveIMG API (no quota is consumed):
 *
 *   - Skip: compressed size > 0, status reset to 0, no savings, and nothing written (status, start time,
 *     processed marker, meta, file bytes, backup).
 *   - Not skipped: all sizes with null compressed, stale in-flight, queued, only watermarked, restored.
 *     "Not intercepted" is proven by forcing ilove_img_compress_num_max_files to 0, so a request that
 *     passes the guard ends queued (status 3) instead of reaching the API.
 *   - Running: fresh status 1 returns an error and keeps the status and the start time.
 *   - Non-image attachments still get "not a valid image".
 *   - AJAX handler: the skip marker for a valid nonce, no marker for an invalid one.
 *
 * It creates temporary GD attachments and always deletes them at the end. The auto-compress hook is
 * removed first so that creating them never reaches the API. Filters and $_POST are restored afterwards.
 *
 * Usage, from the WordPress root (e.g. Local's "Open site shell"), with the plugin active:
 *
 *     wp eval-file wp-content/plugins/iloveimg-wp-compress/tests/manual/verify-bulk-skip.php
 *
 * Exits with code 1 if any check fails.
 *
 * @package iloveimgcompress
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
    exit( 'Run this file with: wp eval-file <path>' . PHP_EOL );
}

use Ilove_Img_Compress\Ilove_Img_Compress_Backup;
use Ilove_Img_Compress\Ilove_Img_Compress_Plugin;
use Ilove_Img_Compress\Ilove_Img_Compress_Process;

/**
 * Records a check result and prints it.
 *
 * @param string $label    What is being checked.
 * @param mixed  $actual   Value observed.
 * @param mixed  $expected Value required.
 * @return int Failures recorded so far (0 when everything passed).
 */
function ilove_img_skip_check( $label, $actual, $expected ) {
    static $failures = 0;

    $passed = $actual === $expected;

    fwrite( $passed ? STDOUT : STDERR, sprintf( '[%s] %s', $passed ? 'OK' : 'FAIL', $label ) . PHP_EOL ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

    if ( ! $passed ) {
        fwrite( STDERR, sprintf( '       expected: %s, got: %s', var_export( $expected, true ), var_export( $actual, true ) ) . PHP_EOL ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.PHP.DevelopmentFunctions.error_log_var_export
        ++$failures;
    }

    return $failures;
}

/**
 * Sets the compress state of the fixture.
 *
 * @param int                  $id    Attachment ID.
 * @param array<string, mixed> $state Keys: meta (array), status (int), started (int), watermark (bool).
 */
function ilove_img_skip_set_state( $id, array $state ) {
    delete_post_meta( $id, 'iloveimg_compress' );
    delete_post_meta( $id, 'iloveimg_status_compress' );
    delete_post_meta( $id, 'iloveimg_compress_started' );
    delete_post_meta( $id, 'iloveimg_watermark' );
    delete_post_meta( $id, 'iloveimg_processed' );

    if ( isset( $state['meta'] ) ) {
        update_post_meta( $id, 'iloveimg_compress', $state['meta'] );
    }
    if ( isset( $state['status'] ) ) {
        update_post_meta( $id, 'iloveimg_status_compress', $state['status'] );
    }
    if ( isset( $state['started'] ) ) {
        update_post_meta( $id, 'iloveimg_compress_started', $state['started'] );
    }
    if ( ! empty( $state['watermark'] ) ) {
        update_post_meta( $id, 'iloveimg_watermark', 1 );
    }
}

/**
 * Snapshot of everything compress() could write for an attachment.
 *
 * @param int    $id   Attachment ID.
 * @param string $path Absolute path of the full-size file.
 * @return array<string, mixed>
 */
function ilove_img_skip_snapshot( $id, $path ) {
    return array(
        'status'    => get_post_meta( $id, 'iloveimg_status_compress', true ),
        'started'   => get_post_meta( $id, 'iloveimg_compress_started', true ),
        'processed' => get_post_meta( $id, 'iloveimg_processed', true ),
        'meta'      => get_post_meta( $id, 'iloveimg_compress', true ),
        'hash'      => md5_file( $path ),
        'backup'    => Ilove_Img_Compress_Backup::has_backup( $id ),
    );
}

/**
 * Checks that compress() returned a skipped result and changed nothing.
 *
 * @param string               $label Check label.
 * @param int                  $id    Attachment ID.
 * @param string               $path  Absolute path of the full-size file.
 * @param array<string, mixed> $state State to set before the call.
 */
function ilove_img_skip_expect_skipped( $label, $id, $path, array $state ) {
    ilove_img_skip_set_state( $id, $state );
    $before = ilove_img_skip_snapshot( $id, $path );
    $result = ( new Ilove_Img_Compress_Process() )->compress( $id );

    ilove_img_skip_check( $label . ': skipped', ! empty( $result['skipped'] ) && false === $result['error'], true );
    ilove_img_skip_check( $label . ': nothing written', ilove_img_skip_snapshot( $id, $path ), $before );
}

/**
 * Checks that compress() did not intercept the call: it went on to the normal path (queued here).
 *
 * @param string               $label Check label.
 * @param int                  $id    Attachment ID.
 * @param array<string, mixed> $state State to set before the call.
 */
function ilove_img_skip_expect_not_intercepted( $label, $id, array $state ) {
    ilove_img_skip_set_state( $id, $state );
    $result = ( new Ilove_Img_Compress_Process() )->compress( $id );

    ilove_img_skip_check( $label . ': not skipped', empty( $result['skipped'] ), true );
    ilove_img_skip_check( $label . ': reached the normal path (queued)', (int) get_post_meta( $id, 'iloveimg_status_compress', true ), 3 );
}

/**
 * Builds a compress meta with a single full size.
 *
 * @param int      $initial    Initial bytes.
 * @param int|null $compressed Compressed bytes, or null while pending.
 * @return array<string, array<string, int|null>>
 */
function ilove_img_skip_meta( $initial, $compressed ) {
    return array(
        'full' => array(
            'initial'    => $initial,
            'compressed' => $compressed,
        ),
    );
}

/**
 * Runs the compress() checks.
 *
 * @param int    $id   Attachment ID.
 * @param string $path Absolute path of the full-size file.
 */
function ilove_img_skip_process( $id, $path ) {
    $saved   = ilove_img_skip_meta( 2000, 1000 );
    $no_gain = ilove_img_skip_meta( 1000, 1200 );
    $pending = array(
        'full'      => ilove_img_skip_meta( 2000, null )['full'],
        'thumbnail' => ilove_img_skip_meta( 500, null )['full'],
    );

    // Not intercepted means "stopped by the saturated queue" (status 3), never the API.
    add_filter( 'ilove_img_compress_num_max_files', '__return_zero' );

    $statuses = array(
        'meta'   => $saved,
        'status' => 0,
    );
    ilove_img_skip_expect_skipped( 'Direct request for a compressed image', $id, $path, $statuses );
    ilove_img_skip_expect_skipped( 'Compressed image whose status was reset', $id, $path, array( 'meta' => $saved ) );
    ilove_img_skip_expect_skipped(
        'Compressed image with no savings',
        $id,
        $path,
        array(
            'meta'   => $no_gain,
            'status' => 0,
        )
    );

    ilove_img_skip_expect_not_intercepted(
        'Meta with every compressed size null',
        $id,
        array(
            'meta'   => $pending,
            'status' => 0,
        )
    );

    // Running: fresh status 1 returns an error and leaves status and start time alone.
    $started = time() - 10;
    ilove_img_skip_set_state(
        $id,
        array(
            'status'  => 1,
            'started' => $started,
        )
    );
    $result = ( new Ilove_Img_Compress_Process() )->compress( $id );
    ilove_img_skip_check( 'Bulk selection includes an image being compressed: error result', ! empty( $result['error'] ) && empty( $result['skipped'] ), true );
    ilove_img_skip_check( 'Bulk selection includes an image being compressed: status unchanged', (int) get_post_meta( $id, 'iloveimg_status_compress', true ), 1 );
    ilove_img_skip_check( 'Bulk selection includes an image being compressed: start time unchanged', (int) get_post_meta( $id, 'iloveimg_compress_started', true ), $started );

    ilove_img_skip_expect_not_intercepted(
        'Stale in-flight image',
        $id,
        array(
            'status'  => 1,
            'started' => time() - ILOVE_IMG_COMPRESS_PROCESS_TIMEOUT - 60,
        )
    );
    ilove_img_skip_expect_not_intercepted(
        'Queued image is retried',
        $id,
        array(
            'status'  => 3,
            'started' => time(),
        )
    );
    ilove_img_skip_expect_not_intercepted( 'Image only watermarked by the sibling plugin', $id, array( 'watermark' => true ) );
    ilove_img_skip_expect_not_intercepted( 'Restored image can be compressed again', $id, array() );

    remove_filter( 'ilove_img_compress_num_max_files', '__return_zero' );
}

/**
 * Checks that a non-image attachment is refused before the skip guard.
 *
 * @param int $id Non-image attachment ID.
 */
function ilove_img_skip_non_image( $id ) {
    $result = ( new Ilove_Img_Compress_Process() )->compress( $id );

    ilove_img_skip_check( 'Non-image attachments in the selection: not skipped', empty( $result['skipped'] ), true );
    ilove_img_skip_check( 'Non-image attachments in the selection: "Not a valid image"', ! empty( $result['error'] ) && false !== strpos( (string) $result['error_msg'], 'is not a valid image' ), true );
}

/**
 * Runs the AJAX handler with a nonce and returns what it printed.
 *
 * @param Ilove_Img_Compress_Plugin $plugin Plugin instance.
 * @param int                       $id     Attachment ID.
 * @param string                    $nonce  Nonce sent as imgnonce.
 * @return string Handler output.
 * @throws RuntimeException When the handler fails for a reason other than the wp_die stop.
 */
function ilove_img_skip_run_handler( $plugin, $id, $nonce ) {
    $_POST['id']       = (string) $id;
    $_POST['imgnonce'] = $nonce;

    ob_start();
    try {
        $plugin->ilove_img_compress_library();
    } catch ( RuntimeException $e ) {
        if ( 'ilove-img-skip-wp-die' !== $e->getMessage() ) {
            ob_end_clean();
            throw $e;
        }
    }

    return (string) ob_get_clean();
}

/**
 * Checks the AJAX handler: skip marker for a valid request, none for an unauthorized one.
 *
 * @param int                       $id     Compressed attachment ID.
 * @param Ilove_Img_Compress_Plugin $plugin Plugin instance.
 * @throws RuntimeException When no administrator exists.
 */
function ilove_img_skip_handler( $id, $plugin ) {
    $admins = get_users(
        array(
            'role'   => 'administrator',
            'number' => 1,
            'fields' => 'ID',
        )
    );
    if ( empty( $admins ) ) {
        throw new RuntimeException( 'An administrator user is needed for the handler checks.' );
    }

    $saved_post = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing
    $die        = function () {
        return function () {
            throw new RuntimeException( 'ilove-img-skip-wp-die' );
        };
    };
    add_filter( 'wp_doing_ajax', '__return_true' );
    add_filter( 'wp_die_ajax_handler', $die );
    add_filter( 'wp_die_handler', $die );

    try {
        ilove_img_skip_set_state(
            $id,
            array(
                'meta'   => ilove_img_skip_meta( 2000, 1000 ),
                'status' => 0,
            )
        );

        wp_set_current_user( (int) $admins[0] );
        $valid = ilove_img_skip_run_handler( $plugin, $id, wp_create_nonce( 'iloveimg_compress_nonce' ) );
        ilove_img_skip_check( 'Compressed ID with a valid nonce: skip marker', false !== strpos( $valid, '<span class="iloveimg-skipped" hidden></span>' ), true );
        ilove_img_skip_check( 'Compressed ID with a valid nonce: savings badge', false !== strpos( $valid, 'iloveimg__badge__percent' ), true );

        $invalid = ilove_img_skip_run_handler( $plugin, $id, 'invalid' );
        ilove_img_skip_check( 'Unauthorized request for a compressed image: no skip marker', false === strpos( $invalid, 'iloveimg-skipped' ), true );
    } finally {
        wp_set_current_user( 0 );
        remove_filter( 'wp_doing_ajax', '__return_true' );
        remove_filter( 'wp_die_ajax_handler', $die );
        remove_filter( 'wp_die_handler', $die );
        $_POST = $saved_post; // phpcs:ignore WordPress.Security.NonceVerification.Missing
    }
}

// ---------------------------------------------------------------------------
// Setup, run and cleanup.
// ---------------------------------------------------------------------------

if ( ! function_exists( 'imagecreatetruecolor' ) ) {
    fwrite( STDERR, 'GD is required to generate the sample image.' . PHP_EOL ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
    exit( 1 );
}

require_once ABSPATH . 'wp-admin/includes/image.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/media.php';

// Auto-compress must never run for the temp attachments: it would call the API.
global $wp_filter;
if ( isset( $wp_filter['wp_generate_attachment_metadata'] ) ) {
    foreach ( $wp_filter['wp_generate_attachment_metadata']->callbacks as $ilove_img_skip_priority => $ilove_img_skip_callbacks ) {
        foreach ( $ilove_img_skip_callbacks as $ilove_img_skip_callback ) {
            $ilove_img_skip_fn = $ilove_img_skip_callback['function'];
            if ( is_array( $ilove_img_skip_fn ) && $ilove_img_skip_fn[0] instanceof Ilove_Img_Compress_Plugin ) {
                remove_filter( 'wp_generate_attachment_metadata', $ilove_img_skip_fn, $ilove_img_skip_priority );
            }
        }
    }
}

$ilove_img_skip_plugin  = new Ilove_Img_Compress_Plugin();
$ilove_img_skip_uploads = wp_get_upload_dir();
$ilove_img_skip_file    = trailingslashit( $ilove_img_skip_uploads['path'] ) . 'iloveimg-verify-skip-' . wp_generate_password( 6, false ) . '.png';
$ilove_img_skip_image   = imagecreatetruecolor( 600, 600 );
imagefilledrectangle( $ilove_img_skip_image, 0, 0, 600, 600, (int) imagecolorallocate( $ilove_img_skip_image, 30, 120, 200 ) );
imagepng( $ilove_img_skip_image, $ilove_img_skip_file );

$ilove_img_skip_id = wp_insert_attachment(
    array(
        'post_mime_type' => 'image/png',
        'post_title'     => 'iloveimg verify bulk skip',
        'post_status'    => 'inherit',
    ),
    $ilove_img_skip_file
);

$ilove_img_skip_doc_id = wp_insert_attachment(
    array(
        'post_mime_type' => 'application/pdf',
        'post_title'     => 'iloveimg verify bulk skip pdf',
        'post_status'    => 'inherit',
    ),
    $ilove_img_skip_file
);

try {
    if ( ! $ilove_img_skip_id || ! $ilove_img_skip_doc_id ) {
        throw new RuntimeException( 'Could not create the temporary attachments.' );
    }

    wp_update_attachment_metadata( $ilove_img_skip_id, wp_generate_attachment_metadata( $ilove_img_skip_id, $ilove_img_skip_file ) );

    ilove_img_skip_process( $ilove_img_skip_id, $ilove_img_skip_file );
    ilove_img_skip_non_image( $ilove_img_skip_doc_id );
    ilove_img_skip_handler( $ilove_img_skip_id, $ilove_img_skip_plugin );
} catch ( Throwable $e ) {
    ilove_img_skip_check( 'unexpected error: ' . $e->getMessage(), true, false );
} finally {
    remove_all_filters( 'ilove_img_compress_num_max_files' );
    if ( $ilove_img_skip_doc_id > 0 ) {
        wp_delete_attachment( $ilove_img_skip_doc_id, true );
    }
    if ( $ilove_img_skip_id > 0 ) {
        wp_delete_attachment( $ilove_img_skip_id, true );
    }
    if ( is_file( $ilove_img_skip_file ) ) {
        wp_delete_file( $ilove_img_skip_file );
    }
}

if ( ilove_img_skip_check( 'all checks', true, true ) > 0 ) {
    fwrite( STDERR, 'Some checks FAILED.' . PHP_EOL ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
    exit( 1 );
}

echo 'All checks passed.' . PHP_EOL;
