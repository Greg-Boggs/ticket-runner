# Ticket Runner plan

Status: draft, 2026-12-24. The risky parts have been [tested](stage-1-findings.md), and the app is being built. "Ticket Runner" is a working name. The clickable wireframe is [wireframe.html](wireframe.html).

## What it is

Ticket Runner is a web app that runs on your own computer. You give it a project plan. It works through the same steps every time until the project is built, and it stops for your review where you tell it to: at the next PR, at the end of the epic, or at the end of the project.

The app decides what happens next. The LLM never does. An agent gets one job, does it, returns a result in a fixed format, and is finished. Ordinary code reads that result and picks the next step.

## The workflow

| Step | Who does it | Ends when |
|---|---|---|
| 1. Plan and research | You and an agent, in a normal T3 chat | You paste or pick the plan in the app |
| 2. Write the docs | Agent | The docs PR has passed its tests and AI review |
| 3. Create epics | Agent writes them, app makes the issues | The epics exist as GitHub issues with the label `epic` |
| 4. Create tickets, one job per epic | Agent writes them, app makes the issues | Every epic has its tickets |
| 5. Do the ticket and open a PR | Agent | One branch and one PR exist |
| 6. Wait for GitHub tests | App | Tests pass. If they fail, an agent fixes them and the app waits again |
| 7. Review the PR | Agent, one review per PR | The review is posted on the PR |
| 8. Fix the review | Agent | Every finding is fixed or answered, and tests pass again |
| **PR is ready for review** | **You**, if you chose this stop | You merge it with Go, or send changes back |
| 9. Merge | App | The PR is on `main` and the ticket is closed |
| **Epic is complete** | **You**, if you chose this stop | You start the next epic with Go, or send changes back |
| 10. Report | App, with a summary written by an agent | Every PR in the project is merged |

Rules that never change:

- One branch per ticket, and one PR per branch.
- Tests run on every PR, and again after every push.
- One AI review per PR. Fixes are not reviewed a second time.
- You choose how often you review: every PR, every epic, or once at the end.
- Tickets run one at a time.

If you stop at each PR, you review before it merges. If you stop at the epic or the project, PRs merge on their own once tests and the AI review are done, so your review happens after the code is in. If you reject something then, the app creates new tickets to change it. It does not undo merges.

## The Go button

One button sits at the top of every screen. Its label says what it will do next, and the menu beside it says when it will stop. A sentence underneath spells out both.

For work that opens a PR, the menu offers three stopping points:

| Go until | What it means | Who merges |
|---|---|---|
| The PR is ready for review | The AI has reviewed the PR, its findings are dealt with, and tests pass | You |
| The epic is complete | Every PR in the epic is merged | The app |
| The project is complete | Every PR in every epic is merged | The app |

Create epics stops when the epic issues exist on GitHub. Create tickets can stop after the next epic gets its tickets or after all epics get their tickets. Both leave building for the next Go. Writing the report stops when the summary is ready.

The label changes with the project:

| Where the project is | The button says |
|---|---|
| Nothing has started yet | Go. A menu beside it has the step to start with |
| The docs are started, but not done | Write the docs |
| Docs PR is ready for review | Merge docs, create epics |
| The docs are done and there are no epics | Create epics |
| Epics still need tickets | Create tickets |
| Building | Pause. You can also change the stopping point while it runs |
| Paused | Carry on with #289 |
| No agent chosen, or a chosen model is gone | Choose agents first, or Choose another agent first (off) |
| A ticket is stuck | Decide on 1 ticket first (off until you have) |
| PR is ready for review | Merge PR #351, start #290 |
| Epic is complete | Start epic 4 |
| No ticket is free to start | Look again. It asks GitHub whether the blockers are closed yet |
| Every ticket is merged or skipped, and the report has no summary | Write the report |
| Project is complete | All done (off) |
| Any review, once you type notes | Send my changes back |

A project does not have to start at the beginning. Before the first Go, you choose the step that it starts with:

| Start with | What has to be there already |
|---|---|
| Write the docs | Your plan. Without one, Go takes you to the page where you add it |
| Create the epics | The docs, on the main branch |
| Create the tickets | The epics, as open issues with the label `epic`. Every one without any sub-issues gets tickets |
| Build tickets | The tickets, as sub-issues of the epics. Go takes you to the page where you choose them |
| Write the report | Everything |

