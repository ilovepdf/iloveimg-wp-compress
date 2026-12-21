<?php
/**
 * Manual probe: verifies the per-attachment backup registry (Ilove_Img_Compress_Backup) without the
 * iLoveIMG API (no quota is used, Ilove_Img_Compress_Process is never called). One sub-command per row
 * of design.md "Test Strategy". Each check prints PASS or FAIL, and the probe exits with a
 * non-zero code when any check FAILs.
 *
 * Usage, from the WordPress root (e.g. Local's "Open site shell"):
 *
 *     wp eval-file wp-content/plugins/iloveimg-wp-compress/tests/manual/verify-backup-registry.php <sub-command> [args]
 *
 * Sub-commands taking attachment IDs use a DEDICATED TEST IMAGE: they reset its backup, processing
 * metas and claim rows, and the "restore" ones modify its file (rotate 90 degrees) and regenerate
 * its metadata. A sub-command refuses to run when the image already has a backup or processing
 * state; add the word "force" as the last argument to reset it anyway.
 *
 *   claim-prepare <id> [force]
 *       Resets the state and stores the sha1 of the original file. Step 1 of the concurrency test.
 *   claim <id>
 *       Calls Ilove_Img_Compress_Backup::ensure_backup() once and logs the result. Step 2, run in
 *       parallel (10 competing processes):
 *           wp eval-file .../verify-backup-registry.php claim-prepare 123
 *           seq 10 | xargs -P10 -I{} wp eval-file .../verify-backup-registry.php claim 123
 *           wp eval-file .../verify-backup-registry.php claim-check 123
 *   claim-cross <id> <n>
 *       Cross-plugin variant of "claim": an odd <n> calls Ilove_Img_Wm_Backup::ensure_backup()
 *       (Watermark) and an even <n> Ilove_Img_Compress_Backup::ensure_backup() (Compress) against
 *       the same image, so both plugins race for the one claim. Needs the Watermark plugin active
 *       (its class loaded, on the shared registry); otherwise every invocation prints SKIP, writes
 *       nothing and exits 0 (do not run claim-check then; use "claim" for the Compress-only race):
 *           wp eval-file .../verify-backup-registry.php claim-prepare 123
 *           seq 10 | xargs -P10 -I{} wp eval-file .../verify-backup-registry.php claim-cross 123 {}
 *           wp eval-file .../verify-backup-registry.php claim-check 123
 *   claim-check <id>
 *       Step 3 (after "claim" or "claim-cross"). Exactly 1 process got "created" and the others
 *       "exists"; 1 record; 1 backup file; sha1 of the backup and of the attached file equal the
 *       pre-run sha1; no iloveimg_backup_lock_* rows left. After "claim-cross" it also requires
 *       both plugins to have taken part. Cleans the state up.
 *   stale <id> [force]
 *       A claim older than 60 s is reclaimed ("created"); a fresh claim makes ensure_backup() give
 *       up with backup_busy after about 10 s (the probe waits for it).
 *   processed <id> [force]
 *       iloveimg_processed, or the legacy iloveimg_watermark / iloveimg_compress metas, with no
 *       record -> "skipped_processed" and no backup file.
 *   restore <id> [force]
 *       sha1(original) -> backup -> modify the file -> REAL restore AJAX handler (wp_send_json
 *       neutralised) -> sha1 equal again; record, marker, status metas and backup file gone; no
 *       auto re-dispatch.
 *   samebase <id1> <id2> [force]
 *       Two attachments with the same basename in different YYYY/MM folders get two distinct backup
 *       paths and each restore returns its own bytes. Create the two test attachments (files with
 *       DIFFERENT content) from the WordPress root:
 *           mkdir -p wp-content/uploads/2020/01 wp-content/uploads/2020/02
 *           cp a.jpg wp-content/uploads/2020/01/probe.jpg
 *           cp b.jpg wp-content/uploads/2020/02/probe.jpg
 *           ID1=$(wp post create --post_type=attachment --post_status=inherit --post_mime_type=image/jpeg --post_title=probe1 --porcelain)
 *           ID2=$(wp post create --post_type=attachment --post_status=inherit --post_mime_type=image/jpeg --post_title=probe2 --porcelain)
 *           wp post meta update $ID1 _wp_attached_file 2020/01/probe.jpg
 *           wp post meta update $ID2 _wp_attached_file 2020/02/probe.jpg
 *       Delete them afterwards with "wp post delete --force $ID1 $ID2".
 *   missing <id> [force]
 *       Backup file deleted -> restore answers 404 and the state (record, metas, file) is unchanged.
 *   paths <id> [force]
 *       Records "../../wp-config.php", "/etc/passwd", "a/../../x", "sub/../../x" and a symlink out
 *       of the backup folder -> get_backup_path() is null and restore answers 404, with the
 *       attached file untouched. A valid record is the positive control.
 *   inflight <id> [force]
 *       Fresh status 1 (compress, then watermark) -> restore answers 409 and nothing is mutated.
 *   restore-all [count]
 *       Creates <count> synthetic images (default 25, 11-100, needs GD), backs up and modifies
 *       them, then drives the REAL restore-all handler in cursor batches of 10: the first batch is
 *       "interrupted" (its cursor is dropped) and the run restarts from cursor 0. Every image must
 *       come back byte-identical, with no auto-dispatch transient and no status 1/3. Aborts when
 *       the site already has backups (Restore all would restore them too). Deletes its images.
 *   migrate
 *       Seeds the legacy iloveimg_images_to_restore option with both JSON encodings
 *       (JSON_FORCE_OBJECT and a plain array) and flat backup files on synthetic images ->
 *       maybe_migrate() writes records = basenames, keeps the _legacy copy and deletes the legacy
 *       option; a second run (also with the option re-seeded) changes nothing. Aborts when the site
 *       has a real legacy registry.
 *   migrate-gate
 *       Defines the sibling's folder constant without its schema constant (a constant can be
 *       defined once per process, hence a separate sub-command) -> maybe_migrate() is a no-op and
 *       the legacy registry still works as a fallback. Reports SKIP when the sibling plugin
 *       already defines its schema constant.
 *   windows-paths
 *       No arguments, touches no site state. Feeds Windows-style (backslashes, drive letter case,
 *       mixed separators, UNC) and Linux path strings to the private path-containment helper of
 *       the backup class, so the check is proven OS independent from any machine.
 *
 * Runs as the current user (global "wp --user=<id>") or, when that user cannot manage options, as
 * the first administrator. When the backup toggle is off in both plugins it is forced on for this
 * process only (nothing is saved). Nonces and keys are never printed.
 *
 * Not executed in CI: it needs a WordPress site with the plugin active and WP-CLI.
 *
 * @package Ilove_Img_Compress
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
    exit( 'Run this file with: wp eval-file <path>' . PHP_EOL );
}

use Ilove_Img_Compress\Ilove_Img_Compress_Backup;
use Ilove_Img_Compress\Ilove_Img_Compress_Plugin;

// ---------------------------------------------------------------------------
// Reporting
// ---------------------------------------------------------------------------

/**
 * Counts and prints one check.
 *
 * @param string $label  What is checked.
 * @param bool   $ok     Result.
 * @param string $detail Extra information shown on FAIL.
 * @return bool The result, for chaining.
 */
function ilove_img_compress_probe_check( $label, $ok, $detail = '' ) {
    if ( ! $ok ) {
        ilove_img_compress_probe_fails( 1 );
    }

    WP_CLI::log( ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( ( ! $ok && '' !== $detail ) ? ' (' . $detail . ')' : '' ) );

    return (bool) $ok;
}

/**
 * Number of FAILs so far.
 *
 * @param int $add FAILs to add.
 * @return int
 */
function ilove_img_compress_probe_fails( $add = 0 ) {
    static $fails = 0;

    $fails += $add;

    return $fails;
}

/**
 * Prints the summary and exits non-zero when any check FAILed.
 *
 * @return void
 */
function ilove_img_compress_probe_finish() {
    $fails = ilove_img_compress_probe_fails();

    WP_CLI::log( sprintf( '== %d FAIL ==', $fails ) );

    if ( $fails > 0 ) {
        WP_CLI::halt( 1 );
    }
}

// ---------------------------------------------------------------------------
// State helpers
// ---------------------------------------------------------------------------

/**
 * Post metas written by the plugins that the probe resets and compares.
 *
 * @return string[]
 */
function ilove_img_compress_probe_state_metas() {
    return array(
        Ilove_Img_Compress_Backup::RECORD_META,
        Ilove_Img_Compress_Backup::PROCESSED_META,
        'iloveimg_status_watermark',
        'iloveimg_watermark',
        'iloveimg_watermark_started',
        'iloveimg_status_compress',
        'iloveimg_compress',
        'iloveimg_compress_started',
    );
}

/**
 * Absolute backup folder, with a trailing slash.
 *
 * @return string
 */
