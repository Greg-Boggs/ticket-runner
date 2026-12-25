// Reads a plan file into the text box. The file stays on this computer, and only what is in the box is saved.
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
    before = box.value;
    fill(text);
    undo.hidden = !before.trim() || before === text;
    said.textContent = `This is the text of ${file.name}. You can change it here. Nothing is saved yet.`;
});
undo.addEventListener('click', () => {
    fill(before);
    undo.hidden = true;
    said.textContent = 'Your earlier text is back.';
    box.focus();
});
