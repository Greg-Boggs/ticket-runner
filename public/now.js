// Keeps the page up to date. It asks every 2 seconds, and not at all while nobody can see the page.
const now = document.getElementById('now');
const lost = document.getElementById('lost');
const said = document.getElementById('said');
let shown = null;
let timer = 0;

const state = () => now.querySelector('[data-say]')?.dataset.say;

function show(html) {
    const before = state();
    const open = [...now.querySelectorAll('details[open]')].map(details => details.id);
    const focused = now.contains(document.activeElement) ? document.activeElement.closest('[href], details, textarea, button') : null;
    const find = focused?.id ? `#${focused.id}${focused.matches('details') ? ' > summary' : ''}` : focused?.value ? `button[value="${focused.value}"]` : focused && `[href="${CSS.escape(focused.getAttribute('href'))}"]`;

    const typed = [...now.querySelectorAll('textarea')].map(({ id, value, selectionStart, selectionEnd }) => ({ id, value, selectionStart, selectionEnd }));

    now.innerHTML = html;
    for (const { id, ...was } of typed) {
        const box = document.getElementById(id);
        if (box) {
            Object.assign(box, was);
        }
    }
    for (const id of open) {
        document.getElementById(id)?.setAttribute('open', '');
    }
    if (find) {
        now.querySelector(find)?.focus({ preventScroll: true });
    }
    // Screen readers hear about a new state, and not about every small change.
    if (state() !== before) {
        said.textContent = state();
    }
}

async function check() {
    clearTimeout(timer);
    if (document.hidden) {
        return;
    }
    try {
        const answer = await fetch(now.dataset.from, { cache: 'no-store', signal: AbortSignal.timeout(10_000) });
        if (!answer.ok) {
            throw new Error(answer.statusText);
        }
        const html = await answer.text();
        if (html !== shown) {
            // The first answer is what the page already shows, unless something just changed. Showing it again does no harm.
            show(html);
            shown = html;
        }
        lost.hidden = true;
    } catch {
        lost.hidden = false;
    }
    clearTimeout(timer);
    timer = setTimeout(check, 2000);
}

document.addEventListener('visibilitychange', check);
timer = setTimeout(check, 2000);
