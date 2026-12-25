// Moves waiting tickets by dragging, and without loading the page again. The arrow buttons also work without this.
import { take, tell } from './now.js';

const now = document.getElementById('now');
const refused = document.getElementById('refused');
let dragged = null;
let isMoving = false;

const waiting = list => [...list.querySelectorAll('[data-waiting]')];

function refuse(reason) {
    refused.textContent = reason;
    refused.hidden = !reason;
}

async function move(form, before) {
    if (isMoving) {
        return;
    }
    isMoving = true;
    // Emptied first, so that the same reason twice in a row is also said twice.
    refuse('');
    const { waiting: number } = form.closest('li').dataset;
    const held = form.contains(document.activeElement);
    try {
        const answer = await fetch(form.action, { method: 'POST', body: new URLSearchParams({ before }), signal: AbortSignal.timeout(10_000) });
        const page = new DOMParser().parseFromString(await answer.text(), 'text/html');
        const fresh = page.getElementById('now');
        if (!fresh) {
            throw new Error(answer.statusText);
        }
        take(fresh.innerHTML);
        refuse(page.getElementById('refused').textContent);
        const row = now.querySelector(`[data-waiting="${number}"]`);
        if (row && answer.ok) {
            const rows = waiting(row.parentElement);
            tell(`#${number} is now ${rows.indexOf(row) + 1} of ${rows.length} waiting tickets in this epic`);
        }
        // At either end one of the buttons is off, and cannot keep the focus.
        if (held && !now.contains(document.activeElement)) {
            row?.querySelector('.move button:enabled')?.focus({ preventScroll: true });
        }
    } catch {
        refuse(`Ticket Runner did not answer, so #${number} may not have moved.`);
    } finally {
        isMoving = false;
    }
}

now.addEventListener('submit', event => {
    if (event.target.matches('.move')) {
        event.preventDefault();
        move(event.target, event.submitter.value);
    }
});

function unmark() {
    for (const row of now.querySelectorAll('.drop-before, .drop-after')) {
        row.classList.remove('drop-before', 'drop-after');
    }
}

function letGo() {
    unmark();
    dragged?.classList.remove('dragged');
    dragged = null;
}

// The row under the mouse, if the dragged one can go there.
function target(event) {
    const row = dragged && event.target.closest?.('[data-waiting]');
    return row && row.parentElement === dragged.parentElement ? row : null;
}

function isBelowMiddle(row, event) {
    const { top, height } = row.getBoundingClientRect();
    return event.clientY > top + height / 2;
}

now.addEventListener('dragstart', event => {
    if (!event.target.matches?.('.grip')) {
        return;
    }
    dragged = event.target.closest('li');
    const { left, top } = dragged.getBoundingClientRect();
    event.dataTransfer.effectAllowed = 'move';
    event.dataTransfer.setData('text/plain', `#${dragged.dataset.waiting}`);
    event.dataTransfer.setDragImage(dragged, event.clientX - left, event.clientY - top);
    dragged.classList.add('dragged');
});

now.addEventListener('dragover', event => {
    unmark();
    const row = target(event);
    if (row) {
        event.preventDefault();
        event.dataTransfer.dropEffect = 'move';
        row.classList.add(isBelowMiddle(row, event) ? 'drop-after' : 'drop-before');
    }
});

now.addEventListener('drop', event => {
    const row = target(event);
    if (!row) {
        return;
    }
    event.preventDefault();
    const rows = waiting(row.parentElement);
    const next = isBelowMiddle(row, event) ? rows[rows.indexOf(row) + 1] : row;
    const form = dragged.querySelector('.move');
    const isSamePlace = next === dragged || next === rows[rows.indexOf(dragged) + 1];
    letGo();
    if (!isSamePlace) {
        move(form, next?.dataset.waiting ?? '0');
    }
});

now.addEventListener('dragend', letGo);
document.documentElement.classList.add('drags');
