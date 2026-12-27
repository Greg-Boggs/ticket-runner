-- What GitHub said when the app last asked for the open tickets of the project, as JSON. The queue screen compares it with the queue.
ALTER TABLE project ADD COLUMN github_looked_at INTEGER NOT NULL DEFAULT 0;
ALTER TABLE project ADD COLUMN github_tickets TEXT;
ALTER TABLE project ADD COLUMN github_problem TEXT;
