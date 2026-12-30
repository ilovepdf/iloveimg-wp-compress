<?php
/**
 * Manual check: the per-image summary must match the detail, and skipped or failed sizes must be reported.
 *
 * This probe checks, WITHOUT any call to the iLoveIMG API (no quota is consumed; the API call is the
 * protected Ilove_Img_Compress_Process::compress_file(), replaced here by a subclass):
 *
 *   - Outcome helpers: get_size_outcome(), is_size_compressed() and count_size_outcomes() for new entries
 *     (every status and reason), legacy entries (null, smaller, equal, larger, 0), `initial` 0, entries that
 *     are not arrays and an unknown or inconsistent stored status.
 *   - Writer (Process::compress): mixed outcomes, a size without URL, a size WordPress did not generate (the
 *     original is not compressed again), a failure in the middle of the job, all selected sizes failing
 *     (error naming the sizes, status 0, no meta, retryable), invalid credentials (401) and the raw service
 *     error never reaching the stored meta, the error message or the rendered detail.
 *   - Writer, shared file: a custom size whose file is the same as another size is not sent again (skipped /
 *     shared_file), is not counted as applied, and a failed first size is not retried for its alias.
 *   - Writer, "processed" marker: an image that was not processed before has no marker after a job that wrote no
 *     file (invalid credentials, every size failing before download); a pre-existing marker (or result meta) is kept; the marker
 *     stays when a file was written. These scenarios force a known size set with the intermediate_image_sizes
 *     filters (removed at the end), so they do not depend on the sizes registered on the site.
 *   - Reader: render_compress_details() for new and legacy meta ("Compressed X of Y sizes", skipped and failed
 *     counts, per-row labels, "-<1%", "—" for an empty original, balanced table rows, no PHP warnings).
 *   - Overview counters: get_files_compressed(), get_files_sizes() and get_saving() with skipped and failed
 *     entries, with no PHP warnings.
 *
 * It creates temporary GD attachments and always deletes them (and their backups) at the end. The auto-compress
 * hook is removed first so that creating them never reaches the API. Options and filters are restored afterwards.
 * The writer logs failed sizes with error_log(), so expect a few "Compress size ..." lines on the PHP error log.
 *
 * Usage, from the WordPress root (e.g. Local's "Open site shell"), with the plugin active:
 *
 *     wp eval-file wp-content/plugins/iloveimg-wp-compress/tests/manual/verify-size-outcomes.php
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
use Ilove_Img_Compress\Ilove_Img_Compress_Resources;

/**
 * Builds a Process whose API call is driven by a plan instead of the network.
 *
 * Each plan value is one of: shrink, tiny, same, grow, false, throw, throw_after_write, throw401. `plan` maps an
 * absolute file path to its action and `calls` records the paths compress_file() was called for, in order.
 * Like the real method, the actions that write the file raise the by-reference flag right before writing, and
 * the actions that throw (throw, throw401) or return false do so before any write, so the flag stays untouched.
 *
 * @return Ilove_Img_Compress_Process
 */
function ilove_img_outcomes_make_process() {
    return new class() extends Ilove_Img_Compress_Process {

        /**
         * Action per absolute file path.
         *
         * @var array<string, string>
         */
        public $plan = array();

        /**
         * Paths compress_file() was called for, in order.
         *
         * @var string[]
         */
        public $calls = array();

        /**
         * Replaces the API call.
         *
         * @param string $path_file    Absolute path of the file to compress.
         * @param bool   $file_written Raised right before the simulated download writes the file.
         * @return bool
         * @throws Exception For the throw, throw_after_write and throw401 actions.
         */
        protected function compress_file( string $path_file, bool &$file_written ): bool {
            global $wp_filesystem;

            $this->calls[] = $path_file;
            $action        = isset( $this->plan[ $path_file ] ) ? $this->plan[ $path_file ] : 'same';
            $content       = (string) $wp_filesystem->get_contents( $path_file );

            switch ( $action ) {
                case 'shrink':
                    $file_written = true;
                    $wp_filesystem->put_contents( $path_file, substr( $content, 0, (int) ( strlen( $content ) / 2 ) ) );
                    return true;
                case 'tiny':
                    $file_written = true;
                    $wp_filesystem->put_contents( $path_file, substr( $content, 0, -1 ) );
                    return true;
                case 'grow':
                    $file_written = true;
                    $wp_filesystem->put_contents( $path_file, $content . 'x' );
                    return true;
                case 'false':
                    return false;
                case 'throw':
                    throw new Exception( 'SECRET-SDK-TEXT service unavailable', 500 );
                case 'throw_after_write':
                    $file_written = true;
                    throw new Exception( 'SECRET-SDK-TEXT failed while downloading', 500 );
                case 'throw401':
                    throw new Exception( 'SECRET-SDK-TEXT unauthorized', 401 );
                default:
                    $file_written = true;
                    return true;
            }
        }
    };
}

/**
 * Records a check result and prints it.
 *
 * @param string $label    What is being checked.
 * @param mixed  $actual   Value observed.
 * @param mixed  $expected Value required.
 * @return int Failures recorded so far (0 when everything passed).
 */
