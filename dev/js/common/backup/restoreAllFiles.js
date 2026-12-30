import { _x, _n, sprintf } from '@wordpress/i18n';
import { createDialogComponent, showAdminNotice } from '../../components';

const getErrorMessage = (jqXHR) => {
	const data = jqXHR && jqXHR.responseJSON && jqXHR.responseJSON.data;
	if (typeof data === 'string' && data !== '') {
		return data;
	}
	return _x('The images could not be restored. Please try again.', 'error message', 'iloveimg');
};

/**
 * Restore images in batches, following the server cursor until it reports done.
 * The spinner is shown before the first batch and hidden only at the terminal state.
 */
const restoreBatches = (element, spinner) => {
	const allRestored = [];
	const allFailed = [];

	const disableBothButtons = () => {
		document.getElementById('iloveimg_restore_all')?.setAttribute('disabled', 'disabled');
		document.getElementById('iloveimg_clear_backup')?.setAttribute('disabled', 'disabled');
	};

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

	const requestBatch = (cursor) => {
		jQuery.ajax({
			url: ajaxurl,
			type: 'POST',
			data: {
				action: 'ilove_img_compress_restore_all',
				nonce: iloveimgCompress.nonce,
				cursor: cursor,
			},
			success: function (response) {
				if (!response || !response.success || !response.data) {
					if (spinner) {
						spinner.style.display = 'none';
					}
					// R1 (H1): re-enable button so the user is not permanently stuck.
					element.removeAttr('disabled');
					showAdminNotice(getErrorMessage({ responseJSON: response }), 'error');
					return;
				}

				if (Array.isArray(response.data.restored_files)) {
					allRestored.push(...response.data.restored_files);
				}
				if (Array.isArray(response.data.failed)) {
					allFailed.push(...response.data.failed);
				}

				if (!response.data.done) {
					// Keep spinner visible and continue with the next batch.
					requestBatch(response.data.cursor);
					return;
				}

				// Terminal state: hide spinner and render all notices at once.
				if (spinner) {
					spinner.style.display = 'none';
				}

				// R2 (H2): only disable buttons and zero span when something was actually
				// restored or when the backup is genuinely empty (no errors either).
				// If every file failed, leave the buttons enabled so the user can retry.
				if (allRestored.length > 0) {
					const names = allRestored.map((f) => f.name).join(', ');
					const message = sprintf(
						/* translators: 1: count of restored files, 2: comma-separated filenames */
						_n('%d file restored: %s', '%d files restored: %s', allRestored.length, 'iloveimg'),
						allRestored.length,
						names
					);
					showAdminNotice(message, 'success');
					disableBothButtons();
					zeroSizeSpan();
				} else if (allFailed.length === 0) {
					// done=true but nothing restored and nothing failed (empty backup).
					showAdminNotice(
						_x('No files were found to restore.', 'notice', 'iloveimg'),
						'info'
					);
					disableBothButtons();
					zeroSizeSpan();
				}
				// else: some files failed and none succeeded — leave buttons enabled for retry.

				allFailed.forEach((item) => {
					const name = item.name || String(item.id);
					showAdminNotice(name + ': ' + item.message, 'error');
				});
			},
			error: function (jqXHR) {
				if (spinner) {
					spinner.style.display = 'none';
				}
				// R1 (H1): re-enable button on network/HTTP error so the user can retry.
				element.removeAttr('disabled');
				showAdminNotice(getErrorMessage(jqXHR), 'error');
			},
		});
	};

	requestBatch(0);
};

/**
 * Initialize restore all files functionality
 */
export const initRestoreAllFiles = () => {
	jQuery('.iloveimg_page_iloveimg-compress-admin-page #iloveimg_restore_all').on('click', function (event) {
		event.preventDefault();

		let element = jQuery(event.currentTarget);

		const dialogComponent = createDialogComponent(
			_x('All tool changes will be lost. Do you want to continue?', 'dialog content', 'iloveimg'),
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

			restoreBatches(element, spinner);
		});

		btnCloseDialog.addEventListener('click', (e) => {
			e.preventDefault();
			dialogElem.close();
			dialogElem.remove();
		});
	});
};
