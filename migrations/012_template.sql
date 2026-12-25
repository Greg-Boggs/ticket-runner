-- The setup that a new project starts with: a copy of the last one that was saved, without anything that belongs to one project.
CREATE TABLE template (
    step TEXT PRIMARY KEY,
    agent TEXT,
    model TEXT,
    options TEXT NOT NULL,
    time_limit INTEGER,
    prompt TEXT,
    CHECK ((agent IS NULL) = (model IS NULL))
) STRICT;
