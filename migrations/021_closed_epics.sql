-- closed: 1 once the app has seen that the epic is closed on GitHub, so that it does not ask again.
ALTER TABLE epic ADD COLUMN closed INTEGER NOT NULL DEFAULT 0 CHECK (closed IN (0, 1));