function ilove_img_compress_probe_backup_folder() {
    return trailingslashit( ILOVE_IMG_COMPRESS_BACKUP_FOLDER );
}

/**
 * Fresh read of a post meta (another process may have just written it).
 *
 * @param int    $id  Attachment ID.
 * @param string $key Meta key.
 * @return mixed
 */
function ilove_img_compress_probe_meta( $id, $key ) {
    wp_cache_delete( $id, 'post_meta' );

    return get_post_meta( $id, $key, true );
}

/**
 * Whether an option row exists in the database.
 *
 * @param string $name Option name.
 * @return bool
 */
function ilove_img_compress_probe_option_row_exists( $name ) {
    global $wpdb;

    return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name = %s", $name )
    ) > 0;
}

/**
 * Number of per-attachment claim rows in wp_options.
 *
 * @return int
 */
function ilove_img_compress_probe_lock_rows() {
    global $wpdb;

    return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( Ilove_Img_Compress_Backup::LOCK_PREFIX ) . '%' )
    );
}

/**
 * Inserts a claim row with a chosen timestamp (INSERT IGNORE, like the real claim).
 *
 * @param string $name Option name.
 * @param int    $time Unix time stored as the claim value.
 * @return void
 */
function ilove_img_compress_probe_seed_lock( $name, $time ) {
    global $wpdb;

    $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $name,
            (string) $time
        )
    );
}

/**
 * Whether the attachment has any backup or processing state.
 *
 * @param int $id Attachment ID.
 * @return bool
 */
function ilove_img_compress_probe_state_is_dirty( $id ) {
    foreach ( ilove_img_compress_probe_state_metas() as $key ) {
        if ( '' !== ilove_img_compress_probe_meta( $id, $key ) ) {
            return true;
        }
    }

    return ilove_img_compress_probe_option_row_exists( Ilove_Img_Compress_Backup::LOCK_PREFIX . $id ) || Ilove_Img_Compress_Backup::has_backup( $id );
}

/**
 * Removes the backup (file and record), processing metas, claim row and auto-dispatch transients.
 *
 * @param int $id Attachment ID.
 * @return void
 */
function ilove_img_compress_probe_reset( $id ) {
    wp_cache_delete( $id, 'post_meta' );

    $backup = Ilove_Img_Compress_Backup::get_backup_path( $id );
    if ( null !== $backup ) {
        wp_delete_file( $backup );
    }

    foreach ( ilove_img_compress_probe_state_metas() as $key ) {
        delete_post_meta( $id, $key );
    }

    delete_option( Ilove_Img_Compress_Backup::LOCK_PREFIX . $id );
    delete_transient( 'iloveimg_wm_autodispatch_' . $id );
    delete_transient( 'iloveimg_compress_autodispatch_' . $id );
}

/**
 * Snapshot used to prove that a failed restore changed nothing.
 *
 * @param int $id Attachment ID.
 * @return array
 */
function ilove_img_compress_probe_snapshot( $id ) {
    $snapshot = array();

    foreach ( ilove_img_compress_probe_state_metas() as $key ) {
        $snapshot[ $key ] = ilove_img_compress_probe_meta( $id, $key );
    }

    clearstatcache();
    $snapshot['attached_sha1'] = ilove_img_compress_probe_sha( $id );
    $snapshot['backup_path']   = Ilove_Img_Compress_Backup::get_backup_path( $id );

    return $snapshot;
}

/**
 * Number of backup files that belong to the attachment (its name or its wp_unique_filename variants).
 *
 * @param int $id Attachment ID.
 * @return int
 */
function ilove_img_compress_probe_count_backup_files( $id ) {
    $relative = (string) ilove_img_compress_probe_meta( $id, '_wp_attached_file' );
    $dir      = dirname( $relative );
    $dir      = ( '.' === $dir ) ? '' : trailingslashit( $dir );
    $folder   = ilove_img_compress_probe_backup_folder() . $dir;

    if ( '' === $relative || ! is_dir( $folder ) ) {
        return 0;
    }

    $info    = pathinfo( $relative );
    $pattern = '/^' . preg_quote( $info['filename'], '/' ) . '(-\d+)?\.' . preg_quote( $info['extension'] ?? '', '/' ) . '$/i';
    $count   = 0;

    foreach ( (array) scandir( $folder ) as $entry ) {
        if ( 1 === preg_match( $pattern, (string) $entry ) ) {
            ++$count;
        }
    }

    return $count;
}

/**
 * Sets the post metas a processed image carries (as if a plugin had finished its job).
 *
 * @param int $id Attachment ID.
 * @return void
 */
function ilove_img_compress_probe_set_processed_metas( $id ) {
    update_post_meta( $id, 'iloveimg_status_watermark', 2 );
    update_post_meta( $id, 'iloveimg_watermark', 'probe' );
    update_post_meta( $id, 'iloveimg_status_compress', 2 );
    update_post_meta( $id, 'iloveimg_compress', 'probe' );
}

// ---------------------------------------------------------------------------
// File helpers
// ---------------------------------------------------------------------------

/**
 * Sha1 of the attached file ('' when it does not exist).
 *
 * @param int $id Attachment ID.
 * @return string
 */
function ilove_img_compress_probe_sha( $id ) {
    $path = get_attached_file( $id, true );

    return ( $path && is_file( $path ) ) ? (string) sha1_file( $path ) : '';
}

/**
 * Modifies the attached file with the image editor (rotate 90 degrees). No API call.
 *
 * @param int $id Attachment ID.
 * @return bool True when the bytes changed.
 */
function ilove_img_compress_probe_modify( $id ) {
    $path   = (string) get_attached_file( $id, true );
    $before = ilove_img_compress_probe_sha( $id );
    $editor = wp_get_image_editor( $path );

    if ( is_wp_error( $editor ) ) {
        return false;
    }

    $rotated = $editor->rotate( 90 );
    if ( is_wp_error( $rotated ) ) {
        return false;
    }

    $saved = $editor->save( $path );
    clearstatcache();

    return ! is_wp_error( $saved ) && ilove_img_compress_probe_sha( $id ) !== $before;
}

/**
 * Writes a small JPEG whose bytes depend on the shade.
 *
 * @param string $file  Destination path.
 * @param int    $shade Number that picks the colour.
 * @return bool
 */
function ilove_img_compress_probe_write_image( $file, $shade ) {
    $image = imagecreatetruecolor( 32, 32 );
    if ( false === $image ) {
        return false;
    }

    imagefill( $image, 0, 0, imagecolorallocate( $image, ( $shade * 37 ) % 256, ( $shade * 91 ) % 256, ( $shade * 13 ) % 256 ) );
    $written = imagejpeg( $image, $file, 90 );
    imagedestroy( $image );

    return $written;
}

/**
 * Creates a synthetic image attachment in the uploads folder (no metadata, so no plugin reacts to it).
 *
 * @param string $label Part of the file name.
 * @param int    $shade Number that picks the colour.
 * @return int Attachment ID (WP_CLI::error() when it cannot be created).
 */
function ilove_img_compress_probe_create_attachment( $label, $shade ) {
    if ( ! function_exists( 'imagecreatetruecolor' ) || ! function_exists( 'imagejpeg' ) ) {
        WP_CLI::error( 'The GD extension is required to create the synthetic test images.' );
    }

    $uploads = wp_upload_dir();
    if ( ! empty( $uploads['error'] ) ) {
        WP_CLI::error( 'Uploads folder not writable: ' . $uploads['error'] );
    }

    $name = wp_unique_filename( $uploads['path'], 'iloveimg-probe-' . "{$label}.jpg" );
    $file = trailingslashit( $uploads['path'] ) . $name;

    if ( ! ilove_img_compress_probe_write_image( $file, $shade ) ) {
        WP_CLI::error( 'Could not write the synthetic test image ' . $name );
    }

    $id = wp_insert_attachment(
        array(
            'post_mime_type' => 'image/jpeg',
            'post_title'     => 'iloveimg probe ' . $label,
            'post_status'    => 'inherit',
        ),
        $file
    );

    if ( ! $id || is_wp_error( $id ) ) {
        wp_delete_file( $file );
        WP_CLI::error( 'Could not create the synthetic attachment ' . $label );
    }

    return (int) $id;
}

/**
 * Deletes a synthetic attachment with its backup, state and files.
 *
 * @param int $id Attachment ID.
 * @return void
 */
function ilove_img_compress_probe_delete_attachment( $id ) {
    ilove_img_compress_probe_reset( $id );
    wp_delete_attachment( $id, true );
}

// ---------------------------------------------------------------------------
// AJAX helpers
// ---------------------------------------------------------------------------

/**
 * The plugin instance whose AJAX handlers the probe calls (created once).
 *
 * @return Ilove_Img_Compress_Plugin
 */
