# Ticket Runner

Ticket Runner is a local web app that builds a whole software project from a plan, one ticket at a time, using AI agents.

Code decides the order of the steps. The AI only does the work inside each one. Every ticket gets its own branch, PR, test run and AI review before it merges, and the app stops for your review at the next PR, the end of the epic or the end of the project.

Status: early development. It can write a project's docs, epics and tickets from your plan, or start at a later step if some of that is done already. It then works through them, or through tickets you choose, one at a time, from issue to merged PR. You start and pause it from your browser. See the [plan](docs/plan.md), the [wireframe](docs/wireframe.html) and the [tickets](https://github.com/Greg-Boggs/ticket-runner/issues).

## Install

You need Linux on an x86_64 computer, [T3 Code](https://t3.codes) and the [GitHub command](https://cli.github.com), signed in. You do not need PHP or administrator rights.

```sh
curl -fsSL https://raw.githubusercontent.com/Greg-Boggs/ticket-runner/main/install.sh | sh
ticket-runner
```

It checks the download and puts one program in `~/.local/bin`. Then `ticket-runner` prints the address to open in your browser. If something is missing or not signed in, the page says so.

To start it each time you log in, or to stop doing that:

```sh
ticket-runner autostart on
ticket-runner autostart off
```

To update, press Pause and wait for the current step, stop the app, and run:

```sh
ticket-runner update
```

An update keeps everything: your projects, the queue, prompts and history. If your data has to be upgraded, the app first saves a copy next to it, as `ticket-runner.sqlite.before-…`. If anything goes wrong, you keep the version you had.

To remove it, stop it first. Your projects and settings stay in `~/.local/share/ticket-runner`, unless you add `--data` at the end.

```sh
curl -fsSL https://raw.githubusercontent.com/Greg-Boggs/ticket-runner/main/install.sh | sh -s -- --uninstall
```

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

### Trying a real ticket

This runs outside DDEV, because it needs your own `t3` and `gh` sign-ins. You need PHP 8.5 with the `pcntl` extension, which PHP on Linux and macOS usually has, T3 Code running, and the repository added to it as a project. The agent works with the permissions T3 gives it, so use a repository made for testing.

```sh
php bin/console serve
```

It prints an address that only your own computer can open. There you can add a project, choose its tickets, choose an agent for each step, press Go, watch the queue and decide on stuck tickets. Tickets are only worked on while it is running. You can close the browser. If you stop it with Ctrl+C in the middle of a ticket, it carries on from there the next time. If you run it twice, the second one only prints the address of the first.

The same work can be started without the browser, while `serve` is not running:

```sh
php bin/console project:add "My test" owner/name /path/to/folder your-github-account
php bin/console step:agent 1 build <agent> <model> --option effort=low
php bin/console step:agent 1 review <agent> <model>
php bin/console ticket:run 1 <issue number>
php bin/console ticket:run 1 <issue number> --merge   # once you have looked at the PR
php bin/console queue:run 1                          # all the tickets you chose, stopping at each PR
```

### Making a release

Push a version tag. GitHub Actions then builds the single program for Linux, tries it on a system without PHP, and publishes it with its checksum and licenses. A version with a dash is marked as a test version.

```sh
git tag v0.1.0
git push origin v0.1.0
```

To build and try the program on your own computer, you need Docker, about 15 minutes, and your changes committed:

```sh
packaging/build.sh 0.1.0 dist
packaging/smoke-test.sh dist/ticket-runner-linux-x86_64 0.1.0
```

## License

[GNU General Public License, version 3](LICENSE).

Ticket Runner is an independent project. It is not affiliated with or endorsed by the makers of T3 Code.
