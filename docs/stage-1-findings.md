# Stage 1 findings

Tested 2026-12-24 with `t3` 0.1.17, `gh` 2.108.0 and PHP 8.5 on Linux. These answer the questions in [plan.md](plan.md#questions-stage-1-must-answer).

Agent tests used small jobs on a small Claude model. No full ticket has gone from issue to merge yet.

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

Not tested: a Claude limit, and exactly what the `t3` command prints when one happens.

### 3. Can the app reconnect after a restart?

Yes, but **`t3 thread show` does not return the structured result**. It returns status, messages, the branch and the worktree path.

- Killing the waiting `t3` command does not stop the agent. It finishes normally.
- Asking the thread to submit its result again, with the same format, returned it. This costs one short agent turn.
- After a hard kill of the T3 server, T3 resumed the interrupted job by itself on restart, as a second run on the same thread.

`show` never says `waiting`. A thread with an open question shows as `running` with `pendingRequestCount` above zero.

### 4. Which permission mode do threads get?

`full-access` on the machine tested. The command has no flag for it, but `runtimeMode` appears in the JSON, so the app can check it. Where the default comes from is not confirmed.

### 5. Does the desktop app have to be open?

No. `t3 serve` ran a job with no desktop app attached to it. Some T3 server must be running, either the desktop app or the background service.

### 6. Can it ship as a single program?

Not answered yet. See [#9](https://github.com/Greg-Boggs/ticket-runner/issues/9).

## Changes this suggests to the plan

1. **Give each ticket a fixed branch name**, such as `ticket/289`. T3 refuses to start a thread on a branch that exists, so a crash cannot start the same ticket twice. To find the lost thread, list the project's threads by title, then read the branch with `show`. The list leaves the branch empty.
2. **After a restart, look before sending.** T3 resumes interrupted and limited threads by itself. A second message would queue extra work behind the first.
3. **Treat a `failed` thread as possibly waiting.** If the cause is a usage limit, wait for the reset. Do not count it as a failed attempt or a stuck ticket.
4. **Recover a lost result by asking again**, and use GitHub to confirm what happened, as the plan already does.

`gh` already covers the GitHub side: `issue create --parent --blocked-by`, `issue view --json subIssues,blockedBy`, and `pr merge --match-head-commit`. These were checked in the help text only.

## Still to prove

- Where the app gets the list of agents and models. No `t3` command prints it. See [#8](https://github.com/Greg-Boggs/ticket-runner/issues/8).
- One real ticket from issue to merged PR, including a failing test and a review. See [#7](https://github.com/Greg-Boggs/ticket-runner/issues/7).
- What a Claude usage limit looks like through the `t3` command.
