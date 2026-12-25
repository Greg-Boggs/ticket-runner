-- What blocked the ticket when the app last asked GitHub, as a JSON list like ["#12", "owner/name#3"].
ALTER TABLE ticket ADD COLUMN blocked_by TEXT NOT NULL DEFAULT '[]';
