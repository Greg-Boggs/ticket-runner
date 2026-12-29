// Small helpers for forms. Every form also works without them.

for (const button of document.querySelectorAll('[data-tick-all]')) {
    button.hidden = false;
    button.addEventListener('click', () => {
        for (const box of button.closest('fieldset').querySelectorAll('input[type=checkbox]:enabled')) {
            box.checked = true;
        }
    });
}

// The checks take a few seconds. A second click must not send the form twice.
for (const form of document.querySelectorAll('form')) {
    const button = form.querySelector('[type=submit]');
    if (!button) {
        continue;
    }
    const labels = new Map([...form.querySelectorAll('[type=submit]')].map((submit) => [submit, submit.textContent]));
    form.addEventListener('submit', (event) => {
        const submitted = event.submitter ?? button;
        submitted.disabled = true;
        submitted.textContent = submitted.dataset.busy;
    });
    // Going back can show the page exactly as it was left.
    addEventListener('pageshow', () => {
        for (const [submit, label] of labels) {
            submit.disabled = false;
            submit.textContent = label;
        }
    });
}
