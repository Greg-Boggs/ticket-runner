-- The plan that the docs are written from. Empty for a project whose tickets were already on GitHub.
ALTER TABLE project ADD COLUMN plan TEXT;
