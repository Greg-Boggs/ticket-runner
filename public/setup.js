// Keeps the three menus of a step in line with each other. What is offered comes from the server.
const form = document.getElementById('setup');
const said = document.getElementById('said');
// Twig writes an empty list where there are no agents.
const agents = JSON.parse(form.dataset.agents);
const steps = [...form.querySelectorAll('.step')];
const parts = step => ['agent', 'model', 'effort'].map(name => step.querySelector(`[name$="[${name}]"]`));

function fill(menu, options, value) {
    menu.replaceChildren(...options);
    menu.value = value;
    // Something that is not offered was asked for, so take the first.
    if (menu.selectedIndex < 0) {
        menu.selectedIndex = 0;
    }
}

function group(label, models) {
    const element = document.createElement('optgroup');
    element.label = label;
    element.append(...models.map(([id, { name }]) => new Option(name, id)));
    return element;
}

function showModels(step, wanted) {
    const [agent, model] = parts(step);
    const offer = agents[agent.value];
    const models = Object.entries(offer?.models ?? {});
    const groups = [group('Current models', models.filter(([, { isOlder }]) => !isOlder)), group('Older models', models.filter(([, { isOlder }]) => isOlder))];
    fill(model, groups.filter(element => element.children.length), wanted ?? offer?.first);
    model.closest('.field').hidden = !offer;
}

function showEfforts(step, wanted) {
    const [agent, model, effort] = parts(step);
    const efforts = agents[agent.value]?.models[model.value]?.efforts ?? [];
    fill(effort, [new Option('The model’s default', ''), ...efforts.map(id => new Option(id[0].toUpperCase() + id.slice(1), id))], wanted ?? '');
    effort.closest('.field').hidden = !efforts.length;
}

// A complaint is about what was chosen before.
function settle(step) {
    step.querySelector('[data-about-agent]')?.remove();
    for (const menu of parts(step)) {
        menu.removeAttribute('aria-invalid');
    }
}

function copy(from) {
    const [agent, model, effort] = parts(from).map(menu => menu.value);
    for (const step of steps) {
        if (step === from) {
            continue;
        }
        settle(step);
        // The steps that carry on follow the one that builds, which has the same choice now.
        parts(step)[0].value = step.dataset.carriesOn === 'yes' ? '' : agent;
        showModels(step, model);
        showEfforts(step, effort);
    }
    if (from.dataset.carriesOn === 'yes') {
        parts(from)[0].value = '';
        showModels(from);
        showEfforts(from);
    }
    said.textContent = 'Every step has this choice now. Save to keep it.';
}

function showCopyButtons() {
    for (const step of steps) {
        step.querySelector('[data-copy]').hidden = !parts(step)[0].value;
    }
}

if (Object.keys(agents).length) {
    form.addEventListener('change', event => {
        const step = event.target.closest('.step');
        const [agent, model, effort] = parts(step);
        if (![agent, model, effort].includes(event.target)) {
            return;
        }
        if (event.target === agent) {
            showModels(step);
        }
        if (event.target !== effort) {
            // The same effort, if the new model has it too.
            showEfforts(step, effort.value);
        }
        settle(step);
        said.textContent = '';
        showCopyButtons();
    });
    form.addEventListener('click', event => {
        const button = event.target.closest('[data-copy]');
        if (button) {
            const step = button.closest('.step');
            copy(step);
            showCopyButtons();
            if (button.hidden) {
                parts(step)[0].focus();
            }
        }
    });
    showCopyButtons();
}

function put(text, box, from, to) {
    box.setRangeText(text, from, to, 'end');
    box.focus();
    box.dispatchEvent(new Event('input', { bubbles: true }));
}

async function preview(button, box, place) {
    button.disabled = true;
    place.textContent = 'Asking GitHub about the ticket…';
    try {
        const answer = await fetch(form.dataset.preview, { method: 'POST', body: new URLSearchParams({ step: button.dataset.try, prompt: box.value }), signal: AbortSignal.timeout(60_000) });
        const { ticket, text, notes, problem } = await answer.json();
        if (problem) {
            place.replaceChildren(line(problem, 'problem'));
            return;
        }
        const message = document.createElement('pre');
        message.textContent = text;
        // It can be too long to see at once, and a keyboard can only scroll what it can reach.
        message.tabIndex = 0;
        place.replaceChildren(line(`This is what the agent would get for #${ticket}:`), ...notes.map(note => line(note, 'dim')), message);
    } catch {
        place.replaceChildren(line('Ticket Runner did not answer. Try again.', 'problem'));
    } finally {
        button.disabled = false;
        // A button that is off loses the focus.
        if (document.activeElement === document.body) {
            button.focus();
        }
    }
}

function line(text, name = '') {
    const element = document.createElement('p');
    element.className = name;
    element.textContent = text;
    return element;
}

for (const hidden of form.querySelectorAll('.insert, [data-scripted]')) {
    hidden.hidden = false;
}

form.addEventListener('click', event => {
    const button = event.target.closest('[data-insert], [data-try], [data-original]');
    if (!button) {
        return;
    }
    const step = button.closest('.step');
    const box = step.querySelector('.prompt');
    if (button.dataset.insert) {
        put(button.dataset.insert, box, box.selectionStart, box.selectionEnd);
    } else if (button.dataset.try) {
        preview(button, box, step.querySelector('.preview'));
    } else {
        put(button.dataset.original, box, 0, box.value.length);
    }
});

// The complaint and the preview are about the text as it was.
form.addEventListener('input', event => {
    if (event.target.matches('.prompt')) {
        document.getElementById(`${event.target.id}-problem`)?.remove();
        event.target.removeAttribute('aria-invalid');
        event.target.closest('.step').querySelector('.preview').replaceChildren();
    }
});

// The browser cannot point at a field that is folded away.
form.addEventListener('invalid', event => event.target.closest('details')?.setAttribute('open', ''), true);
