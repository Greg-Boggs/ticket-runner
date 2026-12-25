-- The epics that a project's chosen tickets belong to.
CREATE TABLE epic (
    project_id INTEGER NOT NULL REFERENCES project (id) ON DELETE CASCADE,
    number INTEGER NOT NULL,
    title TEXT NOT NULL,
    PRIMARY KEY (project_id, number)
) STRICT;
