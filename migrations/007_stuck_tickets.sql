-- Whether the issue has the label needs-human on GitHub, as far as the app knows.
ALTER TABLE ticket ADD COLUMN labelled INTEGER NOT NULL DEFAULT 0 CHECK (labelled IN (0, 1));