function ilove_img_outcomes_check( $label, $actual, $expected ) {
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
 * Builds a per-size entry.
 *
 * @param int         $initial    Original bytes.
 * @param int|null    $compressed Compressed bytes.
 * @param string|null $status     Stored status, or null for a legacy entry.
 * @param string|null $reason     Stored reason.
 * @return array<string, mixed>
 */
function ilove_img_outcomes_entry( $initial, $compressed, $status = null, $reason = null ) {
    $entry = array(
        'initial'    => $initial,
        'compressed' => $compressed,
    );

    if ( null !== $status ) {
        $entry['status'] = $status;
    }
    if ( null !== $reason ) {
        $entry['reason'] = $reason;
    }

    return $entry;
}

/**
 * Checks the outcome helpers with no database access.
 */
function ilove_img_outcomes_pure() {
    $r = 'Ilove_Img_Compress\Ilove_Img_Compress_Resources';

    $cases = array(
        'new applied'                   => array( ilove_img_outcomes_entry( 2000, 1000, $r::SIZE_STATUS_APPLIED ), $r::SIZE_STATUS_APPLIED, '' ),
        'new skipped not_selected'      => array( ilove_img_outcomes_entry( 2000, null, $r::SIZE_STATUS_SKIPPED, $r::SIZE_REASON_NOT_SELECTED ), $r::SIZE_STATUS_SKIPPED, $r::SIZE_REASON_NOT_SELECTED ),
        'new skipped file_missing'      => array( ilove_img_outcomes_entry( 0, null, $r::SIZE_STATUS_SKIPPED, $r::SIZE_REASON_FILE_MISSING ), $r::SIZE_STATUS_SKIPPED, $r::SIZE_REASON_FILE_MISSING ),
        'new skipped not_reduced'       => array( ilove_img_outcomes_entry( 1000, 1200, $r::SIZE_STATUS_SKIPPED, $r::SIZE_REASON_NOT_REDUCED ), $r::SIZE_STATUS_SKIPPED, $r::SIZE_REASON_NOT_REDUCED ),
        'new failed api_error'          => array( ilove_img_outcomes_entry( 1000, null, $r::SIZE_STATUS_FAILED, $r::SIZE_REASON_API_ERROR ), $r::SIZE_STATUS_FAILED, $r::SIZE_REASON_API_ERROR ),
        'legacy smaller'                => array( ilove_img_outcomes_entry( 2000, 1000 ), $r::SIZE_STATUS_APPLIED, '' ),
        'legacy null'                   => array( ilove_img_outcomes_entry( 2000, null ), $r::SIZE_STATUS_SKIPPED, $r::SIZE_REASON_NOT_SELECTED ),
        'legacy compressed key missing' => array( array( 'initial' => 2000 ), $r::SIZE_STATUS_SKIPPED, $r::SIZE_REASON_NOT_SELECTED ),
        'legacy equal'                  => array( ilove_img_outcomes_entry( 1000, 1000 ), $r::SIZE_STATUS_SKIPPED, $r::SIZE_REASON_NOT_REDUCED ),
        'legacy larger'                 => array( ilove_img_outcomes_entry( 1000, 1200 ), $r::SIZE_STATUS_SKIPPED, $r::SIZE_REASON_NOT_REDUCED ),
        'legacy compressed 0'           => array( ilove_img_outcomes_entry( 1000, 0 ), $r::SIZE_STATUS_SKIPPED, $r::SIZE_REASON_NOT_REDUCED ),
        'legacy initial 0'              => array( ilove_img_outcomes_entry( 0, 0 ), $r::SIZE_STATUS_SKIPPED, $r::SIZE_REASON_NOT_REDUCED ),
        'stored applied but initial 0'  => array( ilove_img_outcomes_entry( 0, 0, $r::SIZE_STATUS_APPLIED ), $r::SIZE_STATUS_SKIPPED, $r::SIZE_REASON_NOT_REDUCED ),
        'unknown status falls back'     => array( ilove_img_outcomes_entry( 2000, 1000, 'weird' ), $r::SIZE_STATUS_APPLIED, '' ),
        'not an array (string)'         => array( 'junk', $r::SIZE_STATUS_SKIPPED, '' ),
        'not an array (null)'           => array( null, $r::SIZE_STATUS_SKIPPED, '' ),
    );

    foreach ( $cases as $label => $case ) {
        $outcome = $r::get_size_outcome( $case[0] );
        ilove_img_outcomes_check( "get_size_outcome: $label (status)", $outcome['status'], $case[1] );
        ilove_img_outcomes_check( "get_size_outcome: $label (reason)", $outcome['reason'], $case[2] );
        ilove_img_outcomes_check( "is_size_compressed: $label", $r::is_size_compressed( $case[0] ), $r::SIZE_STATUS_APPLIED === $case[1] );
    }

    $mixed = array(
        'full'         => ilove_img_outcomes_entry( 2000, 1000, $r::SIZE_STATUS_APPLIED ),
        'thumbnail'    => ilove_img_outcomes_entry( 500, 400, $r::SIZE_STATUS_APPLIED ),
        'medium'       => ilove_img_outcomes_entry( 800, null, $r::SIZE_STATUS_SKIPPED, $r::SIZE_REASON_NOT_SELECTED ),
        'medium_large' => ilove_img_outcomes_entry( 0, null, $r::SIZE_STATUS_SKIPPED, $r::SIZE_REASON_FILE_MISSING ),
        'large'        => ilove_img_outcomes_entry( 900, null, $r::SIZE_STATUS_FAILED, $r::SIZE_REASON_API_ERROR ),
    );
    ilove_img_outcomes_check(
        'count_size_outcomes: mixed (2 applied, 2 skipped, 1 failed)',
        $r::count_size_outcomes( $mixed ),
        array(
            'applied' => 2,
            'skipped' => 2,
            'failed'  => 1,
            'total'   => 5,
        )
    );
    ilove_img_outcomes_check(
        'count_size_outcomes: empty and non-array meta',
        array( $r::count_size_outcomes( '' ), $r::count_size_outcomes( false ) ),
        array(
            array(
                'applied' => 0,
                'skipped' => 0,
                'failed'  => 0,
                'total'   => 0,
            ),
            array(
                'applied' => 0,
                'skipped' => 0,
                'failed'  => 0,
                'total'   => 0,
            ),
        )
    );
    ilove_img_outcomes_check( 'get_saving: only applied entries add savings', $r::get_saving( $mixed ), 44.0 );
}

/**
 * Creates a temporary PNG attachment with its generated sizes.
 *
 * @param int $width  Image width.
 * @param int $height Image height.
 * @return array{id: int, file: string}
 * @throws RuntimeException When the attachment cannot be created.
 */
function ilove_img_outcomes_make_image( $width, $height ) {
    $uploads = wp_get_upload_dir();
    $file    = trailingslashit( $uploads['path'] ) . 'iloveimg-verify-outcomes-' . wp_generate_password( 6, false ) . '.png';
    $image   = imagecreatetruecolor( $width, $height );

    imagefilledrectangle( $image, 0, 0, $width, $height, (int) imagecolorallocate( $image, 30, 120, 200 ) );
    imagepng( $image, $file );

    $id = wp_insert_attachment(
        array(
            'post_mime_type' => 'image/png',
            'post_title'     => 'iloveimg verify size outcomes',
            'post_status'    => 'inherit',
        ),
        $file
    );

    if ( ! $id ) {
        throw new RuntimeException( 'Could not create the temporary attachment.' );
    }

    wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file ) );

    return array(
        'id'   => (int) $id,
        'file' => $file,
    );
}

/**
 * Maps the sizes of an attachment: real files (deduplicated by path) and sizes WordPress did not generate.
 *
 * @param int $id Attachment ID.
 * @return array{real: array<string, string>, fake: string[]} Real size => absolute path; fake sizes.
 */
