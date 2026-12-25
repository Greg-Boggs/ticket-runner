CREATE TABLE project (
    id INTEGER PRIMARY KEY,
    name TEXT NOT NULL,
    repository TEXT NOT NULL,
    folder TEXT NOT NULL,
    github_account TEXT NOT NULL,
    allow_no_tests INTEGER NOT NULL DEFAULT 0 CHECK (allow_no_tests IN (0, 1)),
    created_at TEXT NOT NULL,
    UNIQUE (repository, folder)
) STRICT;

CREATE TABLE ticket (
    id INTEGER PRIMARY KEY,
    project_id INTEGER NOT NULL REFERENCES project (id) ON DELETE CASCADE,
    number INTEGER NOT NULL,
    epic_number INTEGER,
    title TEXT NOT NULL,
    position INTEGER NOT NULL,
    state TEXT NOT NULL DEFAULT 'waiting',
    reviewed INTEGER NOT NULL DEFAULT 0 CHECK (reviewed IN (0, 1)),
    test_fixes INTEGER NOT NULL DEFAULT 0,
    conflict_fixes INTEGER NOT NULL DEFAULT 0,
    stuck_reason TEXT,
    stuck_in TEXT,
    pr_number INTEGER,
    build_thread TEXT,
    UNIQUE (project_id, number)
) STRICT;

CREATE TABLE job (
    id INTEGER PRIMARY KEY,
    ticket_id INTEGER NOT NULL REFERENCES ticket (id) ON DELETE CASCADE,
    step TEXT NOT NULL,
    attempt INTEGER NOT NULL,
    prompt TEXT NOT NULL,
    agent TEXT NOT NULL,
    model TEXT NOT NULL,
    effort TEXT,
    thread TEXT,
    outcome TEXT,
    result TEXT,
    started_at TEXT NOT NULL,
    ended_at TEXT
) STRICT;

CREATE INDEX job_by_ticket ON job (ticket_id, id);

CREATE TABLE history (
    id INTEGER PRIMARY KEY,
    ticket_id INTEGER NOT NULL REFERENCES ticket (id) ON DELETE CASCADE,
    at TEXT NOT NULL,
    event TEXT NOT NULL,
    state TEXT NOT NULL,
    detail TEXT
) STRICT;

CREATE INDEX history_by_ticket ON history (ticket_id, id);
