-- Who does each step in a project. A step without a row has not been set up yet.
CREATE TABLE step_setting (
    project_id INTEGER NOT NULL REFERENCES project (id) ON DELETE CASCADE,
    step TEXT NOT NULL,
    agent TEXT NOT NULL,
    model TEXT NOT NULL,
    options TEXT NOT NULL DEFAULT '{}',
    time_limit INTEGER NOT NULL DEFAULT 7200 CHECK (time_limit > 0),
    PRIMARY KEY (project_id, step)
) STRICT;

-- The commit that last passed its tests, which is the only one that may be merged.
ALTER TABLE ticket ADD COLUMN tested_commit TEXT;
