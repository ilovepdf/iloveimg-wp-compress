<?php
/**
 * Manual check: images shown in wp-admin must refresh right after a compress or a Restore.
 *
 * The plugin overwrites image files in place, so the URL never changes and browsers keep
 * showing the old bytes. The fix versions the URLs rendered in wp-admin (?iloveimg_v=<mtime>-<size>).
 *
 * This probe checks, WITHOUT any call to the iLoveIMG API (no quota is consumed):
 *
 *   - Ilove_Img_Compress_Resources::get_upload_path_from_url() (plain, versioned, fragment, schemes,
 *     percent-encoding, traversal, NUL, outside uploads, bare base URL).
 *   - Ilove_Img_Compress_Process::resolve_source_path() accepts versioned URLs.
 *   - get_file_version() / add_version_to_url() (format, change after a rewrite, missing file,
 *     replaced and preserved query args).
 *   - The wp-admin filters (image src, srcset, media modal sizes) and their upload_files gate.
 *   - render_compress_done_fragment() (percent badge, URL map, restore button only with a backup).
 *
 * It creates one temporary attachment from a generated PNG (GD) and always deletes it at the end.
 * The auto-compress hook is removed first so that creating it never reaches the API. Option
 * overrides and filters are removed afterwards.
 *
 * WP-CLI never fires admin_init, so the probe builds a plugin instance and calls
 * register_image_version_filters() itself.
 *
 * Usage, from the WordPress root (e.g. Local's "Open site shell"), with the plugin active:
 *
 *     wp eval-file wp-content/plugins/iloveimg-wp-compress/tests/manual/verify-image-refresh.php
 *
 * Exits with code 1 if any check fails.
 *
 * @package iloveimgcompress
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
    exit( 'Run this file with: wp eval-file <path>' . PHP_EOL );
}

use Ilove_Img_Compress\Ilove_Img_Compress_Plugin;
use Ilove_Img_Compress\Ilove_Img_Compress_Process;
use Ilove_Img_Compress\Ilove_Img_Compress_Resources;

/**
 * Records a check result and prints it.
 *
 * @param string $label    What is being checked.
 * @param mixed  $actual   Value observed.
 * @param mixed  $expected Value required.
 * @return int Failures recorded so far (0 when everything passed).
 */
