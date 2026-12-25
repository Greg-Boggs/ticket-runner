-- ticketed: 1 once the app has the tickets of an epic that it made, so that it never asks for them again.
ALTER TABLE epic ADD COLUMN ticketed INTEGER NOT NULL DEFAULT 0 CHECK (ticketed IN (0, 1));

-- The epic that a job writes the tickets for.
ALTER TABLE job ADD COLUMN epic INTEGER;

-- kind: ticket (you asked for it on the review page), docs, epic, or planned (an agent wrote it for an epic).
-- blocked_by: what the ticket waits for, as JSON. A number is an issue. A text is the mark of a note that comes before it.
CREATE TABLE new_note (
    id INTEGER PRIMARY KEY,
    project_id INTEGER NOT NULL REFERENCES project (id) ON DELETE CASCADE,
    epic_number INTEGER NOT NULL,
    title TEXT NOT NULL,
    body TEXT NOT NULL,
    mark TEXT NOT NULL UNIQUE,
    kind TEXT NOT NULL DEFAULT 'ticket',
    blocked_by TEXT NOT NULL DEFAULT '[]'
) STRICT;
INSERT INTO new_note (id, project_id, epic_number, title, body, mark, kind) SELECT id, project_id, epic_number, title, body, mark, kind FROM note;
DROP TABLE note;
ALTER TABLE new_note RENAME TO note;
