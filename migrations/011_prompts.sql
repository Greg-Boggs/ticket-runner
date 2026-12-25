-- A step can have its own prompt and time limit while it uses the agent of the build step.
CREATE TABLE new_step_setting (
    project_id INTEGER NOT NULL REFERENCES project (id) ON DELETE CASCADE,
    step TEXT NOT NULL,
    agent TEXT,
    model TEXT,
    options TEXT NOT NULL DEFAULT '{}',
    problem TEXT,
    time_limit INTEGER CHECK (time_limit > 0),
    prompt TEXT,
    PRIMARY KEY (project_id, step),
    CHECK ((agent IS NULL) = (model IS NULL))
) STRICT;
INSERT INTO new_step_setting (project_id, step, agent, model, options, problem, time_limit) SELECT project_id, step, agent, model, options, problem, time_limit FROM step_setting;
DROP TABLE step_setting;
ALTER TABLE new_step_setting RENAME TO step_setting;
