# Working on Ticket Runner

Read [docs/plan.md](docs/plan.md) before starting a ticket, and [docs/stage-1-findings.md](docs/stage-1-findings.md) before touching anything that calls `t3` or `gh`.

- One branch and one PR per ticket. Put `Closes #N` in the PR.
- Run tools through DDEV. `ddev composer check` runs everything that CI runs, and must pass before you push.
- The app decides what happens next, never an agent. Check an agent's claims on GitHub.
- Only one module may run `t3`, and only one may run `gh`. Tests use fake versions of both.
- Do not hard-code an agent, model or effort level. They are the user's choice for each step.
- This repository is public. Keep local paths, account names and other projects out of it.
- Symfony 8.2 configures each component at its own root key, not under `framework:`. Prefer attributes to configuration files. There is no JavaScript build step.
