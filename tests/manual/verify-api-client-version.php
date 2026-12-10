<?php
/**
 * Manual check: every request to the iLoveIMG API must carry the "v" parameter with
 * ILOVE_IMG_COMPRESS_API_CLIENT_VERSION (e.g. "iloveimg-wp-compress.3.0.0").
 *
 * Usage, from the WordPress root (e.g. Local's "Open site shell"), with the plugin active:
 *
 *     wp eval-file wp-content/plugins/iloveimg-wp-compress/tests/manual/verify-api-client-version.php
 *
 * It never calls the real API and does not change site data:
 * - SDK task: the SDK start server is pointed to a throwaway PHP built-in server on 127.0.0.1
 *   that records the request. This same file acts as that server's router.
 * - Register, login and account data (Serializer::save(), Plugin::show_notices(), views/account.php):
 *   a pre_http_request filter records the outgoing request and aborts it, before the plugin
 *   stores anything or redirects. Cached/stored values are faked with pre_option_* filters only.
 *
 * NOT covered: the re-set of the client version in Ilove_Img_Compress_Process::compress().
 * The plugin calls Iloveimg::setClientVersion() right before each task because the sibling plugin
 * iloveimg-wp-watermark loads the same static Iloveimg class and overwrites the client version.
 * Running compress() needs a real attachment and writes postmeta (compress status/started time),
 * may copy the file to the backup folder and reads the image from disk, so it cannot run here
 * without side effects. Check 4 only simulates the sibling overwrite and shows that the "v" on the
 * wire follows the static value, and that setClientVersion() with the plugin constant (what
 * Process does) restores it. It does not prove that Process calls it.
 *
 * Exits with code 1 if any check fails.
 *
 * @package iloveimgcompress
 */

// Router mode: running inside the PHP built-in server started by the checks below.
if ( 'cli-server' === PHP_SAPI ) {
    $ilove_img_log = getenv( 'ILOVE_IMG_VERIFY_LOG' );

    if ( $ilove_img_log ) {
        $ilove_img_entry = array(
            'uri'  => $_SERVER['REQUEST_URI'] ?? '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
            'body' => (string) file_get_contents( 'php://input' ), // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
        );
        file_put_contents( $ilove_img_log, json_encode( $ilove_img_entry ) . "\n", FILE_APPEND ); // phpcs:ignore WordPress.WP.AlternativeFunctions
    }

    header( 'Content-Type: application/json' );
    echo json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
        array(
            'server' => '127.0.0.1',
            'task'   => 'verify-task',
        )
    );
    return;
}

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
 * Sends an SDK task start request to a local recording server and returns the "v" it carried.
 *
 * @return string|null The "v" value, or null if the request was not recorded.
 */
function ilove_img_verify_sdk_start_request() {
    $log  = (string) tempnam( get_temp_dir(), 'ilove-img-verify' );
    $port = wp_rand( 20000, 40000 );

    $server = proc_open( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open
        array( PHP_BINARY, '-S', '127.0.0.1:' . $port, __FILE__ ),
        array(
            1 => array( 'file', '/dev/null', 'w' ),
            2 => array( 'file', '/dev/null', 'w' ),
        ),
        $pipes,
        null,
        array( 'ILOVE_IMG_VERIFY_LOG' => $log )
    );

    if ( ! is_resource( $server ) ) {
        ilove_img_verify_out( 'Could not start the local PHP server.', true );
    }

    $original_server = Iloveimg::getStartServer();

    try {
        // Wait up to ~5s for the server to accept connections.
        for ( $i = 0; $i < 50; $i++ ) {
            $socket = @fsockopen( '127.0.0.1', $port ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions
            if ( $socket ) {
                fclose( $socket ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
                break;
            }
            usleep( 100000 );
        }

        Iloveimg::setStartServer( 'http://127.0.0.1:' . $port );

        // Dummy keys: the request only reaches the local server.
        new CompressImageTask( 'project_public_verify', 'secret_key_verify_' . str_repeat( 'x', 32 ) );
    } catch ( Exception $e ) {
        ilove_img_verify_out( 'SDK start request failed: ' . $e->getMessage() );
    } finally {
        Iloveimg::setStartServer( $original_server );
        proc_terminate( $server );
        proc_close( $server );
    }

    $lines = file( $log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
    wp_delete_file( $log );

    if ( empty( $lines ) ) {
        return null;
    }

    $entry = json_decode( $lines[0], true );
    parse_str( $entry['body'], $body );

    return isset( $body['v'] ) ? (string) $body['v'] : null;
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

// 2. SDK patch applied and client version set (without the patch, getClientVersion() does not exist).
$ilove_img_results[] = ilove_img_verify_check( 'Iloveimg::getClientVersion()', Iloveimg::getClientVersion(), $ilove_img_expected );

// 3. SDK task request on the wire.
$ilove_img_results[] = ilove_img_verify_check( 'SDK task start request "v"', ilove_img_verify_sdk_start_request(), $ilove_img_expected );

// 4. Sibling plugin overwrite (iloveimg-wp-watermark shares the static) and the re-set Process does.
Iloveimg::setClientVersion( 'some-other-plugin.0.0.0' );
$ilove_img_results[] = ilove_img_verify_check( 'SDK "v" after a sibling plugin overwrite (simulated)', ilove_img_verify_sdk_start_request(), 'some-other-plugin.0.0.0' );

Iloveimg::setClientVersion( ILOVE_IMG_COMPRESS_API_CLIENT_VERSION );
$ilove_img_results[] = ilove_img_verify_check( 'SDK "v" after setClientVersion( ILOVE_IMG_COMPRESS_API_CLIENT_VERSION )', ilove_img_verify_sdk_start_request(), $ilove_img_expected );

// 5. Plugin requests to the user API. They require an administrator.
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

// 6. Account data requests. Fake a logged-in account without touching the stored options.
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
    ilove_img_verify_out( 'FAILED: some requests do not carry the expected "v" parameter.', true );
}

ilove_img_verify_out( 'SUCCESS: all requests carry v=' . $ilove_img_expected );
