-- A job whose agent hit a usage limit waits until T3 resumes the thread.
-- limited_run: which of the thread's runs hit the limit. limited_at and limit_resets_at are empty when it is not waiting.
-- paused_seconds: time spent waiting so far, which does not count against the job's time limit.
ALTER TABLE job ADD COLUMN limited_run INTEGER;
ALTER TABLE job ADD COLUMN limited_at TEXT;
ALTER TABLE job ADD COLUMN limit_resets_at TEXT;
ALTER TABLE job ADD COLUMN paused_seconds INTEGER NOT NULL DEFAULT 0;
