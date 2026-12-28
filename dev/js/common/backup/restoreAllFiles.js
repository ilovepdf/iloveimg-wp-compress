import { _x, _n, sprintf } from '@wordpress/i18n';
import { createDialogComponent } from '../../components';

const getErrorMessage = (jqXHR) => {
	const data = jqXHR && jqXHR.responseJSON && jqXHR.responseJSON.data;
	if (typeof data === 'string' && data !== '') {
		return data;
	}
	return _x('The images could not be restored. Please try again.', 'error message', 'iloveimg');
};

const showResult = (element, summary, failed) => {
	element.parent().find('.iloveimg-restore-result').remove();

	const result = jQuery('<div class="iloveimg-restore-result"></div>');
	result.append(jQuery('<p></p>').text(summary));

	if (failed.length > 0) {
		const list = jQuery('<ul></ul>');
		failed.forEach((item) => {
			list.append(jQuery('<li></li>').text(`${item.id}: ${item.message}`));
		});
		result.append(list);
	}

	element.parent().append(result);
};

/**
 * Restore images in batches, following the server cursor until it reports done.
 */
const restoreBatches = (element) => {
	const failed = [];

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
					element.removeAttr('disabled');
					showResult(element, getErrorMessage({ responseJSON: response }), failed);
					return;
				}

				if (Array.isArray(response.data.failed)) {
					failed.push(...response.data.failed);
				}

				if (!response.data.done) {
					requestBatch(response.data.cursor);
					return;
				}

				element.removeAttr('disabled');
				if (failed.length === 0) {
					location.reload();
					return;
				}
				showResult(
					element,
					sprintf(_n('%d image could not be restored.', '%d images could not be restored.', failed.length, 'iloveimg'), failed.length),
					failed
				);
			},
			error: function (jqXHR) {
				element.removeAttr('disabled');
				showResult(element, getErrorMessage(jqXHR), failed);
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

			restoreBatches(element);
		});

		btnCloseDialog.addEventListener('click', (e) => {
			e.preventDefault();
			dialogElem.close();
			dialogElem.remove();
		});
	});
};