The app cannot tell how far a project is, so the menu begins at the first step. If you start with the epics, the tickets or the report, the app makes one issue for the chats of the steps that are about the whole project, and closes it at once.

A new project starts on "the PR is ready for review", so the first stop is the docs PR. Once planning is complete, the default for building is "the epic is complete".

Changing the menu can change the label too. If you stop at the epic, nothing outside that epic starts, so the button does not offer it.

Three rules sit behind the button:

- **A stuck ticket never counts as complete.** The app stops and asks, and starts nothing else. The epic is complete once each stuck ticket is merged or you skip it.
- **The order never changes.** Go can run through several steps in one press, but docs always come before epics, epics before tickets, and tickets before code.
- **The server decides what Go means.** The page sends the state it was showing. If the project has moved on since, the app refuses and refreshes the page, so a stale tab or a double click cannot merge the wrong thing.

If GitHub, Git or T3 cannot be reached, the app tries again every 30 seconds. After 10 tries it stops and shows you the error.

## The screens

The wireframe shows all three. The line at the top lets you jump to any point in a project.

### Setup

You choose the repository when you add the project. Next you choose the plan from the text files in the repository, pick another file or paste it, on a page of its own, so that you can do it while T3 is not running. The Setup page has the list of steps. Open a step to edit its prompt in a text box and set its time limit.

**You choose the agent for each step, on this screen.** Each step has three menus: agent, model and effort. The list of steps shows every choice at a glance, and one button copies a choice to every step. The menus offer what your T3 has available, so nothing is hard-coded to Claude or Codex. Model names come from a file T3 keeps. The app asks T3 about each one, shows only those that you have, and asks again once a day or when you say so. T3 itself checks each choice before it is saved. If T3 stops offering a model that you chose, Setup says so and Go stays off until you pick another. You can change a choice while the queue runs, and it applies from the next job. The steps that fix tests, the review or a merge conflict carry on in the chat that built the ticket, so they start as "same as Do the ticket". They can also use another agent, which then reads the same chat.

Every step starts with a working prompt. Words in square brackets, such as `[ticket]` or `[test log]`, are filled in when the app sends it. Buttons below the text box insert them, so you never have to remember their names. A name that the app does not know cannot be saved. A preview shows the exact text the agent will get, filled in with a real ticket. It says so if it had to make something up, such as review findings when no ticket has any. You can always restore the original prompt.

Two short messages cannot be edited: the one that asks an agent to carry on with a build that stopped halfway, and the one that goes along with your note when there is nothing else to fix. The app also adds where the branch is now, your note, and the format of the answer.

Your setup is saved as a template: the agents, prompts and time limits, but nothing that belongs to one project. A new project starts with a copy of the last one you saved, so changing one project never changes another. If a prompt names the repository, the template says `[repository]` instead. A prompt that names your GitHub account, or has a token in it, is left out, and Setup tells you.

If the epics and tickets already exist on GitHub, you choose "Build tickets" as the step to start with, tick the tickets, and skip steps 2 to 4. Go then says "Start epic 1".

### Queue

```
my-shop                                    [Pause] until [the epic is complete]
Epic 3 of 8: Checkout                5 of 12 tickets done

done     #288  Add a shopping cart          merged, PR #351
running  #289  Retry failed payments         fixing tests, try 2 of 3
waiting  #291  Fix Safari checkout
waiting  #290  Add order history
waiting  #287  Email a receipt        blocked by #289
```

- Above the list it says how many open tickets are in the runner and how many are on GitHub, not counting epics. Open tickets that are only on GitHub are listed with links. The app asks GitHub about once a minute while the page is open.
- Only one ticket is ever shown as running. If several have started, such as after you try stuck ones again, the others say "queued" and which ticket they carry on after.
- Click a ticket to see its history: each job with its agent, the exact prompt, the result and how long it took, and links to the T3 thread and the PR. The app keeps this itself, so it is still there after the worktree is gone.
- Drag waiting tickets to reorder them within their epic, or use the arrow buttons beside them. Tickets that have started or are over stay where they are. A move that would put a ticket ahead of one that blocks it is refused, and the page says why.
- **Pause** lets the current step finish. To stop an agent mid-step, open its chat and stop it there. The installed `t3 thread` command has no way to interrupt one.
- A stuck ticket offers three choices: try again with a note, skip it, or mark it as done by hand.