function ilove_img_compress_probe_plugin() {
    static $plugin = null;

    if ( null === $plugin ) {
        $plugin = new Ilove_Img_Compress_Plugin();
    }

    return $plugin;
}

/**
 * Runs a REAL AJAX handler and reads its answer.
 *
 * The handlers end through wp_send_json_*() -> wp_die(); in AJAX mode that goes through the wp_die_ajax_handler
 * filter, which points to a handler that throws instead of ending the process. The HTTP status
 * is read from the status_header filter.
 *
 * @param callable $handler Handler to call.
 * @param array    $post    Request fields (nonce included).
 * @return array{status: int, json: array|null, raw: string, error: string}
 */
function ilove_img_compress_probe_ajax( $handler, array $post ) {
    $captured    = array( 'status' => 0 );
    $die_handler = static function () {
        return static function () {
            throw new RuntimeException( 'ilove_img_compress_probe_wp_die' );
        };
    };
    $status_hook = static function ( $header, $code ) use ( &$captured ) {
        $captured['status'] = (int) $code;

        return $header;
    };
    $saved_post  = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- CLI probe seeding the request the handler verifies.
    $saved_req   = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
    $_POST       = array_merge( $_POST, $post ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
    $_REQUEST    = array_merge( $_REQUEST, $post ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

    add_filter( 'wp_doing_ajax', '__return_true' );
    add_filter( 'wp_die_ajax_handler', $die_handler );
    add_filter( 'status_header', $status_hook, 10, 2 );

    ob_start();
    $error = 'handler returned without ending the request';
    try {
        call_user_func( $handler );
    } catch ( Throwable $e ) {
        // The handler always ends through wp_send_json_*() -> wp_die(), intercepted above.
        $error = ( 'ilove_img_compress_probe_wp_die' === $e->getMessage() ) ? '' : get_class( $e ) . ': ' . $e->getMessage();
    } finally {
        $raw = (string) ob_get_clean();
        remove_filter( 'wp_doing_ajax', '__return_true' );
        remove_filter( 'wp_die_ajax_handler', $die_handler );
        remove_filter( 'status_header', $status_hook, 10 );
        $_POST    = $saved_post;
        $_REQUEST = $saved_req;
    }

    $json = json_decode( $raw, true );
    if ( '' === $error && ! is_array( $json ) ) {
        $error = 'the handler answered without parsable JSON';
    }

    return array(
        'status' => $captured['status'],
        'json'   => is_array( $json ) ? $json : null,
        'raw'    => $raw,
        'error'  => $error,
    );
}

/**
 * Runs the real single-restore handler.
 *
 * @param int $id Attachment ID.
 * @return array{ok: bool, status: int, msg: string, error: string}
 */
function ilove_img_compress_probe_restore_ajax( $id ) {
    $res = ilove_img_compress_probe_ajax(
        array( ilove_img_compress_probe_plugin(), 'ilove_img_restore' ),
        array(
            '_wpnonce' => wp_create_nonce( 'iloveimg_compress_nonce' ),
            'id'       => $id,
        )
    );

    return array(
        'ok'     => '' === $res['error'] && ! empty( $res['json']['success'] ),
        'status' => $res['status'],
        'msg'    => ( is_array( $res['json'] ) && is_string( $res['json']['data'] ?? null ) ) ? $res['json']['data'] : '',
        'error'  => $res['error'],
    );
}

/**
 * Backs up the attachment through the real contract, as a processor does before touching the file.
 *
 * @param int $id Attachment ID.
 * @return string 'created' or the failure code.
 */
function ilove_img_compress_probe_backup( $id ) {
    $result = Ilove_Img_Compress_Backup::ensure_backup( $id );

    return is_wp_error( $result ) ? 'error:' . $result->get_error_code() : $result;
}

// ---------------------------------------------------------------------------
// Preconditions
// ---------------------------------------------------------------------------

/**
 * Aborts unless the ID is an image attachment whose file exists and, without "force", has no state.
 *
 * @param int  $id    Attachment ID.
 * @param bool $force Reset existing state.
 * @return void
 */
function ilove_img_compress_probe_require_attachment( $id, $force ) {
    if ( 'attachment' !== get_post_type( $id ) || ! wp_attachment_is_image( $id ) || '' === ilove_img_compress_probe_sha( $id ) ) {
        WP_CLI::error( sprintf( 'Attachment %d does not exist, is not an image or its file is missing.', $id ) );
    }

    if ( ! $force && ilove_img_compress_probe_state_is_dirty( $id ) ) {
        WP_CLI::error( sprintf( 'Attachment %d already has a backup or processing state. Use a fresh test image, or add "force" to reset it (its backup is deleted).', $id ) );
    }
}

/**
 * Aborts when the sibling plugin is active on a version that only knows the legacy registry
 * (the migration is skipped by design in that case).
 *
 * @return void
 */
function ilove_img_compress_probe_require_new_mode() {
    if ( defined( Ilove_Img_Compress_Backup::SIBLING_FOLDER_CONSTANT ) && ! defined( Ilove_Img_Compress_Backup::SIBLING_SCHEMA_CONSTANT ) ) {
        WP_CLI::error( 'The sibling plugin is active on a legacy backup schema (compat mode). Upgrade or deactivate it to run this sub-command.' );
    }
}

/**
 * Aborts when the site has a real legacy registry (the probe would overwrite it).
 *
 * @return void
 */
function ilove_img_compress_probe_require_no_legacy_registry() {
    if ( false !== get_option( Ilove_Img_Compress_Backup::LEGACY_OPTION, false ) || false !== get_option( Ilove_Img_Compress_Backup::LEGACY_COPY_OPTION, false ) ) {
        WP_CLI::error( 'The site has a real legacy backup registry (iloveimg_images_to_restore or its _legacy copy). The probe would overwrite it; run it on a site without one.' );
    }
}

// ---------------------------------------------------------------------------
// Sub-commands
// ---------------------------------------------------------------------------

/**
 * Path of the log that concurrent `claim` processes append their result to.
 *
 * @param int $id Attachment ID.
 * @return string
 */
function ilove_img_compress_probe_claim_log( $id ) {
    return get_temp_dir() . 'iloveimg-probe-claim-' . $id . '.log';
}

/**
 * Name of the option that stores the pre-run sha1 of the concurrency test.
 *
 * @param int $id Attachment ID.
 * @return string
 */
function ilove_img_compress_probe_claim_sha_option( $id ) {
    return 'iloveimg_probe_claim_sha_' . $id;
}

/**
 * Step 1 of the claim concurrency test.
 *
 * @param int[] $ids   Attachment IDs.
 * @param bool  $force Reset existing state.
 * @return void
 */
function ilove_img_compress_probe_cmd_claim_prepare( array $ids, $force ) {
    $id = $ids[0];
    ilove_img_compress_probe_require_attachment( $id, $force );
    ilove_img_compress_probe_require_new_mode();

    ilove_img_compress_probe_reset( $id );
    wp_delete_file( ilove_img_compress_probe_claim_log( $id ) );
    update_option( ilove_img_compress_probe_claim_sha_option( $id ), ilove_img_compress_probe_sha( $id ), false );

    ilove_img_compress_probe_check( 'claim-prepare: state reset, pre-run sha1 stored', '' !== (string) get_option( ilove_img_compress_probe_claim_sha_option( $id ) ) );
}

/**
 * Step 2 of the claim concurrency test: one competing ensure_backup() call.
 *
 * @param int[] $ids Attachment IDs.
 * @return void
 */
function ilove_img_compress_probe_cmd_claim( array $ids ) {
    $id     = $ids[0];
    $result = ilove_img_compress_probe_backup( $id );

    ilove_img_compress_probe_log_claim( $id, $result, 'cp' );

    ilove_img_compress_probe_check( sprintf( 'claim #%d pid %d -> %s', $id, getmypid(), $result ), in_array( $result, array( 'created', 'exists' ), true ), 'expected created or exists' );
}

/**
 * Whether Watermark's backup registry class is loaded and exposes the shared contract.
 *
 * @return bool
 */
function ilove_img_compress_probe_wm_available() {
    return class_exists( '\Ilove_Img_Wm\Ilove_Img_Wm_Backup' ) && method_exists( '\Ilove_Img_Wm\Ilove_Img_Wm_Backup', 'ensure_backup' );
}

/**
 * Appends one competing process result to the claim log: "<result>\t<cp|wm>".
 *
 * Appended under an exclusive lock so parallel processes do not interleave their lines.
 *
 * @param int    $id     Attachment ID.
 * @param string $result Result of ensure_backup().
 * @param string $plugin 'cp' (Compress) or 'wm' (Watermark).
 * @return void
 */
function ilove_img_compress_probe_log_claim( $id, $result, $plugin ) {
    file_put_contents( ilove_img_compress_probe_claim_log( $id ), $result . "\t" . $plugin . "\n", FILE_APPEND | LOCK_EX ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
}

/**
 * Step 2 of the cross-plugin claim concurrency test: one competing ensure_backup() call, made
 * by Watermark (odd number) or Compress (even number).
 *
 * @param int[] $ids Attachment ID and invocation number.
 * @return void
 */
function ilove_img_compress_probe_cmd_claim_cross( array $ids ) {
    list( $id, $number ) = $ids;

    if ( ! ilove_img_compress_probe_wm_available() ) {
        WP_CLI::log( 'SKIP claim-cross: the Watermark plugin is not active (Ilove_Img_Wm_Backup is not loaded). Use "claim" for the Compress-only race.' );
        return;
    }

    if ( 1 === $number % 2 ) {
        $plugin = 'wm';
        $result = \Ilove_Img_Wm\Ilove_Img_Wm_Backup::ensure_backup( $id );
        $result = is_wp_error( $result ) ? 'error:' . $result->get_error_code() : $result;
    } else {
        $plugin = 'cp';
        $result = ilove_img_compress_probe_backup( $id );
    }

    ilove_img_compress_probe_log_claim( $id, $result, $plugin );

    ilove_img_compress_probe_check( sprintf( 'claim-cross #%d %s pid %d -> %s', $id, $plugin, getmypid(), $result ), in_array( $result, array( 'created', 'exists' ), true ), 'expected created or exists' );
}

/**
 * Step 3 of the claim concurrency test.
 *
 * @param int[] $ids Attachment IDs.
 * @return void
 */
function ilove_img_compress_probe_cmd_claim_check( array $ids ) {
    $id  = $ids[0];
    $log = ilove_img_compress_probe_claim_log( $id );

    try {
        $stored = (string) get_option( ilove_img_compress_probe_claim_sha_option( $id ), '' );
        if ( '' === $stored || ! is_file( $log ) ) {
            ilove_img_compress_probe_check( 'claim-check: claim-prepare and claim were run first', false, 'missing pre-run sha1 or claim log' );
            return;
        }

        $lines   = array_values( array_filter( explode( "\n", (string) file_get_contents( $log ) ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        $results = array();
        $plugins = array();
        foreach ( $lines as $line ) {
            $fields    = explode( "\t", $line );
            $results[] = $fields[0];
            $plugins[] = $fields[1] ?? 'cp';
        }
        $counts  = array_count_values( $results );
        $created = $counts['created'] ?? 0;
        $exists  = $counts['exists'] ?? 0;

        ilove_img_compress_probe_check( sprintf( 'exactly 1 "created" and the rest "exists" (%d created, %d exists, %d total)', $created, $exists, count( $results ) ), 1 === $created && count( $results ) === $created + $exists && $exists >= 1, 'expected 1 created, the others exists, at least 2 processes' );

        if ( in_array( 'wm', $plugins, true ) ) {
            ilove_img_compress_probe_check( 'cross-plugin: both Watermark and Compress took part in the race', in_array( 'cp', $plugins, true ), 'only Watermark processes logged a result' );
        }

        wp_cache_delete( $id, 'post_meta' );
        $records = get_post_meta( $id, Ilove_Img_Compress_Backup::RECORD_META, false );
        ilove_img_compress_probe_check( '1 backup record', 1 === count( $records ), count( $records ) . ' records' );

        $files = ilove_img_compress_probe_count_backup_files( $id );
        ilove_img_compress_probe_check( '1 backup file', 1 === $files, $files . ' files' );

        $backup = Ilove_Img_Compress_Backup::get_backup_path( $id );
        ilove_img_compress_probe_check( 'backup sha1 = pre-run sha1', null !== $backup && sha1_file( $backup ) === $stored );
        ilove_img_compress_probe_check( 'attached file untouched (sha1 = pre-run sha1)', ilove_img_compress_probe_sha( $id ) === $stored );

        $locks = ilove_img_compress_probe_lock_rows();
        ilove_img_compress_probe_check( 'no iloveimg_backup_lock_* rows left', 0 === $locks, $locks . ' rows' );
    } finally {
        ilove_img_compress_probe_reset( $id );
        delete_option( ilove_img_compress_probe_claim_sha_option( $id ) );
        wp_delete_file( $log );
    }
}

/**
 * Stale claim reclaimed, fresh claim respected.
 *
 * @param int[] $ids   Attachment IDs.
 * @param bool  $force Reset existing state.
 * @return void
 */
function ilove_img_compress_probe_cmd_stale( array $ids, $force ) {
    $id   = $ids[0];
    $lock = Ilove_Img_Compress_Backup::LOCK_PREFIX . $id;
    ilove_img_compress_probe_require_attachment( $id, $force );
    ilove_img_compress_probe_require_new_mode();

    try {
        ilove_img_compress_probe_reset( $id );
        ilove_img_compress_probe_seed_lock( $lock, time() - 120 );
        $result = ilove_img_compress_probe_backup( $id );
        ilove_img_compress_probe_check( 'stale claim (120 s old) reclaimed -> created', 'created' === $result, $result );
        ilove_img_compress_probe_check( 'claim row released after the backup', ! ilove_img_compress_probe_option_row_exists( $lock ) );
        ilove_img_compress_probe_check( 'record and backup file exist', null !== Ilove_Img_Compress_Backup::get_backup_path( $id ) );

        ilove_img_compress_probe_reset( $id );
        ilove_img_compress_probe_seed_lock( $lock, time() );
        WP_CLI::log( sprintf( 'Waiting for the fresh claim to time out (about %d s)...', Ilove_Img_Compress_Backup::WAIT_SECONDS ) );
        $start   = microtime( true );
        $result  = Ilove_Img_Compress_Backup::ensure_backup( $id );
        $elapsed = microtime( true ) - $start;
        ilove_img_compress_probe_check( 'fresh claim -> backup_busy', is_wp_error( $result ) && 'backup_busy' === $result->get_error_code(), is_wp_error( $result ) ? $result->get_error_code() : (string) $result );
        ilove_img_compress_probe_check( sprintf( 'it waited the full timeout (%.1f s)', $elapsed ), $elapsed >= Ilove_Img_Compress_Backup::WAIT_SECONDS - 1 );
        ilove_img_compress_probe_check( 'no record or backup file created while busy', null === Ilove_Img_Compress_Backup::get_backup_path( $id ) && '' === ilove_img_compress_probe_meta( $id, Ilove_Img_Compress_Backup::RECORD_META ) && 0 === ilove_img_compress_probe_count_backup_files( $id ) );
        ilove_img_compress_probe_check( 'the fresh claim was not stolen', ilove_img_compress_probe_option_row_exists( $lock ) );
    } finally {
        ilove_img_compress_probe_reset( $id );
    }
}

/**
 * Processed marker, including the legacy result metas.
 *
 * @param int[] $ids   Attachment IDs.
 * @param bool  $force Reset existing state.
 * @return void
 */
function ilove_img_compress_probe_cmd_processed( array $ids, $force ) {
    $id = $ids[0];
    ilove_img_compress_probe_require_attachment( $id, $force );
    ilove_img_compress_probe_require_new_mode();

    $cases = array(
        'iloveimg_processed marker'      => array( Ilove_Img_Compress_Backup::PROCESSED_META, 1 ),
        'legacy iloveimg_watermark meta' => array( 'iloveimg_watermark', 'probe' ),
        'legacy iloveimg_compress meta'  => array( 'iloveimg_compress', 'probe' ),
    );

    try {
        foreach ( $cases as $label => $meta ) {
            ilove_img_compress_probe_reset( $id );
            update_post_meta( $id, $meta[0], $meta[1] );

            $result = ilove_img_compress_probe_backup( $id );
            ilove_img_compress_probe_check( "{$label} without a record -> skipped_processed", 'skipped_processed' === $result, $result );
            ilove_img_compress_probe_check( "{$label}: no record and no backup file", '' === ilove_img_compress_probe_meta( $id, Ilove_Img_Compress_Backup::RECORD_META ) && 0 === ilove_img_compress_probe_count_backup_files( $id ) );
        }

        ilove_img_compress_probe_reset( $id );
        $result = ilove_img_compress_probe_backup( $id );
        ilove_img_compress_probe_check( 'control: an unprocessed image is backed up -> created', 'created' === $result, $result );
    } finally {
        ilove_img_compress_probe_reset( $id );
    }
}

/**
 * Byte-identical restore through the real AJAX handler.
 *
 * @param int[] $ids   Attachment IDs.
 * @param bool  $force Reset existing state.
 * @return void
 */
function ilove_img_compress_probe_cmd_restore( array $ids, $force ) {
    $id = $ids[0];
    ilove_img_compress_probe_require_attachment( $id, $force );
    ilove_img_compress_probe_require_new_mode();

    try {
        ilove_img_compress_probe_reset( $id );
        $original = ilove_img_compress_probe_sha( $id );

        $result = ilove_img_compress_probe_backup( $id );
        ilove_img_compress_probe_check( 'ensure_backup -> created', 'created' === $result, $result );

        $backup = Ilove_Img_Compress_Backup::get_backup_path( $id );
        ilove_img_compress_probe_check( 'backup sha1 = original', null !== $backup && sha1_file( $backup ) === $original );

        Ilove_Img_Compress_Backup::mark_processed( $id );
        ilove_img_compress_probe_set_processed_metas( $id );

        if ( ! ilove_img_compress_probe_check( 'the file was modified (rotate 90)', ilove_img_compress_probe_modify( $id ) ) ) {
            return;
        }

        $res = ilove_img_compress_probe_restore_ajax( $id );
        ilove_img_compress_probe_check( 'restore handler answers success (HTTP 200)', $res['ok'] && 200 === $res['status'], $res['error'] . ' ' . $res['msg'] . ' HTTP ' . $res['status'] );
        ilove_img_compress_probe_check( 'restored sha1 = original (byte-identical)', ilove_img_compress_probe_sha( $id ) === $original );
        ilove_img_compress_probe_check( 'record gone', '' === ilove_img_compress_probe_meta( $id, Ilove_Img_Compress_Backup::RECORD_META ) );
        ilove_img_compress_probe_check( 'processed marker gone', '' === ilove_img_compress_probe_meta( $id, Ilove_Img_Compress_Backup::PROCESSED_META ) );

        $leftover = array();
        foreach ( array( 'iloveimg_status_watermark', 'iloveimg_watermark', 'iloveimg_status_compress', 'iloveimg_compress' ) as $key ) {
            if ( '' !== ilove_img_compress_probe_meta( $id, $key ) ) {
                $leftover[] = $key;
            }
        }
        ilove_img_compress_probe_check( 'status and result metas gone', empty( $leftover ), implode( ', ', $leftover ) );
        ilove_img_compress_probe_check( 'backup file gone', null !== $backup && ! file_exists( $backup ) );
        ilove_img_compress_probe_check( 'no auto-dispatch transient set by the regeneration', false === get_transient( 'iloveimg_wm_autodispatch_' . $id ) && false === get_transient( 'iloveimg_compress_autodispatch_' . $id ) );
    } finally {
        ilove_img_compress_probe_reset( $id );
    }
}

/**
 * Same basename in different folders.
 *
 * @param int[] $ids   Attachment IDs.
 * @param bool  $force Reset existing state.
 * @return void
 */
function ilove_img_compress_probe_cmd_samebase( array $ids, $force ) {
    list( $first, $second ) = $ids;
    ilove_img_compress_probe_require_new_mode();

    if ( $first === $second ) {
        WP_CLI::error( 'The two attachment IDs must be different.' );
    }
    ilove_img_compress_probe_require_attachment( $first, $force );
    ilove_img_compress_probe_require_attachment( $second, $force );

    $path_a = (string) get_attached_file( $first, true );
    $path_b = (string) get_attached_file( $second, true );
    if ( wp_basename( $path_a ) !== wp_basename( $path_b ) || $path_a === $path_b ) {
        WP_CLI::error( 'The attachments must have the same file name in different folders (see the usage in the file header).' );
    }

    try {
        $originals = array();
        $backups   = array();
        foreach ( $ids as $id ) {
            ilove_img_compress_probe_reset( $id );
            $originals[ $id ] = ilove_img_compress_probe_sha( $id );
            $result           = ilove_img_compress_probe_backup( $id );
            ilove_img_compress_probe_check( sprintf( '#%d ensure_backup -> created', $id ), 'created' === $result, $result );
            $backups[ $id ] = Ilove_Img_Compress_Backup::get_backup_path( $id );
        }

        ilove_img_compress_probe_check( 'two distinct backup paths', null !== $backups[ $first ] && null !== $backups[ $second ] && $backups[ $first ] !== $backups[ $second ] );
        ilove_img_compress_probe_check( 'two distinct records', ilove_img_compress_probe_meta( $first, Ilove_Img_Compress_Backup::RECORD_META ) !== ilove_img_compress_probe_meta( $second, Ilove_Img_Compress_Backup::RECORD_META ) );

        foreach ( $ids as $id ) {
            ilove_img_compress_probe_check( sprintf( '#%d backup sha1 = its own original', $id ), null !== $backups[ $id ] && sha1_file( $backups[ $id ] ) === $originals[ $id ] );
            Ilove_Img_Compress_Backup::mark_processed( $id );
            ilove_img_compress_probe_check( sprintf( '#%d file modified', $id ), ilove_img_compress_probe_modify( $id ) );
        }

        foreach ( $ids as $id ) {
            $res = ilove_img_compress_probe_restore_ajax( $id );
            ilove_img_compress_probe_check( sprintf( '#%d restore answers success', $id ), $res['ok'], $res['error'] . ' ' . $res['msg'] );
            ilove_img_compress_probe_check( sprintf( '#%d restored sha1 = its own original', $id ), ilove_img_compress_probe_sha( $id ) === $originals[ $id ] );
        }
    } finally {
        foreach ( $ids as $id ) {
            ilove_img_compress_probe_reset( $id );
        }
    }
}

/**
 * Missing backup file leaves the state unchanged.
 *
 * @param int[] $ids   Attachment IDs.
 * @param bool  $force Reset existing state.
 * @return void
 */
function ilove_img_compress_probe_cmd_missing( array $ids, $force ) {
    $id = $ids[0];
    ilove_img_compress_probe_require_attachment( $id, $force );
    ilove_img_compress_probe_require_new_mode();

    try {
        ilove_img_compress_probe_reset( $id );
        $result = ilove_img_compress_probe_backup( $id );
        ilove_img_compress_probe_check( 'ensure_backup -> created', 'created' === $result, $result );
        Ilove_Img_Compress_Backup::mark_processed( $id );
        ilove_img_compress_probe_set_processed_metas( $id );

        $backup = Ilove_Img_Compress_Backup::get_backup_path( $id );
        if ( null === $backup ) {
            ilove_img_compress_probe_check( 'the backup exists before the test', false );
            return;
        }
        wp_delete_file( $backup );
        clearstatcache();
        ilove_img_compress_probe_check( 'the backup file was deleted', ! file_exists( $backup ) );

        $before = ilove_img_compress_probe_snapshot( $id );
        $res    = ilove_img_compress_probe_restore_ajax( $id );
        ilove_img_compress_probe_check( 'restore handler answers failure with HTTP 404', ! $res['ok'] && 404 === $res['status'] && '' === $res['error'], $res['error'] . ' HTTP ' . $res['status'] );

        $direct = Ilove_Img_Compress_Backup::restore( $id );
        ilove_img_compress_probe_check( 'Backup::restore -> backup_missing (404)', is_wp_error( $direct ) && 'backup_missing' === $direct->get_error_code() && 404 === ( $direct->get_error_data()['status'] ?? 0 ) );
        ilove_img_compress_probe_check( 'state unchanged (record, marker, status metas, attached file)', ilove_img_compress_probe_snapshot( $id ) === $before );
    } finally {
        ilove_img_compress_probe_reset( $id );
    }
}

/**
 * Path safety of the stored record.
 *
 * @param int[] $ids   Attachment IDs.
 * @param bool  $force Reset existing state.
 * @return void
 */
function ilove_img_compress_probe_cmd_paths( array $ids, $force ) {
    $id = $ids[0];
    ilove_img_compress_probe_require_attachment( $id, $force );
    ilove_img_compress_probe_require_new_mode();

    $folder   = ilove_img_compress_probe_backup_folder();
    $link     = $folder . 'iloveimg-probe-link-' . $id . '.jpg';
    $ok_dir   = $folder . 'iloveimg-probe-ok/';
    $ok_file  = $ok_dir . 'probe-' . $id . '.jpg';
    $attached = (string) get_attached_file( $id, true );
    $bad      = array(
        'parent traversal to wp-config' => '../../wp-config.php',
        'absolute path'                 => '/etc/passwd',
        'embedded traversal'            => 'a/../../x',
        'traversal after a folder'      => 'sub/../../x',
    );

    try {
        ilove_img_compress_probe_reset( $id );
        wp_mkdir_p( $folder );

        if ( function_exists( 'symlink' ) && symlink( $attached, $link ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_symlink -- the probe needs a real symlink out of the folder.
            $bad['symlink out of the backup folder'] = wp_basename( $link );
        } else {
            WP_CLI::log( 'SKIP symlink case: symlink() is not available here.' );
        }

        $original = ilove_img_compress_probe_sha( $id );
        foreach ( $bad as $label => $record ) {
            update_post_meta( $id, Ilove_Img_Compress_Backup::RECORD_META, wp_slash( $record ) );
            wp_cache_delete( $id, 'post_meta' );

            ilove_img_compress_probe_check( "{$label}: get_backup_path() is null", null === Ilove_Img_Compress_Backup::get_backup_path( $id ) );

            $direct = Ilove_Img_Compress_Backup::restore( $id );
            ilove_img_compress_probe_check( "{$label}: restore answers 404", is_wp_error( $direct ) && 404 === ( $direct->get_error_data()['status'] ?? 0 ), is_wp_error( $direct ) ? $direct->get_error_code() : 'restore succeeded' );
            ilove_img_compress_probe_check( "{$label}: attached file untouched", ilove_img_compress_probe_sha( $id ) === $original );
        }

        // Positive control: a valid nested record is accepted, so the nulls above are not a bug.
        wp_mkdir_p( $ok_dir );
        copy( $attached, $ok_file );
        update_post_meta( $id, Ilove_Img_Compress_Backup::RECORD_META, 'iloveimg-probe-ok/' . wp_basename( $ok_file ) );
        wp_cache_delete( $id, 'post_meta' );
        ilove_img_compress_probe_check( 'control: a valid nested record resolves inside the backup folder', null !== Ilove_Img_Compress_Backup::get_backup_path( $id ) );
    } finally {
        if ( is_link( $link ) ) {
            wp_delete_file( $link );
        }
        wp_delete_file( $ok_file );
        if ( is_dir( $ok_dir ) ) {
            rmdir( $ok_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
        }
        delete_post_meta( $id, Ilove_Img_Compress_Backup::RECORD_META );
        ilove_img_compress_probe_reset( $id );
    }
}

/**
 * In-flight guard.
 *
 * @param int[] $ids   Attachment IDs.
 * @param bool  $force Reset existing state.
 * @return void
 */
function ilove_img_compress_probe_cmd_inflight( array $ids, $force ) {
    $id = $ids[0];
    ilove_img_compress_probe_require_attachment( $id, $force );
    ilove_img_compress_probe_require_new_mode();

    $cases = array(
        'compress job'  => array( 'iloveimg_status_compress', 'iloveimg_compress_started' ),
        'watermark job' => array( 'iloveimg_status_watermark', 'iloveimg_watermark_started' ),
    );

    try {
        foreach ( $cases as $label => $metas ) {
            ilove_img_compress_probe_reset( $id );
            $result = ilove_img_compress_probe_backup( $id );
            ilove_img_compress_probe_check( "{$label}: ensure_backup -> created", 'created' === $result, $result );
            Ilove_Img_Compress_Backup::mark_processed( $id );
            update_post_meta( $id, $metas[0], 1 );
            update_post_meta( $id, $metas[1], time() );

            $before = ilove_img_compress_probe_snapshot( $id );
            $res    = ilove_img_compress_probe_restore_ajax( $id );
            ilove_img_compress_probe_check( "{$label} in flight: restore handler answers HTTP 409", ! $res['ok'] && 409 === $res['status'] && '' === $res['error'], $res['error'] . ' HTTP ' . $res['status'] );

            $direct = Ilove_Img_Compress_Backup::restore( $id );
            ilove_img_compress_probe_check( "{$label} in flight: Backup::restore -> busy (409)", is_wp_error( $direct ) && 'busy' === $direct->get_error_code() && 409 === ( $direct->get_error_data()['status'] ?? 0 ) );
            ilove_img_compress_probe_check( "{$label} in flight: nothing mutated (record, marker, metas, file)", ilove_img_compress_probe_snapshot( $id ) === $before );
        }
    } finally {
        ilove_img_compress_probe_reset( $id );
    }
}

/**
 * Restore all, with an interrupted run and no auto re-dispatch.
 *
 * @param int[] $ids Optional: the number of synthetic images.
 * @return void
 */
function ilove_img_compress_probe_cmd_restore_all( array $ids ) {
    $count = isset( $ids[0] ) ? $ids[0] : 25;
    $batch = 10; // Batch size of Ilove_Img_Compress_Plugin::ilove_img_restore_all().

    if ( $count <= $batch || $count > 100 ) {
        WP_CLI::error( 'The image count must be between 11 and 100.' );
    }
    ilove_img_compress_probe_require_new_mode();

    if ( array() !== Ilove_Img_Compress_Backup::get_restorable_ids( 0, 1 ) ) {
        WP_CLI::error( 'The site already has backups: Restore all would restore them too. Run the probe on a site without backups.' );
    }

    $created = array();
    $shades  = array();
    $bad     = array();

    try {
        for ( $i = 1; $i <= $count; $i++ ) {
            $id            = ilove_img_compress_probe_create_attachment( 'restoreall-' . $i, $i );
            $created[]     = $id;
            $shades[ $id ] = ilove_img_compress_probe_sha( $id );
            $result        = ilove_img_compress_probe_backup( $id );
            if ( 'created' !== $result ) {
                $bad[] = $id . ':' . $result;
                continue;
            }
            Ilove_Img_Compress_Backup::mark_processed( $id );
            ilove_img_compress_probe_set_processed_metas( $id );
            if ( ! ilove_img_compress_probe_write_image( (string) get_attached_file( $id, true ), $i + 101 ) ) {
                $bad[] = $id . ':not modified';
            }
        }
        ilove_img_compress_probe_check( sprintf( '%d images created, backed up and modified', $count ), empty( $bad ), implode( ', ', $bad ) );
        ilove_img_compress_probe_check( 'get_restorable_ids() lists exactly those images', Ilove_Img_Compress_Backup::get_restorable_ids( 0, $count + 1 ) === $created );

        $nonce = wp_create_nonce( 'iloveimg_compress_nonce' );
        $call  = static function ( $cursor ) use ( $nonce ) {
            return ilove_img_compress_probe_ajax(
                array( ilove_img_compress_probe_plugin(), 'ilove_img_restore_all' ),
                array(
                    'nonce'  => $nonce,
                    'cursor' => $cursor,
                )
            );
        };

        // First run: one batch, then "interrupted" (its cursor is dropped).
        $first = $call( 0 );
        $data  = is_array( $first['json']['data'] ?? null ) ? $first['json']['data'] : array();
        ilove_img_compress_probe_check( 'first batch: 10 restored, not done, cursor = 10th id, no failures', '' === $first['error'] && 10 === ( $data['restored'] ?? 0 ) && false === ( $data['done'] ?? null ) && ( $data['cursor'] ?? 0 ) === $created[ $batch - 1 ] && array() === ( $data['failed'] ?? null ), $first['error'] . ' ' . wp_json_encode( $data ) );

        // Re-run from cursor 0: the restored images have no record any more, so it resumes with the rest.
        $remaining = $count - $batch;
        $requests  = 0;
        $restored  = 0;
        $failed    = array();
        $cursor    = 0;
        do {
            $res  = $call( $cursor );
            $data = is_array( $res['json']['data'] ?? null ) ? $res['json']['data'] : array();
            ++$requests;
            if ( '' !== $res['error'] || empty( $data ) ) {
                ilove_img_compress_probe_check( 'resumed batch answered', false, $res['error'] );
                break;
            }
            $restored += (int) $data['restored'];
            $failed    = array_merge( $failed, (array) $data['failed'] );
            $cursor    = (int) $data['cursor'];
        } while ( empty( $data['done'] ) && $requests <= $count );

        $expected_requests = (int) ceil( $remaining / $batch );
        ilove_img_compress_probe_check( sprintf( 'resumed run from cursor 0: %d request(s), %d restored (expected %d and %d)', $requests, $restored, $expected_requests, $remaining ), $requests === $expected_requests && $restored === $remaining && empty( $failed ), wp_json_encode( $failed ) );
        ilove_img_compress_probe_check( 'nothing left to restore', array() === Ilove_Img_Compress_Backup::get_restorable_ids( 0, 1 ) );

        $bad = array();
        foreach ( $created as $id ) {
            $problems = array();
            if ( ilove_img_compress_probe_sha( $id ) !== $shades[ $id ] ) {
                $problems[] = 'bytes';
            }
            foreach ( array( Ilove_Img_Compress_Backup::RECORD_META, Ilove_Img_Compress_Backup::PROCESSED_META, 'iloveimg_watermark', 'iloveimg_compress' ) as $key ) {
                if ( '' !== ilove_img_compress_probe_meta( $id, $key ) ) {
                    $problems[] = $key;
                }
            }
            foreach ( array( 'iloveimg_status_watermark', 'iloveimg_status_compress' ) as $key ) {
                if ( in_array( (int) ilove_img_compress_probe_meta( $id, $key ), array( 1, 3 ), true ) ) {
                    $problems[] = $key . '=1/3';
                }
            }
            if ( false !== get_transient( 'iloveimg_wm_autodispatch_' . $id ) || false !== get_transient( 'iloveimg_compress_autodispatch_' . $id ) ) {
                $problems[] = 'auto-dispatch transient';
            }
            if ( 0 !== ilove_img_compress_probe_count_backup_files( $id ) ) {
                $problems[] = 'backup file';
            }
            if ( $problems ) {
                $bad[] = '#' . $id . ' ' . implode( '+', $problems );
            }
        }
        ilove_img_compress_probe_check( sprintf( 'all %d images byte-identical to the original, no record, marker or backup file, no auto-dispatch, statuses not 1/3', $count ), empty( $bad ), implode( '; ', array_slice( $bad, 0, 5 ) ) );
    } finally {
        foreach ( $created as $id ) {
            ilove_img_compress_probe_delete_attachment( $id );
        }
    }
}

/**
 * Creates the legacy fixtures of the migration sub-commands: synthetic images with a flat backup file.
 *
 * @param string $label    Part of the file names.
 * @param int    $shade    Number that picks the colour.
 * @param bool   $flat_file Whether the flat backup file exists.
 * @return int Attachment ID.
 */
function ilove_img_compress_probe_create_legacy_item( $label, $shade, $flat_file ) {
    $id = ilove_img_compress_probe_create_attachment( $label, $shade );

    if ( $flat_file ) {
        $target = ilove_img_compress_probe_backup_folder() . wp_basename( (string) get_attached_file( $id, true ) );
        wp_mkdir_p( dirname( $target ) );
        if ( file_exists( $target ) || ! copy( (string) get_attached_file( $id, true ), $target ) ) {
            WP_CLI::error( 'Could not create the flat backup file ' . $target );
        }
    }

    return $id;
}

/**
 * Removes a legacy fixture: flat backup file, record, attachment.
 *
 * @param int $id Attachment ID.
 * @return void
 */
function ilove_img_compress_probe_delete_legacy_item( $id ) {
    $flat = ilove_img_compress_probe_backup_folder() . wp_basename( (string) get_attached_file( $id, true ) );
    if ( is_file( $flat ) ) {
        wp_delete_file( $flat );
    }

    ilove_img_compress_probe_delete_attachment( $id );
}

/**
 * Migration with both JSON encodings, idempotence and re-seeding.
 *
 * @return void
 */
function ilove_img_compress_probe_cmd_migrate() {
    ilove_img_compress_probe_require_new_mode();
    ilove_img_compress_probe_require_no_legacy_registry();

    $items = array();

    try {
        $first   = ilove_img_compress_probe_create_legacy_item( 'migrate-a', 1, true );
        $second  = ilove_img_compress_probe_create_legacy_item( 'migrate-b', 2, true );
        $missing = ilove_img_compress_probe_create_legacy_item( 'migrate-c', 3, false );
        $kept    = ilove_img_compress_probe_create_legacy_item( 'migrate-d', 4, true );
        $items   = array( $first, $second, $missing, $kept );
        $list    = array( $first, $second, $missing, $kept );

        $encodings = array(
            'JSON_FORCE_OBJECT' => wp_json_encode( $list, JSON_FORCE_OBJECT ),
            'plain JSON array'  => wp_json_encode( $list ),
        );

        foreach ( $encodings as $label => $raw ) {
            foreach ( $items as $id ) {
                delete_post_meta( $id, Ilove_Img_Compress_Backup::RECORD_META );
            }
            update_post_meta( $kept, Ilove_Img_Compress_Backup::RECORD_META, 'iloveimg-probe-keep.jpg' );
            delete_option( Ilove_Img_Compress_Backup::LEGACY_COPY_OPTION );
            update_option( Ilove_Img_Compress_Backup::LEGACY_OPTION, $raw );

            WP_CLI::log( '-- ' . "{$label}: " . $raw );
            Ilove_Img_Compress_Backup::maybe_migrate();

            ilove_img_compress_probe_check( "{$label}: records = flat basenames", wp_basename( (string) get_attached_file( $first, true ) ) === ilove_img_compress_probe_meta( $first, Ilove_Img_Compress_Backup::RECORD_META ) && wp_basename( (string) get_attached_file( $second, true ) ) === ilove_img_compress_probe_meta( $second, Ilove_Img_Compress_Backup::RECORD_META ) );
            ilove_img_compress_probe_check( "{$label}: legacy entry without a backup file gets no record", '' === ilove_img_compress_probe_meta( $missing, Ilove_Img_Compress_Backup::RECORD_META ) );
            ilove_img_compress_probe_check( "{$label}: an existing record is kept", 'iloveimg-probe-keep.jpg' === ilove_img_compress_probe_meta( $kept, Ilove_Img_Compress_Backup::RECORD_META ) );
            ilove_img_compress_probe_check( "{$label}: migrated records resolve to the backup files", null !== Ilove_Img_Compress_Backup::get_backup_path( $first ) && null !== Ilove_Img_Compress_Backup::get_backup_path( $second ) );
            ilove_img_compress_probe_check( "{$label}: _legacy copy holds the raw legacy value", get_option( Ilove_Img_Compress_Backup::LEGACY_COPY_OPTION, false ) === $raw );
            ilove_img_compress_probe_check( "{$label}: legacy option gone", false === get_option( Ilove_Img_Compress_Backup::LEGACY_OPTION, false ) && ! ilove_img_compress_probe_option_row_exists( Ilove_Img_Compress_Backup::LEGACY_OPTION ) );
            ilove_img_compress_probe_check( "{$label}: migration claim released", ! ilove_img_compress_probe_option_row_exists( Ilove_Img_Compress_Backup::MIGRATION_LOCK ) );

            $records = array();
            foreach ( $items as $id ) {
                $records[ $id ] = ilove_img_compress_probe_meta( $id, Ilove_Img_Compress_Backup::RECORD_META );
            }

            Ilove_Img_Compress_Backup::maybe_migrate();
            $again = array();
            foreach ( $items as $id ) {
                $again[ $id ] = ilove_img_compress_probe_meta( $id, Ilove_Img_Compress_Backup::RECORD_META );
            }
            ilove_img_compress_probe_check( "{$label}: second run is a no-op (records, copy, no legacy option)", $again === $records && get_option( Ilove_Img_Compress_Backup::LEGACY_COPY_OPTION, false ) === $raw && false === get_option( Ilove_Img_Compress_Backup::LEGACY_OPTION, false ) );

            // The legacy option can reappear (rollback, old sibling re-activated): records are skipped, the option is consumed again.
            update_option( Ilove_Img_Compress_Backup::LEGACY_OPTION, $raw );
            Ilove_Img_Compress_Backup::maybe_migrate();
            $healed = array();
            foreach ( $items as $id ) {
                $healed[ $id ] = ilove_img_compress_probe_meta( $id, Ilove_Img_Compress_Backup::RECORD_META );
            }
            ilove_img_compress_probe_check( "{$label}: re-seeded legacy option is consumed without changing records", $healed === $records && false === get_option( Ilove_Img_Compress_Backup::LEGACY_OPTION, false ) );
        }
    } finally {
        delete_option( Ilove_Img_Compress_Backup::LEGACY_OPTION );
        delete_option( Ilove_Img_Compress_Backup::LEGACY_COPY_OPTION );
        delete_option( Ilove_Img_Compress_Backup::MIGRATION_LOCK );
        foreach ( $items as $id ) {
            ilove_img_compress_probe_delete_legacy_item( $id );
        }
    }
}

/**
 * Sibling gate: the migration does not run while the sibling is active on a legacy schema.
 *
 * @return void
 */
function ilove_img_compress_probe_cmd_migrate_gate() {
    if ( defined( Ilove_Img_Compress_Backup::SIBLING_SCHEMA_CONSTANT ) ) {
        WP_CLI::log( 'SKIP the sibling plugin already defines ' . Ilove_Img_Compress_Backup::SIBLING_SCHEMA_CONSTANT . ': a legacy sibling cannot be simulated in this process (deactivate it, or run it on a site without the sibling).' );
        return;
    }
    ilove_img_compress_probe_require_no_legacy_registry();

    if ( ! defined( Ilove_Img_Compress_Backup::SIBLING_FOLDER_CONSTANT ) ) {
        define( Ilove_Img_Compress_Backup::SIBLING_FOLDER_CONSTANT, ilove_img_compress_probe_backup_folder() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- simulates the legacy sibling for this process only.
    }

    $id = 0;

    try {
        $id  = ilove_img_compress_probe_create_legacy_item( 'migrate-gate', 5, true );
        $raw = wp_json_encode( array( $id ) );
        update_option( Ilove_Img_Compress_Backup::LEGACY_OPTION, $raw );

        Ilove_Img_Compress_Backup::maybe_migrate();

        ilove_img_compress_probe_check( 'legacy sibling active: maybe_migrate() is a no-op (legacy option kept)', get_option( Ilove_Img_Compress_Backup::LEGACY_OPTION, false ) === $raw );
        ilove_img_compress_probe_check( 'no record created', '' === ilove_img_compress_probe_meta( $id, Ilove_Img_Compress_Backup::RECORD_META ) );
        ilove_img_compress_probe_check( 'no _legacy copy written', false === get_option( Ilove_Img_Compress_Backup::LEGACY_COPY_OPTION, false ) );
        ilove_img_compress_probe_check( 'no migration claim left', ! ilove_img_compress_probe_option_row_exists( Ilove_Img_Compress_Backup::MIGRATION_LOCK ) );

        $flat = realpath( ilove_img_compress_probe_backup_folder() . wp_basename( (string) get_attached_file( $id, true ) ) );
        ilove_img_compress_probe_check( 'compat mode: the legacy entry still counts as a backup and resolves to the flat file', Ilove_Img_Compress_Backup::has_backup( $id ) && false !== $flat && Ilove_Img_Compress_Backup::get_backup_path( $id ) === $flat );
    } finally {
        delete_option( Ilove_Img_Compress_Backup::LEGACY_OPTION );
        delete_option( Ilove_Img_Compress_Backup::LEGACY_COPY_OPTION );
        delete_option( Ilove_Img_Compress_Backup::MIGRATION_LOCK );
        if ( $id ) {
            ilove_img_compress_probe_delete_legacy_item( $id );
        }
    }
}

/**
 * Path containment is independent of the OS: Windows-style strings are judged like POSIX ones.
 *
 * @return void
 */
function ilove_img_compress_probe_cmd_windows_paths() {
    $within = new ReflectionMethod( Ilove_Img_Compress_Backup::class, 'path_is_within' );
    $within->setAccessible( true );

    $root = 'C:\\wp\\uploads\\iloveimg-backup';
    $unc  = '\\\\srv\\share\\uploads\\iloveimg-backup';

    // Label => array( path, root, allow_root, expected ).
    $cases = array(
        'Windows subfolder is inside'                  => array( 'C:\\wp\\uploads\\iloveimg-backup\\2026\\12', $root, false, true ),
        'Windows root with allow_root is inside'       => array( $root, $root, true, true ),
        'Windows root without allow_root is outside'   => array( $root, $root, false, false ),
        'Windows file is inside'                       => array( 'C:\\wp\\uploads\\iloveimg-backup\\2026\\12\\a.jpg', $root, false, true ),
        'Windows sibling prefix is outside'            => array( 'C:\\wp\\uploads\\iloveimg-backup-evil\\a.jpg', $root, false, false ),
        'Windows unrelated folder is outside'          => array( 'C:\\wp\\uploads\\2026\\12\\a.jpg', $root, false, false ),
        'Windows drive letter case mismatch is inside' => array( 'c:\\wp\\uploads\\iloveimg-backup\\2026', $root, false, true ),
        'Windows mixed separators are inside'          => array( 'C:/wp/uploads/iloveimg-backup\\2026/12', $root, false, true ),
        'UNC subfolder is inside'                      => array( '\\\\srv\\share\\uploads\\iloveimg-backup\\2026', $unc, false, true ),
        'Linux subfolder is inside (control)'          => array( '/var/www/uploads/iloveimg-backup/2026/12', '/var/www/uploads/iloveimg-backup', false, true ),
        'Linux sibling prefix is outside (control)'    => array( '/var/www/uploads/iloveimg-backup2/x', '/var/www/uploads/iloveimg-backup', false, false ),
    );

    foreach ( $cases as $label => $case ) {
        list( $path, $folder, $allow_root, $expected ) = $case;
        ilove_img_compress_probe_check( $label, $within->invoke( null, $path, $folder, $allow_root ) === $expected );
    }
}

// ---------------------------------------------------------------------------
// Arguments and bootstrap
// ---------------------------------------------------------------------------

$ilove_img_compress_args = ( isset( $args ) && is_array( $args ) ) ? array_values( $args ) : array();
$ilove_img_compress_sub  = (string) array_shift( $ilove_img_compress_args );

// Sub-command => array( function, min IDs, max IDs, accepts "force" ).
$ilove_img_compress_commands = array(
    'claim-prepare' => array( 'ilove_img_compress_probe_cmd_claim_prepare', 1, 1, true ),
    'claim'         => array( 'ilove_img_compress_probe_cmd_claim', 1, 1, false ),
    'claim-cross'   => array( 'ilove_img_compress_probe_cmd_claim_cross', 2, 2, false ),
    'claim-check'   => array( 'ilove_img_compress_probe_cmd_claim_check', 1, 1, false ),
    'stale'         => array( 'ilove_img_compress_probe_cmd_stale', 1, 1, true ),
    'processed'     => array( 'ilove_img_compress_probe_cmd_processed', 1, 1, true ),
    'restore'       => array( 'ilove_img_compress_probe_cmd_restore', 1, 1, true ),
    'samebase'      => array( 'ilove_img_compress_probe_cmd_samebase', 2, 2, true ),
    'missing'       => array( 'ilove_img_compress_probe_cmd_missing', 1, 1, true ),
    'paths'         => array( 'ilove_img_compress_probe_cmd_paths', 1, 1, true ),
    'inflight'      => array( 'ilove_img_compress_probe_cmd_inflight', 1, 1, true ),
    'restore-all'   => array( 'ilove_img_compress_probe_cmd_restore_all', 0, 1, false ),
    'migrate'       => array( 'ilove_img_compress_probe_cmd_migrate', 0, 0, false ),
    'migrate-gate'  => array( 'ilove_img_compress_probe_cmd_migrate_gate', 0, 0, false ),
    'windows-paths' => array( 'ilove_img_compress_probe_cmd_windows_paths', 0, 0, false ),
);

if ( ! isset( $ilove_img_compress_commands[ $ilove_img_compress_sub ] ) ) {
    WP_CLI::error( 'Usage: wp eval-file <this file> <sub-command> [args]. Sub-commands: ' . implode( ', ', array_keys( $ilove_img_compress_commands ) ) . '. See the file header.' );
}

list( $ilove_img_compress_fn, $ilove_img_compress_min, $ilove_img_compress_max, $ilove_img_compress_takes_force ) = $ilove_img_compress_commands[ $ilove_img_compress_sub ];

$ilove_img_compress_ids   = array();
$ilove_img_compress_force = false;
foreach ( $ilove_img_compress_args as $ilove_img_compress_arg ) {
    $ilove_img_compress_arg = (string) $ilove_img_compress_arg;
    if ( 'force' === $ilove_img_compress_arg && $ilove_img_compress_takes_force ) {
        $ilove_img_compress_force = true;
    } elseif ( ctype_digit( $ilove_img_compress_arg ) && (int) $ilove_img_compress_arg > 0 ) {
        $ilove_img_compress_ids[] = (int) $ilove_img_compress_arg;
    } else {
        WP_CLI::error( sprintf( 'Unexpected argument "%s" for "%s".', $ilove_img_compress_arg, $ilove_img_compress_sub ) );
    }
}

if ( count( $ilove_img_compress_ids ) < $ilove_img_compress_min || count( $ilove_img_compress_ids ) > $ilove_img_compress_max ) {
    WP_CLI::error( sprintf( '"%1$s" takes %2$s positive integer argument(s).', $ilove_img_compress_sub, $ilove_img_compress_min === $ilove_img_compress_max ? (string) $ilove_img_compress_min : $ilove_img_compress_min . '-' . $ilove_img_compress_max ) );
}

// Handlers check capabilities and nonces of the current user.
if ( ! current_user_can( 'manage_options' ) ) {
    $ilove_img_compress_admins = get_users(
        array(
            'role'   => 'administrator',
            'number' => 1,
            'fields' => 'ID',
        )
    );
    if ( empty( $ilove_img_compress_admins ) ) {
        WP_CLI::error( 'No administrator user found to run the probe as.' );
    }
    wp_set_current_user( (int) $ilove_img_compress_admins[0] );
}

// ensure_backup() creates nothing while the toggle is off: force it on for this process only.
$ilove_img_compress_forced = false;
if ( ! Ilove_Img_Compress_Backup::is_enabled() ) {
    add_filter(
        'pre_option_iloveimg_options_compress',
        static function () {
            return wp_json_encode( array( 'iloveimg_field_backup' => 'on' ) );
        }
    );
    $ilove_img_compress_forced = true;
}

WP_CLI::log( sprintf( 'Backup registry probe: %s, user %d, backup toggle %s.', $ilove_img_compress_sub, get_current_user_id(), $ilove_img_compress_forced ? 'forced on for this process' : 'on' ) );

if ( $ilove_img_compress_takes_force ) {
    call_user_func( $ilove_img_compress_fn, $ilove_img_compress_ids, $ilove_img_compress_force );
} else {
    call_user_func( $ilove_img_compress_fn, $ilove_img_compress_ids );
}

ilove_img_compress_probe_finish();
