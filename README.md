# Ticket Runner

Ticket Runner is a local web app that builds a whole software project from a plan, one ticket at a time, using AI agents.

Code decides the order of the steps. The AI only does the work inside each one. Every ticket gets its own branch, PR, test run and AI review before it merges, and the app stops for your review at the next PR, the end of the epic or the end of the project.

Status: early development. It can work through the tickets you choose, one at a time, from issue to merged PR. You start it from the command line for now. See the [plan](docs/plan.md), the [wireframe](docs/wireframe.html) and the [tickets](https://github.com/Greg-Boggs/ticket-runner/issues).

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

This runs outside DDEV, because it needs your own `t3` and `gh` sign-ins. You need PHP 8.5, T3 Code running, and the repository added to it as a project. The agent works with the permissions T3 gives it, so use a repository made for testing.

```sh
php bin/console project:add "My test" owner/name /path/to/folder your-github-account
php bin/console step:agent 1 build <agent> <model> --option effort=low
php bin/console step:agent 1 review <agent> <model>
php bin/console ticket:run 1 <issue number>
php bin/console ticket:run 1 <issue number> --merge   # once you have looked at the PR
php bin/console queue:run 1                          # all the tickets you chose, stopping at each PR
```

To add a project, choose its tickets, watch the queue and decide on stuck tickets in your browser, run `php bin/console serve` in another terminal and open the address it prints. Only your own computer can open it.

## License

[GNU General Public License, version 3](LICENSE).

Ticket Runner is an independent project. It is not affiliated with or endorsed by the makers of T3 Code.