### Review

This page fills in when Go reaches its stopping point. It covers one PR, one epic or the whole project, depending on what you chose. It shows what changed, how to try it yourself, links to the PRs, any review findings the agent chose not to fix, and any tickets that were skipped. It also says whether the tests passed on the exact commit under review, which is the head of `main` for an epic or the project. Before the first stop it says that there is nothing to review.

A text box at the bottom asks for changes. Leave it empty and Go carries on. Type in it and Go sends your notes back. For a PR, the agent fixes that same PR and reruns the tests. No other ticket starts, and nothing merges until you press Go. For an epic or the project, your notes become new tickets. If you write a list, each line that starts with `- ` becomes its own ticket. The next epic does not start. Then it stops for you again. Notes that you have not sent stay in the box, also if you load the page again.

## How it is built

```
Browser  <->  Ticket Runner  ->  t3 thread ...  ->  Claude or Codex
              (PHP, SQLite)  ->  gh ...         ->  GitHub
```

**One installable PHP app.** The installer is a single program with PHP built in, so nobody needs PHP, Composer or DDEV on their computer. You install it once and run `ticket-runner`. That starts two processes on your computer: a small web server for the screens, and the runner that works through the queue. The app runs directly on your computer because it needs your `t3` and `gh` commands and their sign-ins. Closing the browser does not stop the queue.

**DDEV is for development only.** We use it to build the screens and run the automated tests, with stand-ins for `t3` and `gh`. Trying a real ticket during development means running the app outside DDEV, the same way an installed copy runs.

**Symfony, kept small.** It has a command runner, a process launcher and Twig. The page is Twig plus a little JavaScript that checks for updates every 2 seconds. There is no JavaScript build step.

**SQLite for storage.** It is one file in your home folder, so there is no database server to install.

**T3 runs the agents.** The app starts each one with `t3 thread start`. That command already creates the worktree and branch, picks the model, takes a prompt, and requires a result in a set format. Every agent is an ordinary T3 thread you can open and type in.

