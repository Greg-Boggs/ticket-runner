-- The summary that an agent writes when the project is complete, or why there is none.
ALTER TABLE review ADD COLUMN summary TEXT;
ALTER TABLE review ADD COLUMN summary_problem TEXT;