function ilove_img_refresh_check( $label, $actual, $expected ) {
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
 * Removes every callback bound to an object from all hooks.
 *
 * @param object $instance The object whose callbacks are removed.
 */
function ilove_img_refresh_unhook( $instance ) {
    global $wp_filter;

    foreach ( $wp_filter as $hook_name => $hook ) {
        foreach ( $hook->callbacks as $priority => $callbacks ) {
            foreach ( $callbacks as $callback ) {
                $function = $callback['function'];
                if ( is_array( $function ) && $function[0] === $instance ) {
                    remove_filter( $hook_name, $function, $priority );
                }
            }
        }
    }
}

/**
 * Gets the iloveimg_v value of a URL.
 *
 * @param string $url The URL.
 * @return string The version, or an empty string if there is none.
 */
function ilove_img_refresh_version_of( $url ) {
    $query = array();
    wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

    return isset( $query['iloveimg_v'] ) ? (string) $query['iloveimg_v'] : '';
}

/**
 * Whether every URL of a list carries a version.
 *
 * @param array<int, string> $urls URLs.
 * @return bool True when the list is not empty and each URL has iloveimg_v.
 */
function ilove_img_refresh_all_versioned( array $urls ) {
    foreach ( $urls as $url ) {
        if ( '' === ilove_img_refresh_version_of( $url ) ) {
            return false;
        }
    }

    return ! empty( $urls );
}

/**
 * Checks get_upload_path_from_url() and resolve_source_path().
 *
 * @param int    $id   Attachment ID.
 * @param string $path Absolute path of the full-size file.
 */
function ilove_img_refresh_paths( $id, $path ) {
    $uploads = wp_get_upload_dir();
    $base    = $uploads['baseurl'];
    $plain   = wp_get_attachment_url( $id );
    $no_http = (string) preg_replace( '#^https?:#', '', $plain );

    $get = array( Ilove_Img_Compress_Resources::class, 'get_upload_path_from_url' );

    ilove_img_refresh_check( 'path: plain URL', $get( $plain ), $path );
    ilove_img_refresh_check( 'path: ?iloveimg_v=', $get( $plain . '?iloveimg_v=1-2' ), $path );
    ilove_img_refresh_check( 'path: #fragment', $get( $plain . '#frag' ), $path );
    ilove_img_refresh_check( 'path: http', $get( 'http:' . $no_http ), $path );
    ilove_img_refresh_check( 'path: https', $get( 'https:' . $no_http ), $path );
    ilove_img_refresh_check( 'path: protocol-relative', $get( $no_http ), $path );
    ilove_img_refresh_check( 'path: %20 decoded', $get( $base . '/a%20b.png' ), trailingslashit( $uploads['basedir'] ) . 'a b.png' );
    ilove_img_refresh_check( 'path: ".." segment rejected', $get( $base . '/../wp-config.php' ), '' );
    ilove_img_refresh_check( 'path: "%2e%2e" rejected', $get( $base . '/%2e%2e/wp-config.php' ), '' );
    ilove_img_refresh_check( 'path: NUL rejected', $get( $base . '/a.png%00.php' ), '' );
    ilove_img_refresh_check( 'path: outside uploads rejected', $get( 'https://example.org/wp-content/uploads/a.png' ), '' );
    ilove_img_refresh_check( 'path: bare base URL rejected', $get( $base ), '' );
    ilove_img_refresh_check( 'path: bare base URL with slash rejected', $get( $base . '/' ), '' );

    $resolve = new ReflectionMethod( Ilove_Img_Compress_Process::class, 'resolve_source_path' );
    $resolve->setAccessible( true );
    $process = ( new ReflectionClass( Ilove_Img_Compress_Process::class ) )->newInstanceWithoutConstructor();

    $resolved = $resolve->invoke( $process, $plain . '?iloveimg_v=1-2' );
    ilove_img_refresh_check( 'resolve_source_path: versioned URL resolves to an existing file', is_string( $resolved ) && is_file( $resolved ) && $resolved === $path, true );
}

/**
 * Checks the file version, the wp-admin filters and their capability gate.
 *
 * @param int                       $id     Attachment ID.
 * @param string                    $path   Absolute path of the full-size file.
 * @param Ilove_Img_Compress_Plugin $plugin Plugin instance used to register the filters.
 */
function ilove_img_refresh_versions( $id, $path, $plugin ) {
    $base  = wp_get_upload_dir()['baseurl'];
    $plain = wp_get_attachment_url( $id );

    $v1 = Ilove_Img_Compress_Resources::get_file_version( $path );
    ilove_img_refresh_check( 'version format <mtime>-<size>', 1 === preg_match( '/^\d+-\d+$/', $v1 ), true );

    $original_bytes = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
    file_put_contents( $path, $original_bytes . 'x' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
    $v2 = Ilove_Img_Compress_Resources::get_file_version( $path );
    ilove_img_refresh_check( 'version changes after a rewrite with different bytes', '' !== $v2 && $v2 !== $v1, true );

    $missing = $base . '/does-not-exist-' . $id . '.png';
    ilove_img_refresh_check( 'missing file: URL unchanged', Ilove_Img_Compress_Resources::add_version_to_url( $missing ), $missing );

    $replaced = Ilove_Img_Compress_Resources::add_version_to_url( $plain . '?iloveimg_v=old' );
    ilove_img_refresh_check( 'existing iloveimg_v replaced, not duplicated', 1 === substr_count( $replaced, 'iloveimg_v=' ) && ilove_img_refresh_version_of( $replaced ) === $v2, true );

    $kept = Ilove_Img_Compress_Resources::add_version_to_url( $plain . '?foo=1' );
    ilove_img_refresh_check( 'other query args kept', false !== strpos( $kept, 'foo=1' ) && ilove_img_refresh_version_of( $kept ) === $v2, true );

    // WP-CLI never fires admin_init, so register the filters explicitly.
    $plugin->register_image_version_filters();

    $src = wp_get_attachment_image_src( $id, 'full' );
    ilove_img_refresh_check( 'image src carries iloveimg_v', is_array( $src ) && ilove_img_refresh_version_of( $src[0] ) === $v2, true );

    $urls = array();
    foreach ( explode( ',', (string) wp_get_attachment_image_srcset( $id, 'full' ) ) as $candidate ) {
        $parts  = preg_split( '/\s+/', trim( $candidate ) );
        $urls[] = false === $parts ? '' : (string) $parts[0];
    }
    ilove_img_refresh_check( 'every srcset candidate carries iloveimg_v', ilove_img_refresh_all_versioned( $urls ), true );

    $js      = wp_prepare_attachment_for_js( $id );
    $js_urls = array();
    foreach ( is_array( $js ) ? (array) $js['sizes'] : array() as $size ) {
        $js_urls[] = (string) $size['url'];
    }
    ilove_img_refresh_check( 'media modal sizes carry iloveimg_v', ilove_img_refresh_all_versioned( $js_urls ), true );
    ilove_img_refresh_check( 'media modal top-level url has no iloveimg_v', is_array( $js ) ? ilove_img_refresh_version_of( (string) $js['url'] ) : 'no-js', '' );

    // Simulated restore: the original bytes come back, so the version changes again.
    file_put_contents( $path, $original_bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
    $v3  = Ilove_Img_Compress_Resources::get_file_version( $path );
    $src = wp_get_attachment_image_src( $id, 'full' );
    ilove_img_refresh_check( 'version changes again after a simulated restore', is_array( $src ) && $v3 !== $v2 && ilove_img_refresh_version_of( $src[0] ) === $v3, true );

    // Capability gate: calling admin_init() as a logged-out user must register no version filter.
    ilove_img_refresh_unhook( $plugin );
    wp_set_current_user( 0 );
    $plugin->admin_init();
    ilove_img_refresh_check( 'logged-out admin_init() registers no src filter', has_filter( 'wp_get_attachment_image_src', array( $plugin, 'filter_image_src_version' ) ), false );
    ilove_img_refresh_check( 'logged-out admin_init() registers no srcset filter', has_filter( 'wp_calculate_image_srcset', array( $plugin, 'filter_srcset_version' ) ), false );
    ilove_img_refresh_check( 'logged-out admin_init() registers no js filter', has_filter( 'wp_prepare_attachment_for_js', array( $plugin, 'filter_attachment_js_version' ) ), false );
    ilove_img_refresh_unhook( $plugin );
}

/**
 * Seed a real backup record: a copy of the attachment's file inside the backup folder plus the meta.
 *
 * @param int $id Attachment ID.
 */
function ilove_img_refresh_seed_backup( $id ) {
    $source = get_attached_file( $id );
    $rel    = 'iloveimg-refresh-probe/' . $id . '-' . wp_basename( (string) $source );
    $target = trailingslashit( ILOVE_IMG_COMPRESS_BACKUP_FOLDER ) . $rel;
    if ( wp_mkdir_p( dirname( $target ) ) && copy( $source, $target ) ) {
        update_post_meta( $id, 'iloveimg_backup', $rel );
    }
}

/**
 * Remove the record and the file seeded by ilove_img_refresh_seed_backup() only.
 *
 * @param int $id Attachment ID.
 */
function ilove_img_refresh_unseed_backup( $id ) {
    $rel = get_post_meta( $id, 'iloveimg_backup', true );
    if ( is_string( $rel ) && 0 === strpos( $rel, 'iloveimg-refresh-probe/' ) ) {
        $target = trailingslashit( ILOVE_IMG_COMPRESS_BACKUP_FOLDER ) . $rel;
        if ( is_file( $target ) ) {
            wp_delete_file( $target );
        }
        @rmdir( dirname( $target ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- only removes our own empty probe dir.
    }
    delete_post_meta( $id, 'iloveimg_backup' );
}

/**
 * Checks the fragment returned when a compress job is done.
 *
 * @param int                       $id     Attachment ID.
 * @param Ilove_Img_Compress_Plugin $plugin Plugin instance used to register the filters.
 */
function ilove_img_refresh_fragment( $id, $plugin ) {
    update_post_meta(
        $id,
        'iloveimg_compress',
        array(
            'full' => array(
                'initial'    => 2000,
                'compressed' => 1000,
            ),
        )
    );
    update_post_meta( $id, 'iloveimg_status_compress', 2 );

    $plugin->register_image_version_filters();

    $render = function () use ( $id ) {
        ob_start();
        Ilove_Img_Compress_Resources::render_compress_done_fragment( $id );
        return (string) ob_get_clean();
    };

    $fragment = $render();
    ilove_img_refresh_check( 'fragment keeps iloveimg__badge__percent', false !== strpos( $fragment, 'iloveimg__badge__percent' ), true );

    $map_ok = false;
    if ( 1 === preg_match( '/data-iloveimg-compress-image-urls="([^"]*)"/', $fragment, $matches ) ) {
        $map = json_decode( html_entity_decode( $matches[1] ), true );
        if ( is_array( $map ) && ! empty( $map ) ) {
            $map_ok = true;
            foreach ( $map as $key => $value ) {
                if ( false !== strpos( (string) $key, '?' ) || false === strpos( (string) $value, 'iloveimg_v=' ) ) {
                    $map_ok = false;
                }
            }
        }
    }
    ilove_img_refresh_check( 'fragment URL map: keys without query, values versioned', $map_ok, true );

    // Fake the backup setting with a pre_option_* filter and seed a real backup record; both removed after each render.
    $set_backup   = function ( $on ) use ( $id ) {
        add_filter(
            'pre_option_iloveimg_options_compress',
            function () use ( $on ) {
                return (string) wp_json_encode( array( 'iloveimg_field_backup' => $on ? 'on' : 'off' ) );
            }
        );
        if ( $on ) {
            ilove_img_refresh_seed_backup( $id );
        } else {
            ilove_img_refresh_unseed_backup( $id );
        }
    };
    $clear_backup = function () use ( $id ) {
        remove_all_filters( 'pre_option_iloveimg_options_compress' );
        ilove_img_refresh_unseed_backup( $id );
    };

    $set_backup( true );
    $with_backup = $render();
    $clear_backup();
    ilove_img_refresh_check( 'restore button present with backup on and image in the restore list', false !== strpos( $with_backup, 'iloveimg_restore_button' ), true );

    $set_backup( false );
    $without_backup = $render();
    $clear_backup();
    ilove_img_refresh_check( 'restore button absent without a backup', false === strpos( $without_backup, 'iloveimg_restore_button' ), true );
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

// Auto-compress must never run for the temp attachment: it would call the API. The plugin
// instance is not reachable (it is created without being stored), so remove the callbacks
// bound to any plugin instance and use a fresh one for the filters under test.
global $wp_filter;
if ( isset( $wp_filter['wp_generate_attachment_metadata'] ) ) {
    foreach ( $wp_filter['wp_generate_attachment_metadata']->callbacks as $ilove_img_refresh_priority => $ilove_img_refresh_callbacks ) {
        foreach ( $ilove_img_refresh_callbacks as $ilove_img_refresh_callback ) {
            $ilove_img_refresh_fn = $ilove_img_refresh_callback['function'];
            if ( is_array( $ilove_img_refresh_fn ) && $ilove_img_refresh_fn[0] instanceof Ilove_Img_Compress_Plugin ) {
                remove_filter( 'wp_generate_attachment_metadata', $ilove_img_refresh_fn, $ilove_img_refresh_priority );
            }
        }
    }
}

$ilove_img_refresh_plugin = new Ilove_Img_Compress_Plugin();
ilove_img_refresh_unhook( $ilove_img_refresh_plugin );

$ilove_img_refresh_uploads = wp_get_upload_dir();
$ilove_img_refresh_file    = trailingslashit( $ilove_img_refresh_uploads['path'] ) . 'iloveimg-verify-refresh-' . wp_generate_password( 6, false ) . '.png';
$ilove_img_refresh_image   = imagecreatetruecolor( 1400, 1400 );
imagefilledrectangle( $ilove_img_refresh_image, 0, 0, 1400, 1400, (int) imagecolorallocate( $ilove_img_refresh_image, 30, 120, 200 ) );
imagepng( $ilove_img_refresh_image, $ilove_img_refresh_file );

$ilove_img_refresh_id = wp_insert_attachment(
    array(
        'post_mime_type' => 'image/png',
        'post_title'     => 'iloveimg verify image refresh',
        'post_status'    => 'inherit',
    ),
    $ilove_img_refresh_file
);

try {
    if ( ! $ilove_img_refresh_id ) {
        throw new RuntimeException( 'Could not create the temporary attachment.' );
    }

    wp_update_attachment_metadata( $ilove_img_refresh_id, wp_generate_attachment_metadata( $ilove_img_refresh_id, $ilove_img_refresh_file ) );

    ilove_img_refresh_paths( $ilove_img_refresh_id, $ilove_img_refresh_file );
    ilove_img_refresh_versions( $ilove_img_refresh_id, $ilove_img_refresh_file, $ilove_img_refresh_plugin );
    ilove_img_refresh_fragment( $ilove_img_refresh_id, $ilove_img_refresh_plugin );
} catch ( Throwable $e ) {
    ilove_img_refresh_check( 'unexpected error: ' . $e->getMessage(), true, false );
    fwrite( STDERR, '[FAIL] ' . $e->getMessage() . PHP_EOL ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
} finally {
    ilove_img_refresh_unhook( $ilove_img_refresh_plugin );
    remove_all_filters( 'pre_option_iloveimg_options_compress' );
    if ( $ilove_img_refresh_id > 0 ) {
        ilove_img_refresh_unseed_backup( $ilove_img_refresh_id );
        wp_delete_attachment( $ilove_img_refresh_id, true );
    }
}

if ( ilove_img_refresh_check( 'all checks', true, true ) > 0 ) {
    fwrite( STDERR, 'Some checks FAILED.' . PHP_EOL ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
    exit( 1 );
}

echo 'All checks passed.' . PHP_EOL;