function ilove_img_outcomes_layout( $id ) {
    $real = array();
    $fake = array();

    foreach ( array_merge( array( 'full' ), get_intermediate_image_sizes() ) as $size ) {
        $image = wp_get_attachment_image_src( $id, $size );

        if ( ! is_array( $image ) || empty( $image[0] ) ) {
            $fake[] = $size;
            continue;
        }

        $path = Ilove_Img_Compress_Resources::get_upload_path_from_url( $image[0] );

        if ( 'full' !== $size && true !== $image[3] ) {
            $fake[] = $size;
        } elseif ( ! in_array( $path, $real, true ) ) {
            $real[ $size ] = $path;
        }
    }

    return array(
        'real' => $real,
        'fake' => $fake,
    );
}

/**
 * Forces the plugin settings (resize off, backup off).
 *
 * @param string[]|null $sizes Selected sizes, or null to remove the override.
 */
function ilove_img_outcomes_force_options( $sizes ) {
    global $ilove_img_outcomes_options_filter;

    if ( $ilove_img_outcomes_options_filter ) {
        remove_filter( 'pre_option_iloveimg_options_compress', $ilove_img_outcomes_options_filter );
        $ilove_img_outcomes_options_filter = null;
    }

    if ( null === $sizes ) {
        return;
    }

    $json                              = wp_json_encode(
        array(
            'iloveimg_field_sizes'       => array_values( $sizes ),
            'iloveimg_field_resize_full' => 0,
        )
    );
    $ilove_img_outcomes_options_filter = function () use ( $json ) {
        return $json;
    };
    add_filter( 'pre_option_iloveimg_options_compress', $ilove_img_outcomes_options_filter );
}

/**
 * Puts the attachment back to its pristine state: original bytes, no meta, no backup.
 *
 * @param int                  $id       Attachment ID.
 * @param array<string,string> $original Absolute path => original contents.
 */
function ilove_img_outcomes_reset( $id, array $original ) {
    global $wp_filesystem;

    foreach ( $original as $path => $content ) {
        $wp_filesystem->put_contents( $path, $content );
    }

    delete_post_meta( $id, 'iloveimg_compress' );
    delete_post_meta( $id, 'iloveimg_status_compress' );
    delete_post_meta( $id, 'iloveimg_compress_started' );
    delete_post_meta( $id, 'iloveimg_processed' );
    Ilove_Img_Compress_Backup::delete_for_attachment( $id );
}

/**
 * Runs compress() with a plan and returns the result and the process (for its calls).
 *
 * @param int                  $id       Attachment ID.
 * @param string[]             $selected Selected sizes.
 * @param array<string,string> $plan     Size => action; sizes are resolved to paths through $real.
 * @param array<string,string> $real     Size => absolute path.
 * @return array{result: array<string, mixed>, process: Ilove_Img_Compress_Process}
 */
function ilove_img_outcomes_run( $id, array $selected, array $plan, array $real ) {
    ilove_img_outcomes_force_options( $selected );

    $process = ilove_img_outcomes_make_process();

    foreach ( $plan as $size => $action ) {
        $process->plan[ $real[ $size ] ] = $action;
    }

    return array(
        'result'  => $process->compress( $id ),
        'process' => $process,
    );
}

/**
 * Runs a callback and returns the PHP warnings, notices and deprecations it raised.
 *
 * @param callable $callback Code to run.
 * @return string[] Error messages.
 */
