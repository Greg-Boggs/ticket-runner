# Stage 1 findings

Tested 2026-12-24 with `t3` 0.1.17, `gh` 2.108.0 and PHP 8.5 on Linux. These answer the questions the [plan](plan.md) depended on.

Agent tests used small jobs on a small Claude model, with Codex as the reviewer.

## Answers

### 1. Does `t3 thread start` behave as described?

Yes. With `--wait --json` it prints `threadId`, `runId`, `status`, `reply`, `error` and the structured result as `output`.

| What happens | Exit code | What you get |
|---|---|---|
| Agent finishes | 0 | JSON with `status: completed` and `output` |
| Agent asks a question | 2 | JSON with `status: waiting` and no `output` |
| Unknown model, base branch or project | 1 | Plain text on stderr, no JSON, no thread created |
| Branch already exists | 1 | Plain text on stderr, no thread created |
| T3 is not running | 1 | Plain text on stderr |
| T3 dies while we wait | 1 | Plain text on stderr. **The job may still finish** |

Exit code 1 therefore does not mean the job failed. The app must look at the thread before deciding.

`t3 thread send` works on the same thread with a different result format each time. Sending to a thread that is waiting on a question answers it, and the original result format still applies.

### 2. What happens at a usage limit?

T3's local history held four real cases, all Codex. Each run ended as `failed`, with the error class `usage_limit` and a reset time. T3 then started a new run on the same thread between 2 and 5 seconds after the reset, and all four completed.

This is a setting in T3, "Resume after usage limits", and it is **off by default**.

The `t3` command does not pass on the error class or the reset time, only the text. These come from T3's own code, and the first one also from its history:

- Codex: `You’ve hit your usage limit. ... or try again at 4:30 PM.` The time is on the computer's own clock.
- Claude: `Claude usage limit reached. Send the message again once the limit resets.` There is no time in it.

If T3 is also set to snooze limited threads, `snoozedUntil` in `t3 thread show --json` holds the reset time.

Not tested: a real limit through the `t3` command, for either agent.

### 3. Can the app reconnect after a restart?

Yes, but **`t3 thread show` does not return the structured result**. It returns status, messages, the branch and the worktree path.

- Killing the waiting `t3` command does not stop the agent. It finishes normally.
- Asking the thread to submit its result again, with the same format, returned it. This costs one short agent turn.
- After a hard kill of the T3 server, T3 resumed the interrupted job by itself on restart, as a second run on the same thread.

`show` never says `waiting`. A thread with an open question shows as `running` with `pendingRequestCount` above zero.

### 4. Which permission mode do threads get?

`full-access` on the machine tested. The command has no flag for it, but `runtimeMode` appears in the JSON, so the app can check it.

Found in #42: the default is T3's own setting. `userdata/settings.json` in T3's data folder has it as `defaultRuntimeMode`, or for one project under `projectSettingsOverrides`, and leaves it out while it is `full-access`. A new thread got the mode of its project, or else the one for all projects. "Resume after usage limits" is `autoResumeLimitedThreads` in the same file.

### 5. Does the desktop app have to be open?

No. `t3 serve` ran a job with no desktop app attached to it. Some T3 server must be running, either the desktop app or the background service.

### 6. Can it ship as a single program?

Yes. A small Symfony 8.2 app was built with FrankenPHP's static builder and run with no PHP on the `PATH`.

- The file is 131 MB. It needs Linux with glibc 2.28 or newer.
- `./probe php-server --listen 127.0.0.1:47822` serves Twig pages, and `./probe php-cli bin/console ...` runs commands.
- Both used the same SQLite file at the same time, and both ran `t3` and `gh` with the existing sign-ins.
- The build took 24 minutes on a first run, about 8 of them exporting a 3.7 GB build image. CI should copy out the file and not export the image.

Things to design around:

- **It unpacks itself into the temp folder** at startup, 16 MB here, and leaves it there. It refuses to start if that folder is writable by other users and has no sticky bit. The app should set `TMPDIR` to its own private folder.
- **The web server does not know its own path.** `PHP_BINARY` is empty there, so it cannot use that to start the runner.
- **The builder chose PHP 8.6.1**, while development used 8.5. Decided in #40: the program has PHP 8.6, because its license fits with the GPL and the one of 8.5 does not. CI runs the tests on both.

The build file was FrankenPHP's documented one, with `dunglas/frankenphp:static-builder-gnu` and a `PHP_EXTENSIONS` list that includes `pdo_sqlite` and `pcntl`. It is now `packaging/build.sh`.

