// Only the objective's own results are editable. Reports remain read-only.
(() => {
    const root = document.querySelector('.wiki-body [data-okr-url]');
    if (!root) return;
    const rows = root.querySelectorAll('[data-okr-row]');
    const actions = root.querySelectorAll('.okr-actions [data-okr-action]');
    let saving = false;

    function setSaving(value) {
        saving = value;
        rows.forEach(refresh);
        for (const button of actions) button.disabled = saving;
    }

    async function send(data) {
        data.set('csrf_token', root.dataset.csrf);
        data.set('revision', root.dataset.revision);
        const response = await fetch(root.dataset.okrUrl, {
            method: 'POST', body: data, credentials: 'same-origin', redirect: 'error'
        });
        const result = await response.json();
        return response.ok && result.ok ? result : { error: result.error || 'Kunde inte spara. Ladda om sidan.' };
    }

    for (const button of actions) button.addEventListener('click', async () => {
        if (saving) return;
        const operation = button.dataset.okrAction;
        const status = button.parentElement.querySelector('[role=status]');
        if (root.querySelector('.okr-metric button:enabled')) {
            status.textContent = 'Spara eller återställ ändrade mätetal först.';
            return;
        }
        if (operation === 'close' && !confirm('Avsluta målet? Det tas ur alla OKR-översikter och beräkningar. Resultaten sparas och målet kan öppnas igen.')) return;
        if (operation === 'remove' && !confirm('Ta bort OKR-inställningar och summering? Artikeln, kryssrutorna och mätetalen finns kvar som Markdown.')) return;
        setSaving(true);
        status.textContent = 'Sparar…';
        try {
            const result = await send(new URLSearchParams({operation}));
            if (result.ok) {
                location.reload();
                return;
            }
            status.textContent = result.error;
        } catch {
            status.textContent = 'Kunde inte bekräfta sparningen. Ladda om sidan.';
        }
        setSaving(false);
    });

    function refresh(row) {
        const button = row.querySelector(':scope > button');
        const inputs = Array.from(row.querySelectorAll(':scope > input, :scope > label > input'));
        for (const input of inputs) input.disabled = saving;
        if (button) button.disabled = saving || inputs.every(input => input.value === input.defaultValue);
    }

    async function save(row) {
        if (saving) return;
        const status = row.querySelector(':scope > [role=status]');
        const check = row.querySelector(':scope > input[type=checkbox]');
        const data = new URLSearchParams({row: row.dataset.okrRow});
        if (check) data.set('checked', check.checked ? '1' : '0');
        else for (const field of row.querySelectorAll('input')) data.set(field.name, field.value.trim());
        const focus = document.activeElement;
        setSaving(true);
        status.textContent = 'Sparar…';
        try {
            const result = await send(data);
            if (!result.ok) {
                status.textContent = result.error;
                if (check) check.checked = check.defaultChecked;
                return;
            }
            root.dataset.revision = result.revision;
            root.querySelector(':scope > .okr-summary').outerHTML = result.summary;
            if (result.meter) row.parentElement.querySelector(':scope > .okr-result-name > .okr-meter').outerHTML = result.meter;
            if (check) check.defaultChecked = check.checked;
            else for (const field of row.querySelectorAll('input')) {
                field.defaultValue = field.value = field.value.trim();
                field.nextElementSibling.textContent = field.value.replace('.', ',');
            }
            status.textContent = 'Sparat';
        } catch {
            if (check) check.checked = check.defaultChecked;
            status.textContent = 'Kunde inte bekräfta sparningen. Ladda om sidan.';
        } finally {
            setSaving(false);
            if (row.contains(focus) && document.activeElement === document.body) focus.focus({preventScroll: true});
        }
    }

    for (const row of rows) {
        refresh(row);
        const check = row.querySelector(':scope > input[type=checkbox]');
        if (check) check.addEventListener('change', () => save(row));
        else {
            const button = row.querySelector('button');
            button.addEventListener('click', () => save(row));
            row.addEventListener('input', () => {
                row.querySelector('[role=status]').textContent = '';
                const message = root.querySelector('.okr-actions [role=status]');
                if (message) message.textContent = '';
                refresh(row);
            });
            row.addEventListener('keydown', event => {
                if (event.key === 'Enter' && event.target.matches('input')) {
                    event.preventDefault();
                    button.click();
                }
            });
        }
    }
})();
