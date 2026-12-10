<?php
namespace Ilove_Img_Compress;

/**
 * Class for handling serialization and management of iLoveIMG plugin settings.
 *
 * This class is responsible for managing the serialization and deserialization of iLoveIMG plugin settings, including options for compression, login, registration, and project settings. It also handles the validation of nonces and redirects based on user actions.
 *
 * @since 1.0.0
 */
class Ilove_Img_Compress_Serializer {

    /**
     * Initializes the class and adds an action hook for saving settings.
     */
    public function init() {
        add_action( 'admin_post_update_compress', array( $this, 'save' ) );
    }

    /**
     * Handles the saving of plugin settings based on user actions.
     */
    public function save() {
        if ( ! ( current_user_can( 'manage_options' ) ) ) {
            die();
        }

        if ( isset( $_POST['iloveimg_action'] ) && $this->has_valid_nonce() ) {// phpcs:ignore WordPress.Security.NonceVerification.Missing

            if ( 'iloveimg_action_options_compress' === $_POST['iloveimg_action'] ) {// phpcs:ignore WordPress.Security.NonceVerification.Missing
                $posts_value = array();
                foreach ( $_POST as $key => $post_value ) {// phpcs:ignore WordPress.Security.NonceVerification.Missing
                    if ( strpos( $key, 'iloveimg_field_' ) === 0 ) {
                        $posts_value[ $key ] = wp_unslash( $post_value );
                    }
                }

                Ilove_Img_Compress_Resources::update_option( 'iloveimg_options_compress', wp_json_encode( $posts_value ) );
            }

            if ( 'iloveimg_action_logout' === $_POST['iloveimg_action'] ) {// phpcs:ignore WordPress.Security.NonceVerification.Missing
                delete_option( 'iloveimg_account' );
                delete_option( 'iloveimg_proyect' );
                $options = json_decode( get_option( 'iloveimg_options_compress' ), true );
                unset( $options['iloveimg_field_compress_activated'] );
                unset( $options['iloveimg_field_autocompress'] );
                unset( $options['iloveimg_field_resize_full'] );
                Ilove_Img_Compress_Resources::update_option( 'iloveimg_options_compress', wp_json_encode( $options ) );
            }

            if ( 'iloveimg_action_login' === $_POST['iloveimg_action'] ) {// phpcs:ignore WordPress.Security.NonceVerification.Missing
                if ( ! isset( $_POST['iloveimg_field_email'] ) && ! isset( $_POST['iloveimg_field_password'] ) ) {// phpcs:ignore WordPress.Security.NonceVerification.Missing
                    $this->redirect();
                }
                $response = wp_remote_post(
                    ILOVE_IMG_COMPRESS_LOGIN_URL,
                    array(
                        'body' => array(
                            'email'        => sanitize_email( wp_unslash( $_POST['iloveimg_field_email'] ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing
                            'password'     => sanitize_text_field( wp_unslash( $_POST['iloveimg_field_password'] ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing
                            'wordpress_id' => md5( get_option( 'siteurl' ) . get_option( 'admin_email' ) ),
                            'v'            => ILOVE_IMG_COMPRESS_API_CLIENT_VERSION,
                        ),
                    )
                );
                if ( wp_remote_retrieve_response_code( $response ) === 200 ) {
                    Ilove_Img_Compress_Resources::update_option( 'iloveimg_account', $response['body'] );
                    Ilove_Img_Compress_Resources::update_option( 'iloveimg_user_is_migrated', 1 );
                    $options                                      = json_decode( get_option( 'iloveimg_options_compress' ), true );
                    $options['iloveimg_field_compress_activated'] = 1;
                    $options['iloveimg_field_autocompress']       = 1;
                    Ilove_Img_Compress_Resources::update_option( 'iloveimg_options_compress', wp_json_encode( $options ) );
                } else {
                    Ilove_Img_Compress_Resources::update_option(
                        'iloveimg_account_error',
                        wp_json_encode(
                            array(
								'action' => 'login',
								'email'  => sanitize_email( wp_unslash( $_POST['iloveimg_field_email'] ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing
                            )
                        )
                    );
                }
            }

            if ( 'iloveimg_action_register' === $_POST['iloveimg_action'] ) {// phpcs:ignore WordPress.Security.NonceVerification.Missing
                if ( ! isset( $_POST['iloveimg_field_name'] ) && ! isset( $_POST['iloveimg_field_email'] ) && ! isset( $_POST['iloveimg_field_password'] ) ) {// phpcs:ignore WordPress.Security.NonceVerification.Missing
                    $this->redirect();
                }
                $response = wp_remote_post(
                    ILOVE_IMG_COMPRESS_REGISTER_URL,
                    array(
                        'body' => array(
                            'name'         => sanitize_text_field( wp_unslash( $_POST['iloveimg_field_name'] ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing
                            'email'        => sanitize_email( wp_unslash( $_POST['iloveimg_field_email'] ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing
                            'new_password' => sanitize_text_field( wp_unslash( $_POST['iloveimg_field_password'] ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing
                            'free_files'   => 0,
                            'wordpress_id' => md5( get_option( 'siteurl' ) . get_option( 'admin_email' ) ),
                            'v'            => ILOVE_IMG_COMPRESS_API_CLIENT_VERSION,
                        ),
                    )
                );
                if ( wp_remote_retrieve_response_code( $response ) === 200 ) {
                    $key = 'iloveimg_number_registered_' . gmdate( 'Ym' );
                    if ( get_option( $key ) ) {
                        $num = (int) get_option( $key );
                        ++$num;
                        Ilove_Img_Compress_Resources::update_option( $key, $num );
                    } else {
                        Ilove_Img_Compress_Resources::update_option( $key, 1 );
                    }
                    if ( (int) get_option( $key ) <= 3 ) {
                        Ilove_Img_Compress_Resources::update_option( 'iloveimg_account', $response['body'] );
                        $options                                      = json_decode( get_option( 'iloveimg_options_compress' ) );
                        $options['iloveimg_field_compress_activated'] = 1;
                        $options['iloveimg_field_autocompress']       = 1;
                        Ilove_Img_Compress_Resources::update_option( 'iloveimg_options_compress', wp_json_encode( $options ) );
                    } else {
                        Ilove_Img_Compress_Resources::update_option( 'iloveimg_account_error', wp_json_encode( array( 'action' => 'register_limit' ) ) );
                    }
                } else {
                    Ilove_Img_Compress_Resources::update_option(
                        'iloveimg_account_error',
                        wp_json_encode(
                            array(
								'action' => 'register',
								'email'  => sanitize_email( wp_unslash( $_POST['iloveimg_field_email'] ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing
                            'name'       => sanitize_text_field( wp_unslash( $_POST['iloveimg_field_name'] ) ), // phpcs:ignore WordPress.Security.NonceVerification.Missing
                            )
                        )
                    );
                }
            }

            if ( 'iloveimg_action_proyect' === $_POST['iloveimg_action'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
                if ( ! isset( $_POST['iloveimg_field_proyect'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
                    $this->redirect();
                }
                Ilove_Img_Compress_Resources::update_option( 'iloveimg_proyect', sanitize_text_field( wp_unslash( $_POST['iloveimg_field_proyect'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
            }
        }

        $this->redirect();
	}

    /**
     * Checks if the nonce field is valid.
     *
     * @return bool True if the nonce is valid, false otherwise.
     */
	private function has_valid_nonce() {

		if ( ! isset( $_REQUEST['_wpnonce'] ) ) {
			return false;
		}

		$field = sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) );

		return wp_verify_nonce( $field );
	}

    /**
     * Redirects the user back to the admin page after processing settings.
     */
	private function redirect() {

        // To make the Coding Standards happy, we have to initialize this.
        if ( ! isset( $_POST['_wp_http_referer'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
            $_POST['_wp_http_referer'] = wp_login_url();
        }

        // Sanitize the value of the $_POST collection for the Coding Standards.
        $url = sanitize_text_field(
            wp_unslash( $_POST['_wp_http_referer'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing
        );

        // Finally, redirect back to the admin page.
        wp_safe_redirect( urldecode( $url ) );
        exit;
    }
}
