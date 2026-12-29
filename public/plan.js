// Reads a plan file into the text box, from the repository or from anywhere on this computer. Only what is in the box is saved.
const picker = document.getElementById('plan-file');
const box = document.getElementById('plan');
const undo = document.getElementById('plan-undo');
const said = document.getElementById('plan-said');
let before = '';

function fill(text) {
    box.value = text;
    // Clears the browser's complaint about an empty box.
    box.dispatchEvent(new Event('input', { bubbles: true }));
}

function use(text, name) {
    before = box.value;
    fill(text);
    undo.hidden = !before.trim() || before === text;
    said.textContent = `This is the text of ${name}. You can change it here. Nothing is saved yet.`;
}

picker.closest('.field').hidden = false;
picker.addEventListener('change', async () => {
    const [file] = picker.files;
    if (!file) {
        return;
    }
    // Picking the same file again, after a change to it, must work too.
    picker.value = '';
    let text;
    try {
        if (file.size > 4 * box.maxLength) {
            throw new RangeError();
        }
        text = new TextDecoder('utf-8', { fatal: true }).decode(await file.arrayBuffer()).replaceAll('\r\n', '\n');
        if (text.includes('\0')) {
            throw new TypeError();
        }
    } catch (error) {
        said.textContent = error instanceof RangeError ? `${file.name} is too long.` : `${file.name} is not a text file. Copy the text out of it and paste it here.`;
        return;
    }
    if (text.length > box.maxLength) {
        said.textContent = `${file.name} is too long.`;
        return;
    }
    use(text, file.name);
});
undo.addEventListener('click', () => {
    fill(before);
    undo.hidden = true;
    said.textContent = 'Your earlier text is back.';
    box.focus();
});

// Without this the page loads again with the text of the file, and what you typed is gone.
const chooser = document.getElementById('repository-file');
document.getElementById('plan-form').addEventListener('submit', async (event) => {
    if (!chooser || event.submitter !== chooser) return;
    event.preventDefault();
    const button = chooser;
    const list = document.getElementById('file');
    const problem = document.getElementById('file-problem');
    const name = list.value;
    let wrong = '';
    try {
        const reply = await fetch(`${chooser.form.action}?${new URLSearchParams({ file: name })}`);
        if (!reply.ok) {
            throw new Error();
        }
        const page = new DOMParser().parseFromString(await reply.text(), 'text/html');
        wrong = page.querySelector('.problem:not([hidden])')?.textContent ?? '';
        if (!wrong) {
            use(page.getElementById('plan').value, name);
        }
    } catch {
        wrong = 'The file could not be read. Is Ticket Runner still running?';
    }
    problem.textContent = wrong;
    problem.hidden = !wrong;
    list.ariaInvalid = wrong ? 'true' : null;
    list.setAttribute('aria-describedby', wrong ? 'file-problem file-help' : 'file-help');
    if (wrong) {
        said.textContent = '';
    }
    button.disabled = false;
    button.textContent = 'Use this file';
    (wrong ? list : button).focus();
});
