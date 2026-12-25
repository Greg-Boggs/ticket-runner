# Ticket Runner

Ticket Runner is a local web app that builds a whole software project from a plan, one ticket at a time, using AI agents.

Code decides the order of the steps. The AI only does the work inside each one. Every ticket gets its own branch, PR, test run and AI review before it merges, and the app stops for your review at the next PR, the end of the epic or the end of the project.

Status: early development. It does not run tickets yet. See the [plan](docs/plan.md), the [wireframe](docs/wireframe.html) and the [tickets](https://github.com/Greg-Boggs/ticket-runner/issues).

## Development

You need [DDEV](https://ddev.com). It is only used for development.

```sh
git clone https://github.com/Greg-Boggs/ticket-runner.git
cd ticket-runner
ddev start            # also installs the PHP packages
ddev launch           # opens the app
ddev composer check   # coding standards, static analysis and tests, the same as CI
```

`ddev composer test` runs only the tests, and `ddev composer fix` corrects the coding style.

## License

[GNU General Public License, version 3](LICENSE).

Ticket Runner is an independent project. It is not affiliated with or endorsed by the makers of T3 Code.
