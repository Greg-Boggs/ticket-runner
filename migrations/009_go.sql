-- The Go button.
-- going: you pressed Go, and the runner has not stopped since. stop_at: pr, epic or project.
-- stop_epic: the epic to finish if stop_at is epic. 0 stands for the tickets without an epic.
-- go_change: goes up each time you press something, so the runner cannot overwrite a choice it has not seen.
-- busy: the runner is in the middle of a ticket. It only means something while a runner is alive.
-- stop_problems: why the runner could not go on, as a JSON list of sentences.
ALTER TABLE project ADD COLUMN going INTEGER NOT NULL DEFAULT 0 CHECK (going IN (0, 1));
ALTER TABLE project ADD COLUMN stop_at TEXT NOT NULL DEFAULT 'epic';
ALTER TABLE project ADD COLUMN stop_epic INTEGER;
ALTER TABLE project ADD COLUMN go_change INTEGER NOT NULL DEFAULT 0;
ALTER TABLE project ADD COLUMN busy INTEGER NOT NULL DEFAULT 0 CHECK (busy IN (0, 1));
ALTER TABLE project ADD COLUMN stop_problems TEXT NOT NULL DEFAULT '[]';
