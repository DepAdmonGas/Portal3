(() => {
    document.addEventListener('submit', async (event) => {
        const form = event.target instanceof HTMLFormElement
            ? event.target.closest('[data-role-period-review-form]')
            : null;
        if (!form) return;
        event.preventDefault();
        const button = form.querySelector('[data-role-period-review-submit]');
        const error = form.querySelector('[data-role-period-review-error]');
        const status = form.querySelector('[data-role-period-review-status]');
        const confirmation = form.querySelector('[name="confirm_action"]');
        if (!window.axios || !button || confirmation?.checked !== true) return;

        const show = (box, message) => {
            if (!box) return;
            box.textContent = String(message || '');
            box.classList.toggle('d-none', !message);
        };
        show(error, '');
        show(status, '');
        button.disabled = true;
        try {
            const response = await window.axios.post(form.action, new FormData(form), {
                headers: { Accept: 'application/json' },
            });
            if (response.data?.ok !== true) {
                throw new Error(response.data?.message || 'No fue posible registrar la revisión.');
            }
            show(status, response.data.message || 'La revisión quedó registrada.');
            window.setTimeout(() => window.location.reload(), 500);
        } catch (requestError) {
            show(error, requestError.response?.data?.message
                || requestError.message
                || 'No se pudo confirmar la revisión. Puedes reintentar esta misma solicitud.');
            button.disabled = false;
        }
    });
})();
