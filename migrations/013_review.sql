-- Where Go last reached its stopping point in each project, which is what the review page is about.
-- kind: pr, epic or project. epic_number: 0 stands for the tickets without an epic.
-- commit_sha: the commit under review. For an epic or a project that is where the main branch was.
-- go_change: the project's go_change at the time, to see whether you have pressed something since.
-- tests: what GitHub last said about that commit. asked_at: when the app last asked.
CREATE TABLE review (
    project_id INTEGER PRIMARY KEY REFERENCES project (id) ON DELETE CASCADE,
    kind TEXT NOT NULL,
    epic_number INTEGER,
    ticket_id INTEGER REFERENCES ticket (id) ON DELETE CASCADE,
    commit_sha TEXT NOT NULL,
    go_change INTEGER NOT NULL,
    at TEXT NOT NULL,
    tests TEXT,
    asked_at TEXT,
    CHECK ((kind = 'pr') = (ticket_id IS NOT NULL)),
    CHECK ((kind = 'epic') = (epic_number IS NOT NULL))
) STRICT;
