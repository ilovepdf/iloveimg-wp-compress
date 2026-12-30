<?php
/**
 * Media Bulk View.
 *
 * @package iloveimgcompress
 */

use Ilove_Img_Compress\Ilove_Img_Compress_Media_List_Table;

// Create an instance of our package class...
$ilove_img_test_list_table = new Ilove_Img_Compress_Media_List_Table();
// Fetch, prepare, sort, and filter our data...
$ilove_img_test_list_table->prepare_items();

?>
<?php // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display-only counts, no action is taken. ?>
<div class="wrap iloveimg_settings" data-deleted="<?php echo esc_attr( isset( $_GET['deleted'] ) ? absint( wp_unslash( $_GET['deleted'] ) ) : 0 ); ?>" data-delete-failed="<?php echo esc_attr( isset( $_GET['delete_failed'] ) ? absint( wp_unslash( $_GET['delete_failed'] ) ) : 0 ); ?>">
<?php // phpcs:enable WordPress.Security.NonceVerification.Recommended ?>
    <img src="<?php echo esc_url( ILOVE_IMG_COMPRESS_PLUGIN_URL . 'assets/images/logo.svg' ); ?>" class="logo" />
    <div class="iloveimg_settings__overview">
        <?php require_once 'overview.php'; ?>
        <?php if ( $ilove_img_test_list_table->pending_items ) : ?>
            <div class="iloveimg_settings__overview__compressAll">
                <button type="button" id="iloveimg_allcompress" class="iloveimg-compress-all button button-small button-primary">
                    <span><?php echo esc_html_x( 'Compress all uploaded images', 'button', 'iloveimg' ); ?></span>
                    <div class="iloveimg-compress-all__percent" style="width: 0%;"></div>
                </button>
            </div>
        <?php endif; ?>
    </div>

    <div class="wrap">
        <form id="images-filter" method="get">
            <input type="hidden" name="page" value="iloveimg-media-page" />
            <?php wp_nonce_field( 'iloveimg_bulk_compress_action', 'iloveimg_bulk_nonce' ); ?>
            <?php $ilove_img_test_list_table->display(); ?>
        </form>
    </div>
</div>
