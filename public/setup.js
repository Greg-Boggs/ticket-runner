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
    step.querySelector('.problem')?.remove();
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
