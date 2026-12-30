<?php
namespace Ilove_Img_Compress;

/**
 * Per-attachment backup registry shared with the iLoveIMG Compress plugin.
 *
 * Each attachment that has an original stored in the shared backup folder carries the post meta
 * `iloveimg_backup` (path relative to the backup folder). The record is created only by the
 * request that wins an atomic `INSERT IGNORE` claim on `wp_options`, so concurrent jobs of either
 * plugin can never lose, duplicate or overwrite a backup.
 *
 * This class is mirrored line-for-line in Watermark (`Ilove_Img_Wm_Backup`). Only the
 * namespace, the plugin constants, the Resources class, the text domain and the sibling constant
 * names differ, so keep both copies in sync.
 *
 * @since 3.1.0
 */
class Ilove_Img_Compress_Backup {

    /**
     * Post meta holding the backup path relative to the backup folder.
     *
     * @var string
     */
    const RECORD_META = 'iloveimg_backup';

    /**
     * Post meta set once either plugin has started modifying the attached file. Only Restore deletes it.
     *
     * @var string
     */
    const PROCESSED_META = 'iloveimg_processed';

    /**
     * Legacy shared registry (JSON list of attachment IDs) used by previous plugin versions.
     *
     * @var string
     */
    const LEGACY_OPTION = 'iloveimg_images_to_restore';

    /**
     * Rollback copy of the legacy registry, written by the migration.
     *
     * @var string
     */
    const LEGACY_COPY_OPTION = 'iloveimg_images_to_restore_legacy';

    /**
     * Prefix of the per-attachment claim option (`iloveimg_backup_lock_{id}`).
     *
     * @var string
     */
    const LOCK_PREFIX = 'iloveimg_backup_lock_';

    /**
     * Claim option that serialises the legacy migration.
     *
     * @var string
     */
    const MIGRATION_LOCK = 'iloveimg_backup_migration_lock';

    /**
     * Seconds after which a per-attachment claim is considered abandoned.
     *
     * @var int
     */
    const CLAIM_STALE_AFTER = 60;

    /**
     * Seconds after which the migration claim is considered abandoned.
     *
     * @var int
     */
    const MIGRATION_STALE_AFTER = 300;

    /**
     * Seconds a job waits for another request's backup before giving up.
     *
     * @var int
     */
    const WAIT_SECONDS = 10;

    /**
     * Poll interval, in microseconds, while waiting for another request's backup.
     *
     * @var int
     */
    const POLL_MICROSECONDS = 250000;

    /**
     * Fallback for a sibling plugin that does not define its process timeout constant.
     *
     * @var int
     */
    const DEFAULT_PROCESS_TIMEOUT = 300;

    /**
     * Constant the sibling plugin defines when it is active (all versions).
     *
     * @var string
     */
    const SIBLING_FOLDER_CONSTANT = 'ILOVE_IMG_WM_BACKUP_FOLDER';

    /**
     * Constant the sibling plugin defines once it uses this backup registry.
     *
     * @var string
     */
    const SIBLING_SCHEMA_CONSTANT = 'ILOVE_IMG_WM_BACKUP_SCHEMA';

    /**
     * Whether new backups must be created (backup enabled in either plugin).
     *
     * Governs backup creation only. Restore depends solely on whether a backup exists.
     *
     * @return bool
     */
    public static function is_enabled(): bool {
        $wm = self::get_json_option( 'iloveimg_options_watermark' );
        $cp = self::get_json_option( 'iloveimg_options_compress' );

        return 'on' === ( $wm['iloveimg_field_backup'] ?? '' ) || 'on' === ( $cp['iloveimg_field_backup'] ?? '' );
    }

