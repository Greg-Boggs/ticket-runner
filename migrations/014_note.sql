-- What you asked for on the review page of an epic or a project, one row for each ticket that is still to be made from it.
-- epic_number: 0 stands for no epic. mark: goes into the issue, so that it is never made twice.
CREATE TABLE note (
    id INTEGER PRIMARY KEY,
    project_id INTEGER NOT NULL REFERENCES project (id) ON DELETE CASCADE,
    epic_number INTEGER NOT NULL,
    title TEXT NOT NULL,
    body TEXT NOT NULL,
    mark TEXT NOT NULL UNIQUE
) STRICT;
-- The only ticket to work on, by its id, after you sent notes on its PR. Empty if Go may take any ticket.
ALTER TABLE project ADD COLUMN stop_ticket INTEGER;
