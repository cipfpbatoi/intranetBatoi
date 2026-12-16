document.querySelectorAll('[data-remove-substitution]').forEach((container) => {
    const button = container.querySelector('button');
    const status = container.querySelector('[data-substitution-status]');

    button.addEventListener('click', async () => {
        if (button.disabled) return;

        button.disabled = true;
        status.textContent = '';
        status.classList.remove('text-danger', 'text-success');

        try {
            const response = await fetch(button.dataset.url, {
                method: 'DELETE',
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': button.dataset.token,
                },
            });

            if (!response.ok) throw new Error('substitution-request-failed');

            const result = await response.json();
            status.textContent = result.message;
            status.classList.add('text-success');
            button.hidden = true;
        } catch {
            status.textContent = button.dataset.error;
            status.classList.add('text-danger');
            button.disabled = false;
        }
    });
});
