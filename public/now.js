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

// The server wrote what the button and the sentence say for each choice.
function say() {
    const pick = document.getElementById('until')?.selectedOptions[0];
    if (pick) {
        document.getElementById('go').textContent = pick.dataset.button;
        document.getElementById('says').textContent = pick.dataset.says;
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
document.addEventListener('visibilitychange', check);
// A browser can bring back an earlier choice when you reload.
say();
timer = setTimeout(check, 2000);