function ilove_img_outcomes_collect_errors( $callback ) {
    $errors  = array();
    $handler = function ( $errno, $errstr ) use ( &$errors ) {
        $errors[] = $errno . ': ' . $errstr;
        return true;
    };

    set_error_handler( $handler ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler
    try {
        $callback();
    } finally {
        restore_error_handler();
    }

    return $errors;
}

/**
 * Renders the details and returns the HTML.
 *
 * @param int $id Attachment ID.
 * @return string
 */
function ilove_img_outcomes_render( $id ) {
    ob_start();
    Ilove_Img_Compress_Resources::render_compress_details( $id );

    return (string) ob_get_clean();
}

/**
 * Checks the writer (Process::compress) scenarios on an image with several generated sizes.
 *
 * @param int                  $id       Attachment ID.
 * @param array<string,string> $original Original file contents by path.
 * @throws RuntimeException When the image does not have enough real sizes.
 */
function ilove_img_outcomes_writer( $id, array $original ) {
    global $wp_filesystem;

    $layout = ilove_img_outcomes_layout( $id );
    $real   = $layout['real'];
    $names  = array_keys( $real );

    if ( count( $names ) < 5 ) {
        throw new RuntimeException( 'The sample image needs at least 5 generated sizes (full + 4); got ' . count( $names ) . '.' );
    }

    $all_sizes = array_merge( array( 'full' ), get_intermediate_image_sizes() );
    $applied   = Ilove_Img_Compress_Resources::SIZE_STATUS_APPLIED;
    $skipped   = Ilove_Img_Compress_Resources::SIZE_STATUS_SKIPPED;
    $failed    = Ilove_Img_Compress_Resources::SIZE_STATUS_FAILED;

    // 1. Mixed outcomes. full shrinks; names[1] throws; names[2] saves a single byte; names[3] has no file on disk;
    // the remaining real sizes (but the last one) return the same bytes; the last real size is not selected.
    $last     = $names[ count( $names ) - 1 ];
    $selected = array_diff( $names, array( $last ) );
    $plan     = array(
        $names[0] => 'shrink',
        $names[1] => 'throw',
        $names[2] => 'tiny',
    );
    ilove_img_outcomes_reset( $id, $original );
    wp_delete_file( $real[ $names[3] ] );

    $run    = ilove_img_outcomes_run( $id, $selected, $plan, $real );
    $result = $run['result'];
    $meta   = get_post_meta( $id, 'iloveimg_compress', true );

    ilove_img_outcomes_check( 'Mixed: no job error', $result['error'], false );
    ilove_img_outcomes_check( 'Mixed: status compressed (2)', (int) get_post_meta( $id, 'iloveimg_status_compress', true ), 2 );
    ilove_img_outcomes_check( 'Mixed: every considered size has an entry (total = rows)', count( $meta ), count( $all_sizes ) );
    ilove_img_outcomes_check( 'Mixed: returned images equal the stored meta', $result['images'], $meta );
    ilove_img_outcomes_check( 'Mixed: full is applied', $meta[ $names[0] ]['status'], $applied );
    ilove_img_outcomes_check( 'Mixed: full compressed < initial', $meta[ $names[0] ]['compressed'] < $meta[ $names[0] ]['initial'], true );
    ilove_img_outcomes_check( 'Mixed: failing size is failed / api_error', array( $meta[ $names[1] ]['status'], $meta[ $names[1] ]['reason'] ), array( $failed, 'api_error' ) );
    ilove_img_outcomes_check( 'Mixed: failing size keeps initial and a null compressed', array( $meta[ $names[1] ]['initial'] > 0, $meta[ $names[1] ]['compressed'] ), array( true, null ) );
    ilove_img_outcomes_check( 'Mixed: size after the failing one is still processed (1 byte saved = applied)', $meta[ $names[2] ]['status'], $applied );
    ilove_img_outcomes_check( 'Mixed: missing file is skipped / file_missing with initial 0', array( $meta[ $names[3] ]['status'], $meta[ $names[3] ]['reason'], $meta[ $names[3] ]['initial'], $meta[ $names[3] ]['compressed'] ), array( $skipped, 'file_missing', 0, null ) );
    ilove_img_outcomes_check( 'Mixed: unselected size is skipped / not_selected', array( $meta[ $last ]['status'], $meta[ $last ]['reason'], $meta[ $last ]['compressed'] ), array( $skipped, 'not_selected', null ) );

    foreach ( array_slice( $names, 4, count( $names ) - 5 ) as $middle ) {
        ilove_img_outcomes_check( "Mixed: $middle with unchanged bytes is skipped / not_reduced", array( $meta[ $middle ]['status'], $meta[ $middle ]['reason'] ), array( $skipped, 'not_reduced' ) );
    }
    foreach ( $layout['fake'] as $fake ) {
        ilove_img_outcomes_check( "Mixed: $fake not generated by WordPress is skipped / file_missing", array( $meta[ $fake ]['status'], $meta[ $fake ]['reason'] ), array( $skipped, 'file_missing' ) );
    }

    ilove_img_outcomes_check( 'Mixed: no call for the missing file or the unselected size', in_array( $real[ $names[3] ], $run['process']->calls, true ) || in_array( $real[ $last ], $run['process']->calls, true ), false );
    ilove_img_outcomes_check( 'Mixed: the raw service error is not stored', false === strpos( wp_json_encode( $meta ), 'SECRET-SDK-TEXT' ), true );

    $counts = Ilove_Img_Compress_Resources::count_size_outcomes( $meta );
    ilove_img_outcomes_check( 'Mixed: summary applied count equals the stored applied entries', Ilove_Img_Compress_Resources::get_sizes_compressed( $id ), 2 );
    ilove_img_outcomes_check( 'Mixed: counts add up to the total', $counts['applied'] + $counts['skipped'] + $counts['failed'], $counts['total'] );

    $html = ilove_img_outcomes_render( $id );
    ilove_img_outcomes_check( 'Mixed: summary reads "Compressed 2 of N sizes"', false !== strpos( $html, sprintf( 'Compressed 2 of %d sizes', count( $all_sizes ) ) ), true );
    ilove_img_outcomes_check( 'Mixed: summary shows the failed count', false !== strpos( $html, '1 failed' ), true );
    ilove_img_outcomes_check( 'Mixed: detail has one row per size plus the header', substr_count( $html, '<tr>' ), count( $all_sizes ) + 1 );
    ilove_img_outcomes_check( 'Mixed: detail rows are closed', substr_count( $html, '</tr>' ), count( $all_sizes ) + 1 );
    ilove_img_outcomes_check( 'Mixed: percent badges = compressed rows + summary badge', substr_count( $html, 'iloveimg__badge__percent' ), 3 );
    ilove_img_outcomes_check( 'Mixed: the raw service error is not rendered', false === strpos( $html, 'SECRET-SDK-TEXT' ), true );

    // 2. A size that returns false (no exception) is failed as well; the next size is still processed.
    ilove_img_outcomes_reset( $id, $original );
    $run  = ilove_img_outcomes_run(
        $id,
        array( $names[0], $names[1] ),
        array(
            $names[0] => 'false',
            $names[1] => 'shrink',
        ),
        $real
    );
    $meta = get_post_meta( $id, 'iloveimg_compress', true );
    ilove_img_outcomes_check( 'False result: full is failed / api_error', array( $meta[ $names[0] ]['status'], $meta[ $names[0] ]['reason'] ), array( $failed, 'api_error' ) );
    ilove_img_outcomes_check( 'False result: the next size is applied', $meta[ $names[1] ]['status'], $applied );
    ilove_img_outcomes_check( 'False result: status compressed (2)', (int) get_post_meta( $id, 'iloveimg_status_compress', true ), 2 );

    // 3. Result larger than the original is skipped / not_reduced.
    ilove_img_outcomes_reset( $id, $original );
    ilove_img_outcomes_run( $id, array( $names[0] ), array( $names[0] => 'grow' ), $real );
    $meta = get_post_meta( $id, 'iloveimg_compress', true );
    ilove_img_outcomes_check( 'Larger result: skipped / not_reduced with both sizes stored', array( $meta[ $names[0] ]['status'], $meta[ $names[0] ]['reason'], $meta[ $names[0] ]['compressed'] > $meta[ $names[0] ]['initial'] ), array( $skipped, 'not_reduced', true ) );

    // 4. All selected sizes fail: error naming the sizes, status 0, no meta, retryable.
    ilove_img_outcomes_reset( $id, $original );
    $run    = ilove_img_outcomes_run(
        $id,
        array( $names[0], $names[1] ),
        array(
            $names[0] => 'throw',
            $names[1] => 'false',
        ),
        $real
    );
    $result = $run['result'];
    ilove_img_outcomes_check( 'All failed: job error', $result['error'], true );
    ilove_img_outcomes_check( 'All failed: the message names the failed sizes', false !== strpos( (string) $result['error_msg'], $names[0] . ', ' . $names[1] ), true );
    ilove_img_outcomes_check( 'All failed: the raw service error is not in the message', false === strpos( (string) $result['error_msg'], 'SECRET-SDK-TEXT' ), true );
    ilove_img_outcomes_check( 'All failed: status 0', (int) get_post_meta( $id, 'iloveimg_status_compress', true ), 0 );
    ilove_img_outcomes_check( 'All failed: no results meta', get_post_meta( $id, 'iloveimg_compress', true ), '' );
    ilove_img_outcomes_check( 'All failed: start time removed', get_post_meta( $id, 'iloveimg_compress_started', true ), '' );

    $retry = ilove_img_outcomes_run( $id, array( $names[0] ), array( $names[0] => 'shrink' ), $real );
    ilove_img_outcomes_check( 'All failed: the image can be processed again', array( $retry['result']['error'], ! empty( $retry['result']['skipped'] ) ), array( false, false ) );

    // 5. Invalid credentials stop the job and keep the existing message.
    ilove_img_outcomes_reset( $id, $original );
    $run             = ilove_img_outcomes_run(
        $id,
        array( $names[0], $names[1] ),
        array(
            $names[0] => 'throw401',
            $names[1] => 'shrink',
        ),
        $real
    );
    $result          = $run['result'];
    $credentials_msg = false !== strpos( (string) $result['error_msg'], 'plugin credentials' );
    ilove_img_outcomes_check( 'Invalid credentials: job error with the credentials message', array( $result['error'], $credentials_msg ), array( true, true ) );
    ilove_img_outcomes_check( 'Invalid credentials: the job stops (one call)', count( $run['process']->calls ), 1 );
    ilove_img_outcomes_check( 'Invalid credentials: status 0 and no meta', array( (int) get_post_meta( $id, 'iloveimg_status_compress', true ), get_post_meta( $id, 'iloveimg_compress', true ) ), array( 0, '' ) );
    ilove_img_outcomes_check( 'Invalid credentials: the raw service error is not in the message', false === strpos( (string) $result['error_msg'], 'SECRET-SDK-TEXT' ), true );

    // 6. A registered size for which WordPress returns no URL is not dropped.
    ilove_img_outcomes_reset( $id, $original );
    $no_url = function ( $image, $attachment_id, $size ) use ( $names ) {
        return $names[1] === $size ? false : $image;
    };
    add_filter( 'wp_get_attachment_image_src', $no_url, 10, 3 );
    try {
        $run = ilove_img_outcomes_run( $id, array( $names[0], $names[1] ), array( $names[0] => 'shrink' ), $real );
    } finally {
        remove_filter( 'wp_get_attachment_image_src', $no_url, 10 );
    }
    $meta = get_post_meta( $id, 'iloveimg_compress', true );
    ilove_img_outcomes_check( 'No URL: recorded as skipped / file_missing', array( $meta[ $names[1] ]['status'], $meta[ $names[1] ]['reason'] ), array( $skipped, 'file_missing' ) );
    ilove_img_outcomes_check( 'No URL: no call for it', in_array( $real[ $names[1] ], $run['process']->calls, true ), false );

    // 7. Rendering a record with no PHP warnings, and the file bytes untouched for skipped sizes.
    ilove_img_outcomes_check( 'No URL: an unselected size keeps its bytes', $wp_filesystem->get_contents( $real[ $last ] ), $original[ $real[ $last ] ] );
}

/**
 * Checks a size WordPress did not generate on a small image: the original is compressed only once.
 *
 * @param int                  $id       Attachment ID.
 * @param array<string,string> $original Original file contents by path.
 */
function ilove_img_outcomes_not_generated( $id, array $original ) {
    $layout = ilove_img_outcomes_layout( $id );
    $real   = $layout['real'];

    ilove_img_outcomes_check( 'Not generated: the small image has sizes WordPress did not create', count( $layout['fake'] ) > 0, true );

    $plan = array();
    foreach ( array_keys( $real ) as $size ) {
        $plan[ $size ] = 'shrink';
    }

    ilove_img_outcomes_reset( $id, $original );
    $run  = ilove_img_outcomes_run( $id, array_merge( array( 'full' ), get_intermediate_image_sizes() ), $plan, $real );
    $meta = get_post_meta( $id, 'iloveimg_compress', true );

    ilove_img_outcomes_check( 'Not generated: each real file is compressed once', count( $run['process']->calls ), count( $real ) );
    ilove_img_outcomes_check( 'Not generated: no file is compressed twice', count( array_unique( $run['process']->calls ) ), count( $run['process']->calls ) );
    foreach ( $layout['fake'] as $fake ) {
        ilove_img_outcomes_check( "Not generated: $fake is skipped / file_missing, initial 0", array( $meta[ $fake ]['status'], $meta[ $fake ]['reason'], $meta[ $fake ]['initial'], $meta[ $fake ]['compressed'] ), array( 'skipped', 'file_missing', 0, null ) );
    }
    ilove_img_outcomes_check( 'Not generated: summary applied = real sizes', Ilove_Img_Compress_Resources::get_sizes_compressed( $id ), count( $real ) );
}

/**
 * Checks the shared-file and "processed" marker scenarios on an image with a known size set.
 *
 * The sizes are forced with the intermediate_image_sizes filters: thumbnail, medium and a custom size
 * (iloveimg_alias) that points to the same file as thumbnail. The filters are removed in the finally block.
 */
function ilove_img_outcomes_shared_and_marker() {
    global $wp_filesystem;

    $sizes_filter    = function () {
        return array( 'thumbnail', 'iloveimg_alias', 'medium' );
    };
    $advanced_filter = function () {
        return array(
            'thumbnail' => array(
                'width'  => 150,
                'height' => 150,
                'crop'   => true,
            ),
            'medium'    => array(
                'width'  => 300,
                'height' => 300,
                'crop'   => false,
            ),
        );
    };
    $sample          = array(
        'id'   => 0,
        'file' => '',
    );

    add_filter( 'intermediate_image_sizes', $sizes_filter, 99 );
    add_filter( 'intermediate_image_sizes_advanced', $advanced_filter, 99 );

    try {
        $sample = ilove_img_outcomes_make_image( 1000, 800 );
        $id     = $sample['id'];

        // The alias has the same file as the thumbnail, like a custom size with identical dimensions.
        $metadata = wp_get_attachment_metadata( $id );
        ilove_img_outcomes_check( 'Shared: the sample image has a thumbnail and a medium size', isset( $metadata['sizes']['thumbnail'], $metadata['sizes']['medium'] ), true );
        $metadata['sizes']['iloveimg_alias'] = $metadata['sizes']['thumbnail'];
        wp_update_attachment_metadata( $id, $metadata );

        $layout   = ilove_img_outcomes_layout( $id );
        $real     = $layout['real'];
        $original = array();
        foreach ( $real as $path ) {
            $original[ $path ] = (string) $wp_filesystem->get_contents( $path );
        }
        ilove_img_outcomes_check( 'Shared: three distinct files, the alias is not one of them', array( array_keys( $real ), $layout['fake'] ), array( array( 'full', 'thumbnail', 'medium' ), array() ) );

        $r        = 'Ilove_Img_Compress\Ilove_Img_Compress_Resources';
        $all      = array( 'full', 'thumbnail', 'iloveimg_alias', 'medium' );
        $shrink   = array(
            'full'      => 'shrink',
            'thumbnail' => 'shrink',
            'medium'    => 'shrink',
        );
        $marker   = 'iloveimg_processed';
        $no_alias = array( 'full', 'thumbnail', 'medium' );

        // 1. Shared file: sent once, the alias is skipped / shared_file and not counted as applied.
        ilove_img_outcomes_reset( $id, $original );
        $sizes_before = $r::get_files_sizes();
        $run          = ilove_img_outcomes_run( $id, $all, $shrink, $real );
        $sizes_after  = $r::get_files_sizes();
        $meta         = get_post_meta( $id, 'iloveimg_compress', true );

        ilove_img_outcomes_check( 'Shared: no job error', $run['result']['error'], false );
        ilove_img_outcomes_check( 'Shared: the service is called once per distinct file', array( count( $run['process']->calls ), count( array_unique( $run['process']->calls ) ) ), array( 3, 3 ) );
        ilove_img_outcomes_check(
            'Shared: the alias is skipped / shared_file, keeps initial and a null compressed',
            array( $meta['iloveimg_alias']['status'], $meta['iloveimg_alias']['reason'], $meta['iloveimg_alias']['initial'], $meta['iloveimg_alias']['compressed'] ),
            array( 'skipped', 'shared_file', $meta['thumbnail']['initial'], null )
        );
        ilove_img_outcomes_check( 'Shared: the first size that owns the file is applied', $meta['thumbnail']['status'], 'applied' );
        ilove_img_outcomes_check( 'Shared: every size has an entry', array_keys( $meta ), $all );
        ilove_img_outcomes_check( 'Shared: summary applied count excludes the alias', $r::get_sizes_compressed( $id ), 3 );
        ilove_img_outcomes_check(
            'Shared: outcome counts (3 applied, 1 skipped)',
            $r::count_size_outcomes( $meta ),
            array(
                'applied' => 3,
                'skipped' => 1,
                'failed'  => 0,
                'total'   => 4,
            )
        );
        ilove_img_outcomes_check( 'Shared: overview bytes only add the applied sizes', $sizes_after[0] - $sizes_before[0], $meta['full']['initial'] + $meta['thumbnail']['initial'] + $meta['medium']['initial'] );

        $html = ilove_img_outcomes_render( $id );
        ilove_img_outcomes_check( 'Shared: summary reads "Compressed 3 of 4 sizes" with 1 skipped', array( false !== strpos( $html, 'Compressed 3 of 4 sizes' ), false !== strpos( $html, '1 skipped' ) ), array( true, true ) );
        ilove_img_outcomes_check( 'Shared: the alias row says it is the same file as another size', false !== strpos( $html, 'Skipped: same file as another size' ), true );

        // 2. A failed first size is not retried for its alias.
        ilove_img_outcomes_reset( $id, $original );
        $run  = ilove_img_outcomes_run(
            $id,
            $all,
            array(
                'full'      => 'shrink',
                'thumbnail' => 'throw',
            ),
            $real
        );
        $meta = get_post_meta( $id, 'iloveimg_compress', true );
        ilove_img_outcomes_check( 'Shared, failed owner: owner failed, alias skipped / shared_file', array( $meta['thumbnail']['status'], $meta['iloveimg_alias']['status'], $meta['iloveimg_alias']['reason'] ), array( 'failed', 'skipped', 'shared_file' ) );
        ilove_img_outcomes_check( 'Shared, failed owner: the shared file is sent only once', count( array_keys( $run['process']->calls, $real['thumbnail'], true ) ), 1 );

        // 3. Marker: an unprocessed image whose job wrote no file keeps no marker (and keeps its backup).
        ilove_img_outcomes_reset( $id, $original );
        ilove_img_outcomes_check( 'Marker: the sample image starts unprocessed', Ilove_Img_Compress_Backup::is_processed( $id ), false );
        $run = ilove_img_outcomes_run( $id, $no_alias, array( 'full' => 'throw401' ), $real );
        ilove_img_outcomes_check( 'Marker, invalid credentials: job error and no marker', array( $run['result']['error'], get_post_meta( $id, $marker, true ) ), array( true, '' ) );
        ilove_img_outcomes_check( 'Marker, invalid credentials: a backup exists only if backups are enabled', Ilove_Img_Compress_Backup::has_backup( $id ), Ilove_Img_Compress_Backup::is_enabled() );

        // A non-401 SDK exception thrown before download() wrote nothing: every size fails and the marker is removed.
        ilove_img_outcomes_reset( $id, $original );
        $run = ilove_img_outcomes_run(
            $id,
            $no_alias,
            array(
                'full'      => 'throw',
                'thumbnail' => 'throw',
                'medium'    => 'throw',
            ),
            $real
        );
        ilove_img_outcomes_check( 'Marker, every size fails before download: job error and no marker', array( $run['result']['error'], get_post_meta( $id, $marker, true ) ), array( true, '' ) );
        ilove_img_outcomes_check( 'Marker, every size fails before download: the image is unprocessed again and its files are untouched', array( Ilove_Img_Compress_Backup::is_processed( $id ), $wp_filesystem->get_contents( $real['full'] ) ), array( false, $original[ $real['full'] ] ) );

        // An exception after the simulated write (e.g. while the result is being saved): the file may have changed, so the marker stays.
        ilove_img_outcomes_reset( $id, $original );
        $run = ilove_img_outcomes_run(
            $id,
            $no_alias,
            array(
                'full'      => 'throw_after_write',
                'thumbnail' => 'throw',
                'medium'    => 'throw',
            ),
            $real
        );
        ilove_img_outcomes_check( 'Marker, exception after the write: job error and marker kept', array( $run['result']['error'], (string) get_post_meta( $id, $marker, true ) ), array( true, '1' ) );

        // 4. Marker: a pre-existing marker (or result meta of the other plugin) is kept.
        ilove_img_outcomes_reset( $id, $original );
        update_post_meta( $id, $marker, 1 );
        ilove_img_outcomes_run( $id, $no_alias, array( 'full' => 'throw401' ), $real );
        ilove_img_outcomes_check( 'Marker, pre-existing marker: kept after a no-write failure', (string) get_post_meta( $id, $marker, true ), '1' );

        ilove_img_outcomes_reset( $id, $original );
        update_post_meta(
            $id,
            'iloveimg_watermark',
            array(
                'full' => array(
                    'initial'    => 10,
                    'compressed' => 5,
                ),
            )
        );
        ilove_img_outcomes_run( $id, $no_alias, array( 'full' => 'throw401' ), $real );
        ilove_img_outcomes_check( 'Marker, image already watermarked: marker is kept after a no-write failure', (string) get_post_meta( $id, $marker, true ), '1' );
        delete_post_meta( $id, 'iloveimg_watermark' );

        // 5. Marker: kept when a file was written before the failure, and after a success.
        ilove_img_outcomes_reset( $id, $original );
        $run = ilove_img_outcomes_run(
            $id,
            $no_alias,
            array(
                'full'      => 'shrink',
                'thumbnail' => 'throw401',
            ),
            $real
        );
        ilove_img_outcomes_check( 'Marker, file written then invalid credentials: job error and marker kept', array( $run['result']['error'], (string) get_post_meta( $id, $marker, true ) ), array( true, '1' ) );

        ilove_img_outcomes_reset( $id, $original );
        ilove_img_outcomes_run( $id, $no_alias, $shrink, $real );
        ilove_img_outcomes_check( 'Marker, successful job: marker set', (string) get_post_meta( $id, $marker, true ), '1' );
    } finally {
        ilove_img_outcomes_force_options( null );
        remove_filter( 'intermediate_image_sizes', $sizes_filter, 99 );
        remove_filter( 'intermediate_image_sizes_advanced', $advanced_filter, 99 );
        delete_post_meta( $sample['id'], 'iloveimg_watermark' );

        if ( $sample['id'] > 0 ) {
            Ilove_Img_Compress_Backup::delete_for_attachment( $sample['id'] );
            wp_delete_attachment( $sample['id'], true );
        }
        if ( '' !== $sample['file'] && is_file( $sample['file'] ) ) {
            wp_delete_file( $sample['file'] );
        }
    }
}

/**
 * Checks the reader with seeded meta (new and legacy), and the overview counters.
 *
 * @param int $id Attachment ID.
 */
function ilove_img_outcomes_reader( $id ) {
    $r = 'Ilove_Img_Compress\Ilove_Img_Compress_Resources';

    delete_post_meta( $id, 'iloveimg_compress' );
    $files_before = $r::get_files_compressed();
    $sizes_before = $r::get_files_sizes();

    $new = array(
        'full'         => ilove_img_outcomes_entry( 2000, 1000, $r::SIZE_STATUS_APPLIED ),
        'thumbnail'    => ilove_img_outcomes_entry( 100000, 99999, $r::SIZE_STATUS_APPLIED ),
        'medium'       => ilove_img_outcomes_entry( 800, null, $r::SIZE_STATUS_SKIPPED, $r::SIZE_REASON_NOT_SELECTED ),
        'medium_large' => ilove_img_outcomes_entry( 0, null, $r::SIZE_STATUS_SKIPPED, $r::SIZE_REASON_FILE_MISSING ),
        'large'        => ilove_img_outcomes_entry( 900, null, $r::SIZE_STATUS_FAILED, $r::SIZE_REASON_API_ERROR ),
    );
    update_post_meta( $id, 'iloveimg_compress', $new );

    $html = '';
    $errs = ilove_img_outcomes_collect_errors(
        function () use ( $id, &$html ) {
            $html = ilove_img_outcomes_render( $id );
        }
    );
    ilove_img_outcomes_check( 'Render new meta: no PHP warnings', $errs, array() );
    ilove_img_outcomes_check( 'Render new meta: "Compressed 2 of 5 sizes"', false !== strpos( $html, 'Compressed 2 of 5 sizes' ), true );
    ilove_img_outcomes_check( 'Render new meta: "2 skipped, 1 failed"', false !== strpos( $html, '2 skipped, 1 failed' ), true );
    ilove_img_outcomes_check( 'Render new meta: summary link keeps its class and anchor', false !== strpos( $html, 'class="thickbox iloveimg_sizes_compressed"' ) && false !== strpos( $html, 'inlineId=iloveimg_detaills_compress_' . $id ), true );
    ilove_img_outcomes_check( 'Render new meta: 5 detail rows + header, all closed', array( substr_count( $html, '<tr>' ), substr_count( $html, '</tr>' ) ), array( 6, 6 ) );
    ilove_img_outcomes_check( 'Render new meta: 2 row badges + 1 summary badge', substr_count( $html, 'iloveimg__badge__percent' ), 3 );
    ilove_img_outcomes_check( 'Render new meta: tiny saving is shown as -<1%, not "Not compressed"', array( false !== strpos( $html, '-&lt;1%' ), false === strpos( $html, 'Not compressed' ) ), array( true, true ) );
    ilove_img_outcomes_check( 'Render new meta: reasons are shown', array( false !== strpos( $html, 'Skipped: not selected in settings' ), false !== strpos( $html, 'Skipped: no file for this size' ), false !== strpos( $html, 'Failed: compression error' ) ), array( true, true, true ) );
    ilove_img_outcomes_check( 'Render new meta: empty original shows a dash', false !== strpos( $html, '&mdash;' ), true );

    // Overview counters with skipped and failed entries.
    $errs = ilove_img_outcomes_collect_errors(
        function () use ( $r, &$files_after, &$sizes_after ) {
            $files_after = $r::get_files_compressed();
            $sizes_after = $r::get_files_sizes();
        }
    );
    ilove_img_outcomes_check( 'Overview: no PHP warnings with skipped and failed entries', $errs, array() );
    ilove_img_outcomes_check( 'Overview: the image counts once', $files_after - $files_before, 1 );
    ilove_img_outcomes_check( 'Overview: only applied sizes add bytes', array( $sizes_after[0] - $sizes_before[0], $sizes_after[1] - $sizes_before[1] ), array( 102000, 100999 ) );
    ilove_img_outcomes_check( 'Overview: get_saving ignores skipped and failed', $r::get_saving( $new ), 1.0 );

    // Single size: singular wording.
    update_post_meta( $id, 'iloveimg_compress', array( 'full' => ilove_img_outcomes_entry( 2000, 1000, $r::SIZE_STATUS_APPLIED ) ) );
    ilove_img_outcomes_check( 'Render: singular "Compressed 1 of 1 size"', 1 === preg_match( '/Compressed 1 of 1 size\s*</', ilove_img_outcomes_render( $id ) ), true );

    // Legacy record: 3 smaller + 2 without a compressed value.
    $legacy = array(
        'full'         => ilove_img_outcomes_entry( 2000, 1000 ),
        'thumbnail'    => ilove_img_outcomes_entry( 500, null ),
        'medium'       => ilove_img_outcomes_entry( 800, 400 ),
        'medium_large' => ilove_img_outcomes_entry( 300, null ),
        'large'        => ilove_img_outcomes_entry( 200, 100 ),
    );
    update_post_meta( $id, 'iloveimg_compress', $legacy );
    $html = '';
    $errs = ilove_img_outcomes_collect_errors(
        function () use ( $id, &$html ) {
            $html = ilove_img_outcomes_render( $id );
        }
    );
    ilove_img_outcomes_check( 'Legacy: no PHP warnings', $errs, array() );
    ilove_img_outcomes_check( 'Legacy: "Compressed 3 of 5 sizes", "2 skipped", no failed', array( false !== strpos( $html, 'Compressed 3 of 5 sizes' ), false !== strpos( $html, '2 skipped' ), false === strpos( $html, 'failed' ) ), array( true, true, true ) );
    ilove_img_outcomes_check( 'Legacy: 2 rows say not selected', substr_count( $html, 'Skipped: not selected in settings' ), 2 );
    ilove_img_outcomes_check( 'Legacy: 3 row badges + 1 summary badge', substr_count( $html, 'iloveimg__badge__percent' ), 4 );
    ilove_img_outcomes_check( 'Legacy: get_sizes_compressed matches the summary', $r::get_sizes_compressed( $id ), 3 );

    // Legacy with an empty original and a size larger than the original: no error, not compressed.
    update_post_meta(
        $id,
        'iloveimg_compress',
        array(
            'full'      => ilove_img_outcomes_entry( 0, 0 ),
            'thumbnail' => ilove_img_outcomes_entry( 1000, 1200 ),
        )
    );
    $html = '';
    $errs = ilove_img_outcomes_collect_errors(
        function () use ( $id, &$html ) {
            $html = ilove_img_outcomes_render( $id );
        }
    );
    ilove_img_outcomes_check( 'Empty original / larger result: renders without errors', $errs, array() );
    ilove_img_outcomes_check( 'Empty original / larger result: "Compressed 0 of 2 sizes", "2 skipped"', array( false !== strpos( $html, 'Compressed 0 of 2 sizes' ), false !== strpos( $html, '2 skipped' ) ), array( true, true ) );
    ilove_img_outcomes_check( 'Empty original / larger result: both shown as no size reduction', substr_count( $html, 'Skipped: no size reduction' ), 2 );

    delete_post_meta( $id, 'iloveimg_compress' );
}

// ---------------------------------------------------------------------------
// Setup, run and cleanup.
// ---------------------------------------------------------------------------

if ( ! function_exists( 'imagecreatetruecolor' ) ) {
    fwrite( STDERR, 'GD is required to generate the sample images.' . PHP_EOL ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
    exit( 1 );
}

require_once ABSPATH . 'wp-admin/includes/image.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/media.php';

global $wp_filesystem;
WP_Filesystem();

// Auto-compress must never run for the temp attachments: it would call the API.
global $wp_filter;
if ( isset( $wp_filter['wp_generate_attachment_metadata'] ) ) {
    foreach ( $wp_filter['wp_generate_attachment_metadata']->callbacks as $ilove_img_outcomes_priority => $ilove_img_outcomes_callbacks ) {
        foreach ( $ilove_img_outcomes_callbacks as $ilove_img_outcomes_callback ) {
            $ilove_img_outcomes_fn = $ilove_img_outcomes_callback['function'];
            if ( is_array( $ilove_img_outcomes_fn ) && $ilove_img_outcomes_fn[0] instanceof Ilove_Img_Compress_Plugin ) {
                remove_filter( 'wp_generate_attachment_metadata', $ilove_img_outcomes_fn, $ilove_img_outcomes_priority );
            }
        }
    }
}

$ilove_img_outcomes_options_filter = null;
$ilove_img_outcomes_large          = array(
    'id'   => 0,
    'file' => '',
);
$ilove_img_outcomes_small          = array(
    'id'   => 0,
    'file' => '',
);

try {
    ilove_img_outcomes_pure();
    ilove_img_outcomes_shared_and_marker();

    // Large image: every default size is generated. Small image: WordPress does not generate the bigger sizes.
    $ilove_img_outcomes_large = ilove_img_outcomes_make_image( 2000, 1500 );
    $ilove_img_outcomes_small = ilove_img_outcomes_make_image( 700, 500 );

    foreach ( array( $ilove_img_outcomes_large, $ilove_img_outcomes_small ) as $ilove_img_outcomes_index => $ilove_img_outcomes_sample ) {
        $ilove_img_outcomes_layout   = ilove_img_outcomes_layout( $ilove_img_outcomes_sample['id'] );
        $ilove_img_outcomes_original = array();
        foreach ( $ilove_img_outcomes_layout['real'] as $ilove_img_outcomes_path ) {
            $ilove_img_outcomes_original[ $ilove_img_outcomes_path ] = (string) $wp_filesystem->get_contents( $ilove_img_outcomes_path );
        }

        if ( 0 === $ilove_img_outcomes_index ) {
            ilove_img_outcomes_writer( $ilove_img_outcomes_sample['id'], $ilove_img_outcomes_original );
            ilove_img_outcomes_reader( $ilove_img_outcomes_sample['id'] );
        } else {
            ilove_img_outcomes_not_generated( $ilove_img_outcomes_sample['id'], $ilove_img_outcomes_original );
        }
    }
} catch ( Throwable $e ) {
    ilove_img_outcomes_check( 'unexpected error: ' . $e->getMessage(), true, false );
} finally {
    ilove_img_outcomes_force_options( null );

    foreach ( array( $ilove_img_outcomes_large, $ilove_img_outcomes_small ) as $ilove_img_outcomes_sample ) {
        if ( $ilove_img_outcomes_sample['id'] > 0 ) {
            Ilove_Img_Compress_Backup::delete_for_attachment( $ilove_img_outcomes_sample['id'] );
            wp_delete_attachment( $ilove_img_outcomes_sample['id'], true );
        }
        if ( '' !== $ilove_img_outcomes_sample['file'] && is_file( $ilove_img_outcomes_sample['file'] ) ) {
            wp_delete_file( $ilove_img_outcomes_sample['file'] );
        }
    }
}

if ( ilove_img_outcomes_check( 'all checks', true, true ) > 0 ) {
    fwrite( STDERR, 'Some checks FAILED.' . PHP_EOL ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
    exit( 1 );
}

echo 'All checks passed.' . PHP_EOL;