    /**
     * Make sure the original of an attachment is backed up before its file is modified.
     *
     * Exactly one request creates the backup. Other requests wait (polling) until the record
     * exists. The caller MUST NOT modify the attached file when a WP_Error is returned.
     *
     * @param int $id Attachment ID.
     * @return string|\WP_Error 'created', 'exists', 'skipped_processed' or 'disabled'; WP_Error
     *                          'backup_busy', 'no_attached_file' or a creation failure otherwise.
     */
    public static function ensure_backup( int $id ) {
        if ( ! self::is_enabled() ) {
            return 'disabled';
        }

        $lock     = self::LOCK_PREFIX . $id;
        $deadline = microtime( true ) + self::WAIT_SECONDS;

        do {
            $state = self::get_existing_state( $id );
            if ( '' !== $state ) {
                return $state;
            }

            if ( self::claim( $lock, self::CLAIM_STALE_AFTER ) ) {
                // Double-check under the claim: the previous holder may have just finished.
                $state = self::get_existing_state( $id );
                if ( '' === $state ) {
                    $state = self::create_backup( $id );
                }

                self::release( $lock );

                return $state;
            }

            usleep( self::POLL_MICROSECONDS );
        } while ( microtime( true ) < $deadline );

        return new \WP_Error(
            'backup_busy',
            __( 'Another process is backing up this image. Please try again in a few seconds.', 'iloveimg' )
        );
    }

    /**
     * Persist the "already processed" marker. Written whatever the backup toggle says.
     *
     * @param int $id Attachment ID.
     * @return void
     */
    public static function mark_processed( int $id ): void {
        update_post_meta( $id, self::PROCESSED_META, 1 );
    }

    /**
     * Remove the "already processed" marker. Only the marker: backups and backup records are kept.
     *
     * For a job that set the marker but ended without writing any file, so the first backup is not blocked.
     *
     * @param int $id Attachment ID.
     * @return void
     */
    public static function unmark_processed( int $id ): void {
        delete_post_meta( $id, self::PROCESSED_META );
    }

    /**
     * Whether either plugin has modified the attachment since its last Restore.
     *
     * The result metas cover images processed before the marker existed.
     *
     * @param int $id Attachment ID.
     * @return bool
     */
    public static function is_processed( int $id ): bool {
        return ! empty( get_post_meta( $id, self::PROCESSED_META, true ) )
            || ! empty( get_post_meta( $id, 'iloveimg_watermark', true ) )
            || ! empty( get_post_meta( $id, 'iloveimg_compress', true ) );
    }

    /**
     * Whether the attachment has a backup record or a legacy registry entry.
     *
     * Does not check that the file exists; use get_backup_path() for that.
     *
     * @param int $id Attachment ID.
     * @return bool
     */
    public static function has_backup( int $id ): bool {
        return '' !== self::get_record( $id ) || in_array( $id, self::get_legacy_ids(), true );
    }

    /**
     * Absolute path of the attachment's backup, proven to exist inside the backup folder.
     *
     * @param int $id Attachment ID.
     * @return string|null Null when there is no backup, the stored path is unsafe or the file is missing.
     */
    public static function get_backup_path( int $id ): ?string {
        $relative = self::get_record( $id );

        if ( '' === $relative && in_array( $id, self::get_legacy_ids(), true ) ) {
            // Legacy backups are flat files named after the attached file.
            $attached = get_attached_file( $id );
            $relative = $attached ? wp_basename( $attached ) : '';
        }

        if ( ! self::is_safe_relative_path( $relative ) ) {
            return null;
        }

        return self::resolve_backup_file( $relative );
    }

