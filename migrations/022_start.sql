-- start_at: the first step that the app does in this project. What comes before it was there already.
ALTER TABLE project ADD COLUMN start_at TEXT NOT NULL DEFAULT 'docs';
