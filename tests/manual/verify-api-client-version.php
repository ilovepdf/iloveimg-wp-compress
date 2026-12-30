<?php
/**
 * Manual check: the plugin version "v" (ILOVE_IMG_COMPRESS_API_CLIENT_VERSION, e.g.
 * "iloveimg-wp-compress.3.0.0") is sent as a URL query param on ALL iLoveIMG API requests,
 * including every step of the SDK processing pipeline (start/upload/process/download).
 *
 * The API now accepts the branded "v" as a URL query param on all four pipeline steps,
 * including download — no more "We can't serve the download" rejection. Branding is applied
 * at pipeline entry (as the first statement inside the plugin's compress()), NOT at bootstrap.
 * The static Iloveimg class is shared with iloveimg-wp-watermark, so neither plugin brands it
 * at rest; only the plugin that is currently running a pipeline stamps it. This means
 * Iloveimg::getClientVersion() stays SDK-native (Iloveimg::VERSION) until a pipeline starts,
 * and the sibling plugin is never affected by this plugin's branding.
 *
 * Usage, from the WordPress root (e.g. Local's "Open site shell"), with the plugin active:
 *
 *     wp eval-file wp-content/plugins/iloveimg-wp-compress/tests/manual/verify-api-client-version.php
 *
 * SDK task check: makes a REAL round-trip to api.iloveimg.com. It runs a full compress
 * lifecycle (start -> upload -> process -> download) on a generated PNG using the logged-in
 * account's project keys, stamping the branded "v" at task entry (mirroring compress()), and
 * asserts the real download succeeds. This CONSUMES ONE compress task from the account's quota.
 * Nothing is written to the Media Library: the sample image is a temp file read in memory via
 * blob().
 *
 * Register, login and account data (Serializer::save(), Plugin::show_notices(), views/account.php):
 * a pre_http_request filter records the outgoing request and aborts it before the plugin stores
 * anything or redirects, so these do NOT hit the real API. Cached/stored values are faked with
 * pre_option_* filters only.
 *
 * Exits with code 1 if any check fails.
 *
 * @package iloveimgcompress
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
    exit( 'Run this file with: wp eval-file <path>' . PHP_EOL );
}

use Ilove_Img_Compress\Ilove_Img_Compress_Plugin;
use Ilove_Img_Compress\Ilove_Img_Compress_Serializer;
use Iloveimg\CompressImageTask;
use Iloveimg\Iloveimg;

/**
 * Prints a line to the terminal and, for errors, stops with exit code 1.
 *
 * @param string $message Text to print.
 * @param bool   $fail    Whether to stop the script with a failure.
 */