### 7. Where do the agent and model menus get their choices?

No `t3` command prints them, but two sources together cover it, and neither needs a sign-in.

- **Names:** `userdata/model-manifest.json` in T3's data folder lists each provider's models, with a display name and whether each is current or legacy.
- **Everything else:** ask T3 to start a thread from a base branch that does not exist. It checks the agent, model and options first, then refuses because of the branch, so nothing is created.

```
t3 thread start --provider codex --model gpt-6-luna --option reasoningEffort=? \
  --worktree no-such-branch --branch x <project> hi
```

| What is wrong | What T3 says |
|---|---|
| Agent is turned off | `Provider instance "cursor" is disabled for project ...` |
| Unknown model | `Model x is not advertised by provider codex. Advertised models: ...` (first eight only) |
| Unknown effort | `Option reasoningEffort must be one of: low, medium, high, xhigh, max.` |
| Nothing | `Base ref "no-such-branch" does not resolve to a commit` |

**An agent that T3 does not know, or that is not ready, is not refused.** T3 skips the checks and only complains about the branch, so a wrong agent looks like a right one. Ask for a model that cannot exist: an agent that works answers that it does not offer it.

**One call answers everything about a model.** Pass both `--option effort=?` and `--option reasoningEffort=?`. T3 says whether it offers the model, which of the two options the model has, and its values. A call takes about half a second, and 30 at the same time took 7 seconds.

The model file also lists models that your account does not have, so ask about each one.

A thread can change to another provider with `t3 thread configure`. A chat that Claude built and Codex carried on with still knew what had happened before.

The effort option is called `effort` for Claude and `reasoningEffort` for Codex, and the levels differ by model.

**Fallback:** if the file is missing or has changed, let the user type a model name and check it with the same dry run. The file is internal to T3, so it could change without notice.

T3's MCP server also returns the full list, but it needs its own browser sign-in. A token from `t3 auth session issue` was refused.

## The full loop

A script took one ticket from issue to merged PR in a private sandbox repository, in about two minutes. The build agent was told to plant a failing test and to miss one requirement, so that both fix steps had something to do.

| Step | What happened |
|---|---|
| Build | One PR on `ticket/1`. The PR number the agent gave matched GitHub |
| Tests | Failed, as planned |
| Fix tests | Same thread, new commit on the same branch, tests passed |
| Review | Codex, in a new thread. It found the missed requirement and one real bug that was not planted |
| Fix review | Same thread as the build. Both findings fixed, tests passed |
| Merge, old commit | Refused: `Head branch was modified. Review and try the merge again.` |
| Merge, tested commit | Merged, and GitHub closed the issue |

Not covered by the script: merge conflicts, a review with no findings, and an agent that disagrees with a finding. The app itself has since done all three for real.

## What this changed in the plan

1. **Give each ticket a fixed branch name**, such as `ticket/289`. T3 refuses to start a thread on a branch that exists, so a crash cannot start the same ticket twice. To find the lost thread, list the project's threads by title, then read the branch with `show`. The list leaves the branch empty.
2. **After a restart, look before sending.** T3 resumes interrupted and limited threads by itself. A second message would queue extra work behind the first.
3. **Treat a `failed` thread as possibly waiting.** If the cause is a usage limit, wait for the reset. Do not count it as a failed attempt or a stuck ticket.
4. **Recover a lost result by asking again**, and use GitHub to confirm what happened, as the plan already does.

`gh` refuses to print a test log that contains colour codes unless it gets `--allow-escape-sequences`. The stage 1 script did not check for this, so the agent that fixed the failing test probably worked without the log.

For some seconds after a push, GitHub's API can still name the old commit as the head of the PR. In one run the app reviewed the old code and posted the review on the new commit. The app now asks the Git server which commit a branch is at.

An agent's worktree does not follow the branch. After someone else pushed, the building agent turned down a correct finding, because the bug was not in its own older copy. Every message to that thread now names the commit to work from.

If the app is killed while it waits, its `t3` command lives on until the agent is done. That command must not inherit the app's lock file, or the app cannot start again until then.

`gh` already covers the GitHub side: `issue create --parent --blocked-by`, `issue view --json subIssues,blockedBy`, and `pr merge --match-head-commit`. The first and last have been used for real, and the parent and blocker fields were read back correctly.

## Still to prove

- That a real usage limit looks this way through the `t3` command.
