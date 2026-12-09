/* global jQuery */
(function ($) {
    'use strict';

    $(function () {
        const notice = document.getElementById('nk-restock-notice');
        if (!notice) return;

        const form = notice.closest('form.checkout');
        if (!form) return;

        const dialog = notice.querySelector('dialog');
        const title = notice.querySelector('h2');
        const receipt = notice.querySelector('input');
        const accept = notice.querySelector('.nk-restock-accept');
        const change = notice.querySelector('.nk-restock-change');
        const reopen = notice.querySelector('.nk-restock-reopen');
        const error = notice.querySelector('.nk-restock-error');
        const storageKey = 'nakama-restock-acceptance';
        let cart = null;

        function showError(message) {
            error.textContent = message;
            error.hidden = !message;
        }

        function openNotice() {
            if (dialog.open) return;
            showError('');
            if (typeof dialog.showModal === 'function') {
                dialog.showModal();
            } else {
                dialog.setAttribute('open', '');
            }
            title.focus({ preventScroll: true });
        }

        function closeNotice() {
            if (!dialog.open) return;
            if (typeof dialog.close === 'function') {
                dialog.close();
            } else {
                dialog.removeAttribute('open');
            }
        }

        function sync() {
            const current = document.getElementById('nk-restock-context')?.dataset.cart || '';
            if (current === cart) return;
            cart = current;
            receipt.value = '';
            try {
                const saved = JSON.parse(sessionStorage.getItem(storageKey));
                if (cart && saved?.cart === cart && typeof saved.receipt === 'string') {
                    receipt.value = saved.receipt;
                } else {
                    sessionStorage.removeItem(storageKey);
                }
            } catch {
                // La aceptación sigue disponible en el formulario sin almacenamiento.
            }
            reopen.hidden = !cart || !!receipt.value;
            if (reopen.hidden) closeNotice();
            else openNotice();
        }

        function goToReview() {
            closeNotice();
            const heading = document.getElementById('order_review_heading');
            const summary = heading?.getClientRects().length
                ? heading
                : document.getElementById('order_review');
            if (summary) {
                if (!summary.hasAttribute('tabindex')) summary.tabIndex = -1;
                summary.focus({ preventScroll: true });
                summary.scrollIntoView({ block: 'start' });
            } else {
                reopen.focus();
            }
        }

        $(document.body).on('updated_checkout', () => sync());
        window.addEventListener('pageshow', function (event) {
            if (event.persisted) $(document.body).trigger('update_checkout');
        });
        $(document.body).on('checkout_error', function () {
            if (!cart || !document.querySelector('[data-id="nakama_restock_receipt"]')) return;
            receipt.value = '';
            try { sessionStorage.removeItem(storageKey); } catch { /* El formulario ya se limpió. */ }
            reopen.hidden = false;
            openNotice();
        });
        $(form).on('checkout_place_order', function () {
            if (!cart || receipt.value) return;
            openNotice();
            return false;
        });
        reopen.addEventListener('click', openNotice);
        change.addEventListener('click', goToReview);
        dialog.addEventListener('cancel', function (event) {
            event.preventDefault();
            goToReview();
        });

        accept.addEventListener('click', async function () {
            const requestedCart = cart;
            if (!requestedCart || accept.disabled) return;
            accept.disabled = true;
            dialog.setAttribute('aria-busy', 'true');
            showError('');
            try {
                const response = await fetch(notice.dataset.endpoint, {
                    method: 'POST',
                    credentials: 'same-origin',
                    body: new URLSearchParams({ nonce: notice.dataset.nonce, cart: requestedCart }),
                });
                const result = await response.json();
                if (requestedCart !== cart) return;
                if (!response.ok || !result.success || !result.data?.receipt) {
                    if (response.status === 409) $(document.body).trigger('update_checkout');
                    showError(result.data?.message || 'No pudimos guardar la aceptación. Inténtalo de nuevo.');
                    return;
                }
                receipt.value = result.data.receipt;
                try { sessionStorage.setItem(storageKey, JSON.stringify({ cart, receipt: receipt.value })); }
                catch { /* El formulario conserva la aceptación. */ }
                if (dialog.open) {
                    closeNotice();
                    form.querySelector('#place_order')?.focus({ preventScroll: true });
                }
                reopen.hidden = true;
            } catch {
                if (requestedCart === cart) {
                    showError('No pudimos guardar la aceptación. Inténtalo de nuevo.');
                }
            } finally {
                accept.disabled = false;
                dialog.removeAttribute('aria-busy');
            }
        });

        sync();
    });
})(jQuery);