    /**
     * Restore the attachment's original, then clear the backup and every processing state.
     *
     * Nothing is deleted until the copy is verified and the metadata regenerated, so every
     * failure leaves the backup, its record and the processed marker in place for a retry.
     *
     * @param int $id Attachment ID.
     * @return true|\WP_Error WP_Error data carries the HTTP status.
     */
    public static function restore( int $id ) {
        $backup = self::get_backup_path( $id );

        if ( null === $backup ) {
            if ( self::has_backup( $id ) ) {
                return new \WP_Error( 'backup_missing', __( 'The backup file of this image is missing, so it cannot be restored.', 'iloveimg' ), array( 'status' => 404 ) );
            }

            return new \WP_Error( 'no_backup', __( 'No backup found.', 'iloveimg' ), array( 'status' => 404 ) );
        }

        $target = get_attached_file( $id );
        if ( ! $target ) {
            return new \WP_Error( 'no_attached_file', __( 'The image file could not be found.', 'iloveimg' ), array( 'status' => 400 ) );
        }

        if ( self::is_in_flight( $id ) ) {
            return new \WP_Error( 'busy', __( 'This image is being processed. Please try again when it finishes.', 'iloveimg' ), array( 'status' => 409 ) );
        }

        if ( ! copy( $backup, $target ) ) {
            return new \WP_Error( 'restore_copy_failed', __( 'The original image could not be copied back.', 'iloveimg' ), array( 'status' => 500 ) );
        }

        $backup_hash = md5_file( $backup );
        $target_hash = md5_file( $target );
        if ( false === $backup_hash || false === $target_hash || ! hash_equals( $backup_hash, $target_hash ) ) {
            return new \WP_Error( 'restore_verify_failed', __( 'The restored image does not match its backup.', 'iloveimg' ), array( 'status' => 500 ) );
        }

        // The record still exists here, so the regeneration does not auto-dispatch processing.
        if ( ! Ilove_Img_Compress_Resources::regenerate_attachment_data( $id ) ) {
            return new \WP_Error( 'restore_regenerate_failed', __( 'The image was restored but its sizes could not be regenerated. Please try again.', 'iloveimg' ), array( 'status' => 500 ) );
        }

        delete_post_meta( $id, 'iloveimg_status_watermark' );
        delete_post_meta( $id, 'iloveimg_watermark' );
        delete_post_meta( $id, 'iloveimg_status_compress' );
        delete_post_meta( $id, 'iloveimg_compress' );
        delete_post_meta( $id, self::PROCESSED_META );

        wp_delete_file( $backup );
        clearstatcache( true, $backup );
        if ( file_exists( $backup ) ) {
            error_log( 'iLoveIMG backup: restored attachment #' . $id . ' but could not delete its backup file; Clear backup will remove it.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
        }

        delete_post_meta( $id, self::RECORD_META );
        self::remove_legacy_id( $id );

        return true;
    }

    /**
     * Attachment IDs that have a backup, ascending, starting after a cursor.
     *
     * Includes legacy registry entries while that option exists.
     *
     * @param int $after_id Only IDs greater than this one are returned.
     * @param int $limit    Maximum number of IDs.
     * @return int[]
     */
    public static function get_restorable_ids( int $after_id, int $limit ): array {
        global $wpdb;

        if ( $limit < 1 ) {
            return array();
        }

        $ids = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->prepare(
                "SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value <> '' AND post_id > %d ORDER BY post_id ASC LIMIT %d",
                self::RECORD_META,
                $after_id,
                $limit
            )
        );

        $ids = array_map( 'intval', (array) $ids );

        foreach ( self::get_legacy_ids() as $legacy_id ) {
            if ( $legacy_id > $after_id ) {
                $ids[] = $legacy_id;
            }
        }

        $ids = array_unique( $ids );
        sort( $ids, SORT_NUMERIC );

        return array_slice( $ids, 0, $limit );
    }

