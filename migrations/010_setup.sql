-- What T3 offered when the app last asked, as JSON. Asking takes some seconds.
ALTER TABLE project ADD COLUMN agents TEXT;
-- Why T3 would turn this choice down. Go is off until you make another one.
ALTER TABLE step_setting ADD COLUMN problem TEXT;
