-- docs: the ticket that writes the project's docs from the plan. It comes first, and its PR may only change documentation.
ALTER TABLE ticket ADD COLUMN kind TEXT NOT NULL DEFAULT 'ticket' CHECK (kind IN ('ticket', 'docs'));
ALTER TABLE note ADD COLUMN kind TEXT NOT NULL DEFAULT 'ticket' CHECK (kind IN ('ticket', 'docs'));
