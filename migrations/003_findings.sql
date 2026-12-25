-- What the review of a ticket found, and what became of each finding.
CREATE TABLE finding (
    ticket_id INTEGER NOT NULL REFERENCES ticket (id) ON DELETE CASCADE,
    number INTEGER NOT NULL,
    severity TEXT NOT NULL,
    file TEXT NOT NULL,
    problem TEXT NOT NULL,
    fixed INTEGER CHECK (fixed IN (0, 1)),
    reason TEXT,
    PRIMARY KEY (ticket_id, number)
) STRICT;
