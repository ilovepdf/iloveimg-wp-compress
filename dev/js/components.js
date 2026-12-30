import { _x } from '@wordpress/i18n';

/**
 * Create the component for the dialog box.
 *
 * Built with DOM APIs so translated/dynamic strings are set via textContent and
 * never parsed as HTML (MED-001 hardening). The returned element has the same ids
 * and class names as before so existing selectors continue to work.
 *
 * @param {string} content content of the dialog box.
 * @param {string} title title of the dialog box.
 * @param {string} buttonActionText text for the action button.
 * @returns {HTMLDialogElement} dialog DOM element ready to append.
 */
export const createDialogComponent = (content, title, buttonActionText) => {
    const dialog = document.createElement('dialog');
    dialog.id = 'iloveimg-compress-restore-dialog';
    dialog.className = 'iloveimg-restore-dialog';

    const h2 = document.createElement('h2');
    h2.className = 'iloveimg-title-dialog';
    h2.textContent = title;

    const p = document.createElement('p');
    p.className = 'iloveimg-content-dialog';
    p.textContent = content;

    const btnGroup = document.createElement('div');
    btnGroup.className = 'iloveimg-btn-groups';

    const btnConfirm = document.createElement('button');
    btnConfirm.id = 'iloveimg-compress-dialog-aceptted';
    btnConfirm.className = 'button-primary';
    btnConfirm.textContent = buttonActionText;

    const btnClose = document.createElement('button');
    btnClose.id = 'iloveimg-compress-dialog-close';
    btnClose.className = 'button-secondary';
    btnClose.textContent = _x('Cancel', 'button dialog box', 'iloveimg');

    btnGroup.appendChild(btnConfirm);
    btnGroup.appendChild(btnClose);

    dialog.appendChild(h2);
    dialog.appendChild(p);
    dialog.appendChild(btnGroup);

    return dialog;
};

/**
 * Show admin notice on dashboard.
 *
 * Builds the notice using DOM APIs so the message is never injected as raw HTML
 * (FR-C8 XSS hardening). The type parameter is validated against an allowlist
 * before it reaches the class string.
 *
 * @param {string} message the message to show.
 * @param {string} type    the type of message (success|error|warning|info). Default: success.
 */
export const showAdminNotice = (message, type = 'success') => {
    // FR-C8: validate type against allowlist before it reaches the class string.
    var allowedTypes = ['success', 'error', 'warning', 'info'];
    var safeType = allowedTypes.indexOf(type) !== -1 ? type : 'success';

    // Build notice via DOM APIs — message is set as textContent, never innerHTML.
    var notice = document.createElement('div');
    notice.className = 'ipdf-notice ilovepdf-base__layout-flex notice notice-' + safeType + ' is-dismissible';

    var figure = document.createElement('figure');
    figure.className = 'ipdf-logo ilovepdf-base__layout-flex ilovepdf-base__layout-items--center';
    var img = document.createElement('img');
    img.src = (window.iloveimgCompress && iloveimgCompress.logoUrl) || '';
    img.alt = 'logo iloveimg'; // FR-C6: corrected alt text.
    figure.appendChild(img);

    var p = document.createElement('p');
    p.textContent = message; // FR-C8: textContent ensures markup in message renders as text.

    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'notice-dismiss';
    var span = document.createElement('span');
    span.className = 'screen-reader-text';
    span.textContent = 'Dismiss this notice.';
    btn.appendChild(span);

    notice.appendChild(figure);
    notice.appendChild(p);
    notice.appendChild(btn);

    const container = document.querySelector(
        '#wpwrap #wpcontent #wpbody #wpbody-content > h1, #wpwrap #wpcontent #wpbody #wpbody-content > h2, #wpwrap #wpcontent #wpbody #wpbody-content'
    );

    if (container) {
        container.insertAdjacentElement('beforebegin', notice);

        setTimeout(() => {
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }, 500);

        const btnsCloseNotice = document.querySelectorAll('.is-dismissible .notice-dismiss');

        if (btnsCloseNotice) {
            btnsCloseNotice.forEach((dismissBtn) => {
                dismissBtn.addEventListener('click', function (e) {
                    e.preventDefault();
                    e.currentTarget.parentNode.remove();
                });
            });
        }
    }
};
