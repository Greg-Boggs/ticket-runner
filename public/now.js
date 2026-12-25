// Keeps the page up to date. It asks every 2 seconds, and not at all while nobody can see the page.
const now = document.getElementById('now');
const lost = document.getElementById('lost');
const said = document.getElementById('said');
const shown = new Map();
let timer = 0;
let turn = 0;

const state = () => now.querySelector('[data-say]')?.dataset.say;

// The page comes in parts, so a change in one does not disturb what you are doing in another.
function show(html) {
    const before = state();
    const fresh = document.createElement('template');
    fresh.innerHTML = html;
    for (const next of fresh.content.querySelectorAll('[data-part]')) {
        const name = next.dataset.part;
        const part = now.querySelector(`[data-part="${name}"]`);
        const text = next.outerHTML;
        // Replacing an open menu would close it, and replacing a row would drop it. It can wait until you are done with it.
        if (!part || shown.get(name) === text || part.querySelector('.dragged') || part.contains(document.activeElement) && document.activeElement.matches('select')) {
            continue;
        }
        shown.set(name, text);
        replace(part, next);
    }
    // Screen readers hear about a new state, and not about every small change.
    if (state() !== before) {
        said.textContent = state();
    }
}

function replace(part, next) {
    const open = [...part.querySelectorAll('details[open]')].map(details => details.id);
    const focused = part.contains(document.activeElement) ? document.activeElement.closest('[id], [href], details') : null;
    const find = !focused || !part.contains(focused) ? null
        : focused.id ? `#${focused.id}${focused.matches('details') ? ' > summary' : ''}`
        : `[href="${CSS.escape(focused.getAttribute('href'))}"]`;
    const typed = [...part.querySelectorAll('textarea')].map(({ id, value, selectionStart, selectionEnd }) => ({ id, value, selectionStart, selectionEnd }));
    const picked = [...part.querySelectorAll('select')].filter(menu => !menu.selectedOptions[0]?.defaultSelected).map(({ id, value }) => ({ id, value }));

    part.replaceWith(next);
    for (const { id, ...was } of [...typed, ...picked]) {
        const box = document.getElementById(id);
        if (box) {
            Object.assign(box, was);
        }
    }
    say();
    for (const id of open) {
        document.getElementById(id)?.setAttribute('open', '');
    }
    if (find) {
        next.querySelector(find)?.focus({ preventScroll: true });
    }
}

// The server wrote what the button and the sentence say for each choice, and what they say once you type notes.
function say() {
    const go = document.getElementById('go');
    if (!go) {
        return;
    }
    const says = document.getElementById('says');
    const menu = document.getElementById('until');
    const notes = document.getElementById('notes');
    const isBack = Boolean(notes?.form && notes.value.trim());
    // Before the first Go, what it does also depends on the step to start with.
    const start = document.getElementById('start');
    const step = start?.selectedOptions[0];
    let stopCount = 0;
    if (menu) {
        for (const option of menu.options) {
            option.hidden = option.disabled = Boolean(step && !step.hasAttribute(`data-${option.value}`));
            stopCount += Number(!option.disabled);
        }
        if (!menu.selectedOptions[0] || menu.selectedOptions[0].disabled) {
            const options = [...menu.options].filter(option => !option.disabled);
            menu.value = (options.find(option => option.defaultSelected) ?? options[0]).value;
        }
    }
    const words = isBack ? notes.dataset : menu?.selectedOptions[0]?.dataset ?? { button: go.dataset.button, says: says.dataset.says };
    if (isBack !== (go.value === 'back')) {
        said.textContent = `The button now says: ${words.button}`;
    }
    go.textContent = !isBack && step ? step.dataset.button : words.button;
    go.value = isBack ? 'back' : go.dataset.action;
    go.disabled = !isBack && 'off' in go.dataset;
    says.textContent = !isBack && step ? step.getAttribute(`data-${menu.value}`) : words.says;
    // Where it stops is then fixed, and the sentence says it.
    for (const other of document.querySelectorAll('.until, #change')) {
        other.hidden = isBack || (other.id === 'stop-options' && stopCount < 2);
    }
}

// Shows an answer to something you did. A question that was already on its way would bring back how it was before.
export function take(html) {
    ++turn;
    show(html);
}

export function tell(text) {
    said.textContent = text;
}

async function check() {
    clearTimeout(timer);
    const mine = turn;
    if (document.hidden) {
        return;
    }
    try {
        const answer = await fetch(now.dataset.from, { cache: 'no-store', signal: AbortSignal.timeout(10_000) });
        if (!answer.ok) {
            throw new Error(answer.statusText);
        }
        const html = await answer.text();
        if (mine === turn) {
            show(html);
        }
        lost.hidden = true;
    } catch {
        lost.hidden = false;
    }
    clearTimeout(timer);
    timer = setTimeout(check, 2000);
}

now.addEventListener('change', say);
now.addEventListener('input', say);
document.addEventListener('visibilitychange', check);
// A browser can bring back an earlier choice when you reload.
say();
timer = setTimeout(check, 2000);
