// Keeps notes that you have not sent, also if you leave the page or load it again.
import './now.js';

const now = document.getElementById('now');
const key = () => `notes-${document.getElementById('notes').dataset.project}`;
const here = new URL(location);

function restore() {
    const notes = document.getElementById('notes');
    if (notes && !notes.value && sessionStorage.getItem(key())) {
        notes.value = sessionStorage.getItem(key());
        notes.dispatchEvent(new Event('input', { bubbles: true }));
    }
}

if (here.searchParams.has('sent')) {
    // A browser can put the text back by itself, and it is not unsent any more.
    const notes = document.getElementById('notes');
    if (notes) {
        sessionStorage.removeItem(key());
        notes.value = '';
        notes.dispatchEvent(new Event('input', { bubbles: true }));
    }
}
// Loading the page again must not say it again.
history.replaceState(null, '', here.pathname);
now.addEventListener('input', ({ target }) => {
    if (target.id === 'notes') {
        sessionStorage.setItem(key(), target.value);
    }
});
restore();
