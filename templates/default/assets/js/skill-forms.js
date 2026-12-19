document.querySelectorAll('form[data-wiki-skill]').forEach(form => {
    form.addEventListener('submit', async event => {
        event.preventDefault();
        const button = form.querySelector('button');
        const status = form.querySelector('[role=status]');
        if (button.disabled) return;
        button.disabled = true;
        status.textContent = 'Sparar…';
        try {
            const response = await fetch(form.action, {method:'POST', body:new FormData(form)});
            const result = await response.json();
            if (!response.ok || !result.edit) {
                status.textContent = result.error || 'Kunde inte spara skillen.';
                return;
            }
            if (!document.getElementById('readySkills')) {
                location.assign('/admin/?tab=skills');
                return;
            }
            form.reset();
            const link = document.createElement('a');
            link.href = result.edit;
            link.target = '_blank';
            link.rel = 'noopener';
            link.textContent = 'Redigera artikeln';
            status.replaceChildren('Skapade ' + result.id + '. ', link);
            form.dispatchEvent(new CustomEvent('skill-created'));
        } catch {
            status.textContent = 'Kunde inte bekräfta sparningen. Ladda om sidan och kontrollera listan.';
        } finally {
            button.disabled = false;
        }
    });
});