    /**
     * Delete every backup file and record of both plugins. Processed markers are kept on purpose.
     *
     * Files are removed first: when the folder cannot be removed the records are kept, so the
     * backups that survived remain restorable.
     *
     * @return true|\WP_Error
     */
    public static function clear_all() {
        global $wpdb;

        $folder = self::backup_folder();

        if ( is_dir( $folder ) ) {
            $removed = Ilove_Img_Compress_Resources::rrmdir( $folder );
            if ( is_wp_error( $removed ) ) {
                return new \WP_Error( 'clear_failed', $removed->get_error_message(), array( 'status' => 500 ) );
            }
        }

        clearstatcache();
        if ( file_exists( $folder ) ) {
            return new \WP_Error( 'clear_failed', __( 'The backup folder could not be deleted completely. Check its file permissions.', 'iloveimg' ), array( 'status' => 500 ) );
        }

        delete_post_meta_by_key( self::RECORD_META );
        delete_option( self::LEGACY_OPTION );
        delete_option( self::LEGACY_COPY_OPTION );

        $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like( self::LOCK_PREFIX ) . '%'
            )
        );

        return true;
    }

    /**
     * Remove the backup file and claim of an attachment that is being deleted.
     *
     * The record meta itself is deleted by core after the `delete_attachment` action.
     *
     * @param int $id Attachment ID.
     * @return void
     */
    public static function delete_for_attachment( int $id ): void {
        $backup = self::get_backup_path( $id );

        if ( null !== $backup ) {
            wp_delete_file( $backup );
        }

        delete_option( self::LOCK_PREFIX . $id );
        self::remove_legacy_id( $id );
    }

    /**
     * Convert the legacy registry into per-attachment records (runs on admin_init only).
     *
     * The presence of the legacy option is the migration flag. Skipped while the sibling plugin
     * is active on a version that still reads the legacy registry.
     *
     * @return void
     */
    public static function maybe_migrate(): void {
        if ( wp_doing_ajax() ) {
            return;
        }

        $raw = get_option( self::LEGACY_OPTION, false );

        if ( false === $raw || self::sibling_is_legacy() ) {
            return;
        }

        if ( ! self::claim( self::MIGRATION_LOCK, self::MIGRATION_STALE_AFTER ) ) {
            return;
        }

        $ids = self::parse_legacy_ids( $raw );

        if ( $ids ) {
            update_meta_cache( 'post', $ids );
        }

        foreach ( $ids as $id ) {
            if ( '' !== self::get_record( $id ) ) {
                continue;
            }

            $attached = 'attachment' === get_post_type( $id ) ? get_attached_file( $id ) : false;
            $relative = $attached ? wp_basename( $attached ) : '';

            if ( ! self::is_safe_relative_path( $relative ) || null === self::resolve_backup_file( $relative ) ) {
                error_log( 'iLoveIMG backup: legacy backup missing for #' . $id . ', no record created.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                continue;
            }

            update_post_meta( $id, self::RECORD_META, $relative );
        }

        Ilove_Img_Compress_Resources::update_option( self::LEGACY_COPY_OPTION, $raw, false, false );

        delete_option( self::LEGACY_OPTION );
        self::release( self::MIGRATION_LOCK );
    }

    /**
     * Whether the sibling plugin is active on a version that only knows the legacy registry.
     *
     * @return bool
     */
    private static function sibling_is_legacy(): bool {
        return defined( self::SIBLING_FOLDER_CONSTANT ) && ! defined( self::SIBLING_SCHEMA_CONSTANT );
    }

    /**
     * Absolute backup folder path, with a trailing slash.
     *
     * @return string
     */
    private static function backup_folder(): string {
        return trailingslashit( ILOVE_IMG_COMPRESS_BACKUP_FOLDER );
    }

    /**
     * Absolute uploads base folder path, with a trailing slash.
     *
     * @return string
     */
    private static function upload_folder(): string {
        return trailingslashit( ILOVE_IMG_COMPRESS_UPLOAD_FOLDER );
    }

    /**
     * Return 'exists' or 'skipped_processed' when no backup must be created, '' otherwise.
     *
     * Reads the post meta fresh, because another request may have just written the record.
     *
     * @param int $id Attachment ID.
     * @return string
     */
    private static function get_existing_state( int $id ): string {
        wp_cache_delete( $id, 'post_meta' );

        if ( self::has_backup( $id ) ) {
            return 'exists';
        }

        if ( self::is_processed( $id ) ) {
            return 'skipped_processed';
        }

        return '';
    }

    /**
     * Copy the attached file into the backup folder and write the record. Caller holds the claim.
     *
     * @param int $id Attachment ID.
     * @return string|\WP_Error 'created' on success.
     */
    private static function create_backup( int $id ) {
        $source = get_attached_file( $id, true );

        if ( ! $source || ! is_file( $source ) ) {
            return new \WP_Error( 'no_attached_file', __( 'The image file could not be found, so it was not processed.', 'iloveimg' ) );
        }

        // Mirror the uploads sub-directory (e.g. 2024/05/) so equal basenames never collide.
        $uploads    = wp_normalize_path( self::upload_folder() );
        $normalized = wp_normalize_path( $source );
        $subdir     = '';
        if ( 0 === strpos( $normalized, $uploads ) ) {
            $subdir = dirname( substr( $normalized, strlen( $uploads ) ) );
            $subdir = ( '.' === $subdir ) ? '' : trailingslashit( $subdir );
        }

        $basename = wp_basename( $source );
        if ( ! self::is_safe_relative_path( $subdir . $basename ) ) {
            return new \WP_Error( 'invalid_backup_path', __( 'The backup path of this image is not valid, so it was not processed.', 'iloveimg' ) );
        }

        $target_dir = self::backup_folder() . $subdir;
        if ( ! wp_mkdir_p( $target_dir ) || ! self::is_inside_backup_folder( $target_dir, true ) ) {
            return new \WP_Error( 'backup_folder_failed', __( 'The backup folder could not be created, so the image was not processed.', 'iloveimg' ) );
        }

        // Never overwrite or adopt an existing file (it may belong to a deleted attachment).
        $name     = wp_unique_filename( $target_dir, $basename );
        $relative = $subdir . $name;
        $target   = $target_dir . $name;

        $copied = copy( $source, $target );
        clearstatcache( true, $target );

        if ( ! $copied || filesize( $source ) !== filesize( $target ) ) {
            if ( file_exists( $target ) ) {
                wp_delete_file( $target );
            }

            return new \WP_Error( 'backup_copy_failed', __( 'The original image could not be backed up, so it was not processed.', 'iloveimg' ) );
        }

        if ( false === update_post_meta( $id, self::RECORD_META, $relative ) ) {
            wp_delete_file( $target );

            return new \WP_Error( 'backup_record_failed', __( 'The backup of this image could not be saved, so it was not processed.', 'iloveimg' ) );
        }

        if ( self::sibling_is_legacy() ) {
            self::add_legacy_id( $id );
        }

        return 'created';
    }

    /**
     * Whether another job of either plugin is processing the attachment right now.
     *
     * A status of 1 counts only when its start time is fresher than that plugin's timeout; a
     * missing start time is treated as stale, like the stalled-process cleanup does.
     *
     * @param int $id Attachment ID.
     * @return bool
     */
    private static function is_in_flight( int $id ): bool {
        $jobs = array(
            'iloveimg_status_watermark' => array( 'iloveimg_watermark_started', 'ILOVE_IMG_WM_PROCESS_TIMEOUT' ),
            'iloveimg_status_compress'  => array( 'iloveimg_compress_started', 'ILOVE_IMG_COMPRESS_PROCESS_TIMEOUT' ),
        );

        wp_cache_delete( $id, 'post_meta' );

        foreach ( $jobs as $status_meta => $job ) {
            if ( 1 !== (int) get_post_meta( $id, $status_meta, true ) ) {
                continue;
            }

            $started = (int) get_post_meta( $id, $job[0], true );
            $timeout = defined( $job[1] ) ? (int) constant( $job[1] ) : self::DEFAULT_PROCESS_TIMEOUT;

            if ( $started && ( time() - $started ) < $timeout ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Atomically take a named claim (one row in wp_options), reclaiming it once when stale.
     *
     * `INSERT IGNORE` affects exactly one row for the single winner, unlike add_option().
     *
     * @param string $name        Option name used as the claim.
     * @param int    $stale_after Seconds after which an existing claim is abandoned.
     * @return bool True when the claim was acquired.
     */
    private static function claim( string $name, int $stale_after ): bool {
        global $wpdb;

        if ( self::insert_claim( $name ) ) {
            return true;
        }

        // Read the DB directly: get_option() may answer from a stale options cache.
        $locked_at = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name )
        );

        if ( null === $locked_at || ( time() - (int) $locked_at ) < $stale_after ) {
            return false;
        }

        // Delete only the stale value we read, so two reclaimers cannot remove a fresh claim.
        $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
                $name,
                $locked_at
            )
        );
        wp_cache_delete( $name, 'options' );

        return self::insert_claim( $name );
    }

    /**
     * Insert the claim row; true only for the single request whose insert affected a row.
     *
     * @param string $name Option name used as the claim.
     * @return bool
     */
    private static function insert_claim( string $name ): bool {
        global $wpdb;

        $inserted = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
            $wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                $name,
                (string) time()
            )
        );

        return 1 === (int) $inserted;
    }

    /**
     * Release a claim taken with claim().
     *
     * @param string $name Option name used as the claim.
     * @return void
     */
    private static function release( string $name ): void {
        delete_option( $name );
    }

    /**
     * Backup record (relative path) of an attachment, or '' when there is none.
     *
     * @param int $id Attachment ID.
     * @return string
     */
    private static function get_record( int $id ): string {
        $relative = get_post_meta( $id, self::RECORD_META, true );

        return is_string( $relative ) ? $relative : '';
    }

    /**
     * Whether a relative backup path read from storage is safe to join to the backup folder.
     *
     * @param string $relative Path relative to the backup folder.
     * @return bool
     */
    private static function is_safe_relative_path( string $relative ): bool {
        if ( '' === $relative || false !== strpos( $relative, "\0" ) ) {
            return false;
        }

        if ( 0 !== validate_file( $relative ) || path_is_absolute( $relative ) ) {
            return false;
        }

        return ! in_array( '..', preg_split( '#[\\\\/]#', $relative ), true );
    }

    /**
     * Resolve a validated relative path to an existing file contained in the backup folder.
     *
     * Symlinks are resolved by realpath(), so links that point outside the folder are rejected.
     *
     * @param string $relative Path relative to the backup folder, already validated.
     * @return string|null
     */
    private static function resolve_backup_file( string $relative ): ?string {
        $real = realpath( self::backup_folder() . $relative );

        if ( false === $real || ! is_file( $real ) || ! self::is_inside_backup_folder( $real, false ) ) {
            return null;
        }

        return $real;
    }

    /**
     * Whether a path resolves inside the backup folder.
     *
     * @param string $path       Path to check.
     * @param bool   $allow_root Whether the backup folder itself counts as inside.
     * @return bool
     */
    private static function is_inside_backup_folder( string $path, bool $allow_root ): bool {
        $root = realpath( self::backup_folder() );
        $real = realpath( $path );

        if ( false === $root || false === $real ) {
            return false;
        }

        return self::path_is_within( $real, $root, $allow_root );
    }

    /**
     * Whether an already resolved path lies inside a resolved root, whatever the OS separators.
     *
     * Both paths go through wp_normalize_path() first: realpath() returns backslashes (and may
     * change the drive letter case) on Windows, while trailingslashit() appends a forward slash.
     *
     * @param string $real       Resolved path (realpath()).
     * @param string $root       Resolved root folder (realpath()).
     * @param bool   $allow_root Whether the root itself counts as inside.
     * @return bool
     */
    private static function path_is_within( string $real, string $root, bool $allow_root ): bool {
        $real = wp_normalize_path( $real );
        $root = wp_normalize_path( $root );

        if ( $allow_root && $real === $root ) {
            return true;
        }

        return 0 === strpos( $real, trailingslashit( $root ) );
    }

    /**
     * Decode a plugin settings option stored as JSON.
     *
     * @param string $option Option name.
     * @return array
     */
    private static function get_json_option( string $option ): array {
        $raw     = get_option( $option );
        $decoded = is_string( $raw ) ? json_decode( $raw, true ) : null;

        return is_array( $decoded ) ? $decoded : array();
    }

    /**
     * Attachment IDs in the legacy registry ([] when the option does not exist).
     *
     * @return int[]
     */
    private static function get_legacy_ids(): array {
        return self::parse_legacy_ids( get_option( self::LEGACY_OPTION, false ) );
    }

    /**
     * Parse the legacy registry into attachment IDs.
     *
     * Old versions wrote it both as a JSON object (JSON_FORCE_OBJECT, `{"0":12}`) and as a plain
     * JSON array (`[12]`); both decode to an array.
     *
     * @param mixed $raw Raw option value.
     * @return int[]
     */
    private static function parse_legacy_ids( $raw ): array {
        $decoded = is_string( $raw ) ? json_decode( $raw, true ) : null;

        if ( ! is_array( $decoded ) ) {
            return array();
        }

        $ids = array();
        foreach ( $decoded as $value ) {
            if ( is_numeric( $value ) && (int) $value > 0 ) {
                $ids[] = (int) $value;
            }
        }

        return array_values( array_unique( $ids ) );
    }

    /**
     * Append an attachment ID to the legacy registry, so an old sibling does not back it up again.
     *
     * This read-modify-write is racy like the legacy code; it is advisory only, records are authoritative.
     *
     * @param int $id Attachment ID.
     * @return void
     */
    private static function add_legacy_id( int $id ): void {
        $ids = self::get_legacy_ids();

        if ( in_array( $id, $ids, true ) ) {
            return;
        }

        $ids[] = $id;
        Ilove_Img_Compress_Resources::update_option( self::LEGACY_OPTION, wp_json_encode( $ids, JSON_FORCE_OBJECT ) );
    }

    /**
     * Remove an attachment ID from the legacy registry when it is listed there.
     *
     * @param int $id Attachment ID.
     * @return void
     */
    private static function remove_legacy_id( int $id ): void {
        $ids = self::get_legacy_ids();
        $key = array_search( $id, $ids, true );

        if ( false === $key ) {
            return;
        }

        unset( $ids[ $key ] );
        Ilove_Img_Compress_Resources::update_option( self::LEGACY_OPTION, wp_json_encode( array_values( $ids ) ) );
    }
}