**We do not use T3 Workflows.** Earlier I recommended that beta feature as the engine. The runner can run the loop itself. That avoids two open T3 bugs, [#46525](https://github.com/pingdotgg/t3code/issues/46525) with usage limits and [#64464](https://github.com/pingdotgg/t3code/issues/64464) with server crashes. It also limits our dependence on T3 to a few commands.

**All T3 calls live in one module.** T3 ships stable releases about once a week. If a command changes, we fix one file. The same module could later call `claude -p` or `codex exec` directly if T3 ever stops fitting.

**GitHub holds the real state of the work.** Epics are issues labelled `epic`. Tickets are sub-issues of their epic. "Blocked by" uses GitHub's own issue dependencies. The SQLite file holds only what GitHub cannot: queue order, prompts, attempts and history.

## Writing the docs

The app makes one GitHub issue for the docs and runs it like any other ticket: one branch, one PR, its tests, an AI review, and your notes. Three things are different.

- The agent and the reviewer get your whole plan.
- The PR may only change documentation. That is everything in `docs/`, Markdown and similar files anywhere, and files such as `LICENSE`. The app looks at the list of changed files each time there is a new commit.
- The PR may go on without tests, because a new repository has none. The review page says that no tests ran.

The repository needs at least one commit, because there is nothing to branch from without one.

## Creating the epics

One agent reads the docs on `main` and returns the epics. It creates nothing itself. The app saves its answer, then makes one issue at a time, with the label `epic`, in build order. Each issue has a hidden mark in its text, so if the app stops halfway, it finds the issues that are there and makes only the rest.

The job belongs to the ticket for the docs, so its chat is on that ticket's page. If the agent fails or finds nothing to build, the project stops and says so. Go then starts a new agent.

## Creating the tickets

This happens for one epic after the other, before any code is written, and in the same way: an agent answers, and the app makes the issues. The agent gets the text of the epic as it is on GitHub now, the tickets that the earlier epics have, and the operating system and commands of this computer, so that it asks only for what can be checked here.

The app checks the answer before it makes anything:

- Every ticket has acceptance criteria.
- A ticket waits only for tickets that come before it, in this epic or an earlier one. So they can never block each other in a circle.
- There is at least one ticket. If an epic needs none, close it on GitHub, and the app passes over it.

If anything is wrong, the project stops and says what. Each ticket becomes a sub-issue of its epic, and blockers become GitHub's own issue dependencies.

## The report

Once every ticket is merged or skipped, the review page is the report. The app counts the epics, PRs and skipped tickets from its own records, and lists what was skipped or left undone and which review findings were turned down, each with the reason.

An agent then adds a short summary of what was built, how to use it and what is weak. It looks at the code, and does not only repeat what the other agents said. The report does not wait for it. If the summary fails, the page says why, and Go has another agent try.

## What happens to a ticket

| State | The app does | Next |
|---|---|---|
| Waiting | Checks that every blocker is closed | Building |
| Building | Starts an agent in a new worktree from the latest `main` | Testing, once the app confirms on GitHub that the PR exists |
| Testing | Waits for every check on the PR's latest commit | Reviewing if this is the first pass. Ready for you or merging if the review is already done. Fixing tests if any check fails |
| Fixing tests | Sends the failing logs to the thread that built the ticket | Testing |
| Reviewing | Starts a new agent that has not seen the build, on a different model by default | Ready for you or merging if there are no findings. Fixing review if there are |
| Fixing review | Sends the findings to the thread that built the ticket | Testing |
| Ready for you | Stops, if you chose to review each PR | Merging, or fixing review with your notes |
| Merging | Merges only the exact commit that passed the tests | Done. Fixing a conflict if GitHub refuses |
| Fixing a conflict | Asks the building thread to bring in `main` and resolve it | Testing |
| Stuck | Labels the issue `needs-human` and shows it to you | Whatever you choose |

### What each agent must return

| Step | Result |
|---|---|
| Create epics | The title and text of each epic, in build order |
| Create tickets | For each ticket: title, text, acceptance criteria, and which earlier tickets it waits for |
| Write the docs, build | PR number, short summary, how to try it, anything left undone |
| Fix tests | Fixed, or not caused by this PR, with a reason |
| Review | List of findings, each with severity, file, and what is wrong. May be empty |
| Report | The summary |
| Fix review | For each finding: fixed, or not fixed with a reason |

The app does not take an agent's word for it. After each step it checks GitHub for the PR, the commit, the test results and the merge.

### When a ticket gets stuck

- Tests still fail after 3 fix attempts. The count covers the whole ticket.
- The same conflict comes back after 2 attempts.
- An agent runs past its time limit, 2 hours by default.
- An agent asks a question.
- An agent says the test failure is not caused by its PR.
- The PR has no tests at all, unless the project is set to allow that or the PR is for the docs.
- The PR for the docs changes a file that is not documentation. The app names the files.

**A stuck ticket stops the whole queue.** There is one track of work, so nothing else starts, no other ticket carries on, and no epics or tickets are written until you have decided on it. Otherwise open PRs would pile up, and tickets that fail for the same reason would each use up your limit. After you decide, press Go to carry on. If several tickets are stuck, decide on all of them first.

You have three choices for a stuck ticket:

- **Try again**, with a note if you like. The ticket goes back to where it got stuck, and the note is part of the next prompt. A build carries on in the same chat, so nothing is lost and a note also answers a question. If the ticket got stuck where no agent works, such as on missing tests, the note goes to the agent that built it.
- **Skip it.** Tickets that depend on it stay blocked, because its issue is still open.
- **Mark it as done by hand.** This closes the issue, so tickets that depend on it can start.

### What runs next

If no ticket is stuck, the queue first finishes any ticket that was already started. After that it takes the first ticket, epic by epic, whose blockers are all closed on GitHub. It looks from the top again after each ticket, so a blocked ticket is only skipped until its blockers are closed. If tickets are left and none can start, the queue stops and says what blocks each one, including tickets that block each other in a circle.

When every ticket of an epic is merged, the app closes the epic on GitHub too. If you stop at the end of each epic, it waits until you press Go after the review, because your notes become new tickets in that epic. An epic stays open while any of its issues is open, such as a skipped ticket.

Two agents never work at the same time. An agent that ran past its time limit may still be going, and T3 has no command to stop it, so nothing else starts until it is done or you stop it in its chat.

## Problems the design has to handle

**Restarts.** The app saves its state before and after every action. On startup it compares that with GitHub and T3 before doing anything. If a PR already exists for a ticket's branch, it uses that PR. If a merge already happened, it moves on.

Each ticket has a fixed branch name, such as `ticket/289`. T3 refuses to start a thread on a branch that already exists, so a crash cannot start the same ticket twice. The thread title includes the job number, so a thread that started just before a crash can be found again.

T3 resumes interrupted threads by itself. The app therefore watches a running thread after a restart and never sends it a second message. T3 has no command that returns a finished thread's structured result, so if the app missed it, it asks that thread to submit it again.

**Usage limits.** When an agent hits a limit, its run ends as failed, and T3 starts it again on the same thread shortly after the limit resets. **T3 only does this if "Resume after usage limits" is on in its settings, and it is off by default.** The app waits for the thread. It does not count as a failed attempt, the wait does not use up the step's time limit, and the app never starts a second agent while the first might still wake up. If the thread has not carried on 30 minutes after the reset, the ticket is stuck. Codex says when its limit resets. Claude does not, so the app then allows for 5 hours, the length of a session's limit.

**Merge safety.** GitHub does not offer branch protection for private repositories on its free plan, so it may not block a bad merge. The app has to. It tells GitHub the exact commit it expects, and GitHub refuses if anything has been pushed since.

**More than one GitHub account.** You can be signed in to `gh` with several. Each project stores which account to use, so work never lands under the wrong one.

**Bad tickets.** A ticket can ask for something that this computer cannot check, such as a macOS-only feature on a Linux machine. It can never finish. The prompt that creates tickets must require criteria that can be tested here. For existing tickets, the app shows you the list before you press Go so you can remove ones like this.

**Leftover worktrees.** Each ticket creates one, and they pile up. The app deletes a worktree after its ticket merges. It only touches worktrees it created, and never one with unsaved changes.

**Security.** The app can start agents with full access to your computer. It listens only on `127.0.0.1`, and it refuses any form that the browser says came from another website, so none of them can press Go for you. It runs only the issues you select. Anyone can write an issue on a public repository, and agents read issue text as instructions.

## First version

In:

- Everything above, for one project at a time, on this computer.
- GitHub only.
- Claude and Codex, through T3.

Out:

- Running tickets in parallel.
- A phone version.
- Other users or accounts beyond yours.
- Undoing merged work.
- Jira, Linear or ZenHub tickets.

## Build order

Each stage is a candidate epic, and each one leaves you with something you can use.

1. **Prove the risky parts.** Run one real ticket through T3 and `gh` with throwaway PHP scripts.
2. **Run one ticket.** The app takes a single ticket from Waiting to Done, with a bare status page. Restarting the app halfway through must not lose or repeat work.
3. **Run a queue.** Epics, blockers, stuck tickets, the queue screen, and the Go button for building.
4. **Prompts and review.** The prompt editor, templates, the review page and sending changes back.
5. **Plan to tickets.** Steps 2 to 4 of the workflow, and the final report.
6. **Make it installable.** One install command, a clear message if `t3` or `gh` is missing or signed out, an option to start at login, and updates that keep your data. The download is a single program with PHP built in, for Linux first.

After stage 3 it can work through tickets that already exist in another project. After stage 4 it can work on its own stage 5.

## What stage 1 showed

The answers are in [stage-1-findings.md](stage-1-findings.md). One question cannot be tested on demand: what a Claude usage limit looks like through the `t3` command.

## Decisions

Nothing is open. Settled so far:

- The name is Ticket Runner, in its own public repository, under the GPL 3 license.
- It is a local web app, not a T3 fork.
- It is built with Symfony. DDEV is for development only.
- It installs as a single program with PHP built in.
- The Go button offers stopping points for the current step.
- You choose the agent, model and effort for each step. Claude building and Codex reviewing is only the starting choice.
