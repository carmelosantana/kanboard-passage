(() => {
    // Booking marks post in the background and the trip redraws from the page the server returns. Without fetch,
    // or when the request fails, the button submits the form normally and the server redirects back to the stop.
    const redraw = html => {
        const template = document.createElement('template');
        template.innerHTML = html;
        const fresh = template.content.querySelector('#passage-trip');
        const current = document.getElementById('passage-trip');
        if (!fresh || !current) return false;
        current.replaceWith(fresh);
        // Keep the next open booking under the thumb; otherwise land on the list heading or the message.
        const target = fresh.querySelector('.passage-alert')
            || fresh.querySelector('.passage-todo .passage-async button')
            || fresh.querySelector('#passage-book-title');
        if (target) {
            if (!target.matches('button')) target.setAttribute('tabindex', '-1');
            target.focus({preventScroll: true});
        }
        return true;
    };

    document.addEventListener('submit', async event => {
        const form = event.target;
        if (!form.matches?.('.passage form[method=post]')) return;
        if (form.dataset.busy) {
            event.preventDefault();
            return;
        }
        form.dataset.busy = '1';
        const submitter = event.submitter;
        if (!form.matches('.passage-async') || !window.fetch || form.dataset.native) {
            // One submit per form. The pressed button stays enabled until the browser has read its value.
            setTimeout(() => form.querySelectorAll('button').forEach(button => { button.disabled = true; }));
            return;
        }
        event.preventDefault();
        const body = new FormData(form);
        form.querySelectorAll('button').forEach(button => { button.disabled = true; });
        submitter?.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(form.getAttribute('action'), {
                method: 'POST', body, credentials: 'same-origin',
                headers: {'X-Requested-With': 'XMLHttpRequest'},
            });
            if (!response.ok) throw new Error('HTTP ' + response.status);
            if (!redraw(await response.text())) throw new Error('No trip in the response');
        } catch (error) {
            delete form.dataset.busy;
            form.dataset.native = '1';
            form.querySelectorAll('button').forEach(button => { button.disabled = false; });
            form.requestSubmit(submitter || undefined);
        }
    });

    // Coming back through the history cache shows usable forms again.
    addEventListener('pageshow', event => {
        if (!event.persisted) return;
        document.querySelectorAll('.passage form[data-busy]').forEach(form => {
            delete form.dataset.busy;
            form.querySelectorAll('button').forEach(button => { button.disabled = false; });
        });
    });

    const ready = () => {
        // A re-rendered form with errors opens its panel and puts the cursor on the first field to fix.
        const invalid = document.querySelector('.passage [aria-invalid=true]');
        if (invalid) {
            invalid.closest('details')?.setAttribute('open', '');
            invalid.focus();
        }
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', ready);
    else ready();
})();
