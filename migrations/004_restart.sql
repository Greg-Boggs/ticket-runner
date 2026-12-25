-- What the app needs to pick up a job again after it was stopped.
-- visit: the ticket's last history row when the job started. A job of the current visit has not been acted on yet.
-- commit_before, runs_before: where the branch and the thread were, to see what changed since.
ALTER TABLE job ADD COLUMN visit INTEGER;
ALTER TABLE job ADD COLUMN commit_before TEXT;
ALTER TABLE job ADD COLUMN runs_before INTEGER;
