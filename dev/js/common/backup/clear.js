import { _x } from '@wordpress/i18n';
import { createDialogComponent, showAdminNotice } from '../../components';

/**
 * Initialize clear backup functionality
 */
export const initClearBackup = () => {
	jQuery('.iloveimg_page_iloveimg-compress-admin-page #iloveimg_clear_backup').on('click', function (event) {
		event.preventDefault();

		let element = jQuery(event.currentTarget);

		const dialogComponent = createDialogComponent(
			_x('All files in the iloveimg-backup folder will be deleted. Continue?', 'dialog content', 'iloveimg'),
			_x('Warning!', 'dialog title', 'iloveimg'),
			_x('Continue', 'button dialog box', 'iloveimg')
		);

		element.parent().append(dialogComponent);

		const dialogElem = document.getElementById('iloveimg-compress-restore-dialog');
		const btnConfirmDialog = document.getElementById('iloveimg-compress-dialog-aceptted');
		const btnCloseDialog = document.getElementById('iloveimg-compress-dialog-close');

		dialogElem.showModal();

		btnConfirmDialog.addEventListener('click', (e) => {
			e.preventDefault();
			element.attr('disabled', 'disabled');
			dialogElem.close();
			dialogElem.remove();

			const spinner = document.querySelector('.iloveimg-backup-spinner');
			if (spinner) {
				spinner.style.display = 'inline';
			}

			// R3 (M1): preserve server-rendered translated label prefix by keeping
			// everything up to and including the colon, then appending ' 0 MB'.
			const zeroSizeSpan = () => {
				const sizeSpan = document.getElementById('iloveimg-backup-folder-size');
				if (sizeSpan) {
					const text = sizeSpan.textContent;
					const colonIndex = text.indexOf(':');
					if (colonIndex !== -1) {
						sizeSpan.textContent = text.substring(0, colonIndex + 1) + ' 0 MB';
					}
				}
			};

			jQuery.ajax({
				url: ajaxurl,
				type: 'POST',
				data: {
					action: 'ilove_img_compress_clear_backup',
					nonce: iloveimgCompress.nonce,
				},
				success: function (response) {
					if (spinner) {
						spinner.style.display = 'none';
					}

					const message =
						response && response.data && typeof response.data === 'string'
							? response.data
							: _x('The backup was deleted.', 'notice', 'iloveimg');
					showAdminNotice(message, 'success');

					// Update in place: zero the size span and disable both backup buttons.
					zeroSizeSpan();
					document.querySelectorAll('#iloveimg_restore_all, #iloveimg_clear_backup').forEach((btn) => {
						btn.disabled = true;
					});
				},
				error: function (jqXHR) {
					if (spinner) {
						spinner.style.display = 'none';
					}
					element.removeAttr('disabled');
					const data = jqXHR.responseJSON && jqXHR.responseJSON.data;
					const message =
						typeof data === 'string' && data !== ''
							? data
							: _x('The backup could not be deleted. Please try again.', 'error message', 'iloveimg');
					showAdminNotice(message, 'error');
				},
			});
		});

		btnCloseDialog.addEventListener('click', (e) => {
			e.preventDefault();
			dialogElem.close();
			dialogElem.remove();
		});
	});
};