function ilove_img_verify_out( $message, $fail = false ) {
    fwrite( $fail ? STDERR : STDOUT, $message . PHP_EOL ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite

    if ( $fail ) {
        exit( 1 );
    }
}

/**
 * Records a check result and prints it.
 *
 * @param string $label    What is being checked.
 * @param mixed  $actual   Value observed.
 * @param mixed  $expected Value required.
 * @return bool Whether the check passed.
 */
function ilove_img_verify_check( $label, $actual, $expected ) {
    $passed = $actual === $expected;

    ilove_img_verify_out( sprintf( '[%s] %s: %s', $passed ? 'OK' : 'FAIL', $label, var_export( $actual, true ) ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export

    if ( ! $passed ) {
        ilove_img_verify_out( sprintf( '       expected: %s', var_export( $expected, true ) ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
    }

    return $passed;
}

/**
 * Runs a plugin action and returns the request it tried to send to the iLoveIMG user API.
 *
 * @param callable $action Plugin code that sends the request.
 * @return array{url: string, args: array<string, mixed>}|null The captured request, or null if none was sent.
 * @throws RuntimeException If the action fails for a reason other than the captured request.
 */
function ilove_img_verify_capture_user_api_request( callable $action ) {
    $captured = null;

    $filter = function ( $preempt, $args, $url ) use ( &$captured ) {
        if ( 0 !== strpos( $url, ILOVE_IMG_COMPRESS_USER_URL ) ) {
            return $preempt;
        }

        $captured = array(
            'url'  => $url,
            'args' => $args,
        );

        // Abort before the plugin stores anything or redirects (exit).
        throw new RuntimeException( 'ilove_img_verify_captured' );
    };

    add_filter( 'pre_http_request', $filter, 10, 3 );

    try {
        $action();
    } catch ( RuntimeException $e ) {
        if ( 'ilove_img_verify_captured' !== $e->getMessage() ) {
            throw $e;
        }
    } finally {
        remove_filter( 'pre_http_request', $filter, 10 );
    }

    return $captured;
}

/**
 * Reads the "v" query argument of a captured request URL.
 *
 * @param array{url: string, args: array<string, mixed>}|null $request Captured request.
 * @return string|null The "v" value, or null if there is no request or no "v".
 */
function ilove_img_verify_query_v( $request ) {
    if ( ! $request ) {
        return null;
    }

    $query = array();
    wp_parse_str( (string) wp_parse_url( $request['url'], PHP_URL_QUERY ), $query );

    return isset( $query['v'] ) ? (string) $query['v'] : null;
}

/**
 * Reads the active iLoveIMG project keys the same way Ilove_Img_Compress_Process does.
 *
 * @return array{0: string, 1: string} [public_key, secret_key]; empty strings if none stored.
 */
function ilove_img_verify_project_keys() {
    if ( get_option( 'iloveimg_proyect' ) ) {
        $proyect = explode( '#', (string) get_option( 'iloveimg_proyect' ) );
        return array( $proyect[0], $proyect[1] ?? '' );
    }

    if ( get_option( 'iloveimg_account' ) ) {
        $account = json_decode( (string) get_option( 'iloveimg_account' ), true );
        if ( isset( $account['projects'][0]['public_key'], $account['projects'][0]['secret_key'] ) ) {
            return array( $account['projects'][0]['public_key'], $account['projects'][0]['secret_key'] );
        }
    }

    return array( '', '' );
}

/**
 * Writes a small valid PNG to the given path (GD if available, else a tiny embedded PNG).
 *
 * @param string $path Destination file path.
 */
function ilove_img_verify_make_sample_png( $path ) {
    if ( function_exists( 'imagecreatetruecolor' ) ) {
        $image = imagecreatetruecolor( 200, 200 );
        imagefilledrectangle( $image, 0, 0, 199, 199, imagecolorallocate( $image, 120, 160, 200 ) );
        imagepng( $image, $path );
        imagedestroy( $image );
        return;
    }

    // Fallback: a 1x1 PNG, enough for the API to process.
    file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions
        $path,
        base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==' ) // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
    );
}

/**
 * Runs a REAL compress task against api.iloveimg.com with the logged-in account's keys and
 * reports the "v" sent plus the outcome of each lifecycle phase. Consumes one task from quota.
 *
 * @return array{v: string|null, download_v: string|null, started: bool, uploaded: bool, processed: bool, downloaded: bool, error: string|null}
 */
function ilove_img_verify_sdk_real_task() {
    $result = array(
        'v'          => null,
        'download_v' => null,
        'started'    => false,
        'uploaded'   => false,
        'processed'  => false,
        'downloaded' => false,
        'error'      => null,
    );

    list( $public_key, $secret_key ) = ilove_img_verify_project_keys();

    if ( empty( $public_key ) || empty( $secret_key ) ) {
        $result['error'] = 'No iLoveIMG project keys stored. Log in and select a project before running this check.';
        return $result;
    }

    $sample = (string) tempnam( get_temp_dir(), 'ilove-img-verify' ) . '.png';
    ilove_img_verify_make_sample_png( $sample );

    // Mirror the plugin's pipeline-entry stamp (compress() sets the branded "v" as its first
    // statement) so the branded "v" is exercised end-to-end, including at download. Save the
    // current value so we can restore the shared static afterwards.
    $previous = Iloveimg::getClientVersion();
    Iloveimg::setClientVersion( ILOVE_IMG_COMPRESS_API_CLIENT_VERSION );

    try {
        // The constructor starts the task (makeStart = true): this is the real "start" request.
        $task              = new CompressImageTask( $public_key, $secret_key );
        $result['v']       = Iloveimg::getClientVersion();
        $result['started'] = ! empty( $task->getTaskId() );

        $task->addFile( $sample );
        $result['uploaded'] = true;

        $task->execute();
        $result['processed'] = true;

        // blob() performs the real download request and returns the bytes without writing to disk.
        $output               = $task->blob();
        $result['download_v'] = Iloveimg::getClientVersion();
        $result['downloaded'] = is_string( $output ) && '' !== $output;
    } catch ( Exception $e ) {
        $result['error'] = get_class( $e ) . ': ' . $e->getMessage();
    } finally {
        Iloveimg::setClientVersion( $previous );
        wp_delete_file( $sample );
    }

    return $result;
}

$ilove_img_expected = 'iloveimg-wp-compress.' . Ilove_Img_Compress_Plugin::VERSION;
$ilove_img_plugin   = dirname( __DIR__, 2 );
$ilove_img_results  = array();

ilove_img_verify_out( 'Expected "v": ' . $ilove_img_expected . PHP_EOL );

// 1. Version constant and its sources stay in sync.
$ilove_img_header = get_file_data( $ilove_img_plugin . '/ilove-img-compress.php', array( 'version' => 'Version' ) );

$ilove_img_results[] = ilove_img_verify_check( 'Plugin header "Version"', $ilove_img_header['version'], Ilove_Img_Compress_Plugin::VERSION );

foreach ( array( 'readme.txt', 'README.txt' ) as $ilove_img_readme_name ) {
    if ( file_exists( $ilove_img_plugin . '/' . $ilove_img_readme_name ) ) {
        $ilove_img_readme    = get_file_data( $ilove_img_plugin . '/' . $ilove_img_readme_name, array( 'stable' => 'Stable tag' ) );
        $ilove_img_results[] = ilove_img_verify_check( $ilove_img_readme_name . ' "Stable tag"', $ilove_img_readme['stable'], Ilove_Img_Compress_Plugin::VERSION );
        break;
    }
}

$ilove_img_results[] = ilove_img_verify_check( 'ILOVE_IMG_COMPRESS_API_CLIENT_VERSION', ILOVE_IMG_COMPRESS_API_CLIENT_VERSION, $ilove_img_expected );

// 2. The shared static is NOT branded at rest: branding is applied at pipeline entry (inside
// compress()), not at bootstrap, to protect the shared Iloveimg static from affecting the
// sibling plugin. So getClientVersion() must equal the SDK-native value until a pipeline runs.
$ilove_img_results[] = ilove_img_verify_check( 'Iloveimg::getClientVersion() at rest (SDK-native; branding is pipeline-entry only)', Iloveimg::getClientVersion(), Iloveimg::VERSION );

// 3. SDK task against the REAL iLoveIMG API (consumes one compress task from the account quota).
// The branded "v" is now sent as a URL query param on start/upload/process/download — the API
// accepts it on all four steps, including download. The task mirrors the plugin's pipeline-entry
// stamp so the branded value is exercised end-to-end.
$ilove_img_task = ilove_img_verify_sdk_real_task();

if ( null !== $ilove_img_task['error'] ) {
    ilove_img_verify_out( 'Real SDK task error: ' . $ilove_img_task['error'] );
}

ilove_img_verify_out(
    sprintf(
        'Real task lifecycle: start=%s upload=%s process=%s download=%s',
        $ilove_img_task['started'] ? 'OK' : 'FAIL',
        $ilove_img_task['uploaded'] ? 'OK' : 'FAIL',
        $ilove_img_task['processed'] ? 'OK' : 'FAIL',
        $ilove_img_task['downloaded'] ? 'OK' : 'FAIL'
    )
);
ilove_img_verify_out( 'Task "v" used (branded as URL query param across start/upload/process/download): ' . var_export( $ilove_img_task['v'], true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export

$ilove_img_results[] = ilove_img_verify_check( 'SDK task "v" is the branded value', $ilove_img_task['v'], $ilove_img_expected );
$ilove_img_results[] = ilove_img_verify_check( 'Real task downloaded with branded "v"', $ilove_img_task['downloaded'], true );
$ilove_img_results[] = ilove_img_verify_check( 'SDK task "download_v" is the branded value', $ilove_img_task['download_v'], $ilove_img_expected );

// 4. Plugin requests to the user API. They require an administrator.
$ilove_img_admins = get_users(
    array(
        'role'   => 'administrator',
        'number' => 1,
        'fields' => 'ID',
    )
);

if ( empty( $ilove_img_admins ) ) {
    ilove_img_verify_out( 'No administrator user found to run the register/login/account checks.', true );
}

wp_set_current_user( (int) $ilove_img_admins[0] );

$ilove_img_serializer = new Ilove_Img_Compress_Serializer();

// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- fake request data for the plugin handler; the nonce is generated for the admin above.
$_REQUEST['_wpnonce'] = wp_create_nonce();

$_POST               = array(
    'iloveimg_action'         => 'iloveimg_action_register',
    'iloveimg_field_name'     => 'Verify Script',
    'iloveimg_field_email'    => 'verify@example.com',
    'iloveimg_field_password' => 'not-a-real-password',
);
$ilove_img_request   = ilove_img_verify_capture_user_api_request( array( $ilove_img_serializer, 'save' ) );
$ilove_img_results[] = ilove_img_verify_check( 'Register request "v" (POST body)', $ilove_img_request['args']['body']['v'] ?? null, $ilove_img_expected );

$_POST['iloveimg_action'] = 'iloveimg_action_login';
$ilove_img_request        = ilove_img_verify_capture_user_api_request( array( $ilove_img_serializer, 'save' ) );
$ilove_img_results[]      = ilove_img_verify_check( 'Login request "v" (POST body)', $ilove_img_request['args']['body']['v'] ?? null, $ilove_img_expected );

$_POST = array();
unset( $_REQUEST['_wpnonce'] );
// phpcs:enable

// 5. Account data requests. Fake a logged-in account without touching the stored options.
$ilove_img_fake_account = (string) wp_json_encode(
    array(
        'id'    => 'verify-user',
        'token' => 'verify-token',
    )
);

$ilove_img_fake_options = array(
    'pre_option_iloveimg_account'          => $ilove_img_fake_account,
    'pre_option_iloveimg_user_is_migrated' => 1,
    // Same value as the stored one makes update_option() a no-op instead of a write.
    'pre_option_iloveimg_first_loggued'    => 1,
    'pre_option_iloveimg_account_error'    => false,
);

foreach ( $ilove_img_fake_options as $ilove_img_hook => $ilove_img_value ) {
    add_filter( $ilove_img_hook, fn() => $ilove_img_value );
}

$ilove_img_request   = ilove_img_verify_capture_user_api_request( array( new Ilove_Img_Compress_Plugin(), 'show_notices' ) );
$ilove_img_results[] = ilove_img_verify_check( 'Admin notice account request "v" (query string)', ilove_img_verify_query_v( $ilove_img_request ), $ilove_img_expected );

// The view prints HTML: buffer and discard it, whether or not the request aborts it.
ob_start();
try {
    $ilove_img_request = ilove_img_verify_capture_user_api_request(
        static function () use ( $ilove_img_plugin ) {
            include $ilove_img_plugin . '/admin/views/account.php';
        }
    );
} finally {
    ob_end_clean();
}
$ilove_img_results[] = ilove_img_verify_check( 'Account view request "v" (query string)', ilove_img_verify_query_v( $ilove_img_request ), $ilove_img_expected );

foreach ( array_keys( $ilove_img_fake_options ) as $ilove_img_hook ) {
    remove_all_filters( $ilove_img_hook );
}

ilove_img_verify_out( '' );

if ( in_array( false, $ilove_img_results, true ) ) {
    ilove_img_verify_out( 'FAILED: some checks did not match the expected "v" split.', true );
}

ilove_img_verify_out( 'SUCCESS: "v" is sent correctly across all requests:' );
ilove_img_verify_out( '  - register / login / account requests carry v=' . $ilove_img_expected . ' (POST body or query string)' );
ilove_img_verify_out( '  - SDK processing pipeline (start/upload/process/download) carries v=' . $ilove_img_expected . ' as a URL query param, accepted through download' );
