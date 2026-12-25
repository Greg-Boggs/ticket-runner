-- planned: 1 for an epic that the app made from the docs. It stays in the project while it has no tickets.
ALTER TABLE epic ADD COLUMN planned INTEGER NOT NULL DEFAULT 0 CHECK (planned IN (0, 1));

-- A note can be an epic now. SQLite cannot change a check, so this is the same table again.
CREATE TABLE new_note (
    id INTEGER PRIMARY KEY,
    project_id INTEGER NOT NULL REFERENCES project (id) ON DELETE CASCADE,
    epic_number INTEGER NOT NULL,
    title TEXT NOT NULL,
    body TEXT NOT NULL,
    mark TEXT NOT NULL UNIQUE,
    kind TEXT NOT NULL DEFAULT 'ticket' CHECK (kind IN ('ticket', 'docs', 'epic'))
) STRICT;
INSERT INTO new_note SELECT id, project_id, epic_number, title, body, mark, kind FROM note;
DROP TABLE note;
ALTER TABLE new_note RENAME TO note;
